<?php

namespace App\Models;

use App\Enums\BoxSizeType;
use App\Enums\CarrierPackaging;
use App\Services\CacheService;
use App\Support\DimensionalWeight;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BoxSize extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(fn () => app(CacheService::class)->clearBoxSizesCache());
        static::deleted(fn () => app(CacheService::class)->clearBoxSizesCache());
    }

    protected $fillable = [
        'height',
        'width',
        'length',
        'max_weight',
        'empty_weight',
        'label',
        'active',
        'type',
        'carrier_packaging',
        'materials_cost',
    ];

    protected $casts = [
        'height' => 'decimal:2',
        'width' => 'decimal:2',
        'length' => 'decimal:2',
        'max_weight' => 'decimal:2',
        'empty_weight' => 'decimal:2',
        'active' => 'boolean',
        'type' => BoxSizeType::class,
        'carrier_packaging' => CarrierPackaging::class,
        'materials_cost' => 'decimal:2',
    ];

    /**
     * Box Sizes in use: on the barcode sheet, the Pack lookup and the pickers.
     * An inactive one stays valid wherever it is already recorded.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function isFlatRatePackaging(): bool
    {
        return $this->carrier_packaging?->isFlatRate() ?? false;
    }

    public function dimensionalWeight(): ?DimensionalWeight
    {
        return DimensionalWeight::fromDimensions(
            $this->length,
            $this->width,
            $this->height,
            $this->carrier_packaging,
        );
    }

    public function referenceDimensionalWeight(): ?int
    {
        return $this->dimensionalWeight()?->dimWeight;
    }

    /**
     * Formatted box dimensions with optional reference DIM weight suffix
     * (e.g. `10" × 8" × 6" · 4 lb DIM`), omitting DIM for flat-rate packaging.
     */
    public function dimensionsWithDimLabel(): string
    {
        $dimensions = sprintf(
            '%s" × %s" × %s"',
            DimensionalWeight::formatInches((float) $this->length),
            DimensionalWeight::formatInches((float) $this->width),
            DimensionalWeight::formatInches((float) $this->height),
        );

        $dimWeight = $this->referenceDimensionalWeight();

        if ($dimWeight === null) {
            return $dimensions;
        }

        return sprintf('%s · %d lb DIM', $dimensions, $dimWeight);
    }

    /**
     * Option label shared by box pickers (Manual Ship and Batch Ship).
     */
    public function pickerLabel(): string
    {
        return sprintf('%s (%s)', $this->label, $this->dimensionsWithDimLabel());
    }
}
