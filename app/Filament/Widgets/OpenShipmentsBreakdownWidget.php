<?php

namespace App\Filament\Widgets;

use App\DataTransferObjects\OpenShipmentsBreakdownRow;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentGrouping;
use App\Filament\Pages\GeneratePickBatch;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\ShipmentResource;
use App\Models\Location;
use App\Services\OpenShipmentsBreakdown;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

/**
 * A Dashboard table of every open Shipment, one row per Channel, Shipping
 * Method or Client (`ShipmentGrouping`). Each count links to the Shipments it
 * counts; Pending and To Print link to the wave pages for the row.
 */
abstract class OpenShipmentsBreakdownWidget extends BaseWidget
{
    protected int|string|array $columnSpan = 'full';

    abstract protected static function grouping(): ShipmentGrouping;

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Packer) ?? false;
    }

    /**
     * Where the row's name links, if anywhere.
     *
     * @param  array<string, mixed>  $record
     */
    protected function nameUrl(array $record): ?string
    {
        return null;
    }

    public function table(Table $table): Table
    {
        $grouping = static::grouping();
        $settings = app(SettingsService::class);

        return $table
            ->heading("Open Shipments by {$grouping->label()}")
            // A table widget polls through its table, not `$pollingInterval`.
            ->poll('60s')
            ->records(fn (): array => $this->records())
            ->columns([
                TextColumn::make('name')
                    ->label($grouping->label())
                    ->weight(FontWeight::Medium)
                    ->formatStateUsing(fn (string $state, array $record): string => $record['inactive'] ? "{$state} (inactive)" : $state)
                    // A Shipment with no method cannot have a label bought.
                    ->color(fn (array $record): ?string => $record['record_id'] === null && $grouping === ShipmentGrouping::ShippingMethod ? 'warning' : null)
                    ->icon(fn (array $record): ?string => $record['record_id'] === null && $grouping === ShipmentGrouping::ShippingMethod ? 'heroicon-m-exclamation-triangle' : null)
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

    /**
     * The breakdown as table records, keyed by record ID and `none`. A count of 0
     * is null, so it shows as a dash with no link.
     *
     * @return array<string, array<string, mixed>>
     */
    private function records(): array
    {
        $records = [];

        foreach (app(OpenShipmentsBreakdown::class)->rows(static::grouping()) as $row) {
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
            ...static::grouping()->listFilters($record['record_id']),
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

        $filters = static::grouping()->waveFilters($record['record_id']);

        return $count === 'pending'
            ? GeneratePickBatch::waveUrl(...$filters)
            : PrintPackSlips::waveUrl(...$filters);
    }
}
