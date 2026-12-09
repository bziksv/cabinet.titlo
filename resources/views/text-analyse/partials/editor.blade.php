<div class="cabinet-esenin-editor" data-ta-editor>
    <div class="nav nav-pills nav-fill mb-2 cabinet-esenin-editor-views" role="group" aria-label="Представление текста">
        @foreach(['split' => 'Редактор + HTML', 'html' => 'HTML', 'plain' => 'Текст'] as $view => $label)
            <button type="button" class="nav-link {{ $view === 'split' ? 'active' : '' }}" data-ta-view="{{ $view }}" aria-pressed="{{ $view === 'split' ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>
    <div data-ta-panel="split">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <span class="small text-secondary">{{ __('Editor layout') }}</span>
            <div class="btn-group btn-group-sm" role="group" aria-label="{{ __('Editor layout') }}">
                <button type="button" class="btn btn-outline-secondary active" data-ta-layout="side" aria-pressed="true">{{ __('Side by side') }}</button>
                <button type="button" class="btn btn-outline-secondary" data-ta-layout="stacked" aria-pressed="false">{{ __('Code below editor') }}</button>
            </div>
        </div>
        <div class="cabinet-esenin-split row g-3 cabinet-esenin-split--side" data-ta-split>
            <div class="cabinet-esenin-split-col cabinet-esenin-split-col--visual col-12 col-lg-6 d-flex flex-column">
                <div class="cabinet-esenin-pane flex-grow-1">
                    <div class="cabinet-esenin-pane-head">{{ __('Visual editor') }}</div>
                    <div class="cabinet-esenin-pane-body cabinet-esenin-editor-wrap p-0">
                        <textarea name="textarea" id="cabinet-ta-textarea" class="form-control cabinet-ta-textarea" rows="12" placeholder="{{ __('Paste at least 200 characters of text…') }}">{{ $editorHtml }}</textarea>
                    </div>
                </div>
            </div>
            <div class="cabinet-esenin-split-col cabinet-esenin-split-col--code col-12 col-lg-6 d-flex flex-column">
                <div class="cabinet-esenin-pane flex-grow-1">
                    <div class="cabinet-esenin-pane-head d-flex justify-content-between align-items-center"><span>{{ __('HTML code') }}</span><button type="button" class="btn btn-outline-secondary btn-sm" data-ta-copy>{{ __('Copy HTML') }}</button></div>
                    <div class="cabinet-esenin-pane-body"><textarea data-ta-code="split" class="form-control font-monospace" rows="12" spellcheck="false" aria-label="{{ __('HTML code') }}">{{ $editorHtml }}</textarea></div>
                </div>
            </div>
        </div>
    </div>
    <div data-ta-panel="html" class="d-none cabinet-esenin-pane">
        <div class="cabinet-esenin-pane-head d-flex justify-content-between align-items-center"><span>{{ __('HTML code') }}</span><button type="button" class="btn btn-outline-secondary btn-sm" data-ta-copy>{{ __('Copy HTML') }}</button></div>
        <div class="cabinet-esenin-pane-body"><textarea data-ta-code="html" class="form-control font-monospace" rows="16" spellcheck="false" aria-label="{{ __('HTML code') }}">{{ $editorHtml }}</textarea></div>
    </div>
    <div data-ta-panel="plain" class="d-none"><textarea data-ta-plain class="form-control" rows="16" aria-label="Обычный текст"></textarea><p class="form-text">Правки в режиме «Текст» заменяют HTML обычными абзацами.</p></div>
    <span class="small text-secondary" data-ta-editor-status role="status" aria-live="polite"></span>
</div>
