<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->where('number', strtoupper($value))->first();
    }
}
