<?php

namespace App\Models;

use Database\Factories\ManifestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Manifest extends Model
{
    /** @use HasFactory<ManifestFactory> */
    use HasFactory;

    /**
     * The number prefix of a placeholder `ManifestService` makes for parcels
     * USPS said were already on a form: it has no image and no real number.
     */
    public const string EXTERNAL_PREFIX = 'EXTERNAL-';

    protected $fillable = [
        'carrier',
        'location_id',
        'manifest_number',
        'image',
        'manifest_date',
        'package_count',
    ];

    protected function casts(): array
    {
        return [
            'manifest_date' => 'date',
            'package_count' => 'integer',
        ];
    }

    /**
     * Whether this is a placeholder for parcels already on a form made
     * elsewhere, rather than a form of our own whose number a driver can use.
     */
    public function isExternal(): bool
    {
        return str_starts_with((string) $this->manifest_number, self::EXTERNAL_PREFIX);
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    /**
     * Every Label this form carries, voided ones included.
     *
     * A void clears the Package's `manifest_id` so its next Label can reach the
     * next form, but the voided Label keeps its own: it was on this form, and a
     * Package re-shipped after a void has Labels on two. So "what does this form
     * hold" is read here, not from {@see packages()}.
     *
     * @return HasMany<PackageLabel, $this>
     */
    public function labels(): HasMany
    {
        return $this->hasMany(PackageLabel::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
