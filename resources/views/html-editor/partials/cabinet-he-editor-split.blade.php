@php
    $editorId = $editorId ?? 'description';
    $rows = (int) ($rows ?? 14);
    $fieldName = $fieldName ?? 'description';
    $fieldValue = $fieldValue ?? '';
    $invalid = $invalid ?? false;
@endphp

<div class="cabinet-he-split-wrap mb-3" data-he-split-wrap>
    <div class="cabinet-he-split-toolbar d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <span class="small text-secondary fw-semibold">{{ __('Editor layout') }}</span>
        <div class="form-check form-switch mb-0 ms-auto cabinet-he-sync-toggle">
            <input class="form-check-input" type="checkbox" role="switch" id="{{ $editorId }}-he-sync" data-he-sync-toggle checked>
            <label class="form-check-label small" for="{{ $editorId }}-he-sync">{{ __('Sync panes') }}</label>
            <span class="small text-muted d-none d-xl-inline ms-1">— {{ __('scroll together, click a word to find it in the other pane') }}</span>
        </div>
        <div class="btn-group btn-group-sm cabinet-he-layout-toggle" role="group" aria-label="{{ __('Editor layout') }}">
            <button type="button"
                    class="btn btn-outline-secondary active"
                    data-he-layout-mode="side"
                    aria-pressed="true">
                <i class="bi bi-layout-split me-1" aria-hidden="true"></i>{{ __('Side by side') }}
            </button>
            <button type="button"
                    class="btn btn-outline-secondary"
                    data-he-layout-mode="stacked"
                    aria-pressed="false">
                <i class="bi bi-layout-text-window-reverse me-1" aria-hidden="true"></i>{{ __('Code below editor') }}
            </button>
        </div>
        <button type="button"
                class="btn btn-outline-secondary btn-sm cabinet-he-fullscreen-btn"
                data-he-fullscreen
                data-he-label-enter="{{ __('Full screen') }}"
                data-he-label-exit="{{ __('Exit full screen') }}"
                aria-pressed="false">
            <i class="bi bi-arrows-fullscreen me-1" aria-hidden="true"></i><span data-he-fullscreen-label>{{ __('Full screen') }}</span>
        </button>
    </div>

    <div class="cabinet-he-split row g-3 cabinet-he-split--side mb-0"
         data-he-split-editor
         data-he-editor-id="{{ $editorId }}"
         data-he-layout-storage-key="cabinet-he-editor-layout">
        <div class="cabinet-he-split-col cabinet-he-split-col--visual col-12 col-lg-6 d-flex flex-column">
            <div class="cabinet-he-pane flex-grow-1">
                <div class="cabinet-he-pane-head">{{ __('Visual editor') }}</div>
                <div class="cabinet-he-pane-body cabinet-he-editor-wrap p-0">
                    <textarea
                        name="{{ $fieldName }}"
                        id="{{ $editorId }}"
                        class="form-control border-0 rounded-0 @if($invalid) is-invalid @endif"
                        rows="{{ $rows }}"
                    >{!! $fieldValue !!}</textarea>
                </div>
            </div>
        </div>
        <div class="cabinet-he-split-col cabinet-he-split-col--code col-12 col-lg-6 d-flex flex-column">
            <div class="cabinet-he-pane flex-grow-1">
                <div class="cabinet-he-pane-head">{{ __('HTML code') }}</div>
                @php
                    $heCodeTools = [
                        [['undo', 'bi-arrow-counterclockwise', __('Undo'), 'Ctrl+Z'], ['redo', 'bi-arrow-clockwise', __('Redo'), 'Ctrl+Y']],
                        [['find', 'bi-search', __('Find in code'), 'Ctrl+F'], ['replace', 'bi-arrow-left-right', __('Find and replace'), 'Shift+Ctrl+F'], ['jump', 'bi-list-ol', __('Go to line'), 'Alt+G']],
                        [['foldAll', 'bi-arrows-collapse', __('Fold all tags'), ''], ['unfoldAll', 'bi-arrows-expand', __('Unfold all tags'), '']],
                        [['indent', 'bi-text-indent-left', __('Fix indentation'), ''], ['wrap', 'bi-text-wrap', __('Wrap long lines'), ''], ['fontDown', 'bi-dash-lg', __('Smaller code font'), ''], ['fontUp', 'bi-plus-lg', __('Larger code font'), '']],
                    ];
                @endphp
                <div class="cabinet-he-code-toolbar" data-he-code-toolbar role="toolbar" aria-label="{{ __('HTML code tools') }}">
                    @foreach($heCodeTools as $group)
                        <div class="cabinet-he-code-toolbar__group">
                            @foreach($group as [$tool, $icon, $label, $hotkey])
                                <button type="button" class="cabinet-he-code-tool" data-he-code-tool="{{ $tool }}" aria-label="{{ $label }}">
                                    <i class="bi {{ $icon }}" aria-hidden="true"></i>
                                    <span class="cabinet-he-code-tool__tip" aria-hidden="true">{{ $label }}@if($hotkey !== '')<span class="cabinet-he-code-tool__kbd">{{ $hotkey }}</span>@endif</span>
                                </button>
                            @endforeach
                        </div>
                    @endforeach
                    <div class="cabinet-he-code-toolbar__group cabinet-he-code-toolbar__group--end">
                        <button type="button" class="cabinet-he-code-tool cabinet-he-code-tool--text" data-he-copy-html data-he-copied-label="{{ __('HTML copied') }}">
                            <i class="bi bi-clipboard me-1" aria-hidden="true"></i>{{ __('Copy HTML') }}
                        </button>
                    </div>
                </div>
                <div class="cabinet-he-pane-body d-flex flex-column">
                    <div class="cabinet-he-code-editor-wrap flex-grow-1" data-he-code-wrap>
                        <textarea
                            class="form-control font-monospace cabinet-he-html-source"
                            data-he-html-source
                            rows="{{ $rows }}"
                            spellcheck="false"
                            aria-label="{{ __('HTML code') }}"
                        ></textarea>
                    </div>
                    <p class="cabinet-he-html-meta small text-muted mb-0 mt-2" data-he-html-meta aria-live="polite"
                       data-he-html-chars-label="{{ __('chars in HTML') }}"
                       data-he-text-chars-label="{{ __('chars of visible text') }}"></p>
                </div>
            </div>
        </div>
    </div>
</div>
