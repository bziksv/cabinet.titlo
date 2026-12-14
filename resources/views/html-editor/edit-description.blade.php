@component('component.card', [
    'title' => __('HTML editor') . ' — ' . __('Edit HTML text'),
    'titleHtml' => e(__('HTML editor')) . ' — ' . e(__('Edit HTML text')) . ' · ' . e($project->project_name ?? '') . (trim((string) $project->title) !== '' ? ' · ' . e($project->title) : '') . view('partials.cabinet-module-version-badge', ['configKey' => 'cabinet-html-editor'])->render(),
])
    @slot('css')
        <link rel="stylesheet" href="{{ asset('css/cabinet-html-editor.css') }}?v={{ @filemtime(public_path('css/cabinet-html-editor.css')) ?: time() }}">
        @include('partials.cabinet-html-editor-codemirror', ['part' => 'css'])
        <style>#header-nav-bar .cabinet-header-limits-menu tr.HtmlEditor { background: oldlace; }</style>
    @endslot

    <div class="cabinet-html-editor-page cabinet-html-editor-form" data-he-lang="{{ $lang }}">
        @include('html-editor.partials.cabinet-he-nav', [
            'backUrl' => route('HTML.editor') . '?project=' . $project->project_id,
        ])

        <form action="{{ route('save.edit.description') }}" method="POST" data-he-save-form>
            @csrf
            <input type="hidden" name="description_id" value="{{ $project->id }}" data-he-description-id>

            @include('html-editor.partials.cabinet-he-text-title', ['titleValue' => old('title', $project->title)])

            <details class="cabinet-he-fold mb-3">
                <summary class="cabinet-he-fold-summary">{{ __('HTML presets') }}</summary>
                <div class="cabinet-he-fold-body">
                    @include('html-editor.partials.cabinet-he-presets', ['compact' => true])
                </div>
            </details>

            <details class="cabinet-he-fold mb-3">
                <summary class="cabinet-he-fold-summary">{{ __('Public link without registration') }}</summary>
                <div class="cabinet-he-fold-body">
                    @include('html-editor.partials.cabinet-he-public-share', [
                        'descriptionId' => $project->id,
                        'publicShare' => $publicShare ?? null,
                        'compact' => true,
                    ])
                </div>
            </details>

            @include('html-editor.partials.cabinet-he-editor-split', [
                'fieldValue' => old('description', $project->description),
                'invalid' => $errors->has('description'),
            ])
            @error('description') <div class="invalid-feedback d-block mb-3">{{ $message }}</div> @enderror
            @include('html-editor.partials.cabinet-he-save-bar', [
                'backUrl' => route('HTML.editor') . '?project=' . $project->project_id,
            ])
        </form>
    </div>

    @slot('js')
        @include('partials.cabinet-html-editor-ckeditor')
        @include('partials.cabinet-html-editor-codemirror', ['part' => 'js'])
        <script src="{{ asset('js/cabinet-html-editor.js') }}?v={{ @filemtime(public_path('js/cabinet-html-editor.js')) ?: time() }}"></script>
    @endslot
@endcomponent
