<x-filament-panels::page>
    <form wire:submit="runImport">
        {{ $this->form }}

        <div class="mt-6 flex justify-end gap-x-2">
            @foreach ($this->getFormActions() as $action)
                {{ $action }}
            @endforeach
        </div>
    </form>
</x-filament-panels::page>
