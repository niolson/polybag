<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What a matching shipping rule does, each named for its effect, applied in a
 * fixed order: every Never use and Don't buy automatically, then Hold for a
 * person, then the highest-priority Try first, then rate shopping
 * (shipping-rules PRD decision 2, `shipping-rules/09`).
 */
enum ShippingRuleAction: string implements HasDescription, HasLabel
{
    /** Removes offers from packers and automation, at display and at purchase. */
    case NeverUse = 'never_use';

    /**
     * Removes offers from automation only, optionally only those over a price.
     * A packer can still buy them.
     */
    case DontBuyAutomatically = 'dont_buy_automatically';

    /** Automation buys nothing for the shipments it matches. */
    case HoldForPerson = 'hold_for_person';

    /** Buys the cheapest on-time offer among its targets, else rate shops. */
    case TryFirst = 'try_first';

    /**
     * Lets its services compete in rate shopping for the shipments it matches.
     * Stored and read, but not yet offered or applied: `shipping-rules/09`
     * Part 2.
     */
    case AlsoCompare = 'also_compare';

    public function getLabel(): string
    {
        return match ($this) {
            self::NeverUse => 'Never use',
            self::DontBuyAutomatically => "Don't buy automatically",
            self::HoldForPerson => 'Hold for a person',
            self::TryFirst => 'Try first',
            self::AlsoCompare => 'Also compare',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::NeverUse => 'Packers and automation never see what it matches, and a purchase of it is refused.',
            self::DontBuyAutomatically => 'Automation skips what it matches, or only what is over a price. A packer can still buy it from the Ship page.',
            self::HoldForPerson => 'Automation buys nothing for these shipments. A person ships them from the Ship page.',
            self::TryFirst => 'Automation buys the cheapest on-time offer among its services. When none is on time, quoted or allowed, it rate shops.',
            self::AlsoCompare => 'Its services compete in rate shopping for these shipments.',
        };
    }

    /**
     * The actions a person can choose on the rule form. Also compare joins
     * them in `shipping-rules/09` Part 2.
     *
     * @return list<self>
     */
    public static function offered(): array
    {
        return [self::NeverUse, self::DontBuyAutomatically, self::HoldForPerson, self::TryFirst];
    }

    /**
     * Whether it buys the services it names, so a method must list them for
     * it to do anything (`shipping-rules/08`). Also compare joins Try first
     * here in `shipping-rules/09` Part 2.
     */
    public function buysServices(): bool
    {
        return in_array($this, self::buying(), true);
    }

    /**
     * The actions that buy the services they name.
     *
     * @return list<self>
     */
    public static function buying(): array
    {
        return [self::TryFirst];
    }

    /**
     * Whether it names services or a source. Hold for a person names nothing.
     */
    public function namesTargets(): bool
    {
        return $this !== self::HoldForPerson;
    }

    /**
     * Whether it can name carriers. Try first and Also compare name services
     * only (shipping-rules PRD decision 7).
     */
    public function namesCarriers(): bool
    {
        return in_array($this, [self::NeverUse, self::DontBuyAutomatically], true);
    }

    /**
     * Where its rules sort in a list: in the order they apply.
     */
    public function sortOrder(): int
    {
        return match ($this) {
            self::NeverUse => 1,
            self::DontBuyAutomatically => 2,
            self::HoldForPerson => 3,
            self::TryFirst => 4,
            self::AlsoCompare => 5,
        };
    }
}
