<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Which postage source a rule's offers must come from (shipping-rules PRD
 * decision 7).
 *
 * Any narrows nothing. A Try first rule sold through Any ranks priced offers
 * only, so it never picks a blind purchase; naming Shopify is how a rule
 * opts into one.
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
