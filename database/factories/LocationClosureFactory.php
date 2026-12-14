<?php

namespace Database\Factories;

use App\Models\Carrier;
use App\Models\Location;
use App\Models\LocationClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationClosure>
 */
class LocationClosureFactory extends Factory
{
    protected $model = LocationClosure::class;

    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'date' => fake()->dateTimeBetween('now', '+6 months')->format('Y-m-d'),
            'name' => 'Warehouse closed',
            'carrier_id' => null,
        ];
    }

    public function forCarrier(Carrier $carrier): static
    {
        return $this->state(fn (): array => [
            'carrier_id' => $carrier->id,
        ]);
    }
}
