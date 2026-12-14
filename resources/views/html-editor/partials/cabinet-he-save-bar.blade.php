<div class="cabinet-he-save-bar d-flex flex-wrap align-items-center gap-2 mt-2"
     data-he-save-bar
     data-he-label-saving="{{ __('Saving…') }}"
     data-he-label-saved="{{ __('Saved at') }}"
     data-he-label-dirty="{{ __('Unsaved changes') }}"
     data-he-label-error="{{ __('Not saved') }}"
     data-he-label-leave="{{ __('There are unsaved changes. Leave the page?') }}">
    <button type="submit" class="btn btn-secondary" data-he-save>
        <i class="bi bi-floppy me-1" aria-hidden="true"></i>{{ __('Save') }}
        <span class="cabinet-he-save-kbd ms-1">Ctrl+S</span>
    </button>
    <button type="submit" class="btn btn-outline-secondary" name="exit" value="1" data-he-save-exit>
        {{ __('Save and exit') }}
    </button>
    <a href="{{ $backUrl }}" class="btn btn-link text-secondary" data-he-back>{{ __('Back to projects') }}</a>
    <span class="cabinet-he-save-status small text-muted" data-he-save-status aria-live="polite"></span>
</div>
