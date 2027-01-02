<?php

namespace App\Http\Controllers;

use App\DataTransferObjects\AmazonMarketplaceDiscoveryResult;
use App\Enums\AmazonMarketplace;
use App\Enums\Role;
use App\Models\CarrierAccount;
use App\Models\DataSource;
use App\Services\OAuthService;
use App\Services\ShopifyLocationSynchronizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OAuthCallbackController extends Controller
{
    public function __construct(
        private readonly OAuthService $oauthService,
        private readonly ShopifyLocationSynchronizer $locationSynchronizer,
    ) {}

    /**
     * Handle the broker's redirect back with a transfer code.
     * Claims the tokens server-to-server and stores them.
     */
    public function receive(Request $request, string $provider): RedirectResponse
    {
        abort_unless($request->user()?->role->isAtLeast(Role::Admin), 403);

        // The trip is over, so a create page no longer returns to the record it made.
        session()->forget(OAuthService::AWAITING_RECORD_SESSION_KEY);

        $accountId = session()->pull("oauth_account_id.{$provider}");
        $account = $accountId ? CarrierAccount::find($accountId) : null;

        $importSourceId = session()->pull("oauth_data_source_id.{$provider}");
        $importSource = $importSourceId ? DataSource::find($importSourceId) : null;

        // Handle error redirects from the broker
        if ($request->has('error')) {
            session()->forget("oauth_state.{$provider}");

            logger()->error("OAuth error for {$provider}", [
                'error' => $request->input('error'),
                'description' => $request->input('error_description'),
            ]);

            $redirect = $importSource
                ? redirect()->route('filament.app.resources.data-sources.edit', $importSource->id)
                : ($account
                    ? redirect()->route('filament.app.resources.carrier-accounts.edit', $account->id)
                    : redirect()->route('filament.app.pages.settings'));

            $prefix = $account && ! $importSource ? 'Carrier Account Not Connected' : 'Connection Failed';

            return $redirect->with('oauth_notification', [
                'status' => 'danger',
                // The query string is anyone's to write, so only a standard OAuth
                // error code is shown; the provider's description goes to the log.
                'title' => preg_match('/^[a-z_]{1,64}$/', (string) $request->input('error'))
                    ? "{$prefix} ({$request->input('error')})"
                    : $prefix,
                'body' => 'Details are in the log.',
            ]);
        }

        $transferCode = $request->input('transfer_code');

        if (empty($transferCode)) {
            $redirect = $importSource
                ? redirect()->route('filament.app.resources.data-sources.edit', $importSource->id)
                : ($account
                    ? redirect()->route('filament.app.resources.carrier-accounts.edit', $account->id)
                    : redirect()->route('filament.app.pages.settings'));

            return $redirect->with('oauth_notification', [
                'status' => 'danger',
                'title' => $account && ! $importSource ? 'Carrier Account Not Connected' : 'Connection Failed',
                'body' => 'No transfer code was received. Start again.',
            ]);
        }

        try {
            if ($importSource) {
                $wasActive = $importSource->active;
                $discoveryResult = $this->oauthService->handleReceiveForDataSource($provider, $transferCode, $importSource);
                $conflictingConnection = $provider === 'sp-api' ? $importSource->conflictingConnection() : null;

                $notification = match (true) {
                    $conflictingConnection !== null => [
                        'status' => 'warning',
                        'title' => $wasActive
                            ? 'Amazon Connected — Saved Inactive'
                            : 'Amazon Connected — Stays Inactive',
                        // A connection with history cannot be deleted (`connection-identity/02`).
                        'body' => $importSource->accountConflictMessage($conflictingConnection).($importSource->hasShippingHistory()
                            ? ' Leave this connection inactive, or deactivate the other one.'
                            : ' Delete this connection, or deactivate the other one.'),
                    ],
                    $provider === 'shopify' => $this->synchronizeShopifyLocations($importSource),
                    default => $this->dataSourceNotification($provider, $discoveryResult),
                };

                return redirect()
                    ->route('filament.app.resources.data-sources.edit', $importSource->id)
                    ->with('oauth_notification', $notification)
                    // A newly connected store or seller account is offered a catalog
                    // sync once (`product-catalog-sync/02`, `04`).
                    ->with('offer_product_catalog_sync', $conflictingConnection === null && in_array($provider, ['shopify', 'sp-api'], true) ? $importSource->id : null);
            }

            if ($account) {
                $this->oauthService->handleReceiveForAccount($provider, $transferCode, $account);

                return redirect()
                    ->route('filament.app.resources.carrier-accounts.edit', $account->id)
                    ->with('oauth_notification', [
                        'status' => 'success',
                        'title' => $this->providerDisplayName($provider).' Connected',
                    ]);
            }

            // No carrier account or data source in session — nothing to connect to.
            return redirect()->route('filament.app.pages.settings')
                ->with('oauth_notification', [
                    'status' => 'danger',
                    'title' => 'Connection Failed',
                    'body' => 'No carrier account or connection to connect.',
                ]);
        } catch (\Throwable $e) {
            logger()->error("OAuth receive failed for {$provider}", [
                'error' => $e->getMessage(),
            ]);

            if ($importSource) {
                return redirect()
                    ->route('filament.app.resources.data-sources.edit', $importSource->id)
                    ->with('oauth_notification', [
                        'status' => 'danger',
                        'title' => 'Connection Failed',
                        'body' => $e->getMessage(),
                    ]);
            }

            $redirectRoute = $account
                ? redirect()->route('filament.app.resources.carrier-accounts.edit', $account->id)
                : redirect()->route('filament.app.pages.settings');

            return $redirectRoute->with('oauth_notification', [
                'status' => 'danger',
                'title' => $account ? 'Carrier Account Not Connected' : 'Connection Failed',
                'body' => $e->getMessage(),
            ]);
        }
    }

    private function providerDisplayName(string $provider): string
    {
        return match ($provider) {
            'sp-api' => 'Amazon',
            'usps' => 'USPS',
            'ups' => 'UPS',
            'fedex' => 'FedEx',
            default => ucfirst($provider),
        };
    }

    /**
     * Read the store's locations as soon as it is connected, so a store with
     * one location and a PolyBag with one is ready to import without a visit
     * to the mapping. A failure leaves the connection made and says how to
     * retry.
     *
     * @return array{status: string, title: string, body?: string}
     */
    private function synchronizeShopifyLocations(DataSource $dataSource): array
    {
        try {
            $result = $this->locationSynchronizer->synchronize($dataSource);
        } catch (\Throwable $e) {
            logger()->warning('Shopify location sync after connect failed', [
                'data_source_id' => $dataSource->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'warning',
                'title' => 'Shopify Connected — Locations Not Retrieved',
                'body' => $e->getMessage().' Use Sync Shopify Locations to try again.',
            ];
        }

        $unmapped = $dataSource->locations()
            ->where('is_active', true)
            ->whereNull('location_id')
            ->whereNull('ignored_at')
            ->pluck('name');

        if ($unmapped->isNotEmpty()) {
            return [
                'status' => 'warning',
                'title' => 'Shopify Connected — Map Locations',
                'body' => 'Map these locations before importing: '.$unmapped->implode(', ').'.',
            ];
        }

        if ($result['auto_mapped'] > 0) {
            $mapped = $dataSource->locations()->with('location')->where('is_active', true)->whereNotNull('location_id')->first();

            return [
                'status' => 'success',
                'title' => 'Shopify Connected',
                'body' => "{$mapped?->name} was mapped to {$mapped?->location?->name} automatically.",
            ];
        }

        return [
            'status' => 'success',
            'title' => 'Shopify Connected',
        ];
    }

    /** @return array{status: string, title: string, body?: string} */
    private function dataSourceNotification(
        string $provider,
        ?AmazonMarketplaceDiscoveryResult $discoveryResult,
    ): array {
        if ($provider !== 'sp-api' || $discoveryResult === null) {
            return [
                'status' => 'success',
                'title' => $this->providerDisplayName($provider).' Connected',
            ];
        }

        if (! $discoveryResult->succeeded) {
            return [
                'status' => 'warning',
                'title' => 'Amazon Connected — Marketplaces Not Retrieved',
                'body' => $discoveryResult->error ?? 'Use Refresh Amazon Marketplaces to try again.',
            ];
        }

        if ($discoveryResult->unavailableMarketplaceIds !== []) {
            return [
                'status' => 'warning',
                'title' => 'Amazon Connected — Marketplace Not Returned',
                'body' => 'Not returned: '.AmazonMarketplace::names($discoveryResult->unavailableMarketplaceIds).'. The marketplace selection was preserved. Review it before changing imports.',
            ];
        }

        if ($discoveryResult->marketplaces === []) {
            return [
                'status' => 'warning',
                'title' => 'Amazon Connected — No Supported Marketplaces',
                'body' => 'PolyBag currently supports Amazon retail marketplaces in North America.',
            ];
        }

        if ($discoveryResult->selectionRequired) {
            return [
                'status' => 'warning',
                'title' => 'Amazon Connected',
                'body' => 'Choose its marketplaces before importing.',
            ];
        }

        $marketplace = AmazonMarketplace::tryFrom((string) ($discoveryResult->selectedMarketplaceIds[0] ?? ''));

        if (count($discoveryResult->marketplaces) === 1 && $marketplace !== null) {
            return [
                'status' => 'success',
                'title' => 'Amazon Connected',
                'body' => "{$marketplace->label()} ({$marketplace->countryCode()}) was selected automatically.",
            ];
        }

        return [
            'status' => 'success',
            'title' => 'Amazon Connected',
        ];
    }
}
