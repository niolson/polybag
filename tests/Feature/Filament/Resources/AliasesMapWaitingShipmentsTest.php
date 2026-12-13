<?php

use App\Enums\Role;
use App\Filament\Pages\UnmappedChannelReferences;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\ChannelResource\Pages\EditChannel;
use App\Filament\Resources\ChannelResource\RelationManagers\AliasesRelationManager as ChannelAliasesRelationManager;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\RelationManagers\AliasesRelationManager as ShippingMethodAliasesRelationManager;
use App\Models\Channel;
use App\Models\ChannelAlias;
use App\Models\Client;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodAlias;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

it('maps the shipments already waiting on a reference when an alias is added on the method', function (): void {
    $method = ShippingMethod::factory()->create();
    $waiting = Shipment::factory()->withoutShippingMethod()->count(2)->create([
        'shipping_method_reference' => 'Standard Shipping',
        'validation_attempted_at' => now(),
    ]);
    $otherReference = Shipment::factory()->withoutShippingMethod()->create(['shipping_method_reference' => 'Overnight Shipping']);

    Livewire::test(ShippingMethodAliasesRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => EditShippingMethod::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), ['reference' => 'Standard Shipping'])
        ->assertHasNoActionErrors()
        ->assertNotified('2 unmapped shipments now use this method');

    $waiting->each(function (Shipment $shipment) use ($method): void {
        $shipment->refresh();
        expect($shipment->shipping_method_id)->toBe($method->id)
            ->and($shipment->validation_attempted_at)->toBeNull();
    });

    expect($otherReference->fresh()->shipping_method_id)->toBeNull()
        ->and(UnmappedShippingReferences::unmappedCount())->toBe(1);
});

it('maps the shipments waiting on a reference an alias is edited to', function (): void {
    $method = ShippingMethod::factory()->create();
    $alias = ShippingMethodAlias::factory()->create(['shipping_method_id' => $method->id, 'reference' => 'Standrd Shipping']);
    $waiting = Shipment::factory()->withoutShippingMethod()->create(['shipping_method_reference' => 'Standard Shipping']);

    Livewire::test(ShippingMethodAliasesRelationManager::class, [
        'ownerRecord' => $method,
        'pageClass' => EditShippingMethod::class,
    ])
        ->callAction(TestAction::make(EditAction::class)->table($alias), ['reference' => 'Standard Shipping'])
        ->assertHasNoActionErrors();

    expect($waiting->fresh()->shipping_method_id)->toBe($method->id);
});

it('maps only the alias client\'s shipments', function (): void {
    $method = ShippingMethod::factory()->create();
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $mine = Shipment::factory()->withoutShippingMethod()->create(['client_id' => $client->id, 'shipping_method_reference' => 'Ground']);
    $theirs = Shipment::factory()->withoutShippingMethod()->create(['client_id' => $otherClient->id, 'shipping_method_reference' => 'Ground']);

    $mapped = ShippingMethodAlias::create([
        'client_id' => $client->id,
        'reference' => 'Ground',
        'shipping_method_id' => $method->id,
    ])->mapUnmappedShipments();

    expect($mapped)->toBe(1)
        ->and($mine->fresh()->shipping_method_id)->toBe($method->id)
        ->and($theirs->fresh()->shipping_method_id)->toBeNull();
});

it('maps the shipments already waiting on a reference when an alias is added on the channel', function (): void {
    $channel = Channel::factory()->create();
    $waiting = Shipment::factory()->create(['channel_id' => null, 'channel_reference' => 'web-store']);

    Livewire::test(ChannelAliasesRelationManager::class, [
        'ownerRecord' => $channel,
        'pageClass' => EditChannel::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), ['reference' => 'web-store'])
        ->assertHasNoActionErrors()
        ->assertNotified('1 unmapped shipment now uses this channel');

    expect($waiting->fresh()->channel_id)->toBe($channel->id)
        ->and(ChannelAlias::sole()->channel_id)->toBe($channel->id);
});

it('maps a channel reference only for the client the Map page row belongs to', function (): void {
    $channel = Channel::factory()->create();
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $mine = Shipment::factory()->create(['client_id' => $client->id, 'channel_id' => null, 'channel_reference' => 'web-store']);
    $theirs = Shipment::factory()->create(['client_id' => $otherClient->id, 'channel_id' => null, 'channel_reference' => 'web-store']);

    expect(UnmappedChannelReferences::unmappedReferences()->get())->toHaveCount(2);

    Livewire::test(UnmappedChannelReferences::class)
        ->callAction(TestAction::make('assign')->table($mine), ['channel_id' => $channel->id]);

    // The other client's orders stay unmapped, and stay listed to be mapped.
    expect($mine->fresh()->channel_id)->toBe($channel->id)
        ->and($theirs->fresh()->channel_id)->toBeNull()
        ->and(UnmappedChannelReferences::unmappedReferences()->get()->map(fn (Shipment $row): array => [$row->channel_reference, $row->client_id])->all())
        ->toBe([['web-store', $otherClient->id]]);
});

it('gives a channel alias added on the channel to the client chosen for it', function (): void {
    config()->set('features.multi_client_enabled', true);
    $channel = Channel::factory()->create();
    $client = Client::factory()->create();
    $mine = Shipment::factory()->create(['client_id' => $client->id, 'channel_id' => null, 'channel_reference' => 'web-store']);
    $theirs = Shipment::factory()->create(['channel_id' => null, 'channel_reference' => 'web-store']);

    Livewire::test(ChannelAliasesRelationManager::class, [
        'ownerRecord' => $channel,
        'pageClass' => EditChannel::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), ['client_id' => $client->id, 'reference' => 'web-store'])
        ->assertHasNoActionErrors();

    expect(ChannelAlias::sole()->client_id)->toBe($client->id)
        ->and($mine->fresh()->channel_id)->toBe($channel->id)
        ->and($theirs->fresh()->channel_id)->toBeNull();
});
