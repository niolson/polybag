<?php

namespace App\Filament\Widgets;

use App\Enums\Role;
use App\Filament\Pages\Pack;
use App\Filament\Pages\PrintPackSlips;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Services\SettingsService;
use Filament\Widgets\Widget;

class DeviceStatusWidget extends Widget
{
    protected static ?int $sort = -5;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.device-status';

    protected ?string $pollingInterval = null;

    public function isPacker(): bool
    {
        return auth()->user()?->role === Role::Packer;
    }

    /**
     * Workflow actions shown on the right for a Packer, adapted to the steps
     * PolyBag is configured to handle.
     *
     * @return list<array{label: string, url: string, primary: bool}>
     */
    public function packerActions(): array
    {
        if (! $this->isPacker()) {
            return [];
        }

        $settings = app(SettingsService::class);

        if ((bool) $settings->get('picking_enabled', false)) {
            return [
                [
                    'label' => 'Pick batches',
                    'url' => PickBatchResource::getUrl('index'),
                    'primary' => false,
                ],
                [
                    'label' => 'Scan & Pack',
                    'url' => Pack::getUrl(),
                    'primary' => true,
                ],
            ];
        }

        if ($settings->packSlipsEnabled()) {
            return [
                [
                    'label' => 'Print pack slips',
                    'url' => PrintPackSlips::getUrl(),
                    'primary' => false,
                ],
                [
                    'label' => 'Scan & Pack',
                    'url' => Pack::getUrl(),
                    'primary' => true,
                ],
            ];
        }

        return [
            [
                'label' => 'Start packing',
                'url' => Pack::getUrl(),
                'primary' => true,
            ],
        ];
    }
}
