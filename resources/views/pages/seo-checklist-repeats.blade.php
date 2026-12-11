@component('component.card', [
    'titleHtml' => cabinet_sc_module_title_html(),
    'documentTitle' => 'Повторяющиеся',
])
    @slot('css')
        <link rel="stylesheet" href="{{ asset('plugins/select2/css/select2.min.css') }}">
        <link rel="stylesheet" href="{{ asset('plugins/select2-bootstrap4-theme/select2-bootstrap4.min.css') }}">
        <link rel="stylesheet" href="{{ asset('css/cabinet-seo-checklist.css') }}?v={{ @filemtime(public_path('css/cabinet-seo-checklist.css')) ?: time() }}">
    @endslot

    @include('pages.partials.seo-checklist-nav', [
        'scTab' => 'project',
        'scContextProject' => $project,
    ])

    @if(session('success'))
        <div class="alert alert-success py-2 px-3 small">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger py-2 px-3 small">{{ session('error') }}</div>
    @endif

    <div class="cabinet-sc-plan-topbar">
        <div class="cabinet-sc-plan-topbar__main">
            <p class="cabinet-sc-plan-topbar__eyebrow">
                <a href="{{ route('pages.seo-checklist.show', ['id' => $project->id]) }}" class="cabinet-sc-plan-topbar__back">{{ $project->domain }}</a>
                · Повторяющиеся
            </p>
            <h1 class="cabinet-sc-plan-topbar__title">{{ $project->title ?: $project->domain }}</h1>
        </div>
    </div>

    <p class="small text-secondary">Цикл не повторяется, если карточка этой задачи уже стоит в отмеченном статусе. Пока такая карточка есть, новый пункт не создаётся.</p>

    @if($items->isEmpty())
        <p class="text-secondary mb-0">Повторяющихся задач нет.</p>
    @else
        <div class="cabinet-sc-repeats">
            @foreach($items as $item)
                @php
                    $stageKey = (string) $item->stage_key;
                    $stageOptions = $stagesMeta;
                    if (!isset($stageOptions[$stageKey])) {
                        $stageOptions = [
                            $stageKey => [
                                'title' => \App\Support\SeoChecklistDefaultTemplate::stageTitle($stageKey),
                                'sort' => (int) $item->stage_sort,
                            ],
                        ] + $stageOptions;
                    }
                    $holds = $item->repeatHoldStatuses();
                @endphp
                <form method="post" action="{{ route('pages.seo-checklist.repeats.update', ['id' => $project->id, 'itemId' => $item->id]) }}" class="cabinet-sc-repeats__row">
                    @csrf
                    <div class="cabinet-sc-repeats__main">
                        <div class="cabinet-sc-repeats__field">
                            <span class="small text-secondary d-block mb-1">Название</span>
                            <input type="text" name="title" class="form-control form-control-sm" value="{{ $item->title }}" maxlength="255" required @if(!$canEdit) disabled @endif>
                        </div>
                        <div class="cabinet-sc-repeats__field">
                            <span class="small text-secondary d-block mb-1">Этап</span>
                            <select name="stage_key" class="form-select form-select-sm" @if(!$canEdit) disabled @endif>
                                @foreach($stageOptions as $sk => $sm)
                                    <option value="{{ $sk }}" @if((string) $sk === $stageKey) selected @endif>{{ $sm['title'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="small text-secondary">{{ $statusLabels[$item->status] ?? $item->status }}</div>
                    </div>
                    <div class="cabinet-sc-repeats__period">
                        <span class="small text-secondary d-block mb-1">Период</span>
                        <select name="repeat_rule" class="form-select form-select-sm js-repeat-period" @if(!$canEdit) disabled @endif>
                            @include('pages.partials.seo-checklist-repeat-options', ['selected' => $item->repeat_rule])
                        </select>
                    </div>
                    <fieldset class="cabinet-sc-repeats__holds">
                        <legend class="small text-secondary">Цикл не повторяется, если карточка в статусе</legend>
                        <div class="cabinet-sc-repeats__checks">
                            @foreach($holdOptions as $status)
                                <label class="cabinet-sc-repeats__check">
                                    <input type="checkbox" name="hold_statuses[]" value="{{ $status }}" @if(in_array($status, $holds, true)) checked @endif @if(!$canEdit) disabled @endif>
                                    <span>{{ $statusLabels[$status] ?? $status }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    @if($canEdit)
                        <div class="cabinet-sc-repeats__actions">
                            <button type="submit" class="btn btn-primary btn-sm">Сохранить</button>
                            <button type="submit" class="btn btn-outline-danger btn-sm" name="clear" value="1" formnovalidate>Убрать из повтора</button>
                        </div>
                    @endif
                </form>
            @endforeach
        </div>
    @endif

    @slot('js')
        <script src="{{ asset('plugins/select2/js/select2.full.min.js') }}"></script>
        <script src="{{ asset('js/cabinet-select2-defaults.js') }}?v={{ @filemtime(public_path('js/cabinet-select2-defaults.js')) ?: time() }}"></script>
        <script>
            document.querySelectorAll('.js-repeat-period').forEach(function (el) {
                if (window.jQuery && jQuery.fn.select2) {
                    jQuery(el).select2({ theme: 'bootstrap4', width: '100%', minimumResultsForSearch: 0 });
                }
            });
        </script>
    @endslot
@endcomponent
