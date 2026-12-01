<?php

namespace App\Filament\Resources\ShippingRules;

use App\Filament\Resources\ShippingRules\Pages\CreateShippingRule;
use App\Filament\Resources\ShippingRules\Pages\EditShippingRule;
use App\Filament\Resources\ShippingRules\Pages\ListShippingRules;
use App\Filament\Resources\ShippingRules\Pages\ViewShippingRule;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\ShippingRule;
use App\Policies\ShippingRulePolicy;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Every shipping rule, on one page (shipping-rules PRD decision 6). A Manager
 * views; an Admin creates, changes and reorders ({@see ShippingRulePolicy}).
 */
class ShippingRuleResource extends Resource
{
    protected static ?string $model = ShippingRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static \UnitEnum|string|null $navigationGroup = 'Shipping Setup';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return ShippingRuleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ShippingRulesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShippingRules::route('/'),
            'create' => CreateShippingRule::route('/create'),
            'view' => ViewShippingRule::route('/{record}'),
            'edit' => EditShippingRule::route('/{record}/edit'),
        ];
    }
}
