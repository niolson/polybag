<?php

namespace App\Filament\Resources\ShippingRules\Pages\Concerns;

use App\DataTransferObjects\Shipping\ServiceListingOffer;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Models\ShippingRule;
use App\Services\PostageSources\MethodSourceAllowance;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;

/**
 * Saving a rule that buys a service a method in its scope doesn't list
 * offers to list it there as *Only by rules* (`shipping-rules/08` decision
 * 3). Rules never add services: the offer only does the listing for the
 * admin, in the same transaction as the save.
 *
 * With nothing to offer, the save is as it always was.
 */
trait OffersToListRuleServices
{
    /**
     * The offers the admin ticked, by {@see ServiceListingOffer::key()}, once
     * they have answered; null until then.
     *
     * @var list<string>|null
     */
    public ?array $servicesToList = null;

    /**
     * Save the rule, now that the admin has answered the offer.
     */
    abstract protected function saveAfterOffer(): void;

    /**
     * Whether the save must wait for the admin's answer: the form is valid,
     * and saving it would offer to list a service. Mounts the confirmation
     * when it must.
     */
    protected function offerBeforeSaving(): bool
    {
        if ($this->servicesToList !== null) {
            return false;
        }

        // Offer only for a rule that would save. Validate without the
        // hooks: on Edit they would save the rule's relationships before
        // the admin answers, and a cancel must save nothing.
        $this->form->getState(shouldCallHooksBefore: false);

        if ($this->offersFor(ShippingRuleForm::ruleFromState($this->form->getRawState(), $this->ruleBeingEdited())) === []) {
            return false;
        }

        $this->mountAction('listRuleServices');

        return true;
    }

    public function listRuleServicesAction(): Action
    {
        return Action::make('listRuleServices')
            ->modalHeading('List this rule\'s services?')
            ->modalDescription('The rule buys only services a method lists. Listed as Only by rules, a service is quoted on every shipment, and automation buys it only when a rule picks it.')
            ->schema(function (): array {
                $offers = $this->offersFor(ShippingRuleForm::ruleFromState($this->form->getRawState(), $this->ruleBeingEdited()));

                return [
                    CheckboxList::make('list')
                        ->hiddenLabel()
                        ->options(collect($offers)->mapWithKeys(fn (ServiceListingOffer $offer): array => [
                            $offer->key() => "Add {$offer->serviceName()} to {$offer->method->name} as Only by rules",
                        ])->all())
                        ->descriptions(collect($offers)->mapWithKeys(fn (ServiceListingOffer $offer): array => [
                            $offer->key() => self::offerDescription($offer),
                        ])->all())
                        ->default(collect($offers)
                            ->filter(fn (ServiceListingOffer $offer): bool => $offer->ticked)
                            ->map(fn (ServiceListingOffer $offer): string => $offer->key())
                            ->values()
                            ->all()),
                ];
            })
            ->modalSubmitActionLabel('Save rule')
            ->action(function (array $data): void {
                $this->servicesToList = array_values(array_map(strval(...), (array) ($data['list'] ?? [])));

                try {
                    $this->saveAfterOffer();
                } finally {
                    $this->servicesToList = null;
                }
            });
    }

    /**
     * Lists the ticked services on their methods, as *Only by rules*. Called
     * once the rule and its relationships are saved, inside the save's
     * transaction (each page turns Filament's transactions on). The offers are worked out again from the saved rule, so
     * only what is still on offer is listed.
     */
    protected function listChosenServices(ShippingRule $rule): void
    {
        if ($this->servicesToList === null || $this->servicesToList === []) {
            return;
        }

        $rule->load(['shippingMethods', 'targetServices.carrier', 'targetCarriers']);

        foreach ($this->offersFor($rule) as $offer) {
            if (in_array($offer->key(), $this->servicesToList, true)) {
                $offer->method->carrierServices()->attach($offer->service->getKey(), ['excluded_from_rate_shopping' => true]);
            }
        }
    }

    /**
     * What saving this rule offers to list, on the methods this admin may
     * change.
     *
     * @return list<ServiceListingOffer>
     */
    private function offersFor(?ShippingRule $rule): array
    {
        if ($rule === null) {
            return [];
        }

        return array_values(array_filter(
            app(MethodSourceAllowance::class)->listingOffers($rule),
            fn (ServiceListingOffer $offer): bool => auth()->user()?->can('update', $offer->method) ?? false,
        ));
    }

    private function ruleBeingEdited(): ?ShippingRule
    {
        $record = $this->record ?? null;

        return $record instanceof ShippingRule ? $record : null;
    }

    /**
     * The line about quoting, and the Amazon warning where it applies.
     */
    private static function offerDescription(ServiceListingOffer $offer): string
    {
        $line = "{$offer->method->name} will quote {$offer->serviceName()} on every shipment. Automation buys it only when a rule picks it.";

        if ($offer->amazonRateShops) {
            $line .= " Amazon offers for {$offer->serviceName()} on {$offer->method->name} currently compete in rate shopping; listing it as Only by rules stops that.";
        }

        return $line;
    }
}
