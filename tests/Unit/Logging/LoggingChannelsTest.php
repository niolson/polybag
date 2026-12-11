<?php

use App\Logging\CustomizeFormatter;

it('gives the daily and single channels the same formatter tap', function (string $channel): void {
    expect(config("logging.channels.{$channel}.tap"))->toContain(CustomizeFormatter::class);
})->with(['single', 'daily']);
