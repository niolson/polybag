@php
    use App\DataTransferObjects\Shipping\ShippingRuleSimulationResult;

    $result = $this->simulationSnapshot;
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Phase 1 dry-run notice --}}
        <div class="flex items-start gap-3 rounded-xl border border-sky-200 bg-sky-50/70 px-4 py-3 text-sm text-sky-900 dark:border-sky-500/30 dark:bg-sky-950/40 dark:text-sky-100">
            <x-filament::icon
                icon="heroicon-o-information-circle"
                class="mt-0.5 h-5 w-5 shrink-0 text-sky-600 dark:text-sky-400"
            />
            <p>
                Checks which rules apply without quoting carriers—live carrier prices and delivery dates aren't fetched here.
            </p>
        </div>

        {{-- Two-mode input form --}}
        {{ $this->form }}

        @if ($result !== null)
            @php
                $statusColor = match ($result['automationStatus']) {
                    ShippingRuleSimulationResult::STATUS_READY => 'success',
                    ShippingRuleSimulationResult::STATUS_HELD => 'warning',
                    ShippingRuleSimulationResult::STATUS_DECLINED_UNREADABLE => 'danger',
                    default => 'gray',
                };

                $statusIcon = match ($result['automationStatus']) {
                    ShippingRuleSimulationResult::STATUS_READY => 'heroicon-o-check-circle',
                    ShippingRuleSimulationResult::STATUS_HELD => 'heroicon-o-hand-raised',
                    ShippingRuleSimulationResult::STATUS_DECLINED_UNREADABLE => 'heroicon-o-exclamation-triangle',
                    default => 'heroicon-o-question-mark-circle',
                };
            @endphp

            {{-- Automation status & evaluated context --}}
            <x-filament::section>
                <x-slot name="heading">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <span>Automation Status</span>
                        <x-filament::badge :color="$statusColor" :icon="$statusIcon">
                            {{ $result['automationStatusLabel'] }}
                        </x-filament::badge>
                    </div>
                </x-slot>

                <x-slot name="description">
                    @if ($result['isHypothetical'])
                        Simulated from hypothetical package inputs (no database changes or carrier calls).
                    @elseif ($result['shipmentReference'] !== null)
                        Simulated from Shipment {{ $result['shipmentReference'] }}
                        @if ($result['packageDraftId'] !== null)
                            using active Package Draft #{{ $result['packageDraftId'] }}.
                        @else
                            (no active Package Draft yet).
                        @endif
                    @endif
                </x-slot>

                @if ($result['unreadableMessages'] !== [])
                    <div class="mb-4 rounded-lg border border-danger-200 bg-danger-50 px-3.5 py-2.5 text-sm text-danger-800 dark:border-danger-500/30 dark:bg-danger-950/40 dark:text-danger-200">
                        <div class="font-medium">Automation declines while any in-scope rule cannot be checked:</div>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">
                            @foreach ($result['unreadableMessages'] as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-3 lg:grid-cols-4">
                    @foreach ($result['contextSummary'] as $label => $value)
                        <div>
                            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                            <dd class="mt-0.5 font-medium text-gray-950 dark:text-white">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-filament::section>

            {{-- Guardrails & Options summary: Special services, Blocked, Price caps --}}
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                {{-- Special services added --}}
                <x-filament::section compact>
                    <x-slot name="heading">
                        Special Services Added ({{ count($result['specialServices']) }})
                    </x-slot>

                    @if ($result['specialServices'] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            No special services added by rules.
                        </p>
                    @else
                        <ul class="space-y-3 text-sm">
                            @foreach ($result['specialServices'] as $specialService)
                                <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="font-medium text-gray-950 dark:text-white">
                                            {{ $specialService['name'] }}
                                            <span class="font-mono text-xs text-gray-500 dark:text-gray-400">({{ $specialService['code'] }})</span>
                                        </div>
                                        <x-filament::badge :color="$specialService['isRequired'] ? 'warning' : 'info'">
                                            {{ $specialService['modeLabel'] }}
                                        </x-filament::badge>
                                    </div>
                                    <div class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                        Rule:
                                        <a href="{{ $this->ruleUrl($specialService['ruleId']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                            {{ $specialService['ruleName'] }}
                                        </a>
                                    </div>
                                    @if ($specialService['declaredValueNote'] !== null)
                                        <div class="mt-1.5 text-xs font-medium text-gray-700 dark:text-gray-300">
                                            @if ($specialService['declaredValueUsd'] !== null)
                                                Declared amount: {{ $specialService['declaredValueNote'] }}
                                            @else
                                                {{ $specialService['declaredValueNote'] }}
                                            @endif
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-filament::section>

                {{-- Blocked --}}
                <x-filament::section compact>
                    <x-slot name="heading">
                        Blocked ({{ count($result['hardBlocks']) + count($result['automationBlocks']) }})
                    </x-slot>

                    @if ($result['hardBlocks'] === [] && $result['automationBlocks'] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            No carriers, services, or sources blocked.
                        </p>
                    @else
                        <ul class="space-y-3 text-sm">
                            @foreach ($result['hardBlocks'] as $block)
                                <li class="rounded-lg border border-danger-200 bg-danger-50/40 p-3 dark:border-danger-500/30 dark:bg-danger-950/20">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-medium text-gray-950 dark:text-white">{{ $block['targetSummary'] }}</span>
                                        <x-filament::badge color="danger">Everyone</x-filament::badge>
                                    </div>
                                    <div class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                        Hidden on Ship page and refused at purchase · Rule:
                                        <a href="{{ $this->ruleUrl($block['ruleId']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                            {{ $block['ruleName'] }}
                                        </a>
                                    </div>
                                </li>
                            @endforeach

                            @foreach ($result['automationBlocks'] as $block)
                                <li class="rounded-lg border border-warning-200 bg-warning-50/40 p-3 dark:border-warning-500/30 dark:bg-warning-950/20">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-medium text-gray-950 dark:text-white">{{ $block['targetSummary'] }}</span>
                                        <x-filament::badge color="warning">Automation only</x-filament::badge>
                                    </div>
                                    <div class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                        Skipped by automation; packers can still pick it · Rule:
                                        <a href="{{ $this->ruleUrl($block['ruleId']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                            {{ $block['ruleName'] }}
                                        </a>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-filament::section>

                {{-- Price caps --}}
                <x-filament::section compact>
                    <x-slot name="heading">
                        Price Caps ({{ count($result['priceCaps']) }})
                    </x-slot>

                    @if ($result['priceCaps'] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            No price limits apply.
                        </p>
                    @else
                        <ul class="space-y-3 text-sm">
                            @foreach ($result['priceCaps'] as $cap)
                                <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-semibold text-gray-950 dark:text-white">
                                            ${{ number_format($cap['amount'], 2) }} max
                                        </span>
                                        <x-filament::badge color="gray">{{ $cap['sourceLabel'] }}</x-filament::badge>
                                    </div>
                                    <div class="mt-1 text-xs text-gray-700 dark:text-gray-300">
                                        Applies to: {{ $cap['targetSummary'] }}
                                    </div>
                                    <div class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                        Rule:
                                        <a href="{{ $this->ruleUrl($cap['ruleId']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                            {{ $cap['ruleName'] }}
                                        </a>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-filament::section>
            </div>

            {{-- Service Routing chain --}}
            <x-filament::section compact>
                <x-slot name="heading">
                    Service Routing Chain
                </x-slot>

                <x-slot name="description">
                    Matching Prefer and Require rules are walked in priority order before falling back to rate shopping (method defaults plus any stacked Also rate-shop rules).
                </x-slot>

                <div class="space-y-4 text-sm">
                    @if ($result['routingChain'] === [])
                        <p class="text-gray-500 dark:text-gray-400">
                            No Prefer or Require rules matched — automation will rate-shop eligible services directly.
                        </p>
                    @else
                        <ol class="space-y-2.5">
                            @foreach ($result['routingChain'] as $step)
                                <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-700 dark:bg-white/10 dark:text-gray-200">
                                            {{ $step['position'] }}
                                        </span>
                                        <x-filament::badge :color="$step['required'] ? 'warning' : 'info'">
                                            {{ $step['actionLabel'] }}
                                        </x-filament::badge>
                                        <span class="font-medium text-gray-950 dark:text-white">{{ $step['targetSummary'] }}</span>
                                        <x-filament::badge color="gray">{{ $step['sourceLabel'] }}</x-filament::badge>
                                        @if (! $step['allowedByMethod'])
                                            <x-filament::badge color="danger">Source not allowed on method</x-filament::badge>
                                        @endif
                                    </div>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 pl-8 text-xs text-gray-600 dark:text-gray-400">
                                        <span>
                                            Rule:
                                            <a href="{{ $this->ruleUrl($step['ruleId']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                                {{ $step['ruleName'] }}
                                            </a>
                                        </span>
                                        <span>
                                            If none qualifies: <strong class="font-medium text-gray-800 dark:text-gray-200">{{ $step['fallbackBehavior'] }}</strong>
                                        </span>
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif

                    @if ($result['alsoRateShopRules'] !== [])
                        <div class="border-t border-gray-200 pt-4 dark:border-white/10">
                            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                Stacked Also Rate-Shop Rules ({{ count($result['alsoRateShopRules']) }})
                            </h4>
                            <ul class="mt-2 space-y-2">
                                @foreach ($result['alsoRateShopRules'] as $also)
                                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 px-3 py-2 dark:border-white/10">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-filament::badge color="primary">Also rate-shop</x-filament::badge>
                                            <span class="font-medium text-gray-950 dark:text-white">{{ $also['targetSummary'] }}</span>
                                            <x-filament::badge color="gray">{{ $also['sourceLabel'] }}</x-filament::badge>
                                            @if (! $also['allowedByMethod'])
                                                <x-filament::badge color="danger">Source not allowed on method</x-filament::badge>
                                            @endif
                                        </div>
                                        <a href="{{ $this->ruleUrl($also['ruleId']) }}" class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">
                                            {{ $also['ruleName'] }}
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </x-filament::section>

            {{-- Services that will be quoted & allowed postage sources --}}
            <x-filament::section compact>
                <x-slot name="heading">
                    Services That Will Be Quoted ({{ count($result['candidateServices']) }})
                </x-slot>

                <x-slot name="description">
                    Active catalog services from the method's defaults plus matching Service Routing rules, filtered by destination capability and the method's allowed postage sources.
                </x-slot>

                @if ($result['destinationCapabilityFilters'] !== [])
                    <div class="mb-3 flex flex-wrap items-center gap-2 text-xs">
                        <span class="font-medium text-gray-600 dark:text-gray-400">Destination filters applied:</span>
                        @foreach ($result['destinationCapabilityFilters'] as $filter)
                            <x-filament::badge color="warning">{{ $filter }}</x-filament::badge>
                        @endforeach
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                    <div class="lg:col-span-2">
                        <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            Candidate Catalog Services
                        </h4>

                        @if ($result['candidateServices'] === [])
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                                No catalog services qualify for direct or Shopify quoting under the method's active services, destination capability, and allowed postage sources.
                            </p>
                        @else
                            <ul class="mt-2 divide-y divide-gray-200 rounded-lg border border-gray-200 text-sm dark:divide-white/10 dark:border-white/10">
                                @foreach ($result['candidateServices'] as $candidate)
                                    <li class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-medium text-gray-950 dark:text-white">{{ $candidate['label'] }}</span>
                                            @if ($candidate['isMethodDefault'])
                                                <x-filament::badge color="gray">Method default</x-filament::badge>
                                            @else
                                                <x-filament::badge color="primary">
                                                    Added by: {{ implode(', ', $candidate['addedByRuleNames']) }}
                                                </x-filament::badge>
                                            @endif
                                        </div>
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            @foreach ($candidate['sourceLabels'] as $sourceLabel)
                                                <x-filament::badge color="info">{{ $sourceLabel }}</x-filament::badge>
                                            @endforeach
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>

                    <div>
                        <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            Allowed Postage Sources
                        </h4>

                        @if ($result['allowedPostageSources'] === [])
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                                None configured — automation cannot buy labels for this method.
                            </p>
                        @else
                            <ul class="mt-2 space-y-2 text-sm">
                                @foreach ($result['allowedPostageSources'] as $source)
                                    <li class="rounded-lg border p-2.5 {{ $source['activeForOrder'] === false ? 'border-gray-200/70 bg-gray-50/60 opacity-75 dark:border-white/5 dark:bg-white/5' : 'border-gray-200 dark:border-white/10' }}">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <span class="font-medium text-gray-950 dark:text-white">{{ $source['label'] }}</span>
                                            @if ($source['activeForOrder'] === false)
                                                <x-filament::badge color="gray">Not asked</x-filament::badge>
                                            @endif
                                        </div>
                                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $source['scope'] }}</div>
                                        @if ($source['note'] !== null)
                                            <div class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                                {{ $source['note'] }}
                                            </div>
                                        @endif
                                        @if ($source['otdr'] !== null)
                                            <div class="mt-1 text-xs text-warning-700 dark:text-warning-400">
                                                OTDR protection required for: {{ $source['otdr'] }}
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            </x-filament::section>

            {{-- Rule-by-rule trace --}}
            <x-filament::section compact>
                <x-slot name="heading">
                    Rule-by-Rule Trace ({{ count($result['trace']) }})
                </x-slot>

                <x-slot name="description">
                    Every enabled rule in scope for this shipping method and client, showing whether it matched and the deciding condition when it didn't.
                </x-slot>

                @if ($result['trace'] === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        No enabled shipping rules are in scope for this package.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                            <thead>
                                <tr class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <th class="py-2 pr-4">Rule</th>
                                    <th class="py-2 pr-4">Group</th>
                                    <th class="py-2 pr-4">Outcome</th>
                                    <th class="py-2">Detail</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($result['trace'] as $entry)
                                    @php
                                        $outcomeColor = match ($entry['outcome']) {
                                            'matched' => 'success',
                                            'unreadable' => 'danger',
                                            default => 'gray',
                                        };
                                    @endphp
                                    <tr class="align-top">
                                        <td class="py-3 pr-4">
                                            <a href="{{ $this->ruleUrl($entry['ruleId']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                                {{ $entry['ruleName'] }}
                                            </a>
                                            <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                                {{ $entry['sentence'] }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4">
                                            <x-filament::badge :color="$entry['groupValue'] === 'routing' ? 'info' : 'gray'">
                                                {{ $entry['groupLabel'] }}
                                            </x-filament::badge>
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4">
                                            <x-filament::badge :color="$outcomeColor">
                                                {{ $entry['outcomeLabel'] }}
                                            </x-filament::badge>
                                        </td>
                                        <td class="py-3 text-gray-700 dark:text-gray-300">
                                            @if ($entry['outcome'] === 'not_matched')
                                                @if ($entry['conditionLabel'] !== null)
                                                    Deciding condition: <span class="font-medium">{{ $entry['conditionLabel'] }}</span>
                                                @else
                                                    {{ ucfirst($entry['summary']) }}
                                                @endif
                                            @elseif ($entry['outcome'] === 'unreadable')
                                                <span class="text-danger-700 dark:text-danger-400">{{ ucfirst($entry['summary']) }}</span>
                                            @else
                                                {{ implode(', ', $entry['actionLabels']) ?: 'Matched' }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
