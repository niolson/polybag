<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Support\CarrierLogoColumn;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Services\PostageSources\MethodSourceAllowance;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

/**
 * What the method buys: each service it lists, and whether rate shopping
 * buys it or only a rule does (shipping-rules PRD decision 1,
 * `shipping-rules/08`). Stored as `excluded_from_rate_shopping`.
 */
class CarrierServicesRelationManager extends RelationManager
{
    /**
     * What *Only by rules* means.
     */
    private const ONLY_BY_RULES_HELP = 'Only by rules: the method quotes it, but automation buys it only when a shipping rule picks it (Try first) or lets it compete (Also compare). Packers can still choose it.';

    /**
     * The choices, keyed by the stored flag.
     *
     * @var array<int, string>
     */
    private const BOUGHT_BY = [
        0 => 'Rate shopping',
        1 => 'Only by rules',
    ];

    protected static string $relationship = 'carrierServices';

    /**
     * The *Only by rules* services and the rules that buy them, read once per
     * render (`shipping-rules/08` decision 4). Nothing about who listed a
     * service is stored.
     *
     * @var array<int, array{service: CarrierService, rules: Collection<int, ShippingRule>}>|null
     */
    private ?array $onlyByRules = null;

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->description(self::ONLY_BY_RULES_HELP)
            ->columns([
                CarrierLogoColumn::make('carrier.name', fn ($record) => $record->carrier),
                Tables\Columns\TextColumn::make('service_code'),
                Tables\Columns\TextColumn::make('name'),
                // Nothing buys a service unless it and its carrier are both
                // active; the Ship page shows its offers grayed out.
                Tables\Columns\IconColumn::make('active')
                    ->label('Active')
                    ->boolean()
                    ->state(fn (CarrierService $record): bool => $record->active && $record->carrier?->active)
                    ->tooltip(fn (CarrierService $record): ?string => match (true) {
                        ! $record->active => 'Inactive: nothing buys this service. Its offers show grayed out on the Ship page.',
                        ! $record->carrier?->active => "{$record->carrier?->label()} is inactive: nothing buys this service. Its offers show grayed out on the Ship page.",
                        default => null,
                    }),
                Tables\Columns\SelectColumn::make('excluded_from_rate_shopping')
                    ->label('Bought by')
                    ->options(self::BOUGHT_BY)
                    ->selectablePlaceholder(false)
                    ->state(fn (CarrierService $record): int => (int) (bool) $record->getAttribute('excluded_from_rate_shopping'))
                    ->updateStateUsing(function (CarrierService $record, mixed $state): mixed {
                        $this->method()->carrierServices()->updateExistingPivot($record->getKey(), ['excluded_from_rate_shopping' => (bool) $state]);
                        $this->onlyByRules = null;

                        return $state;
                    })
                    // An editable column never asks the policy, so the
                    // Admin-only rule (`warehouse-permissions/02`) is said here.
                    ->disabled(fn (): bool => ! $this->canChangeMethod()),
                Tables\Columns\TextColumn::make('buying_rules')
                    ->label('Rules')
                    ->state(fn (CarrierService $record): ?HtmlString => $this->buyingRulesFor($record))
                    ->wrap(),
            ])
            ->headerActions([
                Actions\AttachAction::make()
                    ->preloadRecordSelect()
                    ->schema(fn (Actions\AttachAction $action): array => [
                        $action->getRecordSelect(),
                        Forms\Components\Select::make('excluded_from_rate_shopping')
                            ->label('Bought by')
                            ->options(self::BOUGHT_BY)
                            ->default(0)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->helperText(self::ONLY_BY_RULES_HELP),
                    ])
                    ->mutateDataUsing(fn (array $data): array => [
                        ...$data,
                        'excluded_from_rate_shopping' => (bool) ($data['excluded_from_rate_shopping'] ?? false),
                    ])
                    ->after(function (): void {
                        $this->onlyByRules = null;
                    }),
            ])
            ->recordActions([
                // The cleanup for a service no rule buys any more
                // (`shipping-rules/08` decision 4).
                Actions\DetachAction::make('remove')
                    ->label('Remove')
                    ->color('warning')
                    ->modalHeading(fn (CarrierService $record): string => "Remove {$record->carrier?->label()} {$record->name}?")
                    ->modalDescription('No enabled shipping rule buys it here, and rate shopping doesn\'t, so automation never buys it on this method. Removing it stops the method quoting it.')
                    ->visible(fn (CarrierService $record): bool => $this->noRuleBuys($record)),
                Actions\DetachAction::make()
                    ->hidden(fn (CarrierService $record): bool => $this->noRuleBuys($record)),
            ])
            ->groupedBulkActions([
                Actions\DetachBulkAction::make(),
            ]);
    }

    /**
     * Who buys an *Only by rules* service: the enabled rules in scope that buy
     * it here, linked, with their clients in multi-client mode. Or a warning
     * that none does.
     */
    private function buyingRulesFor(CarrierService $record): ?HtmlString
    {
        $entry = $this->onlyByRules()[$record->getKey()] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['rules']->isEmpty()) {
            return new HtmlString('<span class="text-warning-600 dark:text-warning-400">'
                .e('Automation never buys this on this method: it is bought only by rules, and no enabled rule here buys it.')
                .'</span>');
        }

        $multiClient = ShippingRuleForm::multiClientEnabled();

        return new HtmlString($entry['rules']
            ->map(function (ShippingRule $rule) use ($multiClient): string {
                $url = ShippingRuleResource::getUrl(auth()->user()?->can('update', $rule) ? 'edit' : 'view', ['record' => $rule]);
                $link = '<a href="'.e($url).'" class="text-primary-600 underline">'.e($rule->name).'</a>';

                if (! $multiClient) {
                    return $link;
                }

                $clients = $rule->clients->pluck('name');

                return $link.' '.e($clients->isEmpty() ? '(every client)' : "(for {$clients->implode(', ')})");
            })
            ->implode('<br>'));
    }

    /**
     * Whether it is listed *Only by rules* and no enabled rule buys it here,
     * so **Remove** is offered. A Manager never gets it.
     */
    private function noRuleBuys(CarrierService $record): bool
    {
        return $this->canChangeMethod()
            && ($this->onlyByRules()[$record->getKey()]['rules'] ?? null)?->isEmpty() === true;
    }

    /**
     * @return array<int, array{service: CarrierService, rules: Collection<int, ShippingRule>}>
     */
    private function onlyByRules(): array
    {
        return $this->onlyByRules ??= app(MethodSourceAllowance::class)->onlyByRulesServices($this->method());
    }

    private function canChangeMethod(): bool
    {
        return auth()->user()?->can('update', $this->getOwnerRecord()) ?? false;
    }

    private function method(): ShippingMethod
    {
        /** @var ShippingMethod */
        return $this->getOwnerRecord();
    }
}
