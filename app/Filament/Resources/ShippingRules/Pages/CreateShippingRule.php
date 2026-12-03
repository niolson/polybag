<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Filament\Resources\ShippingRules\Pages\Concerns\OffersToListRuleServices;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use Filament\Resources\Pages\CreateRecord;

class CreateShippingRule extends CreateRecord
{
    use OffersToListRuleServices;

    protected static string $resource = ShippingRuleResource::class;

    /** The rule and the services its save lists are saved together. */
    protected ?bool $hasDatabaseTransactions = true;

    /** Whether the save the offer interrupted was "Create & create another". */
    public bool $creatingAnother = false;

    /**
     * Saving may first offer to list the rule's services
     * (`shipping-rules/08`).
     */
    public function create(bool $another = false): void
    {
        if ($this->offerBeforeSaving()) {
            $this->creatingAnother = $another;

            return;
        }

        parent::create($another);
    }

    protected function saveAfterOffer(): void
    {
        parent::create($this->creatingAnother);
    }

    protected function afterCreate(): void
    {
        /** @var ShippingRule $rule */
        $rule = $this->record;

        $this->listChosenServices($rule);
    }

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
