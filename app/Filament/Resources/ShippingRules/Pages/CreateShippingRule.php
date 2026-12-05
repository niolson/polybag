<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Enums\ShippingRuleGroup;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\Client;
use App\Models\ShippingRule;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\RequireAction;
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

    protected function fillForm(): void
    {
        parent::fillForm();

        $overrides = [];

        $requestedGroup = request()->query('group');

        if ($requestedGroup === ShippingRuleGroup::Routing->value) {
            $overrides['group'] = ShippingRuleGroup::Routing->value;
        }

        $requestedClient = request()->query('client');

        if (ShippingRuleForm::multiClientEnabled() && is_numeric($requestedClient)) {
            $clientId = (int) $requestedClient;

            if (Client::query()->whereKey($clientId)->exists()) {
                $overrides['clients'] = [$clientId];
            }
        }

        if ($overrides !== []) {
            $this->form->fill([
                ...($this->data ?? []),
                ...$overrides,
            ]);
        }
    }

    protected function afterCreate(): void
    {
        /** @var ShippingRule $rule */
        $rule = $this->record;

        $rule->assertScopeIsValid();
        $rule->replaceActions($this->pendingActions);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingActions = ShippingRuleForm::extractActions($data);

        $dehydrated = ShippingRuleForm::dehydrate($data, $this->data ?? []);

        $firstType = $this->pendingActions[0]['type'] ?? null;

        if (($dehydrated['group'] ?? null) === ShippingRuleGroup::Routing->value
            && in_array($firstType, [PreferAction::KEY, RequireAction::KEY], true)) {
            $dehydrated['priority'] = ShippingRule::nextRoutingPriority();
        }

        return $dehydrated;
    }
}
