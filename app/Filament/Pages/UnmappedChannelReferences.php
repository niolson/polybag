<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Models\Channel;
use App\Models\ChannelAlias;
use App\Models\Shipment;
use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class UnmappedChannelReferences extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-link';

    protected static ?string $navigationLabel = 'Map Channel Refs';

    protected static ?string $title = 'Map Channel References';

    protected static UnitEnum|string|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.unmapped-channel-references';

    public static function canAccess(): bool
    {
        return auth()->user()->role->isAtLeast(Role::Manager);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Cache::remember('nav:unmapped_channel_references', 60, fn (): int => DB::query()
            ->fromSub(static::unmappedReferences(), 'unmapped')
            ->count());

        return $count > 0 ? number_format($count) : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * One row per unmapped reference (per client), as the table lists them.
     * Aliases belong to a client, so a reference one client has mapped stays
     * listed for every other client still waiting on it.
     *
     * @return Builder<Shipment>
     */
    public static function unmappedReferences(): Builder
    {
        return Shipment::query()
            ->selectRaw('MIN(id) as id, channel_reference, client_id, COUNT(*) as shipment_count')
            ->whereNotNull('channel_reference')
            ->where('channel_reference', '!=', '')
            ->whereNull('channel_id')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('channel_aliases')
                    ->whereColumn('channel_aliases.reference', 'shipments.channel_reference')
                    ->whereColumn('channel_aliases.client_id', 'shipments.client_id');
            })
            ->groupBy('channel_reference', 'client_id');
    }

    public function table(Table $table): Table
    {
        $multiClient = app(SettingsService::class)->get('multi_client_enabled', false);

        return $table
            ->emptyStateHeading('No unmapped references')
            ->query(static::unmappedReferences())
            ->defaultSort('channel_reference')
            ->defaultKeySort(false)
            ->columns([
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->visible($multiClient),
                Tables\Columns\TextColumn::make('channel_reference')
                    ->label('Reference')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('shipment_count')
                    ->label('Shipments')
                    ->sortable(),
            ])
            ->recordActions([
                Actions\Action::make('assign')
                    ->label('Map')
                    ->modalSubmitActionLabel('Map')
                    ->icon('heroicon-o-link')
                    ->form([
                        Forms\Components\Select::make('channel_id')
                            ->label('Channel')
                            ->options(Channel::query()->pluck('name', 'id'))
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (Shipment $record, array $data): void {
                        $reference = $record->channel_reference;
                        $channelId = $data['channel_id'];

                        $updated = ChannelAlias::create([
                            'client_id' => $record->client_id,
                            'reference' => $reference,
                            'channel_id' => $channelId,
                        ])->mapUnmappedShipments();

                        Notification::make()
                            ->success()
                            ->title("Mapped. {$updated} shipment(s) updated")
                            ->send();
                    }),
            ]);
    }

    public function resolveTableRecord(?string $key): ?Model
    {
        return Shipment::find($key);
    }
}
