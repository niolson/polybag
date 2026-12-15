<?php

namespace App\Filament\Resources\LabelBatchResource\Pages;

use App\Enums\LabelBatchStatus;
use App\Filament\Concerns\NotifiesUser;
use App\Filament\Concerns\RefreshesNavigationBadges;
use App\Filament\Resources\LabelBatchResource;
use App\Filament\Resources\LabelBatchResource\RelationManagers\LabelBatchItemsRelationManager;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\LabelBatch;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Bus;
use Livewire\Attributes\On;
use LogicException;

class ViewLabelBatch extends ViewRecord
{
    use NotifiesUser;
    use RefreshesNavigationBadges;

    protected static string $resource = LabelBatchResource::class;

    protected string $view = 'filament.resources.label-batch-resource.pages.view-label-batch';

    /**
     * The progress poll. The rows are a separate component, so tell it to
     * re-render in the same tick: polling on its own schedule, it could show
     * items Processing for a while after the header reads finished.
     */
    public function refreshProgress(): void
    {
        $this->dispatch(LabelBatchItemsRelationManager::REFRESH_EVENT)->to(LabelBatchItemsRelationManager::class);

        // The poll stops once the batch finishes; its last tick recounts the
        // sidebar, which the batch's purchases changed throughout.
        if ($this->batch()->isComplete()) {
            $this->refreshNavigationBadges(NavigationBadgeCache::LABEL_BATCHES_ATTENTION, ...NavigationBadgeCache::AFTER_PURCHASES);
        }
    }

    /**
     * Re-render once the browser finishes a batch print run, so the printed counts
     * and the "Print Labels (N)" action reflect what was just acknowledged.
     */
    #[On('batch-print-finished')]
    public function refreshPrintedCounts(): void
    {
        $this->record->refresh();
    }

    public function getProgressPercent(): int
    {
        if ($this->record->bus_batch_id) {
            $busBatch = Bus::findBatch($this->record->bus_batch_id);

            return $busBatch ? $busBatch->progress() : 0;
        }

        $processed = $this->record->successful_shipments + $this->record->failed_shipments;

        return $this->record->total_shipments > 0
            ? (int) round(($processed / $this->record->total_shipments) * 100)
            : 0;
    }

    /**
     * Amber as soon as anything fails, not only once the batch finishes, so a
     * run that is going wrong doesn't look like it is going well.
     */
    public function getProgressBarColorClass(): string
    {
        $batch = $this->batch();

        return match (true) {
            $batch->status === LabelBatchStatus::Failed => 'bg-danger-500',
            $batch->failed_shipments > 0 => 'bg-warning-500',
            $batch->isComplete() => 'bg-success-500',
            default => 'bg-primary-500',
        };
    }

    private function batch(): LabelBatch
    {
        $batch = $this->getRecord();

        if (! $batch instanceof LabelBatch) {
            throw new LogicException('View Label Batch was opened for a record that is not a LabelBatch.');
        }

        return $batch;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printUnprintedLabels')
                ->label(fn (): string => 'Print Labels ('.$this->record->unprintedCount().')')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->visible(fn (): bool => $this->record->isComplete() && $this->record->unprintedCount() > 0)
                ->action(fn () => $this->dispatchBatchPrint(unprintedOnly: true)),
            Action::make('reprintAllLabels')
                ->label(fn (): string => 'Reprint All ('.$this->record->printableItems()->count().')')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Reprint every label in this batch')
                ->modalDescription(fn (): string => 'This reprints all '.$this->record->printableItems()->count()
                    .' labels, including ones already printed.')
                ->visible(fn (): bool => $this->record->isComplete() && $this->record->printedCount() > 0)
                ->action(fn () => $this->dispatchBatchPrint(unprintedOnly: false)),
        ];
    }

    /**
     * Send this batch's labels to QZ Tray. Each label carries its package id so the
     * browser can report the print back as it goes — if the operator closes the tab
     * partway through, the labels that did print stay marked and "Print Labels"
     * picks up from where it stopped.
     */
    private function dispatchBatchPrint(bool $unprintedOnly): void
    {
        $items = $unprintedOnly
            ? $this->record->unprintedItems()->with('package')->get()
            : $this->record->printableItems()->with('package')->get();

        $labels = $items
            ->map(fn ($item): array => [
                'label' => $item->package->label_data,
                'orientation' => $item->package->label_orientation ?? 'portrait',
                'format' => $item->package->label_format ?? $this->record->label_format,
                'dpi' => $item->package->label_dpi ?? $this->record->label_dpi,
                'packageId' => $item->package->id,
                // Printed to the report printer straight after its own label, so
                // the paperwork stays with the parcel it belongs to rather than
                // arriving as an unordered stack at the end of the run.
                'customsForm' => $item->package->customs_form_data,
                'customsFormFormat' => $item->package->customs_form_format ?? 'pdf',
            ])
            ->values()
            ->toArray();

        if (empty($labels)) {
            $this->notifyWarning('No Labels', 'No printable labels found.');

            return;
        }

        $this->dispatch('print-batch-labels', labels: $labels);
    }
}
