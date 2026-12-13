<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;

class LinesRelationManager extends RelationManager
{
    protected static string $relationship = 'lines';
}
