<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Who a Block action applies to (shipping-rules-redesign PRD decision 2).
 */
enum ShippingRuleBlockScope: string implements HasDescription, HasLabel
{
    case Automation = 'automation';
    case Everyone = 'everyone';

    public function getLabel(): string
    {
        return match ($this) {
            self::Automation => 'Automation only',
            self::Everyone => 'Everyone',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Automation => 'Automation skips matching offers. Packers can still choose them on the Ship page.',
            self::Everyone => 'Hidden on the Ship page and refused at purchase for packers and automation alike.',
        };
    }
}
