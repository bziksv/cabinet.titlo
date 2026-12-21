@component('component.card', [
    'title' => 'Аудит сайта',
    'titleHtml' => e('Аудит сайта') . view('partials.cabinet-module-version-badge', ['configKey' => 'cabinet-site-audit'])->render(),
])
    @slot('css')
        <link rel="stylesheet" href="{{ asset('css/cabinet-site-audit.css') }}?v={{ @filemtime(public_path('css/cabinet-site-audit.css')) ?: time() }}">
    @endslot

    <div class="cabinet-sa-page cabinet-sa-copy-page">
        @include('pages.partials.site-audit-module-nav', ['active' => 'copy'])

        @if(session('status'))
            <div class="alert alert-success py-2">{{ session('status') }}</div>
        @endif

        <div class="cabinet-sa-copy-head mb-3">
            <h2 class="h5 mb-1">Названия и подсказки</h2>
            <p class="text-secondary small mb-2">
                Свои формулировки для отчётов аудита, задач в чеклисте и SEO-отчётов.
                Пустое поле — стандартный текст. Правятся только ваши проекты (владелец проверки).
            </p>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <input type="search"
                       id="sa-copy-search"
                       class="form-control form-control-sm cabinet-sa-copy-search"
                       placeholder="Поиск: название или код…"
                       autocomplete="off">
                <span class="text-secondary small" id="sa-copy-stats">
                    Своих правок:
                    <strong>{{ number_format((int) ($customCount ?? 0), 0, '', ' ') }}</strong>
                    из {{ number_format(count($rows ?? []), 0, '', ' ') }}
                </span>
            </div>
        </div>

        <div class="cabinet-sa-copy-list" id="sa-copy-list">
            @php $prevSev = null; @endphp
            @foreach(($rows ?? []) as $row)
                @if($prevSev !== $row['severity'])
                    @php $prevSev = $row['severity']; @endphp
                    <div class="cabinet-sa-copy-sev" data-sa-copy-sev="{{ $row['severity'] }}">
                        {{ $row['severity_label'] }}
                    </div>
                @endif
                @include('pages.partials.site-audit-finding-copy-row', ['row' => $row])
            @endforeach
        </div>
    </div>

    @slot('js')
        <script src="{{ asset('js/cabinet-ajax-form.js') }}?v={{ @filemtime(public_path('js/cabinet-ajax-form.js')) ?: time() }}"></script>
        <script>
            (function () {
                var search = document.getElementById('sa-copy-search');
                var list = document.getElementById('sa-copy-list');
                if (!search || !list) return;

                function applyFilter() {
                    var q = (search.value || '').toLowerCase().trim();
                    list.querySelectorAll('[data-sa-copy-row]').forEach(function (row) {
                        var hay = (row.getAttribute('data-search') || '');
                        var on = !q || hay.indexOf(q) !== -1;
                        row.hidden = !on;
                    });
                    list.querySelectorAll('[data-sa-copy-sev]').forEach(function (sev) {
                        var next = sev.nextElementSibling;
                        var any = false;
                        while (next && !next.hasAttribute('data-sa-copy-sev')) {
                            if (next.hasAttribute('data-sa-copy-row') && !next.hidden) {
                                any = true;
                                break;
                            }
                            next = next.nextElementSibling;
                        }
                        sev.hidden = !any;
                    });
                }

                search.addEventListener('input', applyFilter);

                list.addEventListener('click', function (e) {
                    var btn = e.target.closest('[data-sa-copy-toggle]');
                    if (!btn) return;
                    var row = btn.closest('[data-sa-copy-row]');
                    if (!row) return;
                    var open = row.classList.toggle('is-open');
                    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                });

                document.addEventListener('cabinet:ajax-form:success', function (ev) {
                    var form = ev.detail && ev.detail.form;
                    var data = ev.detail && ev.detail.data;
                    if (!form || !data) return;
                    var row = form.closest('[data-sa-copy-row]');
                    if (!row) return;
                    row.classList.toggle('is-custom', !!data.has_custom);
                    var badge = row.querySelector('[data-sa-copy-custom-badge]');
                    if (badge) badge.hidden = !data.has_custom;
                    var titleEl = row.querySelector('[data-sa-copy-compact-title]');
                    var titleInput = form.querySelector('[name="title"]');
                    if (titleEl && titleInput) {
                        var v = (titleInput.value || '').trim();
                        titleEl.textContent = v || (row.getAttribute('data-default-title') || '');
                    }
                    var custom = list.querySelectorAll('[data-sa-copy-row].is-custom').length;
                    var total = list.querySelectorAll('[data-sa-copy-row]').length;
                    var stats = document.getElementById('sa-copy-stats');
                    if (stats) {
                        stats.innerHTML = 'Своих правок: <strong>' + custom + '</strong> из ' + total;
                    }
                });
            })();
        </script>
    @endslot
@endcomponent
