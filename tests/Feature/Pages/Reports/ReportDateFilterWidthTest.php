<?php

use App\Enums\DutiesTerms;
use App\Enums\Role;
use App\Filament\Pages\Reports\DeliveryPerformanceReport;
use App\Filament\Pages\Reports\DimensionalWeightReport;
use App\Filament\Pages\Reports\FulfillmentSpeedReport;
use App\Filament\Pages\Reports\PrepaidDutiesReport;
use App\Filament\Pages\Reports\VoidedLabelsReport;
use App\Filament\Pages\Reports\VolumeReport;
use App\Models\Client;
use App\Models\User;
use Filament\Tables\Contracts\HasTable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

/**
 * In a row of three or four filters, a date range given one column split it
 * in two again, and at 1280px each picker cut off part of its year.
 */
it('gives the From and Until dates two filter columns', function (string $report): void {
    // Prepaid Duties opens only while DDP is in use.
    Client::factory()->create(['duties_policy' => [DutiesTerms::Ddp->value]]);
    PrepaidDutiesReport::forgetDdpInUse();

    $page = Livewire::test($report)->instance();

    if (! $page instanceof HasTable) {
        throw new LogicException("{$report} has no table.");
    }

    $table = $page->getTable();

    expect($table->getFiltersFormColumns())->toBeGreaterThanOrEqual(3)
        ->and($table->getFilter('date_range')->getColumnSpan())->toBe(2);
})->with([
    DeliveryPerformanceReport::class,
    DimensionalWeightReport::class,
    FulfillmentSpeedReport::class,
    PrepaidDutiesReport::class,
    VoidedLabelsReport::class,
    VolumeReport::class,
]);
