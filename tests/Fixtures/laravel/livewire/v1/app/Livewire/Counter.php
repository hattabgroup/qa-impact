<?php

namespace App\Livewire;

use Livewire\Component;

class Counter extends Component
{
    public int $count = 0;

    public function increment(): void
    {
        $this->count += 1;
    }

    public function render()
    {
        return view('livewire.counter');
    }
}
