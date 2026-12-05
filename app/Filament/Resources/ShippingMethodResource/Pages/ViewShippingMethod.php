<?php

namespace App\Filament\Resources\ShippingMethodResource\Pages;

use App\Filament\Pages\TestShippingRules;
use App\Filament\Resources\ShippingMethodResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * A Manager's read-only view of a method and its tabs; relation managers are
 * read-only on a View page (`warehouse-permissions/02`).
 */
class ViewShippingMethod extends ViewRecord
{
    protected static string $resource = ShippingMethodResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testRules')
                ->label('Test rules')
                ->icon(Heroicon::OutlinedBeaker)
                ->color('gray')
                ->url(fn (): string => TestShippingRules::getUrl(['shipping_method_id' => $this->getRecord()->getKey()]))
                ->authorize(fn (): bool => TestShippingRules::canAccess()),
            EditAction::make(),
        ];
    }
}
