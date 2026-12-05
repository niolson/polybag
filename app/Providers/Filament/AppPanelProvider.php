<?php

namespace App\Providers\Filament;

use App\Enums\AppMode;
use App\Filament\Auth\EmailAuthenticationForEmailUsers;
use App\Filament\AvatarProviders\LocalAvatarProvider;
use App\Filament\GlobalSearch\ScanCodeGlobalSearchProvider;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\DeviceSettings;
use App\Http\Middleware\EnsureDemoHasNotEnded;
use App\Http\Middleware\EnsurePasswordNotExpired;
use App\Http\Middleware\EnsureRequiredMfaIsEnabled;
use App\Http\Middleware\EnsureSetupComplete;
use App\Models\User;
use App\Services\DemoLifetime;
use App\Services\SettingsService;
use App\Services\ViewAsRole;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Enums\ThemeMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Platform;
use Filament\Support\Enums\Width;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $appName = (string) config('app.name', 'PolyBag');
        $escapedAppName = e($appName);

        return $panel
            ->default()
            ->id('app')
            ->path('/')
            ->viteTheme('resources/css/filament/app/theme.css')
            ->login(Login::class)
            ->profile(EditProfile::class, isSimple: false)
            ->multiFactorAuthentication(
                [
                    AppAuthentication::make()->recoverable(),
                    EmailAuthenticationForEmailUsers::make()->codeExpiryMinutes(10),
                ],
                // Always registered: EnsureRequiredMfaIsEnabled reads require_mfa
                // per request, because Filament reads this flag only when the
                // (cached) routes are registered.
                isRequired: true,
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureRequiredMfaIsEnabled::class)
            ->brandName($appName)
            ->brandLogo(new HtmlString('<div style="display:flex;align-items:center;gap:0.625rem;"><svg width="20" height="24" viewBox="0 0 32 38" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="1.5" y="1.5" width="29" height="35" rx="2" stroke="#0d9488" stroke-width="2.5"/><rect x="1.5" y="1.5" width="29" height="7.5" rx="2" fill="rgba(13,148,136,0.08)" stroke="#0d9488" stroke-width="2.5"/><line x1="15" y1="26" x2="15" y2="34" stroke="#0d9488" stroke-width="2.5" stroke-linecap="round"/><line x1="18.5" y1="26" x2="18.5" y2="34" stroke="#0d9488" stroke-width="2.5" stroke-linecap="round"/><line x1="22" y1="26" x2="22" y2="34" stroke="#0d9488" stroke-width="2.5" stroke-linecap="round"/><line x1="25.5" y1="26" x2="25.5" y2="34" stroke="#0d9488" stroke-width="2.5" stroke-linecap="round"/></svg><span style="font-weight:600;font-size:1.125rem;color:#0f172a;">'.$escapedAppName.'</span></div>'))
            ->darkModeBrandLogo(new HtmlString('<div style="display:flex;align-items:center;gap:0.625rem;"><svg width="20" height="24" viewBox="0 0 32 38" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="0" y="0" width="32" height="38" rx="4" fill="#0d9488"/><rect x="0" y="0" width="32" height="9" rx="4" fill="rgba(255,255,255,0.18)"/><rect x="0" y="5" width="32" height="4" fill="rgba(255,255,255,0.18)"/><line x1="15" y1="26" x2="15" y2="34" stroke="white" stroke-width="2.5" stroke-linecap="round"/><line x1="18.5" y1="26" x2="18.5" y2="34" stroke="white" stroke-width="2.5" stroke-linecap="round"/><line x1="22" y1="26" x2="22" y2="34" stroke="white" stroke-width="2.5" stroke-linecap="round"/><line x1="25.5" y1="26" x2="25.5" y2="34" stroke="white" stroke-width="2.5" stroke-linecap="round"/></svg><span style="font-weight:600;font-size:1.125rem;color:#f1f5f9;">'.$escapedAppName.'</span></div>'))
            ->brandLogoHeight('2rem')
            ->favicon(secure_asset('favicon.svg'))
            ->font(
                'DM Sans',
                url: secure_asset('fonts/dm-sans/dm-sans.css'),
                provider: LocalFontProvider::class,
                preload: [secure_asset('fonts/dm-sans/DMSans-Variable.woff2')],
            )
            ->defaultAvatarProvider(LocalAvatarProvider::class)
            ->defaultThemeMode(ThemeMode::System)
            ->colors([
                'primary' => '#0d9488',
                'gray' => Color::Slate,
                'info' => Color::Sky,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
            ])
            ->sidebarWidth('16rem')
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
            ->sidebarCollapsibleOnDesktop()
            ->globalSearch(ScanCodeGlobalSearchProvider::class)
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldSuffix(fn (): ?string => match (Platform::detect()) {
                Platform::Windows, Platform::Linux => 'CTRL+K',
                Platform::Mac => '⌘K',
                default => null,
            })
            ->unsavedChangesAlerts()
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->navigationGroups(['Ship', 'Fulfillment', 'Picking', 'Reports', 'Shipping Setup', 'Carriers', 'Integrations', 'Admin'])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->userMenuItems([
                Action::make('workstationSettings')
                    ->label('Workstation Settings')
                    ->icon('heroicon-o-computer-desktop')
                    ->url(fn (): string => DeviceSettings::getUrl()),
            ])
            ->databaseNotifications()
            ->widgets([])
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn (): string => match (true) {
                    AppMode::current() === AppMode::Demo => '<span class="text-xs font-medium text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-950 px-2 py-0.5 rounded-full">(demo mode)</span>',
                    app(SettingsService::class)->get('sandbox_mode', false) => '<span class="text-xs font-medium text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-950 px-2 py-0.5 rounded-full">(sandbox mode)</span>',
                    default => '',
                },
            )
            // Dev and demo installs can view the app as a lower role without
            // signing in as someone else (App\Services\ViewAsRole).
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                function (): string {
                    $user = auth()->user();
                    $choices = $user instanceof User ? app(ViewAsRole::class)->choicesFor($user) : [];

                    if (count($choices) < 2) {
                        return '';
                    }

                    return view('filament.view-as-role-switcher', [
                        'current' => $user->role,
                        'actual' => $user->actualRole(),
                        'choices' => $choices,
                    ])->render();
                },
            )
            // A demo with a time limit says on every page when it ends, in the
            // timezone of the Location the user works at (`live-store-demo/04`).
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                function (): string {
                    $endsAt = app(DemoLifetime::class)->endsAt();

                    if ($endsAt === null) {
                        return '';
                    }

                    $timezone = auth()->user()?->resolveLocation()?->timezone ?: config('app.timezone');

                    return view('filament.demo-ends-banner', ['endsAt' => $endsAt->setTimezone($timezone)])->render();
                },
            )
            // Lazy widgets and action modals arrive through Livewire updates, which do
            // not run inline <script> tags, so PrinterSettings must be on every page.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => Blade::render('<x-printer-settings-script />'),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => Blade::render('<x-global-search-scan-script />'),
            )
            // Filament's selection indicator is a row of its own that appears above the
            // records when the first one is checked, pushing them down. The count and its
            // links go in the toolbar instead; the theme hides the stock row.
            ->renderHook(
                TablesRenderHook::TOOLBAR_GROUPING_SELECTOR_AFTER,
                fn (): string => view('filament.table-selection-summary')->render(),
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsureDemoHasNotEnded::class,
                EnsureSetupComplete::class,
                EnsurePasswordNotExpired::class,
            ])
            // Replay the expired-password guard on Livewire updates too. Without this,
            // a user with an expired password could still fire actions from an existing
            // component snapshot. Livewire reconstructs the original page request, so the
            // change-password route stays exempt without opening every Livewire endpoint.
            // An ended demo is replayed for the same reason.
            ->persistentMiddleware([
                EnsureDemoHasNotEnded::class,
                EnsurePasswordNotExpired::class,
            ]);
    }
}
