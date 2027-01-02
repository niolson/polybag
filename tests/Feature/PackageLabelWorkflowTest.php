<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageLabelWorkflow;
use App\DataTransferObjects\Shipping\CancelResponse;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\VoidReason;
use App\Exceptions\Carriers\CarrierException;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Saloon\Exceptions\Request\Statuses\RequestTimeOutException;
use Saloon\Http\Response;

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

it('voids a shipped package label and clears shipping data', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
        'label_data' => 'base64-label',
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->with('9400111899223456789012', Mockery::on(fn (Package $argument): bool => $argument->is($package)))
        ->andReturn(CancelResponse::success('Label voided successfully.'));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Label voided successfully.')
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($package->fresh()->tracking_number)->toBeNull()
        ->and($package->fresh()->label_data)->toBeNull();
});

it('records the operator who voided the label on the label record', function (): void {
    $operator = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
        'shipped_by_user_id' => $operator->id,
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')->once()->andReturn(CancelResponse::success('Label voided successfully.'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    app(PackageLabelWorkflow::class)->voidOwnLabel($package, $operator);

    $label = $package->labels()->sole();

    expect($label->void_reason)->toBe(VoidReason::Operator)
        ->and($label->voided_by_user_id)->toBe($operator->id)
        ->and($label->tracking_number)->toBe('9400111899223456789012');
});

it('refuses to void a label for a user who neither shipped the package nor is a manager', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'shipped_by_user_id' => User::factory()->create(['role' => Role::Packer])->id,
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')->never()->andReturn(CancelResponse::success('voided'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidOwnLabel($package, User::factory()->create(['role' => Role::Packer]));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Access Denied')
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('limits voiding from the Packages pages to managers, even for the shipper who bought the label', function (): void {
    $shipper = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'shipped_by_user_id' => $shipper->id,
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')->never()->andReturn(CancelResponse::success('voided'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, $shipper);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Access Denied')
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('lets a manager void a label another user bought through the own-label command', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
        'shipped_by_user_id' => User::factory()->create(['role' => Role::Packer])->id,
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')->once()->andReturn(CancelResponse::success('voided'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidOwnLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('returns a failure result when carrier label voiding fails', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->andReturn(CancelResponse::failure('Already voided.'));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Void Failed')
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('refuses to void a package that is not shipped', function (): void {
    $package = Package::factory()->create([
        'status' => PackageStatus::Unshipped,
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Not Shipped');
});

it('refuses to void a shipped package missing tracking information', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => null,
        'tracking_number' => null,
    ]);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Cannot Void');
});

it('reports a state change when voiding hits a runtime exception', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->andThrow(new RuntimeException('Package was modified by another user.'));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Package Changed')
        ->and($result->message)->toBe('Someone else changed this package. Refresh the page and try again.');
});

it('reports a carrier error when voiding hits a request exception', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->andThrow(new RequestTimeOutException(Mockery::mock(Response::class), 'timed out'));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Void Failed');
});

it('reports a generic error when voiding hits an unexpected exception', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->andThrow(new Exception('boom'));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Void Failed');
});

it('refuses label reprint when the package is not shipped', function (): void {
    $user = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->create();

    $result = app(PackageLabelWorkflow::class)->labelForReprint($package, $user);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('No Label to Print');
});

it('refuses label reprint when the shipped package has no stored label file', function (): void {
    $user = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $user->id,
        'label_data' => null,
    ]);

    $result = app(PackageLabelWorkflow::class)->labelForReprint($package, $user);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Label File Not Available');
});

it('allows a manager to reprint a label for a package shipped by someone else', function (): void {
    $shipper = User::factory()->create(['role' => Role::Packer]);
    $manager = User::factory()->create(['role' => Role::Manager]);
    $package = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $shipper->id,
        'label_data' => 'base64-label',
        'tracking_number' => 'TRACK999',
    ]);

    $result = app(PackageLabelWorkflow::class)->labelForReprint($package, $manager);

    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Tracking TRACK999');
});

it('returns a print request for label reprint when the user can access the package', function (): void {
    $user = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $user->id,
        'tracking_number' => 'TRACK123',
        'label_data' => 'base64-label',
        'label_orientation' => 'landscape',
        'label_format' => 'zpl',
        'label_dpi' => 203,
    ]);

    $result = app(PackageLabelWorkflow::class)->labelForReprint($package, $user);

    expect($result->success)->toBeTrue()
        ->and($result->printRequest->label)->toBe('base64-label')
        ->and($result->printRequest->orientation)->toBe('landscape')
        ->and($result->printRequest->format)->toBe('zpl')
        ->and($result->printRequest->dpi)->toBe(203)
        ->and($result->printRequest->packageId)->toBe($package->id)
        ->and($result->message)->toBe('Tracking TRACK123');
});

it('describes the action as a reprint once the label has already been printed', function (): void {
    $user = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $user->id,
        'tracking_number' => 'TRACK123',
        'label_data' => 'base64-label',
        'label_printed_at' => now()->subMinutes(5),
    ]);

    $result = app(PackageLabelWorkflow::class)->labelForReprint($package, $user);

    expect($result->success)->toBeTrue()
        ->and($result->title)->toBe('Label Sent to Printer')
        ->and($result->message)->toBe('Tracking TRACK123');
});

it('records the first label print and audits it as a new print', function (): void {
    $user = User::factory()->create();
    $package = Package::factory()->shipped()->create(['label_printed_at' => null]);

    $wasReprint = app(PackageLabelWorkflow::class)->markLabelPrinted($package, $user);

    expect($wasReprint)->toBeFalse()
        ->and($package->fresh()->label_printed_at)->not->toBeNull();

    $audit = AuditLog::where('action', AuditAction::LabelPrinted)
        ->where('auditable_id', $package->id)
        ->sole();

    expect($audit->user_id)->toBe($user->id)
        ->and($audit->metadata['reprint'])->toBeFalse();
});

it('advances label_printed_at on each print and audits every one', function (): void {
    $user = User::factory()->create();
    $package = Package::factory()->shipped()->create([
        'label_printed_at' => now()->subHour(),
    ]);
    $firstPrintedAt = $package->label_printed_at;

    $wasReprint = app(PackageLabelWorkflow::class)->markLabelPrinted($package, $user);

    expect($wasReprint)->toBeTrue()
        ->and($package->fresh()->label_printed_at->greaterThan($firstPrintedAt))->toBeTrue();

    app(PackageLabelWorkflow::class)->markLabelPrinted($package->fresh(), $user);

    $audits = AuditLog::where('action', AuditAction::LabelPrinted)
        ->where('auditable_id', $package->id)
        ->get();

    expect($audits)->toHaveCount(2)
        ->and($audits->every(fn ($audit): bool => $audit->metadata['reprint'] === true))->toBeTrue();
});

it('clears the printed timestamp when a label is voided', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
        'label_printed_at' => now(),
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->andReturn(CancelResponse::success('Label voided successfully.'));

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($package->fresh()->label_printed_at)->toBeNull();
});

it('lets a shipper reprint a label another shipper bought', function (): void {
    $shipper = User::factory()->create(['role' => Role::Packer]);
    $otherUser = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create([
        'shipped_by_user_id' => $shipper->id,
        'label_data' => 'base64-label',
    ]);

    $result = app(PackageLabelWorkflow::class)->labelForReprint($package, $otherUser);

    expect($result->success)->toBeTrue()
        ->and($result->printRequest)->not->toBeNull();
});

/**
 * Fail the next update of `package_labels` with a database error, once. Not a
 * deadlock: Laravel leaves a deadlocked savepoint for the outer transaction to
 * roll back, and every test runs inside one.
 */
function failNextLabelUpdate(): void
{
    $failed = false;

    DB::listen(function (QueryExecuted $query) use (&$failed): void {
        if (! $failed && str_starts_with(strtolower($query->sql), 'update "package_labels"')) {
            $failed = true;

            throw new QueryException($query->connectionName, $query->sql, $query->bindings, new Exception('SQLSTATE[HY000]: General error: 1021 Disk full'));
        }
    });
}

it('says a label was voided but not recorded, and lets a manager record it without voiding again', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);
    $manager = User::factory()->manager()->create();

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')->once()->andReturn(CancelResponse::success('Label voided successfully.'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    failNextLabelUpdate();
    $voided = app(PackageLabelWorkflow::class)->voidLabel($package, $manager);

    expect($voided->success)->toBeFalse()
        ->and($voided->title)->toBe('Voided, Not Recorded')
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);

    $recorded = app(PackageLabelWorkflow::class)->recordVoid($package->fresh(), $manager);

    expect($recorded->success)->toBeTrue()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($package->labels()->sole()->void_reason)->toBe(VoidReason::Recorded)
        ->and($package->labels()->sole()->voided_by_user_id)->toBe($manager->id);
});

it('limits recording a void to managers', function (): void {
    $shipper = User::factory()->create(['role' => Role::Packer]);
    $package = Package::factory()->shipped()->create(['carrier' => 'USPS', 'shipped_by_user_id' => $shipper->id]);

    $result = app(PackageLabelWorkflow::class)->recordVoid($package, $shipper);

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Access Denied')
        ->and($package->fresh()->status)->toBe(PackageStatus::Shipped);
});

it('drops the label identifiers a source recorded only when the void is recorded', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
        'metadata' => [
            'amazon_shipment_id' => 'amzn-shipment-1',
            'amazon_carrier_id' => 'USPS',
            'shopify_shipping_label_id' => 'gid://shopify/ShippingLabel/1',
            'unrelated' => 'kept',
        ],
    ]);

    failNextLabelUpdate();

    expect(fn () => $package->clearShipping(VoidReason::Operator))->toThrow(PDOException::class)
        ->and($package->fresh()->metadata)->toHaveKey('amazon_shipment_id');

    $package->fresh()->clearShipping(VoidReason::Operator);

    expect($package->fresh()->metadata)->toBe(['unrelated' => 'kept']);
});

it('titles a carrier exception during void as Void Failed rather than Package Changed', function (): void {
    $package = Package::factory()->shipped()->create([
        'carrier' => 'USPS',
        'tracking_number' => '9400111899223456789012',
    ]);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('cancelShipment')
        ->once()
        ->andThrow(new CarrierException('USPS', 'The account that bought this label was deleted.'));
    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

    $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe('Void Failed')
        ->and($result->message)->toBe('The account that bought this label was deleted.');
});
