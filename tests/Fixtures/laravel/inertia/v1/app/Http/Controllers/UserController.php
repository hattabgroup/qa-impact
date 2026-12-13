<?php

namespace App\Http\Controllers;

use Inertia\Inertia;

class UserController extends Controller
{
    public function index()
    {
        return Inertia::render('Users/Index', ['users' => []]);
    }

    public function show(int $user)
    {
        return inertia('Users/Show', ['user' => $user]);
    }
}
