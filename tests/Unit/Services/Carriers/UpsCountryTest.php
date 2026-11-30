<?php

use App\Services\Carriers\UpsCountry;

it('sends a US territory as its own country', function (?string $country, ?string $state, ?string $expected): void {
    expect(UpsCountry::code($country, $state))->toBe($expected);
})->with([
    'puerto rico under US' => ['US', 'PR', 'PR'],
    'virgin islands under US' => ['US', 'VI', 'VI'],
    'guam under US' => ['US', 'GU', 'GU'],
    'american samoa under US' => ['US', 'AS', 'AS'],
    'northern marianas under US' => ['US', 'MP', 'MP'],
    'lower-case state' => ['US', ' pr ', 'PR'],
    'already its own country' => ['PR', null, 'PR'],
    'a state' => ['US', 'WA', 'US'],
    'military post office' => ['US', 'AE', 'US'],
    'no state' => ['US', null, 'US'],
    'another country' => ['CA', 'ON', 'CA'],
    'no country' => [null, 'PR', null],
]);
