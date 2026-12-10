<?php

namespace App\Filament\Concerns;

use App\Contracts\PackageLabelWorkflow;
use App\DataTransferObjects\PrintRequest;
use App\Models\Package;
use App\Services\SettingsService;
use Filament\Notifications\Notification;

/**
 * Provides dispatchPrint() for Filament pages that send labels to QZ Tray.
 * Requires the using class to also use NotifiesUser (for the suppressed sandbox notification).
 */
trait PrintsLabels
{
    /**
     * What the OS reports wrong with this workstation's label printer, such as
     * "Zebra ZP 450 is offline", kept current by the page's printer status
     * listener (QzPrinterStatus.bindLabelPrinter); null when it is fine or does
     * not report.
     */
    public ?string $labelPrinterProblem = null;

    /**
     * Refuse to buy a label the label printer cannot print. Bought anyway, the
     * print system would hold it and print it whenever the printer came back,
     * long after the operator moved on. A printer that reports nothing is never
     * refused; the print deadline covers it.
     */
    protected function refusesForLabelPrinter(): bool
    {
        if ($this->labelPrinterProblem === null || app(SettingsService::class)->get('suppress_printing', false)) {
            return false;
        }

        $this->notifyError('Label printer is offline', "{$this->labelPrinterProblem}. Reconnect it, then buy the label. No label was bought.");

        return true;
    }

    /**
     * Reprint a package's stored label.
     *
     * Public because Filament table actions dispatch through the host page, which
     * means it is reachable from the browser — so it takes only an id and runs the
     * same access check as any other reprint rather than trusting caller-supplied
     * label data.
     */
    public function printStoredPackageLabel(int $packageId): void
    {
        $package = Package::find($packageId);

        if (! $package) {
            Notification::make()->danger()->title('Package Not Found')->body('It may have been deleted. Refresh the list.')->send();

            return;
        }

        $result = app(PackageLabelWorkflow::class)->labelForReprint($package, auth()->user());

        if (! $result->success) {
            Notification::make()->danger()->title($result->title)->body($result->message)->send();

            return;
        }

        $this->dispatchPrint($result->printRequest);
    }

    /**
     * Dispatch a print-label browser event, respecting the suppress_printing setting.
     *
     * When suppressed: shows a sandbox-mode notification and redirects if a URL is given.
     * When not suppressed: dispatches the event (QZ Tray JS picks it up; redirectTo is
     * handled client-side after printing completes).
     *
     * $afterPrint names a public method of this component that the browser calls once
     * the print is done, instead of going to $redirectTo itself; the method does the
     * redirect, from the server. $redirectTo is then where the browser goes only if
     * that call fails.
     */
    protected function dispatchPrint(PrintRequest $request, ?string $redirectTo = null, ?string $afterPrint = null): void
    {
        if (app(SettingsService::class)->get('suppress_printing', false)) {
            Notification::make()
                ->title('Label printing suppressed (sandbox mode)')
                ->info()
                ->send();

            if ($redirectTo) {
                $this->redirect($redirectTo);
            }

            return;
        }

        // The customs form and the redirect are only sent where there is one,
        // so the listener can tell "no customs document" from "a customs
        // document that did not print".
        $this->dispatch('print-label', ...array_filter([
            'label' => $request->label,
            'orientation' => $request->orientation,
            'format' => $request->format,
            'dpi' => $request->dpi,
            'packageId' => $request->packageId,
            'customsForm' => $request->customsForm,
            'customsFormFormat' => $request->customsForm === null ? null : ($request->customsFormFormat ?? 'pdf'),
            'redirectTo' => $redirectTo,
            'afterPrint' => $afterPrint === null ? null : ['component' => $this->getId(), 'method' => $afterPrint],
        ], fn (mixed $value, string $key): bool => $value !== null
            || ! in_array($key, ['customsForm', 'customsFormFormat', 'redirectTo', 'afterPrint'], true), ARRAY_FILTER_USE_BOTH));
    }
}
