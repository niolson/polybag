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
     * A new rule goes last: priority orders Prefer rules, and a new one
     * shouldn't silently outrank the ones already there.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [
            ...ShippingRuleForm::dehydrate($data),
            'priority' => ((int) ShippingRule::query()->max('priority')) + 1,
        ];
    }
}
