<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * The two shipping-rule types (shipping-rules-redesign PRD decision 2).
 *
 * Policies are cumulative (every matching policy applies, order does
 * not matter) and may carry multiple actions. Service Routing rules carry
 * exactly one action and must scope to at least one shipping method.
 */
enum ShippingRuleGroup: string implements HasDescription, HasLabel
{
    /** Shown as "Policy"; the case name and stored value predate the rename. */
    case Guardrail = 'guardrail';
    case Routing = 'routing';

    public function getLabel(): string
    {
        return match ($this) {
            self::Guardrail => 'Policy',
            self::Routing => 'Service Routing',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Guardrail => 'Every matching policy applies. Order does not matter.',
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
