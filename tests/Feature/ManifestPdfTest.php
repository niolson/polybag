<?php

use App\Enums\Role;
use App\Filament\Pages\EndOfDay;
use App\Models\Manifest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    // A Wednesday morning: before the USPS cutoff, not a weekend or holiday.
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00'));
});

it('serves a manifest to a manager as an inline PDF', function (): void {
    $manifest = Manifest::factory()->withImage()->create(['manifest_number' => '9475711201080']);

    $this->actingAs(User::factory()->manager()->create())
        ->get(route('manifests.pdf', $manifest))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename="manifest-9475711201080.pdf"')
        ->assertContent('fake-pdf-content');
});

it('refuses a packer', function (): void {
    $manifest = Manifest::factory()->withImage()->create();

    $this->actingAs(User::factory()->create(['role' => Role::Packer]))
        ->get(route('manifests.pdf', $manifest))
        ->assertForbidden();
});

it('refuses a manager who has been deactivated', function (): void {
    $manifest = Manifest::factory()->withImage()->create();

    $this->actingAs(User::factory()->manager()->create(['active' => false]))
        ->get(route('manifests.pdf', $manifest))
        ->assertForbidden();
});

it('sends a guest to log in', function (): void {
    $manifest = Manifest::factory()->withImage()->create();

    $this->get(route('manifests.pdf', $manifest))->assertRedirect();
});

it('returns 404 for a manifest with no image', function (): void {
    $manifest = Manifest::factory()->create(['image' => null]);

    $this->actingAs(User::factory()->manager()->create())
        ->get(route('manifests.pdf', $manifest))
        ->assertNotFound();
});

it('shows View on End of Day only for a manifest with an image', function (): void {
    $this->actingAs(User::factory()->manager()->create());

    $withImage = Manifest::factory()->withImage()->create();
    $withoutImage = Manifest::factory()->create(['image' => null]);

    Livewire::test(EndOfDay::class)
        ->assertActionVisible(TestAction::make('viewManifest')->table($withImage))
        ->assertActionHasUrl(TestAction::make('viewManifest')->table($withImage), route('manifests.pdf', $withImage))
        ->assertActionShouldOpenUrlInNewTab(TestAction::make('viewManifest')->table($withImage))
        ->assertActionHidden(TestAction::make('viewManifest')->table($withoutImage));
});
