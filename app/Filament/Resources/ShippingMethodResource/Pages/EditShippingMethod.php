<?php

namespace App\Filament\Resources\ShippingMethodResource\Pages;

use App\Filament\Resources\ShippingMethodResource;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;

class EditShippingMethod extends EditRecord
{
    protected static string $resource = ShippingMethodResource::class;

    protected function getHeaderActions(): array
    {
        return [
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
