<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Enums\ShippingRuleGroup;
use App\Filament\Pages\TestShippingRules;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\ShippingRule;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

class ListShippingRules extends ListRecords
{
    protected static string $resource = ShippingRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testRules')
                ->label('Test rules')
                ->icon(Heroicon::OutlinedBeaker)
                ->color('gray')
                ->url(fn (): string => TestShippingRules::getUrl())
                ->authorize(fn (): bool => TestShippingRules::canAccess()),
            CreateAction::make()
                ->url(fn (): string => ShippingRuleResource::getUrl(
                    'create',
                    $this->activeTab === ShippingRulesTable::ROUTING_TAB
                        ? ['group' => ShippingRuleGroup::Routing->value]
                        : [],
                )),
        ];
    }

    /**
     * Guardrails & Options tab and Service Routing tab (with Prefer/Require
     * drag-to-reorder priority list and additive Also rate-shop section below).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            ShippingRulesTable::GUARDRAILS_TAB => Tab::make('Guardrails & Options')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('group', ShippingRuleGroup::Guardrail->value)),
            ShippingRulesTable::ROUTING_TAB => Tab::make('Service Routing')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->where('group', ShippingRuleGroup::Routing->value)
                    ->whereDoesntHave('actions', fn (Builder $actions) => $actions->where('type', AlsoRateShopAction::KEY))),
        ];
    }

    public function getFooter(): ?View
    {
        if ($this->activeTab !== ShippingRulesTable::ROUTING_TAB) {
            return null;
        }

        return view('filament.resources.shipping-rules.also-rate-shop-section');
    }

    /**
     * Only Prefer and Require rules are priority-ordered: any other key sent
     * (Guardrail or Also rate-shop) is dropped so its priority never changes.
     *
     * @param  array<int|string, int|string>  $order
     */
    #[Exposed]
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        $prioritized = ShippingRule::query()
            ->prioritizedRouting()
            ->whereKey(array_values($order))
            ->pluck('id')
            ->map(fn (int $id): string => (string) $id)
            ->all();

        parent::reorderTable(
            array_values(array_filter($order, fn (int|string $key): bool => in_array((string) $key, $prioritized, true))),
            $draggedRecordKey,
        );
    }
}
