<?php

namespace App\Filament\Resources\ShippingMethodResource\Pages;

use App\Filament\Pages\TestShippingRules;
use App\Filament\Resources\ShippingMethodResource;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

class EditShippingMethod extends EditRecord
{
    protected static string $resource = ShippingMethodResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Managers view methods on ViewShippingMethod (which carries its own
            // Test rules action); keep EditRecord header actions Admin-only so
            // AuthorizationTest's per-action policy check stays intact.
            Actions\Action::make('testRules')
                ->label('Test rules')
                ->icon(Heroicon::OutlinedBeaker)
                ->color('gray')
                ->url(fn (): string => TestShippingRules::getUrl(['shipping_method_id' => $this->getRecord()->getKey()]))
                ->authorize(fn (): bool => (auth()->user()?->can('update', $this->getRecord()) ?? false) && TestShippingRules::canAccess()),
            Actions\DeleteAction::make()
                ->before(function (Actions\DeleteAction $action): void {
                    if (Shipment::where('shipping_method_id', $this->record->id)->exists()) {
                        Notification::make()
                            ->title('Cannot delete shipping method')
                            ->body('This shipping method is referenced by existing shipments.')
                            ->danger()
                            ->send();

                        $action->cancel();

                        return;
                    }

                    // A rule left with no methods would apply to every method,
                    // so only a rule naming others too lets this one go.
                    $rule = ShippingRule::query()->scopedOnlyTo('shippingMethods', (int) $this->getRecord()->getKey())->first();

                    if ($rule instanceof ShippingRule) {
                        Notification::make()
                            ->title('Cannot delete shipping method')
                            ->body("The shipping rule “{$rule->name}” applies only to this method. Change the rule first.")
                            ->danger()
                            ->send();

                        $action->cancel();
                    }
                })
                // The scope pivot restricts deletion, so the rules that also
                // name other methods let go of this one first.
                ->using(fn (ShippingMethod $record): bool => DB::transaction(function () use ($record): bool {
                    $record->shippingRules()->detach();

                    return (bool) $record->delete();
                })),
        ];
    }
}
