<?php

use App\Enums\LabelBatchStatus;
use App\Enums\Role;
use App\Filament\Resources\LabelBatchResource\Pages\ViewLabelBatch;
use App\Models\LabelBatch;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

it('colors the progress bar by how the batch is going, not only how it ended', function (LabelBatchStatus $status, int $failed, string $class): void {
    $batch = LabelBatch::factory()->create([
        'status' => $status,
        'total_shipments' => 3,
        'successful_shipments' => 1,
        'failed_shipments' => $failed,
    ]);

    $page = Livewire::test(ViewLabelBatch::class, ['record' => $batch->id])->instance();

    if (! $page instanceof ViewLabelBatch) {
        throw new LogicException('Expected the View Label Batch page.');
    }

    expect($page->getProgressBarColorClass())->toBe($class);
})->with([
    'processing, nothing failed' => [LabelBatchStatus::Processing, 0, 'bg-primary-500'],
    'processing, one failed' => [LabelBatchStatus::Processing, 1, 'bg-warning-500'],
    'completed' => [LabelBatchStatus::Completed, 0, 'bg-success-500'],
    'completed with errors' => [LabelBatchStatus::CompletedWithErrors, 1, 'bg-warning-500'],
    'failed' => [LabelBatchStatus::Failed, 2, 'bg-danger-500'],
]);

it('has no Back to Shipments button: the breadcrumb and sidebar lead back', function (): void {
    $batch = LabelBatch::factory()->completed()->create();

    Livewire::test(ViewLabelBatch::class, ['record' => $batch->id])
        ->assertDontSee('Back to Shipments');
});
