<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Which postage source a rule action's offers must come from
 * (shipping-rules-redesign PRD decision 2).
 *
 * Any narrows nothing. On routing actions, Any ranks priced offers only and
 * never picks a Shopify blind purchase.
 */
enum ShippingRuleSoldThrough: string implements HasLabel
{
    case Any = 'any';
    case Direct = 'direct';
    case Shopify = 'shopify';
    case Amazon = 'amazon';

    public function getLabel(): string
    {
        return $this->kind()?->label() ?? 'Any';
    }

    /**
     * The one kind of source this names, or null for Any.
     */
    public function kind(): ?PostageSourceKind
    {
        return PostageSourceKind::tryFrom($this->value);
    }

    public function admits(PostageSourceKind $kind): bool
    {
        return $this === self::Any || $this->kind() === $kind;
    }
}
