<?php

use App\Http\Integrations\Gotenberg\GotenbergConnector;
use App\Http\Integrations\Gotenberg\Requests\HtmlToPdfRequest;
use GuzzleHttp\RequestOptions;
use Saloon\Data\MultipartValue;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

function gotenbergFields(HtmlToPdfRequest $request): array
{
    return collect($request->body()->all())
        ->mapWithKeys(fn (MultipartValue $value): array => [$value->name => $value->value])
        ->all();
}

it('lets a document\'s own @page size decide the paper, so pack slips render 4x6', function (): void {
    $fields = gotenbergFields(new HtmlToPdfRequest('<html></html>'));

    expect($fields['preferCssPageSize'])->toBe('true')
        ->and($fields)->not->toHaveKeys(['paperWidth', 'paperHeight']);
});

it('renders in print media with no page margins', function (): void {
    $fields = gotenbergFields(new HtmlToPdfRequest('<html></html>'));

    expect($fields['emulatedMediaType'])->toBe('print')
        ->and([$fields['marginTop'], $fields['marginBottom'], $fields['marginLeft'], $fields['marginRight']])
        ->toBe(['0', '0', '0', '0']);
});

it('applies explicit connect and request timeouts on Gotenberg requests', function (): void {
    config()->set('services.gotenberg.url', 'http://gotenberg:3000');

    Saloon::fake([
        HtmlToPdfRequest::class => MockResponse::make('%PDF-fake'),
    ]);

    $connector = new GotenbergConnector;
    $response = $connector->send(new HtmlToPdfRequest('<html></html>'));

    expect($response->getPendingRequest()->config()->get(RequestOptions::CONNECT_TIMEOUT))->toBe(5.0)
        ->and($response->getPendingRequest()->config()->get(RequestOptions::TIMEOUT))->toBe(15.0);

    config()->set('services.gotenberg.timeout', 8);

    $configuredResponse = $connector->send(new HtmlToPdfRequest('<html></html>'));

    expect($configuredResponse->getPendingRequest()->config()->get(RequestOptions::TIMEOUT))->toBe(8.0);
});
