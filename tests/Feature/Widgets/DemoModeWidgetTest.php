<?php

use App\Filament\Pages\DeviceSettings;
use App\Filament\Widgets\DemoModeWidget;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('shows only in demo mode', function (): void {
    expect(DemoModeWidget::canView())->toBeFalse();

    $this->app['env'] = 'demo';

    expect(DemoModeWidget::canView())->toBeTrue();
});

it('keeps the notice short, with the printing steps folded away and a link to Workstation Settings', function (): void {
    $this->app['env'] = 'demo';

    Livewire::test(DemoModeWidget::class)
        ->assertSee('Demo Mode — No Real Labels or Charges.')
        ->assertSeeHtml('<details class="mt-1">')
        ->assertSee('Test label printing')
        ->assertSeeHtml('href="'.DeviceSettings::getUrl().'"')
        ->assertDontSee('from the user menu (top right)');
});
