<?php

namespace App\Http\Controllers;

class InvoiceController extends Controller
{
    public function index(): string
    {
        return 'invoices';
    }

    public function show(string $invoice): string
    {
        return $invoice;
    }
}
