<?php

namespace App\Facades;

use App\Services\Currency;
use Illuminate\Support\Facades\Facade;

class Money extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Currency::class;
    }
}
