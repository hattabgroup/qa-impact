<?php

namespace App\Filament\Resources\Orders;

use App\Services\OrderLabels;
use Filament\Resources\Resource;

class OrderResource extends Resource
{
    public static function form($schema)
    {
        return $schema->components([(new OrderLabels())->status()]);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\LinesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
