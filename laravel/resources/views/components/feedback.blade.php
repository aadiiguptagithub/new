{{-- A page fetched ahead of a click leaves the message to the page that is opened. --}}
@if((session('status') || $errors->any()) && request()->header('X-Panel-Prefetch') !== '1')
    <div class="toast-region" data-toast-region>
        @if(session('status'))
            <div class="toast" role="status" aria-live="polite" data-toast="status">
                <span>{{ session('status') }}</span>
                <button type="button" class="toast-close" data-toast-close aria-label="Dismiss notification"><x-icon name="close" class="icon-inline" /></button>
            </div>
        @endif
        @if($errors->any())
            <div class="toast toast-error" role="alert" data-toast="error">
                <span>{{ $errors->first('subscription') ?: 'Check the highlighted fields and try again.' }}</span>
                <button type="button" class="toast-close" data-toast-close aria-label="Dismiss error"><x-icon name="close" class="icon-inline" /></button>
            </div>
        @endif
    </div>
@endif
