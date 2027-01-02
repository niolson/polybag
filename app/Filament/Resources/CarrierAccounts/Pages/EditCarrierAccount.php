<?php

namespace App\Filament\Resources\CarrierAccounts\Pages;

use App\Filament\Resources\CarrierAccounts\CarrierAccountResource;
use App\Filament\Resources\CarrierAccounts\Concerns\HasFedexRegistration;
use App\Filament\Resources\CarrierAccounts\Schemas\CarrierAccountForm;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\User;
use App\Services\Carriers\UspsAdapter;
use App\Services\CredentialFieldVisibility;
use App\Services\OAuthService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use LogicException;

class EditCarrierAccount extends EditRecord
{
    use HasFedexRegistration;

    protected static string $resource = CarrierAccountResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        if ($notification = session('oauth_notification')) {
            $message = Notification::make()
                ->{$notification['status']}()
                ->title($notification['title']);

            if (filled($notification['body'] ?? null)) {
                $message->body($notification['body']);
            }

            $message->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            // USPS OAuth actions
            Action::make('usps_connect')
                ->authorize('update')
                ->label(fn (): string => app(OAuthService::class)->isAccountConnected($this->record) ? 'Reconnect USPS' : 'Connect USPS')
                ->icon('heroicon-o-link')
                ->color(fn (): string => app(OAuthService::class)->isAccountConnected($this->record) ? 'warning' : 'primary')
                ->visible(fn (): bool => $this->record->carrier?->name === Carrier::USPS
                    && app(CredentialFieldVisibility::class)->offersCarrierOAuth(Carrier::USPS))
                ->disabled(fn (): bool => ! app(OAuthService::class)->isBrokerConfigured())
                ->tooltip(fn () => app(OAuthService::class)->brokerlessGuidance('Enter your own USPS developer app credentials under Advanced / API App Credentials instead.'))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => app(OAuthService::class)->isAccountConnected($this->record) ? 'Reconnect USPS' : 'Connect USPS')
                ->modalDescription(fn (): string => app(OAuthService::class)->isAccountConnected($this->record)
                    ? 'This will replace the existing OAuth token with a new one. You will be redirected to USPS to re-authorize.'
                    : 'You will be redirected to USPS to authorize access.')
                ->action(function (): void {
                    $url = app(OAuthService::class)->initiateAuthorization('usps', $this->record->id);
                    $this->redirect($url, navigate: false);
                }),

            Action::make('usps_test_connection')
                ->authorize('update')
                ->label('Test USPS Connection')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->visible(fn (): bool => $this->record->carrier?->name === Carrier::USPS)
                ->action(fn () => $this->testUspsConnection()),

            Action::make('usps_disconnect')
                ->authorize('update')
                ->label('Disconnect USPS')
                ->icon('heroicon-o-x-mark')
                ->color('danger')
                ->visible(fn (): bool => $this->record->carrier?->name === Carrier::USPS && app(OAuthService::class)->isAccountConnected($this->record))
                ->requiresConfirmation()
                ->modalHeading('Disconnect USPS OAuth')
                ->modalDescription('This will remove the OAuth access token. You can reconnect anytime, or the app will fall back to client credentials if configured.')
                ->action(function (): void {
                    app(OAuthService::class)->disconnectAccount($this->record, 'usps');
                    Notification::make()->success()->title('USPS Disconnected')->send();
                    $this->redirect(static::getUrl(['record' => $this->carrierAccountRecord()->id]));
                }),

            Action::make('usps_accept_ddp_terms')
                ->label('Accept USPS DDP Terms')
                ->icon('heroicon-o-document-check')
                ->color('gray')
                ->visible(fn (): bool => $this->carrierAccountRecord()->carrier?->name === Carrier::USPS && ! $this->carrierAccountRecord()->hasAcceptedDdpTerms())
                ->authorize(fn (): bool => Gate::allows('acceptDdpTerms', $this->carrierAccountRecord()))
                ->modalHeading('Accept USPS Prepaid-Duties Terms')
                ->modalDescription(new HtmlString(
                    'Sending USPS a label with prepaid duties and taxes (DDP) is agreement to the provider\'s '
                    .'<a href="'.e(CarrierAccountForm::DDP_TERMS_URL).'" target="_blank" rel="noopener noreferrer" class="text-primary-600 underline">terms of service</a>. '
                    .'Duties, taxes and fees on each such label are charged to this account at purchase, on top of the postage.'
                ))
                ->schema([
                    Checkbox::make('accepted')
                        ->label('I have read and accept the terms for this account, and will use DDP to ship goods to customers.')
                        ->accepted()
                        ->required(),
                ])
                ->modalSubmitActionLabel('Accept Terms')
                ->action(function (): void {
                    $user = auth()->user();

                    if (! $user instanceof User || Gate::denies('acceptDdpTerms', $this->carrierAccountRecord())) {
                        abort(403);
                    }

                    $this->carrierAccountRecord()->recordDdpTermsAcceptance($user);
                    Notification::make()->success()->title('USPS DDP Terms Accepted')->send();
                    $this->redirect(static::getUrl(['record' => $this->carrierAccountRecord()->id]));
                }),

            Action::make('usps_withdraw_ddp_terms')
                ->label('Withdraw DDP Terms')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->carrierAccountRecord()->carrier?->name === Carrier::USPS && $this->carrierAccountRecord()->hasAcceptedDdpTerms())
                ->authorize(fn (): bool => Gate::allows('acceptDdpTerms', $this->carrierAccountRecord()))
                ->requiresConfirmation()
                ->modalDescription('USPS DDP rates stop being offered on this account until an Admin accepts the terms again.')
                ->action(function (): void {
                    if (Gate::denies('acceptDdpTerms', $this->carrierAccountRecord())) {
                        abort(403);
                    }

                    $this->carrierAccountRecord()->withdrawDdpTermsAcceptance();
                    Notification::make()->success()->title('USPS DDP Terms Withdrawn')->send();
                    $this->redirect(static::getUrl(['record' => $this->carrierAccountRecord()->id]));
                }),

            // FedEx wizard and disconnect
            $this->fedexRegisterAction(),
            $this->fedexDisconnectAction(),

            // UPS OAuth actions
            Action::make('ups_connect')
                ->authorize('update')
                ->label(fn (): string => app(OAuthService::class)->isAccountConnected($this->record) ? 'Reconnect UPS' : 'Connect UPS')
                ->icon('heroicon-o-link')
                ->color(fn (): string => app(OAuthService::class)->isAccountConnected($this->record) ? 'warning' : 'primary')
                ->visible(fn (): bool => $this->carrierAccountRecord()->carrier?->name === Carrier::UPS
                    && app(CredentialFieldVisibility::class)->offersCarrierOAuth(Carrier::UPS))
                ->disabled(fn (): bool => ! app(OAuthService::class)->isBrokerConfigured())
                ->tooltip(fn () => app(OAuthService::class)->brokerlessGuidance('Enter your own UPS developer app credentials under Advanced / API App Credentials instead.'))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => app(OAuthService::class)->isAccountConnected($this->record) ? 'Reconnect UPS' : 'Connect UPS')
                ->modalDescription(fn (): string => app(OAuthService::class)->isAccountConnected($this->record)
                    ? 'This will replace the existing OAuth token with a new one. You will be redirected to UPS to re-authorize.'
                    : 'You will be redirected to UPS to authorize access.')
                ->action(function (): void {
                    $url = app(OAuthService::class)->initiateAuthorization('ups', $this->carrierAccountRecord()->id);
                    $this->redirect($url, navigate: false);
                }),

            Action::make('ups_disconnect')
                ->authorize('update')
                ->label('Disconnect UPS')
                ->icon('heroicon-o-x-mark')
                ->color('danger')
                ->visible(fn (): bool => $this->carrierAccountRecord()->carrier?->name === Carrier::UPS && app(OAuthService::class)->isAccountConnected($this->record))
                ->requiresConfirmation()
                ->modalHeading('Disconnect UPS OAuth')
                ->modalDescription('This will remove the OAuth access token. You can reconnect anytime, or the app will fall back to client credentials if configured.')
                ->action(function (): void {
                    app(OAuthService::class)->disconnectAccount($this->record, 'ups');
                    Notification::make()->success()->title('UPS Disconnected')->send();
                    $this->redirect(static::getUrl(['record' => $this->carrierAccountRecord()->id]));
                }),

            DeleteAction::make(),
        ];
    }

    private function carrierAccountRecord(): CarrierAccount
    {
        $record = $this->getRecord();

        if (! $record instanceof CarrierAccount) {
            throw new LogicException('Carrier account actions require a carrier account record.');
        }

        return $record;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Merge dot-notation credentials (USPS fields) into existing credentials
        // to preserve keys not present in the form (e.g. oauth_connected_at).
        if (isset($data['credentials'])) {
            $data['credentials'] = array_merge($this->record->credentials ?? [], $data['credentials']);
        }

        // Virtual credential fields for FedEx and UPS (stored in credentials JSON)
        $credentialFieldMap = [
            'fedex_production_account_number' => 'production_account_number',
            'fedex_sandbox_account_number' => 'sandbox_account_number',
            'ups_account_number' => 'account_number',
        ];

        foreach ($credentialFieldMap as $field => $credentialKey) {
            if (array_key_exists($field, $data)) {
                $data['credentials'] = array_merge(
                    $data['credentials'] ?? $this->record->credentials ?? [],
                    [$credentialKey => $data[$field]]
                );
                unset($data[$field]);
            }
        }

        // Virtual secret credential fields — merge into record before fill/save
        $secretMappings = [
            'usps_adv_client_id' => 'client_id',
            'usps_adv_client_secret' => 'client_secret',
            'fedex_adv_api_key' => 'api_key',
            'fedex_adv_api_secret' => 'api_secret',
            'fedex_adv_sandbox_api_key' => 'sandbox_api_key',
            'fedex_adv_sandbox_api_secret' => 'sandbox_api_secret',
            'ups_adv_client_id' => 'client_id',
            'ups_adv_client_secret' => 'client_secret',
        ];

        foreach ($secretMappings as $formField => $secretKey) {
            if (isset($data[$formField]) && filled($data[$formField])) {
                $this->record->mergeSecret($secretKey, $data[$formField]);
            }
            unset($data[$formField]);
        }

        return $data;
    }

    public function testUspsConnection(): void
    {
        $record = $this->carrierAccountRecord();
        $account = $record->replicate();
        $account->id = $record->id;
        $formCredentials = array_filter(
            (array) ($this->data['credentials'] ?? []),
            fn ($value): bool => $value !== null && $value !== '',
        );
        $account->credentials = array_merge($record->credentials ?? [], $formCredentials);
        $unsavedCredentials = $account->credentials !== $record->credentials;

        try {
            $pricingType = app(UspsAdapter::class)->detectPricingType($account, cache: ! $unsavedCredentials);
        } catch (\Throwable $e) {
            logger()->error('USPS connection test failed', ['carrier_account_id' => $record->id, 'error' => $e->getMessage()]);

            Notification::make()
                ->danger()
                ->title('USPS Not Connected')
                ->body('USPS did not accept these credentials. Check them and try again.')
                ->send();

            return;
        }

        if ($pricingType === 'CONTRACT') {
            Notification::make()
                ->success()
                ->title('USPS Connected — Contract Pricing')
                ->body('Negotiated rates are available for this account.')
                ->send();
        } else {
            Notification::make()
                ->warning()
                ->title('USPS Connected — Retail Pricing')
                ->body('Authentication succeeded, but this account does not have EPS contract access. Standard retail rates will be used. Contact USPS to enable negotiated rates.')
                ->send();
        }
    }
}
