<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * The two shipping-rule groups (shipping-rules-redesign PRD decision 2).
 *
 * Guardrails & Options are cumulative (every matching rule applies, order does
 * not matter) and may carry multiple actions. Service Routing rules carry
 * exactly one action and must scope to at least one shipping method.
 */
enum ShippingRuleGroup: string implements HasDescription, HasLabel
{
    case Guardrail = 'guardrail';
    case Routing = 'routing';

    public function getLabel(): string
    {
        return match ($this) {
            self::Guardrail => 'Guardrails & Options',
            self::Routing => 'Service Routing',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Guardrail => 'Every matching rule applies. Order does not matter.',
            self::Routing => 'Prefer, require, or widen rate shopping for matching packages.',
        };
    }

    public function allowsMultipleActions(): bool
    {
        return $this === self::Guardrail;
    }

    public function requiresShippingMethod(): bool
    {
        return $this === self::Routing;
    }
}
