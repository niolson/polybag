<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\DestinationZone;
use App\Enums\RuleConditionOutcome;
use App\Services\AddressReferenceService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

/**
 * Where the shipment goes: countries, optionally narrowed to some of their
 * regions, or the dynamic Domestic / International presets (shipping-rules
 * PRD decision 9).
 *
 * Stored as `{operator: in|not_in, preset: countries|domestic|international,
 * countries: ['US', 'CA'], regions: ['US-AK', 'US-HI']}`. A region is its
 * country's code and the subdivision code {@see RuleContext} holds, so the
 * same `WA` in two countries stays two regions. A chosen country with none of
 * its regions picked matches anywhere in it. A preset stores no countries:
 * the two are exclusive, and "International except Canada" is two conditions.
 *
 * A US territory is its own country here, as {@see RuleContext} reads it, so
 * the US region list leaves the territories out: a "US / PR" region could
 * never match.
 */
class DestinationCondition implements ShippingRuleCondition
{
    public const PRESET_COUNTRIES = 'countries';

    public const PRESET_DOMESTIC = 'domestic';

    public const PRESET_INTERNATIONAL = 'international';

    private const PRESETS = [
        self::PRESET_COUNTRIES => 'Countries',
        self::PRESET_DOMESTIC => 'Domestic',
        self::PRESET_INTERNATIONAL => 'International',
    ];

    private const OPERATORS = [
        'in' => 'Is in',
        'not_in' => 'Is not in',
    ];

    /** How many countries, or one country's regions, a summary names before it counts. */
    private const SUMMARY_LIMIT = 5;

    /**
     * US regions that aren't states: DC, the military post regions and the
     * freely associated states. A summary names these rather than counting
     * them as states.
     */
    private const US_NON_STATES = ['DC', 'AA', 'AE', 'AP', 'MH', 'FM', 'PW'];

    public function __construct(private readonly AddressReferenceService $addressReference) {}

    public function key(): string
    {
        return 'destination';
    }

    public function label(): string
    {
        return 'Destination';
    }

    public function icon(): string
    {
        return 'heroicon-o-globe-americas';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Select::make('operator')
                ->options(self::OPERATORS)
                ->default('in')
                ->selectablePlaceholder(false)
                ->afterStateHydrated(self::fillMissing('in'))
                ->required(),
            ToggleButtons::make('preset')
                ->label('Destination')
                ->options(self::PRESETS)
                ->default(self::PRESET_COUNTRIES)
                ->afterStateHydrated(self::fillMissing(self::PRESET_COUNTRIES))
                ->inline()
                ->live()
                ->required()
                ->helperText(fn (Get $get): ?string => match ($get('preset')) {
                    self::PRESET_DOMESTIC => "The package's location's country. For a US location, the US and its territories.",
                    self::PRESET_INTERNATIONAL => "Anywhere outside the package's location's country. For a US location, the US territories are domestic.",
                    default => null,
                }),
            Actions::make([
                $this->shortcut('contiguousUs', 'Contiguous US', ['US'], DestinationZone::ContinentalUs->states()),
                $this->shortcut('alaskaHawaii', 'Alaska & Hawaii', ['US'], DestinationZone::NonContinentalUs->states()),
                $this->shortcut('usTerritories', 'US territories', DestinationZone::UsTerritories->states(), []),
            ])
                ->key('shortcuts')
                ->visible(fn (Get $get): bool => self::presetFrom($get('preset')) === self::PRESET_COUNTRIES),
            Select::make('countries')
                ->multiple()
                ->searchable()
                ->options(fn (): array => $this->addressReference->getCountryOptions())
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set, mixed $state): mixed => $set(
                    'regions',
                    self::regionsWithin((array) $get('regions'), self::stringList($state)),
                ))
                ->required(fn (Get $get): bool => self::presetFrom($get('preset')) === self::PRESET_COUNTRIES)
                ->visible(fn (Get $get): bool => self::presetFrom($get('preset')) === self::PRESET_COUNTRIES),
            Select::make('regions')
                ->multiple()
                ->searchable()
                ->options(fn (Get $get): array => $this->regionOptions(self::stringList($get('countries'))))
                ->helperText('A country with none of its regions picked matches anywhere in it.')
                ->visible(fn (Get $get): bool => self::presetFrom($get('preset')) === self::PRESET_COUNTRIES
                    && $this->regionOptions(self::stringList($get('countries'))) !== []),
        ];
    }

    /**
     * "In US (AK, HI)", "Not in CA, MX", "In US (48 states, DC), PR +3 more",
     * "Domestic", "Not International". Nothing for data `evaluate()` can't
     * read, so the list never shows a plausible condition for a rule that
     * declines.
     */
    public function summarize(array $data): ?string
    {
        $read = self::read($data);

        if ($read === null) {
            return null;
        }

        if ($read['preset'] !== self::PRESET_COUNTRIES) {
            return ($read['negated'] ? 'Not ' : '').self::PRESETS[$read['preset']];
        }

        if ($read['countries'] === []) {
            return null;
        }

        $parts = array_map(
            fn (string $country): string => $this->summarizeCountry($country, $read['regions'][$country] ?? []),
            array_slice($read['countries'], 0, self::SUMMARY_LIMIT),
        );
        $more = count($read['countries']) - self::SUMMARY_LIMIT;

        return ($read['negated'] ? 'Not in ' : 'In ').implode(', ', $parts).($more > 0 ? " +{$more} more" : '');
    }

    public function clause(array $data): ?string
    {
        $read = self::read($data);

        if ($read === null) {
            return null;
        }

        $is = $read['negated'] ? 'is not' : 'is';

        if ($read['preset'] !== self::PRESET_COUNTRIES) {
            return "the destination {$is} ".strtolower(self::PRESETS[$read['preset']]);
        }

        if ($read['countries'] === []) {
            return null;
        }

        $parts = array_map(
            fn (string $country): string => $this->summarizeCountry($country, $read['regions'][$country] ?? []),
            array_slice($read['countries'], 0, self::SUMMARY_LIMIT),
        );
        $more = count($read['countries']) - self::SUMMARY_LIMIT;

        return "the destination {$is} in ".implode(', ', $parts).($more > 0 ? " +{$more} more" : '');
    }

    /**
     * Domestic and International are worked out from the Location's country,
     * so with no Location, or one with no country, they can't be read. A
     * destination with no country can't be placed anywhere, and one in a
     * country narrowed to regions needs its region. Malformed data is
     * unreadable too, see {@see self::read()}.
     */
    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $read = self::read($data);

        if ($read === null) {
            return RuleConditionOutcome::Unreadable;
        }

        $outcome = $read['preset'] === self::PRESET_COUNTRIES
            ? self::inCountries($context, $read['countries'], $read['regions'])
            : self::inPreset($context, $read['preset']);

        return $outcome->negatedWhen($read['negated']);
    }

    /**
     * The countries a Location ships to domestically: the US and its
     * territories for a US location, else its own country. Null when the
     * Location has no country.
     *
     * @return list<string>|null
     */
    public static function domesticCountries(?string $locationCountry): ?array
    {
        $country = strtoupper(trim((string) $locationCountry));

        if ($country === '') {
            return null;
        }

        $unitedStates = ['US', ...DestinationZone::UsTerritories->states()];

        return in_array($country, $unitedStates, true) ? $unitedStates : [$country];
    }

    /**
     * The regions of every chosen country, grouped by country and labeled
     * the way the country names them: "Canada (Province)".
     *
     * @param  list<string>  $countries
     * @return array<string, array<string, string>>
     */
    public function regionOptions(array $countries): array
    {
        $groups = [];
        $countryNames = $this->addressReference->getCountryOptions();

        foreach ($countries as $country) {
            $options = [];

            foreach ($this->addressReference->getSubdivisionOptions($country) as $code => $name) {
                if ($country === 'US' && in_array($code, DestinationZone::UsTerritories->states(), true)) {
                    continue;
                }

                $options["{$country}-{$code}"] = $name;
            }

            if ($options !== []) {
                $name = $countryNames[$country] ?? $country;
                $groups["{$name} ({$this->addressReference->getAdministrativeAreaLabel($country)})"] = $options;
            }
        }

        return $groups;
    }

    /**
     * A button that adds countries and regions to the lists, keeping what
     * is already picked. A country already chosen with none of its regions
     * picked covers the shortcut's regions, so they aren't added: that would
     * narrow it. It is disabled wherever the form is, so a Manager's
     * read-only view can't change it.
     *
     * @param  list<string>  $countries
     * @param  list<string>  $regionCodes  subdivision codes of the first country
     */
    private function shortcut(string $name, string $label, array $countries, array $regionCodes): Action
    {
        return Action::make($name)
            ->label($label)
            ->link()
            ->icon('heroicon-m-plus')
            ->disabled(fn (Actions $component): bool => $component->isDisabled())
            ->action(function (Get $get, Set $set) use ($countries, $regionCodes): void {
                $selectedCountries = self::stringList($get('countries'));
                $selectedRegions = self::stringList($get('regions'));
                $coversWholeCountry = in_array($countries[0], $selectedCountries, true)
                    && ! array_any($selectedRegions, fn (string $region): bool => str_starts_with($region, "{$countries[0]}-"));
                $regions = $coversWholeCountry ? [] : array_map(fn (string $code): string => "{$countries[0]}-{$code}", $regionCodes);

                $set('countries', array_values(array_unique([...$selectedCountries, ...$countries])));
                $set('regions', array_values(array_unique([...$selectedRegions, ...$regions])));
            });
    }

    /**
     * @param  list<string>  $regions
     */
    private function summarizeCountry(string $country, array $regions): string
    {
        if ($regions === []) {
            return $country;
        }

        if (count($regions) <= self::SUMMARY_LIMIT) {
            return "{$country} (".implode(', ', $regions).')';
        }

        if ($country === 'US') {
            $states = array_diff($regions, self::US_NON_STATES);
            $others = array_values(array_intersect($regions, self::US_NON_STATES));

            if ($states !== []) {
                return 'US ('.implode(', ', [count($states).' '.Str::plural('state', count($states)), ...$others]).')';
            }
        }

        $label = $this->addressReference->getAdministrativeAreaLabel($country);
        $noun = str_contains($label, '/') ? 'regions' : Str::plural(Str::lower($label));

        return "{$country} (".count($regions)." {$noun})";
    }

    /**
     * @param  list<string>  $countries
     * @param  array<string, list<string>>  $regions
     */
    private static function inCountries(RuleContext $context, array $countries, array $regions): RuleConditionOutcome
    {
        if ($countries === [] || $context->country === null) {
            return RuleConditionOutcome::Unreadable;
        }

        if (! in_array($context->country, $countries, true)) {
            return RuleConditionOutcome::NotMatched;
        }

        $countryRegions = $regions[$context->country] ?? [];

        if ($countryRegions === []) {
            return RuleConditionOutcome::Matched;
        }

        if ($context->region === null) {
            return RuleConditionOutcome::Unreadable;
        }

        return RuleConditionOutcome::fromMatch(in_array($context->region, $countryRegions, true));
    }

    private static function inPreset(RuleContext $context, string $preset): RuleConditionOutcome
    {
        $domestic = self::domesticCountries($context->location?->country);

        if ($domestic === null || $context->country === null) {
            return RuleConditionOutcome::Unreadable;
        }

        $isDomestic = in_array($context->country, $domestic, true);

        return RuleConditionOutcome::fromMatch($preset === self::PRESET_DOMESTIC ? $isDomestic : ! $isDomestic);
    }

    /**
     * The stored data as `evaluate()` and `summarize()` read it, or null when
     * any part can't be read: an unknown operator or preset, a list that
     * isn't a list of codes, or a region that isn't `CC-…` under one of the
     * chosen countries. Dropping a bad entry instead would widen the match,
     * and under "is not in" quietly stop an exclusion. A missing operator or
     * preset reads as its default.
     *
     * @param  array<string, mixed>  $data
     * @return array{negated: bool, preset: string, countries: list<string>, regions: array<string, list<string>>}|null
     */
    private static function read(array $data): ?array
    {
        $operator = $data['operator'] ?? 'in';
        $preset = $data['preset'] ?? self::PRESET_COUNTRIES;

        if (! is_string($operator) || ! array_key_exists($operator, self::OPERATORS) || ! is_string($preset) || ! array_key_exists($preset, self::PRESETS)) {
            return null;
        }

        $read = ['negated' => $operator === 'not_in', 'preset' => $preset, 'countries' => [], 'regions' => []];

        if ($preset !== self::PRESET_COUNTRIES) {
            return $read;
        }

        $countries = self::strictList($data['countries'] ?? null);
        $regions = self::strictList($data['regions'] ?? null);

        if ($countries === null || $regions === null) {
            return null;
        }

        foreach ($regions as $region) {
            $parts = explode('-', $region, 2);

            if (count($parts) !== 2 || $parts[1] === '' || ! in_array($parts[0], $countries, true)) {
                return null;
            }

            $read['regions'][$parts[0]][] = $parts[1];
        }

        $read['countries'] = $countries;

        return $read;
    }

    /**
     * A stored list of codes, uppercased; empty when absent, and null when
     * it isn't a list or holds anything but non-empty strings.
     *
     * @return list<string>|null
     */
    private static function strictList(mixed $values): ?array
    {
        if ($values === null) {
            return [];
        }

        if (! is_array($values) || ! array_is_list($values)) {
            return null;
        }

        $list = [];

        foreach ($values as $value) {
            $value = is_string($value) ? strtoupper(trim($value)) : '';

            if ($value === '') {
                return null;
            }

            $list[] = $value;
        }

        return array_values(array_unique($list));
    }

    /**
     * Fills a select left empty by data stored without it, so the form shows
     * what `evaluate()` reads and can be saved.
     */
    private static function fillMissing(string $default): Closure
    {
        return function (Field $component, mixed $state) use ($default): void {
            if ($state === null || $state === '') {
                $component->state($default);
            }
        };
    }

    /**
     * The regions that belong to one of these countries.
     *
     * @param  array<mixed>  $regions
     * @param  list<string>  $countries
     * @return list<string>
     */
    private static function regionsWithin(array $regions, array $countries): array
    {
        return array_values(array_filter(
            self::stringList($regions),
            fn (string $region): bool => in_array(explode('-', $region, 2)[0], $countries, true),
        ));
    }

    private static function presetFrom(mixed $preset): string
    {
        return is_string($preset) && array_key_exists($preset, self::PRESETS) ? $preset : self::PRESET_COUNTRIES;
    }

    /**
     * Uppercased, non-empty strings, for the form's lenient reading of its
     * own state.
     *
     * @return list<string>
     */
    private static function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $list = [];

        foreach ($values as $value) {
            $value = is_string($value) ? strtoupper(trim($value)) : '';

            if ($value !== '') {
                $list[] = $value;
            }
        }

        return array_values(array_unique($list));
    }
}
