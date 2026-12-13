<?php

use Livewire\Component;

new class extends Component
{
    public string $query = '';

    public function results(): array
    {
        return array_slice(['mug', 'plate'], 0, 1);
    }
};
?>

<div>
    <input wire:model.live="query">
</div>
