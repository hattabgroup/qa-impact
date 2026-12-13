<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = ['number', 'status'];

    public function scopeOpen($query)
    {
        return $query->where('status', 'pending');
    }
}
