<div class="mb-3 cabinet-he-text-title">
    <label class="form-label" for="cabinet-he-text-title">{{ __('Text title') }}</label>
    <input type="text"
           name="title"
           id="cabinet-he-text-title"
           maxlength="255"
           class="form-control @error('title') is-invalid @enderror"
           value="{{ $titleValue ?? '' }}"
           placeholder="{{ __('For example: Home page — benefits block') }}"
           data-he-text-title>
    <div class="form-text">{{ __('Shown in the project list instead of the beginning of the text. Optional.') }}</div>
    @error('title') <div class="invalid-feedback">{{ $message }}</div> @enderror
</div>
