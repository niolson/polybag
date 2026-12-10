<?php

namespace App\Filament\Widgets;

use App\DataTransferObjects\OpenShipmentsBreakdownRow;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentGrouping;
use App\Filament\Pages\GeneratePickBatch;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\ShipmentResource;
use App\Models\Channel;
use App\Models\Client;
use App\Models\Location;
use App\Services\OpenShipmentsBreakdown;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Contracts\View\View;

/**
 * A single Dashboard table of every open Shipment, switchable between
 * Shipping Method, Channel (only when the tenant has more than one channel),
 * and Client (only when multi-client mode is enabled).
 */
class OpenShipmentsBreakdownWidget extends BaseWidget
{
    protected static ?int $sort = -2;

    protected int|string|array $columnSpan = 'full';

    public string $grouping = ShipmentGrouping::ShippingMethod->value;

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Packer) ?? false;
    }

    /**
     * Groupings offered by the switcher, in display order.
     *
     * Channel is omitted for single-channel tenants unless open shipments are
     * actually split across multiple channel rows (e.g. an inactive channel or
     * unmapped orders). Client is shown only in multi-client mode.
     *
     * @return list<ShipmentGrouping>
     */
    public function availableGroupings(): array
    {
        $groupings = [ShipmentGrouping::ShippingMethod];

        if ($this->hasMultipleChannels()) {
            $groupings[] = ShipmentGrouping::Channel;
        }

        if ((bool) app(SettingsService::class)->get('multi_client_enabled', false)) {
            $groupings[] = ShipmentGrouping::Client;
        }

        return $groupings;
    }

    public function activeGrouping(): ShipmentGrouping
    {
        $selected = ShipmentGrouping::tryFrom($this->grouping);
        $available = $this->availableGroupings();

        if ($selected !== null && in_array($selected, $available, true)) {
            return $selected;
        }

        return $available[0];
    }

    public function setGrouping(string $grouping): void
    {
        $selected = ShipmentGrouping::tryFrom($grouping);

        if ($selected !== null && in_array($selected, $this->availableGroupings(), true)) {
            $this->grouping = $selected->value;
        }
    }

    public function table(Table $table): Table
    {
        $settings = app(SettingsService::class);

        return $table
            ->header(fn (): View => view('filament.widgets.open-shipments-header', [
                'groupings' => $this->availableGroupings(),
                'active' => $this->activeGrouping(),
            ]))
            // A table widget polls through its table, not `$pollingInterval`.
            ->poll('60s')
            ->records(fn (): array => $this->records())
            ->columns([
                TextColumn::make('name')
                    ->label(fn (): string => $this->activeGrouping()->label())
                    ->weight(FontWeight::Medium)
                    ->formatStateUsing(fn (string $state, array $record): string => $record['inactive'] ? "{$state} (inactive)" : $state)
                    // A Shipment with no method cannot have a label bought.
                    ->color(fn (array $record): ?string => $record['record_id'] === null && $this->activeGrouping() === ShipmentGrouping::ShippingMethod ? 'warning' : null)
                    ->icon(fn (array $record): ?string => $record['record_id'] === null && $this->activeGrouping() === ShipmentGrouping::ShippingMethod ? 'heroicon-m-exclamation-triangle' : null)
                    ->url(fn (array $record): ?string => $this->nameUrl($record)),
                TextColumn::make('open')
                    ->label('Open')
                    ->numeric()
                    ->url(fn (array $record): string => $this->shipmentsUrl($record)),
                TextColumn::make('pending')
                    ->label('Pending')
                    ->numeric()
                    ->placeholder('—')
                    ->tooltip(fn (array $record): ?string => $this->waveUrl($record, 'pending') === null ? null : 'Generate a pick batch')
                    ->url(fn (array $record): ?string => $this->waveUrl($record, 'pending'))
                    ->visible(fn (): bool => (bool) $settings->get('picking_enabled', false)),
                TextColumn::make('batched')
                    ->label('Batched')
                    ->numeric()
                    ->placeholder('—')
                    ->visible(fn (): bool => (bool) $settings->get('picking_enabled', false)),
                TextColumn::make('picked')
                    ->label('Picked')
                    ->numeric()
                    ->placeholder('—')
                    ->visible(fn (): bool => (bool) $settings->get('picking_enabled', false)),
                TextColumn::make('to_print')
                    ->label('To Print')
                    ->numeric()
                    ->placeholder('—')
                    ->tooltip(fn (array $record): ?string => $this->waveUrl($record, 'to_print') === null ? null : 'Print pack slips')
                    ->url(fn (array $record): ?string => $this->waveUrl($record, 'to_print'))
                    ->visible(fn (): bool => $settings->packSlipsEnabled()),
                TextColumn::make('past_ship_by')
                    ->label('Past Ship-By')
                    ->badge()
                    ->color('danger')
                    ->placeholder('—')
                    ->url(fn (array $record): ?string => $record['past_ship_by'] === null ? null : $this->shipmentsUrl($record, ShipByDue::Overdue)),
                TextColumn::make('due_today')
                    ->label('Due Today')
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->url(fn (array $record): ?string => $record['due_today'] === null ? null : $this->shipmentsUrl($record, ShipByDue::Today)),
                TextColumn::make('oldest_waiting_at')
                    ->label('Oldest Waiting')
                    ->placeholder('—')
                    ->formatStateUsing(fn (CarbonImmutable $state): string => self::formatWaitingSince($state))
                    ->tooltip(fn (array $record): ?string => $record['oldest_waiting_at']?->format('M j, Y g:i A T'))
                    ->url(fn (array $record): ?string => $record['oldest_shipment_id'] === null
                        ? null
                        : ShipmentResource::getUrl('view', ['record' => $record['oldest_shipment_id']])),
            ])
            ->paginated(false);
    }

    /**
     * When the oldest open order was placed, in the default location's timezone:
     * the time alone today, with the date otherwise.
     */
    public static function formatWaitingSince(CarbonImmutable $at): string
    {
        $now = now(Location::timezone());

        return match (true) {
            $at->isSameDay($now) => $at->format('\T\o\d\a\y, g:i A'),
            $at->isSameYear($now) => $at->format('M j, g:i A'),
            default => $at->format('M j, Y, g:i A'),
        };
    }

    private function hasMultipleChannels(): bool
    {
        if (Channel::query()->where('active', true)->limit(2)->count() > 1) {
            return true;
        }

        return count(app(OpenShipmentsBreakdown::class)->rows(ShipmentGrouping::Channel)) > 1;
    }

    /**
     * Where the row's name links, if anywhere.
     *
     * @param  array<string, mixed>  $record
     */
    private function nameUrl(array $record): ?string
    {
        if ($this->activeGrouping() !== ShipmentGrouping::Client || $record['record_id'] === null) {
            return null;
        }

        // The policy decides by role, so an unsaved Client with the row's key
        // stands in for loading each row's Client.
        $client = (new Client)->forceFill(['id' => $record['record_id']]);

        return ClientResource::canEdit($client)
            ? ClientResource::getUrl('edit', ['record' => $record['record_id']])
            : null;
    }

    /**
     * The breakdown as table records, keyed by record ID and `none`. A count of 0
     * is null, so it shows as a dash with no link.
     *
     * @return array<string, array<string, mixed>>
     */
    private function records(): array
    {
        $records = [];

        foreach (app(OpenShipmentsBreakdown::class)->rows($this->activeGrouping()) as $row) {
            $records[$row->recordId === null ? 'none' : (string) $row->recordId] = self::toRecord($row);
        }

        return $records;
    }

    /**
     * @return array<string, mixed>
     */
    private static function toRecord(OpenShipmentsBreakdownRow $row): array
    {
        $count = fn (?int $count): ?int => $count === 0 ? null : $count;

        return [
            'record_id' => $row->recordId,
            'name' => $row->name,
            'inactive' => $row->inactive,
            'open' => $row->open,
            'pending' => $count($row->pending),
            'batched' => $count($row->batched),
            'picked' => $count($row->picked),
            'to_print' => $count($row->toPrint),
            'past_ship_by' => $count($row->pastShipBy),
            'due_today' => $count($row->dueToday),
            'oldest_waiting_at' => $row->oldestWaitingAt,
            'oldest_shipment_id' => $row->oldestShipmentId,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function shipmentsUrl(array $record, ?ShipByDue $shipByDue = null): string
    {
        return ShipmentResource::openShipmentsUrl(
            ...$this->activeGrouping()->listFilters($record['record_id']),
            shipByDue: $shipByDue,
        );
    }

    /**
     * The wave page a Pending or To Print count opens, for a row it can select:
     * the wave pages offer no "none" choice.
     *
     * @param  array<string, mixed>  $record
     * @param  'pending'|'to_print'  $count
     */
    private function waveUrl(array $record, string $count): ?string
    {
        if ($record['record_id'] === null || $record[$count] === null) {
            return null;
        }

        $filters = $this->activeGrouping()->waveFilters($record['record_id']);

        return $count === 'pending'
            ? GeneratePickBatch::waveUrl(...$filters)
            : PrintPackSlips::waveUrl(...$filters);
    }
}
