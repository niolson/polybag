<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Enums\ShippingRuleGroup;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\RequireAction;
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
        $this->record->assertScopeIsValid();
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
        $wasPrioritized = $this->record->isPrioritizedRouting();
        $this->pendingActions = ShippingRuleForm::extractActions($data);

        $dehydrated = ShippingRuleForm::dehydrate($data, $this->data ?? [], $this->record);

        $firstType = $this->pendingActions[0]['type'] ?? null;
        $nowPrioritized = ($dehydrated['group'] ?? null) === ShippingRuleGroup::Routing->value
            && in_array($firstType, [PreferAction::KEY, RequireAction::KEY], true);

        if ($nowPrioritized && ! $wasPrioritized) {
            $dehydrated['priority'] = ShippingRule::nextRoutingPriority();
        }

        return $dehydrated;
    }
}
