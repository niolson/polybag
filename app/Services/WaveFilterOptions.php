<?php

namespace App\Services;

use App\DataTransferObjects\WaveFilters;
use App\Enums\ShipmentStatus;
use App\Models\Channel;
use App\Models\Client;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * The Clients, Channels and Shipping Methods Generate Pick Batch and Print Pack
 * Slips offer as wave filters: every active one, and any inactive one that still
 * has open Shipments, marked inactive, so retired work can still be pulled and a
 * Dashboard row (which lists only records with open work) always resolves.
 *
 * Each list is read once per instance. A page holds one instance for a request,
 * so the options, the warning and its message share one read.
 */
class WaveFilterOptions
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $lists = [];

    /**
     * @return array<int, string>
     */
    public function clients(): array
    {
        return $this->lists['clients'] ??= $this->options(Client::query());
    }

    /**
     * @return array<int, string>
     */
    public function channels(): array
    {
        return $this->lists['channels'] ??= $this->options(Channel::query());
    }

    /**
     * @return array<int, string>
     */
    public function shippingMethods(): array
    {
        return $this->lists['shipping_methods'] ??= $this->options(ShippingMethod::query());
    }

    /**
     * The filters naming a record not among the options: deleted, or inactive
     * with no open work. They stay applied and match nothing.
     *
     * @return list<string>
     */
    public function unresolvedIn(WaveFilters $filters): array
    {
        return array_keys(array_filter([
            'client' => $filters->clientId !== null && ! array_key_exists($filters->clientId, $this->clients()),
            'channel' => array_diff($filters->channelIds, array_keys($this->channels())) !== [],
            'shipping method' => array_diff($filters->shippingMethodIds, array_keys($this->shippingMethods())) !== [],
        ]));
    }

    /**
     * What the warning says about the filters `unresolvedIn()` names.
     *
     * @param  list<string>  $filters
     */
    public static function describeUnresolved(array $filters, string $nothingMatches): string
    {
        $named = Arr::join(array_map(fn (string $filter): string => "a {$filter}", $filters), ', ', ' and ');
        $single = count($filters) === 1;

        return sprintf(
            '%s %s that no longer %s or %s no open orders, so %s.',
            $single ? 'This filter names' : 'These filters name',
            $named,
            $single ? 'exists' : 'exist',
            $single ? 'has' : 'have',
            $nothingMatches,
        );
    }

    /**
     * @template TModel of Client|Channel|ShippingMethod
     *
     * @param  Builder<TModel>  $query
     * @return array<int, string>
     */
    private function options(Builder $query): array
    {
        $model = $query->getModel();
        $foreignKey = $model->shipments()->getForeignKeyName();

        // `IN` rather than `whereHas()`: MySQL answers a correlated EXISTS from the
        // status index, reading every open Shipment once per inactive record (0.65 s
        // for five retired channels against 50,000 open orders), and materializes
        // this list of open Shipments' keys once (0.13 s).
        $withOpenWork = Shipment::query()
            ->select($foreignKey)
            ->where('status', ShipmentStatus::Open)
            ->whereNotNull($foreignKey);

        return $query
            ->where(fn (Builder $query): Builder => $query
                ->where('active', true)
                ->orWhereIn($model->getQualifiedKeyName(), $withOpenWork))
            ->orderBy('name')
            ->get(['id', 'name', 'active'])
            ->mapWithKeys(fn (Model $record): array => [
                (int) $record->getKey() => $record->getAttribute('active')
                    ? (string) $record->getAttribute('name')
                    : $record->getAttribute('name').' (inactive)',
            ])
            ->all();
    }
}
