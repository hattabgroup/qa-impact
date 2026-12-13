<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use App\Services\OrderList;

class OrderController extends Controller
{
    public function index(OrderList $orders): array
    {
        return $orders->all();
    }

    public function store(StoreOrderRequest $request): string
    {
        return 'stored';
    }

    public function show(Order $order): Order
    {
        return $order;
    }
}
