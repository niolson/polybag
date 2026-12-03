<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use Filament\Resources\Pages\CreateRecord;

class CreateShippingRule extends CreateRecord
{
    protected static string $resource = ShippingRuleResource::class;

    /**
     * A new rule goes to the bottom of the Try first order: priority orders
     * only those, and a new one shouldn't silently outrank the ones already
     * there (`shipping-rules/09` decision 4).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [
            ...ShippingRuleForm::dehydrate($data),
            'priority' => ShippingRule::nextTryFirstPriority(),
        ];
    }
}
