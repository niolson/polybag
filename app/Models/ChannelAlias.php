<?php

namespace App\Models;

use App\Models\Concerns\HasDefaultClient;
use Database\Factories\ChannelAliasFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelAlias extends Model
{
    /** @use HasFactory<ChannelAliasFactory> */
    use HasDefaultClient, HasFactory;

    protected $fillable = [
        'client_id',
        'reference',
        'channel_id',
    ];

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * Put this client's shipments already imported with this reference, and
     * still without a channel, on this alias's channel, as
     * {@see ShippingMethodAlias::mapUnmappedShipments()} does for methods.
     *
     * @return int The shipments mapped
     */
    public function mapUnmappedShipments(): int
    {
        return Shipment::query()
            ->where('channel_reference', $this->reference)
            ->where('client_id', $this->client_id)
            ->whereNull('channel_id')
            ->update(['channel_id' => $this->channel_id]);
    }
}
