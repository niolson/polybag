<?php

namespace App\Filament\Pages;

use App\DataTransferObjects\PickBatchPreview;
use App\DataTransferObjects\WaveFilters;
use App\Enums\DeliverabilityGroup;
use App\Enums\OrderShape;
use App\Enums\ShipByDue;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Models\Client;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use App\Services\WaveFilterOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class GeneratePickBatch extends Page implements HasForms
{
    use InteractsWithForms;

    /**
     * The query parameters a Dashboard link pre-fills the filters from.
     */
    private const LINK_PARAMETERS = ['client_id', 'channel_ids', 'shipping_method_ids'];

    public ?array $data = [];

    /**
     * Read once per request: the filter options, the warning and its message
     * all ask it.
     */
    private ?WaveFilterOptions $waveFilterOptions = null;

    /**
     * Reached from the Pick Batches list, which stays highlighted in the sidebar.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.generate-pick-batch';

    protected static ?string $slug = 'generate-pick-batch';

    protected ?string $heading = 'Generate Pick Batch';

    public static function canAccess(): bool
    {
        return auth()->check()
            && app(SettingsService::class)->get('picking_enabled', false);
    }

    /**
     * The page with a Dashboard row's slice already selected. A link without a
     * Client leaves the multi-client Client field for the operator to choose.
     */
    public static function waveUrl(?int $clientId = null, ?int $channelId = null, ?int $shippingMethodId = null): string
    {
        return static::getUrl(array_filter([
            'client_id' => $clientId,
            'channel_ids' => $channelId === null ? null : [$channelId],
            'shipping_method_ids' => $shippingMethodId === null ? null : [$shippingMethodId],
        ], fn (mixed $value): bool => $value !== null));
    }

    private function defaultClientId(): ?int
    {
        return Client::query()
            ->where('active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->value('id');
    }

    /**
     * A plain visit gets the default Client; a link's filters are taken as they
     * are, so an ID that no longer resolves matches nothing rather than all.
     */
    public function mount(): void
    {
        $query = request()->query();
        $isLink = Arr::hasAny($query, self::LINK_PARAMETERS);

        $this->form->fill([
            'batch_size' => 25,
            'client_id' => $isLink ? WaveFilters::id($query['client_id'] ?? null) : $this->defaultClientId(),
            'channel_ids' => WaveFilters::ids($query['channel_ids'] ?? null),
            'shipping_method_ids' => WaveFilters::ids($query['shipping_method_ids'] ?? null),
            'ship_by_due' => null,
            'order_shape' => null,
            'deliverability' => null,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Callout::make('A filter could not be applied')
                    ->warning()
                    ->description(fn (): string => $this->unresolvedFiltersMessage())
                    ->visible(fn (): bool => $this->unresolvedFilters() !== []),
                Section::make()
                    ->schema([
                        TextInput::make('batch_size')
                            ->label('Batch Size')
                            ->helperText('Maximum number of orders to include in this batch.')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->maxValue(500)
                            ->default(25),
                        Select::make('client_id')
                            ->label('Client')
                            ->options(fn (): array => $this->waveFilterOptions()->clients())
                            ->placeholder('Select a client')
                            ->required(fn (): bool => $this->multiClient())
                            ->searchable()
                            ->live()
                            ->visible(fn (): bool => $this->multiClient()),
                        Select::make('channel_ids')
                            ->label('Channels')
                            ->multiple()
                            ->options(fn (): array => $this->waveFilterOptions()->channels())
                            ->placeholder('All channels')
                            ->searchable()
                            ->live(),
                        Select::make('shipping_method_ids')
                            ->label('Shipping Methods')
                            ->multiple()
                            ->options(fn (): array => $this->waveFilterOptions()->shippingMethods())
                            ->placeholder('All methods')
                            ->searchable()
                            ->live(),
                        Select::make('ship_by_due')
                            ->label('Ship By')
                            ->options(ShipByDue::class)
                            ->placeholder('All')
                            ->live(),
                        Select::make('order_shape')
                            ->label('Order Shape')
                            ->options(OrderShape::class)
                            ->placeholder('Any')
                            ->live(),
                        Select::make('deliverability')
                            ->label('Deliverability')
                            ->options(DeliverabilityGroup::class)
                            ->placeholder('Any')
                            ->live(),
                        View::make('filament.pages.generate-pick-batch-preview')
                            ->viewData(fn (): array => ['preview' => $this->preview()]),
                    ])
                    ->footerActions([
                        Action::make('generate')
                            ->label('Generate Batch')
                            ->action(fn () => $this->generate()),
                    ]),
            ])
            ->statePath('data');
    }

    /**
     * The pending Shipments the current filters match, or null while a
     * multi-client operator has yet to choose the Client: a batch holds one.
     */
    public function preview(): ?PickBatchPreview
    {
        if ($this->multiClient() && blank($this->data['client_id'] ?? null)) {
            return null;
        }

        return app(PickBatchService::class)->preview($this->waveFilters($this->data ?? []));
    }

    public function generate(): void
    {
        $data = $this->form->getState();

        $batch = app(PickBatchService::class)->autoGenerate(
            batchSize: (int) $data['batch_size'],
            filters: $this->waveFilters($data),
            user: auth()->user(),
        );

        if ($batch === null) {
            Notification::make()
                ->warning()
                ->title('No Open Shipments')
                ->body('There are no open shipments waiting to be picked that match the selected filters.')
                ->send();

            return;
        }

        $this->redirect(PickBatchResource::getUrl('view', ['record' => $batch]));
    }

    /**
     * The filters naming a Client, Channel or Shipping Method the page does not
     * offer, read from the form as it stands, so the warning goes once they are
     * changed.
     *
     * @return list<string>
     */
    public function unresolvedFilters(): array
    {
        return $this->waveFilterOptions()->unresolvedIn($this->waveFilters($this->data ?? []));
    }

    private function unresolvedFiltersMessage(): string
    {
        return WaveFilterOptions::describeUnresolved($this->unresolvedFilters(), 'no orders match').' Choose another or clear it.';
    }

    private function waveFilterOptions(): WaveFilterOptions
    {
        return $this->waveFilterOptions ??= app(WaveFilterOptions::class);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function waveFilters(array $state): WaveFilters
    {
        return new WaveFilters(
            clientId: $this->multiClient() ? WaveFilters::id($state['client_id'] ?? null) : null,
            channelIds: WaveFilters::ids($state['channel_ids'] ?? null),
            shippingMethodIds: WaveFilters::ids($state['shipping_method_ids'] ?? null),
            shipByDue: ShipByDue::fromState($state['ship_by_due'] ?? null),
            orderShape: OrderShape::fromState($state['order_shape'] ?? null),
            deliverability: DeliverabilityGroup::fromState($state['deliverability'] ?? null),
        );
    }

    private function multiClient(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }
}
