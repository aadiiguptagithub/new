@props(['id', 'action', 'title', 'confirm'])
<x-button type="button" :data-dialog-open="$id" aria-haspopup="dialog" :aria-controls="$id">{{ $action }}</x-button>
<dialog id="{{ $id }}" class="confirm-dialog" aria-labelledby="{{ $id }}-title" aria-describedby="{{ $id }}-message" closedby="any">
    <div class="drawer-heading">
        <h2 id="{{ $id }}-title">{{ $title }}</h2>
        <x-button type="button" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
    </div>
    <div class="drawer-body">
        <p id="{{ $id }}-message">{{ $slot }}</p>
    </div>
    <div class="drawer-footer">
        <x-button type="button" data-dialog-close autofocus>Cancel</x-button>
        <x-button primary type="submit">{{ $confirm }}</x-button>
    </div>
</dialog>