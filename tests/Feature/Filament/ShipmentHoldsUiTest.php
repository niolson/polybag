<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Resources\ShipmentResource\Pages\ViewShipment;
use App\Models\AuditLog;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

use function Livewire\invade;

function actingAsRole(Role $role): User
{
    $user = User::factory()->create(['role' => $role]);
    Auth::login($user);

    return $user;
}

describe('Shipments list', function (): void {
    it('badges a hold in force beside the status, with its reason, but not on a closed Shipment', function (): void {
        actingAsRole(Role::Manager);
        $held = Shipment::factory()->held('Waiting on customer')->create();
        $closed = Shipment::factory()->held('Old reason')->shipped()->create();

        Livewire::test(ListShipments::class, ['activeStatusTab' => 'all'])
            ->assertTableColumnStateSet('status', [$held->status, 'On Hold'], $held)
            ->assertTableColumnStateSet('status', [$closed->status], $closed)
            ->assertSee('Waiting on customer');
    });

    it('badges a Shipment waiting behind the validation gate only while the gate is on', function (): void {
        actingAsRole(Role::Manager);
        $waiting = Shipment::factory()->awaitingValidation()->create();

        Livewire::test(ListShipments::class)
            ->assertTableColumnStateSet('status', [$waiting->status], $waiting);

        app(SettingsService::class)->set('address_validation_gate_enabled', true);

        Livewire::test(ListShipments::class)
            ->assertTableColumnStateSet('status', [$waiting->status, 'Awaiting validation'], $waiting);
    });

    it('filters by hold status', function (): void {
        actingAsRole(Role::Manager);
        $held = Shipment::factory()->held()->create();
        $plain = Shipment::factory()->create();
        $waiting = Shipment::factory()->awaitingValidation()->create();

        Livewire::test(ListShipments::class)
            ->filterTable('hold_status', ShipmentResource::HOLD_STATUS_HELD)
            ->assertCanSeeTableRecords([$held])
            ->assertCanNotSeeTableRecords([$plain, $waiting])
            ->filterTable('hold_status', ShipmentResource::HOLD_STATUS_NOT_HELD)
            ->assertCanSeeTableRecords([$plain, $waiting])
            ->assertCanNotSeeTableRecords([$held]);

        app(SettingsService::class)->set('address_validation_gate_enabled', true);

        Livewire::test(ListShipments::class)
            ->filterTable('hold_status', ShipmentResource::HOLD_STATUS_AWAITING_VALIDATION)
            ->assertCanSeeTableRecords([$waiting])
            ->assertCanNotSeeTableRecords([$held, $plain]);
    });

    it('offers Awaiting validation as a hold status only while the gate is on', function (): void {
        actingAsRole(Role::Manager);

        $options = fn (): array => invade(Livewire::test(ListShipments::class)->instance())
            ->getTable()->getFilter('hold_status')->getOptions();

        expect($options())->not->toHaveKey(ShipmentResource::HOLD_STATUS_AWAITING_VALIDATION);

        app(SettingsService::class)->set('address_validation_gate_enabled', true);

        expect($options())->toHaveKey(ShipmentResource::HOLD_STATUS_AWAITING_VALIDATION);
    });

    it('finds held Shipments whose address now confirms', function (): void {
        actingAsRole(Role::Manager);
        $confirmed = Shipment::factory()->held()->validated()->create();
        $unconfirmed = Shipment::factory()->held()->undeliverable()->create();
        $notHeld = Shipment::factory()->validated()->create();

        Livewire::test(ListShipments::class)
            ->filterTable('held_address_confirmed')
            ->assertCanSeeTableRecords([$confirmed])
            ->assertCanNotSeeTableRecords([$unconfirmed, $notHeld]);
    });

    it('builds links to the hold filters it reads', function (): void {
        actingAsRole(Role::Manager);
        $confirmed = Shipment::factory()->held()->validated()->create();
        $unconfirmed = Shipment::factory()->held()->create();

        $query = [];
        parse_str((string) parse_url(ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD, addressConfirmed: true), PHP_URL_QUERY), $query);

        expect($query['filters'])->toBe([
            'hold_status' => ['value' => ShipmentResource::HOLD_STATUS_HELD],
            'held_address_confirmed' => ['isActive' => '1'],
        ]);

        Livewire::withQueryParams($query)
            ->test(ListShipments::class)
            ->assertCanSeeTableRecords([$confirmed])
            ->assertCanNotSeeTableRecords([$unconfirmed]);
    });

    it('puts selected open Shipments on hold, skipping closed and already-held ones', function (): void {
        $manager = actingAsRole(Role::Manager);
        $open = Shipment::factory()->create();
        $alreadyHeld = Shipment::factory()->held('Original reason')->create();
        $closed = Shipment::factory()->shipped()->create();

        Livewire::test(ListShipments::class, ['activeStatusTab' => 'all'])
            ->callTableBulkAction('put-on-hold', [$open, $alreadyHeld, $closed], data: ['hold_reason' => 'Fraud review'])
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified('1 shipment put on hold');

        expect($open->fresh()->on_hold)->toBeTrue()
            ->and($open->fresh()->hold_reason)->toBe('Fraud review')
            ->and($alreadyHeld->fresh()->hold_reason)->toBe('Original reason')
            ->and($closed->fresh()->on_hold)->toBeFalse()
            ->and(AuditLog::query()->where('action', AuditAction::ShipmentHeld)->sole()->user_id)->toBe($manager->id);
    });

    it('requires a reason to put Shipments on hold', function (): void {
        actingAsRole(Role::Manager);
        $open = Shipment::factory()->create();

        Livewire::test(ListShipments::class)
            ->callTableBulkAction('put-on-hold', [$open], data: ['hold_reason' => ''])
            ->assertHasTableBulkActionErrors(['hold_reason' => 'required']);

        expect($open->fresh()->on_hold)->toBeFalse();
    });

    it('releases holds on selected open Shipments without letting any past the validation gate', function (): void {
        actingAsRole(Role::Manager);
        app(SettingsService::class)->set('address_validation_gate_enabled', true);
        $held = Shipment::factory()->held()->create();
        $gated = Shipment::factory()->awaitingValidation()->create();
        $closed = Shipment::factory()->held()->cancelled()->create();

        Livewire::test(ListShipments::class, ['activeStatusTab' => 'all'])
            ->callTableBulkAction('release-hold', [$held, $gated, $closed])
            ->assertNotified('1 hold released');

        expect($held->fresh()->on_hold)->toBeFalse()
            ->and($gated->fresh()->awaiting_validation)->toBeTrue()
            ->and($closed->fresh()->on_hold)->toBeTrue();
    });

    it('warns before releasing holds on addresses that need review', function (): void {
        actingAsRole(Role::Manager);
        $partial = Shipment::factory()->held()->partlyVerified()->create();
        $undeliverable = Shipment::factory()->held()->undeliverable()->create();
        $confirmed = Shipment::factory()->held()->validated()->create();

        Livewire::test(ListShipments::class)
            ->mountTableBulkAction('release-hold', [$partial, $undeliverable, $confirmed])
            ->assertMountedActionModalSee('2 of them have addresses that need review');
    });

    it('offers hold actions to Managers and Admins only', function (Role $role, bool $allowed): void {
        actingAsRole($role);
        Shipment::factory()->create();

        $component = Livewire::test(ListShipments::class);

        foreach (['put-on-hold', 'release-hold'] as $action) {
            $allowed
                ? $component->assertTableBulkActionVisible($action)
                : $component->assertTableBulkActionHidden($action);
        }
    })->with([
        [Role::Packer, false],
        [Role::Manager, true],
        [Role::Admin, true],
    ]);
});

describe('View Shipment', function (): void {
    it('puts a Shipment on hold with a required reason, then offers Update Hold', function (): void {
        $manager = actingAsRole(Role::Manager);
        $shipment = Shipment::factory()->create();

        Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->assertActionHasLabel('hold', 'Put on Hold')
            ->assertActionHidden('releaseHold')
            ->callAction('hold', data: ['hold_reason' => ''])
            ->assertHasActionErrors(['hold_reason' => 'required'])
            ->setActionData(['hold_reason' => 'Waiting on customer'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionHasLabel('hold', 'Update Hold')
            ->assertActionVisible('releaseHold')
            ->assertActionHasLabel('releaseHold', 'Release Hold')
            ->assertSee('Waiting on customer');

        expect($shipment->fresh()->hold_reason)->toBe('Waiting on customer');

        Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->mountAction('hold')
            ->assertActionDataSet(['hold_reason' => 'Waiting on customer'])
            ->setActionData(['hold_reason' => 'Customer will call back'])
            ->callMountedAction();

        expect($shipment->fresh()->hold_reason)->toBe('Customer will call back')
            ->and(AuditLog::query()->where('action', AuditAction::ShipmentHeld)->where('user_id', $manager->id)->count())->toBe(2);
    });

    it('releases a hold with a note, warning when the address needs review', function (): void {
        actingAsRole(Role::Manager);
        $shipment = Shipment::factory()->held('Bad suite')->partlyVerified()->create();

        Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->mountAction('releaseHold')
            ->assertMountedActionModalSee(['This address needs review', 'Primary address confirmed, secondary number missing'])
            ->setActionData(['note' => 'Customer confirmed no suite'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect($shipment->fresh()->on_hold)->toBeFalse()
            ->and(AuditLog::query()->where('action', AuditAction::ShipmentHoldReleased)->sole()->metadata['note'])->toBe('Customer confirmed no suite');
    });

    it('does not overwrite a hold someone else placed while the Put on Hold form was open', function (): void {
        actingAsRole(Role::Manager);
        $shipment = Shipment::factory()->create();

        $page = Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->mountAction('hold');

        Shipment::query()->whereKey($shipment->id)->update(['on_hold' => true, 'hold_reason' => 'Placed by someone else']);

        $page->setActionData(['hold_reason' => 'My reason'])
            ->callMountedAction()
            ->assertNotified('Nothing changed');

        expect($shipment->fresh()->hold_reason)->toBe('Placed by someone else');
    });

    it('does not release the validation gate when the hold it meant to release was released first', function (): void {
        actingAsRole(Role::Manager);
        app(SettingsService::class)->set('address_validation_gate_enabled', true);
        $shipment = Shipment::factory()->held()->awaitingValidation()->create();

        $page = Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->assertActionHasLabel('releaseHold', 'Release Hold')
            ->mountAction('releaseHold');

        Shipment::query()->whereKey($shipment->id)->update(['on_hold' => false, 'hold_reason' => null]);

        $page->callMountedAction()
            ->assertNotified('Nothing to release');

        expect($shipment->fresh()->awaiting_validation)->toBeTrue();
    });

    it('lets a Manager release the validation gate on a Shipment that is not held', function (): void {
        actingAsRole(Role::Manager);
        app(SettingsService::class)->set('address_validation_gate_enabled', true);
        $shipment = Shipment::factory()->awaitingValidation()->create();

        Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->assertSee('Awaiting address validation')
            ->assertActionHasLabel('releaseHold', 'Release Validation Gate')
            ->callAction('releaseHold');

        expect($shipment->fresh()->awaiting_validation)->toBeFalse();
    });

    it('shows the hold callout and actions only on an open Shipment', function (): void {
        actingAsRole(Role::Manager);
        $shipment = Shipment::factory()->held('Old reason')->cancelled()->create();

        Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->assertActionHidden('hold')
            ->assertActionHidden('releaseHold')
            ->assertDontSee('Old reason');
    });

    it('disables Print Pack Slip while held or behind the gate, keeping View Pack Slip', function (): void {
        actingAsRole(Role::Packer);
        $held = Shipment::factory()->held()->create();
        $waiting = Shipment::factory()->awaitingValidation()->create();
        $plain = Shipment::factory()->create();

        Livewire::test(ViewShipment::class, ['record' => $held->id])
            ->assertActionDisabled('printPackSlip')
            ->assertActionEnabled('viewPackSlip');

        Livewire::test(ViewShipment::class, ['record' => $waiting->id])
            ->assertActionEnabled('printPackSlip');

        app(SettingsService::class)->set('address_validation_gate_enabled', true);

        Livewire::test(ViewShipment::class, ['record' => $waiting->id])
            ->assertActionDisabled('printPackSlip');

        Livewire::test(ViewShipment::class, ['record' => $plain->id])
            ->assertActionEnabled('printPackSlip');
    });

    it('does not let a Packer place or release a hold', function (): void {
        actingAsRole(Role::Packer);
        $held = Shipment::factory()->held()->create();

        Livewire::test(ViewShipment::class, ['record' => $held->id])
            ->assertSee('On Hold')
            ->assertActionHidden('hold')
            ->assertActionHidden('releaseHold');

        expect($held->fresh()->on_hold)->toBeTrue();
    });
});
