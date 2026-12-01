<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * A Manager's read-only view of a rule (`warehouse-permissions/02`).
 *
 * @property ShippingRule $record
 */
class ViewShippingRule extends ViewRecord
{
    protected static string $resource = ShippingRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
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
}
