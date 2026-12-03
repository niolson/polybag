<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Filament\Resources\ShippingRules\Pages\Concerns\OffersToListRuleServices;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

/**
 * @property ShippingRule $record
 */
class EditShippingRule extends EditRecord
{
    use OffersToListRuleServices;

    protected static string $resource = ShippingRuleResource::class;

    /**
     * Saving may first offer to list the rule's services
     * (`shipping-rules/08`). Deleting or disabling a rule asks nothing about
     * them: the method page's warning covers that.
     */
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        if ($this->offerBeforeSaving()) {
            return;
        }

        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }

    protected function saveAfterOffer(): void
    {
        parent::save();
    }

    protected function afterSave(): void
    {
        $this->listChosenServices($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return ShippingRuleForm::hydrate($data, $this->record);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ShippingRuleForm::dehydrate($data, $this->record);
    }
}
