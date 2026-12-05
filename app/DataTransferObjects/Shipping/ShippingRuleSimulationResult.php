<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\PostageSourceKind;
use App\Enums\SpecialServiceMode;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Services\ShippingRules\ShippingRuleSimulator;

/**
 * Structured Phase 1 output of {@see ShippingRuleSimulator}
 * (`shipping-rules-redesign/06`). Zero carrier API calls are made and no live
 * prices or delivery dates are fetched.
 */
final readonly class ShippingRuleSimulationResult
{
    public const STATUS_READY = 'ready';

    public const STATUS_HELD = 'held';

    public const STATUS_DECLINED_UNREADABLE = 'declined_unreadable';

    public const STATUS_NO_METHOD = 'no_method';

    /**
     * @param  array<string, string>  $contextSummary
     * @param  list<SimulatedSpecialService>  $specialServices
     * @param  list<array{ruleId: int, ruleName: string, targetSummary: string}>  $hardBlocks
     * @param  list<array{ruleId: int, ruleName: string, targetSummary: string}>  $automationBlocks
     * @param  list<array{ruleId: int, ruleName: string, amount: float, targetSummary: string, sourceLabel: string}>  $priceCaps
     * @param  list<array{position: int, ruleId: int, ruleName: string, actionLabel: string, required: bool, targetSummary: string, sourceLabel: string, fallbackBehavior: string, allowedByMethod: bool}>  $routingChain
     * @param  list<array{ruleId: int, ruleName: string, targetSummary: string, sourceLabel: string, allowedByMethod: bool}>  $alsoRateShopRules
     * @param  list<SimulatedCandidateService>  $candidateServices
     * @param  list<array{kind: PostageSourceKind, label: string, scope: string, otdr: ?string, activeForOrder: ?bool, note: ?string}>  $allowedPostageSources
     * @param  list<string>  $destinationCapabilityFilters
     * @param  list<array{ruleId: int, ruleName: string, groupLabel: string, groupValue: string, actionLabels: list<string>, outcome: string, outcomeLabel: string, conditionLabel: ?string, summary: string, sentence: string}>  $trace
     */
    public function __construct(
        public ShippingRulePlan $plan,
        public bool $isHypothetical,
        public ?ShippingMethod $shippingMethod,
        public ?Shipment $shipment,
        public ?Package $packageDraft,
        public AddressData $destination,
        public array $contextSummary,
        public string $automationStatus,
        public string $automationStatusLabel,
        public array $specialServices,
        public array $hardBlocks,
        public array $automationBlocks,
        public array $priceCaps,
        public array $routingChain,
        public array $alsoRateShopRules,
        public array $candidateServices,
        public array $allowedPostageSources,
        public array $destinationCapabilityFilters,
        public array $trace,
    ) {}

    /**
     * Plain serializable snapshot for Livewire state caching so unrelated UI
     * requests (such as typing in the open-Shipment search input) do not
     * re-run rule evaluation or catalog queries.
     *
     * @return array{
     *     isHypothetical: bool,
     *     shipmentReference: ?string,
     *     packageDraftId: ?int,
     *     automationStatus: string,
     *     automationStatusLabel: string,
     *     unreadableMessages: list<string>,
     *     contextSummary: array<string, string>,
     *     specialServices: list<array{ruleId: int, ruleName: string, code: string, name: string, modeLabel: string, isRequired: bool, declaredValueUsd: ?float, declaredValueNote: ?string}>,
     *     hardBlocks: list<array{ruleId: int, ruleName: string, targetSummary: string}>,
     *     automationBlocks: list<array{ruleId: int, ruleName: string, targetSummary: string}>,
     *     priceCaps: list<array{ruleId: int, ruleName: string, amount: float, targetSummary: string, sourceLabel: string}>,
     *     routingChain: list<array{position: int, ruleId: int, ruleName: string, actionLabel: string, required: bool, targetSummary: string, sourceLabel: string, fallbackBehavior: string, allowedByMethod: bool}>,
     *     alsoRateShopRules: list<array{ruleId: int, ruleName: string, targetSummary: string, sourceLabel: string, allowedByMethod: bool}>,
     *     candidateServices: list<array{carrierServiceId: int, label: string, isMethodDefault: bool, addedByRuleNames: list<string>, sourceLabels: list<string>}>,
     *     allowedPostageSources: list<array{kind: string, label: string, scope: string, otdr: ?string, activeForOrder: ?bool, note: ?string}>,
     *     destinationCapabilityFilters: list<string>,
     *     trace: list<array{ruleId: int, ruleName: string, groupLabel: string, groupValue: string, actionLabels: list<string>, outcome: string, outcomeLabel: string, conditionLabel: ?string, summary: string, sentence: string}>,
     * }
     */
    public function toViewArray(): array
    {
        return [
            'isHypothetical' => $this->isHypothetical,
            'shipmentReference' => $this->shipment !== null
                ? ($this->shipment->shipment_reference ?: '#'.$this->shipment->id)
                : null,
            'packageDraftId' => $this->packageDraft?->id,
            'automationStatus' => $this->automationStatus,
            'automationStatusLabel' => $this->automationStatusLabel,
            'unreadableMessages' => array_map(
                fn (UnreadableRule $unreadable): string => $unreadable->message(),
                $this->plan->unreadableRules,
            ),
            'contextSummary' => $this->contextSummary,
            'specialServices' => array_map(
                fn (SimulatedSpecialService $service): array => [
                    'ruleId' => $service->ruleId,
                    'ruleName' => $service->ruleName,
                    'code' => $service->code,
                    'name' => $service->name,
                    'modeLabel' => $service->modeLabel(),
                    'isRequired' => $service->mode === SpecialServiceMode::Required,
                    'declaredValueUsd' => $service->declaredValueUsd,
                    'declaredValueNote' => $service->declaredValueNote,
                ],
                $this->specialServices,
            ),
            'hardBlocks' => $this->hardBlocks,
            'automationBlocks' => $this->automationBlocks,
            'priceCaps' => $this->priceCaps,
            'routingChain' => $this->routingChain,
            'alsoRateShopRules' => $this->alsoRateShopRules,
            'candidateServices' => array_map(
                fn (SimulatedCandidateService $candidate): array => [
                    'carrierServiceId' => $candidate->carrierServiceId,
                    'label' => $candidate->label(),
                    'isMethodDefault' => $candidate->isMethodDefault,
                    'addedByRuleNames' => $candidate->addedByRuleNames,
                    'sourceLabels' => $candidate->sourceLabels(),
                ],
                $this->candidateServices,
            ),
            'allowedPostageSources' => array_map(
                fn (array $source): array => [
                    'kind' => $source['kind']->value,
                    'label' => $source['label'],
                    'scope' => $source['scope'],
                    'otdr' => $source['otdr'],
                    'activeForOrder' => $source['activeForOrder'],
                    'note' => $source['note'],
                ],
                $this->allowedPostageSources,
            ),
            'destinationCapabilityFilters' => $this->destinationCapabilityFilters,
            'trace' => $this->trace,
        ];
    }
}
