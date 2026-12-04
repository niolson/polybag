<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One FK-backed target attached to a {@see ShippingRuleAction}.
 *
 * Exactly one of `carrier_service_id`, `carrier_id`, or `special_service_id`
 * must be non-null (enforced both here and by the database CHECK constraint).
 */
class ShippingRuleActionTarget extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'shipping_rule_action_id',
        'carrier_service_id',
        'carrier_id',
        'special_service_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $target): void {
            $nonNull = (int) ($target->carrier_service_id !== null)
                + (int) ($target->carrier_id !== null)
                + (int) ($target->special_service_id !== null);

            if ($nonNull !== 1) {
                throw new DomainException('A shipping rule action target must reference exactly one carrier service, carrier, or special service.');
            }
        });
    }

    /**
     * @return BelongsTo<ShippingRuleAction, $this>
     */
    public function action(): BelongsTo
    {
        return $this->belongsTo(ShippingRuleAction::class, 'shipping_rule_action_id');
    }

    /**
     * @return BelongsTo<CarrierService, $this>
     */
    public function carrierService(): BelongsTo
    {
        return $this->belongsTo(CarrierService::class);
    }

    /**
     * @return BelongsTo<Carrier, $this>
     */
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    /**
     * @return BelongsTo<SpecialService, $this>
     */
    public function specialService(): BelongsTo
    {
        return $this->belongsTo(SpecialService::class);
    }
}
