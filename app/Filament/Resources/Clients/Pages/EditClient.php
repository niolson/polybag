<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Schemas\ClientForm;
use App\Models\Client;
use App\Models\ShippingRule;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                // A rule left with no clients would apply to every client, so
                // only a rule naming others too lets this one go.
                ->before(function (DeleteAction $action): void {
                    $rule = ShippingRule::query()->scopedOnlyTo('clients', (int) $this->getRecord()->getKey())->first();

                    if ($rule instanceof ShippingRule) {
                        Notification::make()
                            ->title('Cannot delete client')
                            ->body("The shipping rule “{$rule->name}” applies only to this client. Change the rule first.")
                            ->danger()
                            ->send();

                        $action->cancel();
                    }
                })
                // The scope pivot restricts deletion, so the rules that also
                // name other clients let go of this one first.
                ->using(fn (Client $record): bool => DB::transaction(function () use ($record): bool {
                    $record->shippingRules()->detach();

                    return (bool) $record->delete();
                })),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return ClientForm::fillDutiesPolicy($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ClientForm::saveDutiesPolicy($data);
    }
}
