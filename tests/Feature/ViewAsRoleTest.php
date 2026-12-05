<?php

use App\Enums\Role;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Services\ViewAsRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Dev and demo installs let a user view the app as a lower role without
 * signing in as someone else. The stored role is the ceiling, and Production
 * ignores the choice entirely.
 */
beforeEach(function (): void {
    // CSRF is checked once APP_ENV is no longer `testing`.
    $this->withoutMiddleware(PreventRequestForgery::class);
});

it('views the app as a lower role without changing the stored one', function (string $environment): void {
    $this->app['env'] = $environment;
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $this->get(ListUsers::getUrl())->assertOk();

    $this->post(route('view-as', Role::Packer))
        ->assertRedirect(Filament::getUrl());

    $this->get(ListUsers::getUrl())->assertForbidden();
    expect($admin->role)->toBe(Role::Packer)
        ->and($admin->actualRole())->toBe(Role::Admin)
        ->and($admin->fresh()->actualRole())->toBe(Role::Admin);
    $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => Role::Admin->value]);
})->with(['local', 'demo']);

it('returns to the page it was on when switching back up, and clears the override', function (): void {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->post(route('view-as', Role::Manager));

    $this->from(Filament::getUrl())
        ->post(route('view-as', Role::Admin))
        ->assertRedirect(Filament::getUrl())
        ->assertSessionMissing('view_as_role');

    $this->get(ListUsers::getUrl())->assertOk();
});

it('never views the app as more than the stored role', function (): void {
    $manager = User::factory()->manager()->create();

    $this->actingAs($manager)
        ->post(route('view-as', Role::Admin))
        ->assertForbidden();

    $this->withSession(['view_as_role' => ['user_id' => $manager->id, 'role' => Role::Admin->value]])
        ->get(ListUsers::getUrl())
        ->assertForbidden();
});

it('drops an override the stored role no longer reaches', function (): void {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->post(route('view-as', Role::Manager));

    $admin->update(['role' => Role::Packer]);

    expect($admin->role)->toBe(Role::Packer);
});

it('ignores an override in Production, even one already in the session', function (): void {
    $this->app['env'] = 'production';
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $this->post(route('view-as', Role::Packer))->assertNotFound();

    $this->withSession(['view_as_role' => ['user_id' => $admin->id, 'role' => Role::Packer->value]])
        ->get(ListUsers::getUrl())
        ->assertOk();
});

it('applies an override only to the user who chose it', function (): void {
    $admin = User::factory()->admin()->create();
    $otherAdmin = User::factory()->admin()->create();
    $this->actingAs($admin)->post(route('view-as', Role::Packer));

    expect($admin->role)->toBe(Role::Packer)
        ->and($otherAdmin->role)->toBe(Role::Admin);
});

it('offers only the stored role and those beneath it', function (): void {
    $viewAsRole = app(ViewAsRole::class);

    expect($viewAsRole->choicesFor(User::factory()->admin()->create()))->toBe([Role::Packer, Role::Manager, Role::Admin])
        ->and($viewAsRole->choicesFor(User::factory()->manager()->create()))->toBe([Role::Packer, Role::Manager])
        ->and($viewAsRole->choicesFor(User::factory()->create(['role' => Role::Packer])))->toBe([Role::Packer]);
});

it('shows the switcher in the topbar only when there is a role to switch to', function (string $environment, Closure $user, bool $shown): void {
    $this->app['env'] = $environment;
    $this->actingAs($user());

    $response = $this->get('/')->assertOk();

    $shown
        ? $response->assertSee('data-view-as-role-switcher', escape: false)
        : $response->assertDontSee('data-view-as-role-switcher', escape: false);
})->with([
    'admin in dev' => ['local', fn (): User => User::factory()->admin()->create(), true],
    'manager in demo' => ['demo', fn (): User => User::factory()->manager()->create(), true],
    'packer in dev' => ['local', fn (): User => User::factory()->create(['role' => Role::Packer]), false],
    'admin in production' => ['production', fn (): User => User::factory()->admin()->create(), false],
]);

it('labels the switcher with the role being viewed as', function (): void {
    $this->actingAs(User::factory()->admin()->create())->post(route('view-as', Role::Packer));

    $this->get('/')->assertOk()->assertSee('Viewing as Packer');
});

it('still stores the role as its enum value and serializes it', function (): void {
    $user = User::factory()->create(['role' => 'manager']);

    expect($user->role)->toBe(Role::Manager)
        ->and($user->toArray()['role'])->toBe(Role::Manager)
        ->and(User::where('role', Role::Manager)->pluck('id')->all())->toBe([$user->id])
        ->and(fn (): string => $user->role = 'superuser')->toThrow(ValueError::class);
});
