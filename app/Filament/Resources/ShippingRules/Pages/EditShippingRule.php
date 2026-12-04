<?php

namespace App\Filament\Resources\ShippingRules\Pages;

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
    protected static string $resource = ShippingRuleResource::class;

    /** The rule and its actions/targets save atomically. */
    protected ?bool $hasDatabaseTransactions = true;

    /**
     * @var list<array{type: string, config: array<string, mixed>, carrier_service_ids: list<int>, carrier_ids: list<int>, special_service_ids: list<int>}>
     */
    private array $pendingActions = [];

    protected function afterSave(): void
    {
        $this->record->replaceActions($this->pendingActions);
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
        $this->pendingActions = ShippingRuleForm::extractActions($data);

        return ShippingRuleForm::dehydrate($data, $this->data ?? [], $this->record);
    }
}
