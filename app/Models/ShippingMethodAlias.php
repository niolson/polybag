<?php

namespace App\Models;

use App\Models\Concerns\HasDefaultClient;
use Database\Factories\ShippingMethodAliasFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShippingMethodAlias extends Model
{
    /** @use HasFactory<ShippingMethodAliasFactory> */
    use HasDefaultClient, HasFactory;

    protected $fillable = [
        'client_id',
        'reference',
        'shipping_method_id',
    ];

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<ShippingMethod, $this>
     */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class);
    }

    /**
     * Put this client's shipments already imported with this reference, and
     * still without a method, on this alias's method. Import resolves only
     * the rows it writes, so without this an alias added after the orders
     * arrived leaves them unmapped and, because the reference now has an
     * alias, off the Map Shipping Refs page too.
     *
     * @return int The shipments mapped
     */
    public function mapUnmappedShipments(): int
    {
        return Shipment::query()
            ->where('shipping_method_reference', $this->reference)
            ->where('client_id', $this->client_id)
            ->whereNull('shipping_method_id')
            // A query-builder update skips the model's saving hook, so clear
            // the validation attempt here: a carrier validator the new
            // method allows should get its turn on the schedule.
            ->update(['shipping_method_id' => $this->shipping_method_id, 'validation_attempted_at' => null]);
    }
}
