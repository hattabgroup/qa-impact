<?php

namespace App\View\Components;

use Illuminate\View\Component;

class Badge extends Component
{
    public string $label;

    public function __construct()
    {
        $this->label = 'New';
    }

    public function render()
    {
        return view('components.badge');
    }
}
