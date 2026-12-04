<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use Filament\Resources\Pages\CreateRecord;

class CreateShippingRule extends CreateRecord
{
    protected static string $resource = ShippingRuleResource::class;

    /** The rule and its actions/targets save atomically. */
    protected ?bool $hasDatabaseTransactions = true;

    /**
     * @var list<array{type: string, config: array<string, mixed>, carrier_service_ids: list<int>, carrier_ids: list<int>, special_service_ids: list<int>}>
     */
    private array $pendingActions = [];

    protected function afterCreate(): void
    {
        /** @var ShippingRule $rule */
        $rule = $this->record;

        $rule->replaceActions($this->pendingActions);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingActions = ShippingRuleForm::extractActions($data);

        return ShippingRuleForm::dehydrate($data, $this->data ?? []);
    }
}
