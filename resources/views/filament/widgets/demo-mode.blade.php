<x-filament-widgets::widget>
    {{-- Kept to two lines, the printing steps folded away: open, this box pushed the
         dashboard's figures halfway down the first screen a prospect sees. --}}
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 dark:border-amber-800 dark:bg-amber-950">
        <div class="flex items-start gap-3">
            <div class="mt-0.5 shrink-0 text-amber-500 dark:text-amber-400">
                <x-heroicon-o-beaker class="h-5 w-5" />
            </div>
            <div class="flex-1 text-sm text-amber-800 dark:text-amber-200">
                <p>
                    <span class="font-semibold text-amber-900 dark:text-amber-100">Demo Mode — No Real Labels or Charges.</span>
                    @if (config('app.fake_carriers'))
                        This instance uses sample carriers. Labels are marked SAMPLE and nothing is sent to any carrier.
                    @else
                        Carrier and Amazon calls go to sandbox accounts, so no real labels are bought and nothing is charged.
                    @endif
                </p>
                <details class="mt-1">
                    <summary class="cursor-pointer font-medium text-amber-900 dark:text-amber-100">Test label printing</summary>
                    <ol class="ml-4 mt-1 list-decimal space-y-1">
                        <li>Open <a href="{{ \App\Filament\Pages\DeviceSettings::getUrl() }}" class="font-semibold underline">Workstation Settings</a>, install the print bridge on this workstation, and run the trust installer.</li>
                        <li>Select your label printer and format, then ship a package to print a test label.</li>
                    </ol>
                </details>
            </div>
        </div>
    </div>
</x-filament-widgets::widget>
