<?php

namespace App\Models;

use App\Services\PickupCalendar;
use Carbon\CarbonImmutable;
use Database\Factories\LocationClosureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A day with no pickup at a Location: for one carrier, or for every carrier
 * when `carrier_id` is null (`carrier-aware-deadlines/02`).
 *
 * The warehouse shut for a day of its own, a reduced-service day such as UPS
 * Ground on Christmas Eve, or an unplanned closure. Built-in holidays are
 * never stored; they are derived by {@see PickupCalendar}.
 *
 * @property int $id
 * @property int $location_id
 * @property CarbonImmutable $date
 * @property string $name
 * @property int|null $carrier_id
 */
class LocationClosure extends Model
{
    /** @use HasFactory<LocationClosureFactory> */
    use HasFactory;

    protected $fillable = [
        'location_id',
        'date',
        'name',
        'carrier_id',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<Carrier, $this>
     */
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }
}
