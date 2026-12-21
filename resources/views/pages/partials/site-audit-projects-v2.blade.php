<section class="cabinet-sa-sites" id="sa-projects" data-sa-tour="projects">
    @php
        $projectsTotal = method_exists($projects, 'total') ? (int) $projects->total() : $projects->count();
        $projectsDomainValue = (string) ($projectsDomain ?? '');
    @endphp
    <header class="cabinet-sa-sites__head">
        <div>
            <h2 class="cabinet-sa-sites__title">Ваши сайты</h2>
            <p class="cabinet-sa-sites__sub mb-0">
                @if(isset($projectsLimit))
                    проверок {{ number_format((int) ($projectsUsed ?? 0), 0, '', ' ') }}/{{ number_format((int) $projectsLimit, 0, '', ' ') }}
                    · сайтов {{ number_format($projectsTotal, 0, '', ' ') }}
                @else
                    сайтов {{ number_format($projectsTotal, 0, '', ' ') }}
                @endif
                @if(isset($schedulesLimit))
                    <span data-sa-pro>· авто {{ number_format((int) ($schedulesUsed ?? 0), 0, '', ' ') }}/{{ number_format((int) $schedulesLimit, 0, '', ' ') }}</span>
                @endif
                @if($projectsDomainValue !== '')
                    · «{{ $projectsDomainValue }}»
                @endif
            </p>
        </div>
        <div class="cabinet-sa-sites__head-actions" data-sa-pro>
            <form method="GET" action="{{ route('pages.site-audit') }}#sa-projects" class="cabinet-sa-sites__search">
                @if(request()->filled('domain'))
                    <input type="hidden" name="domain" value="{{ request('domain') }}">
                @endif
                @if(request()->filled('sa_ui'))
                    <input type="hidden" name="sa_ui" value="{{ request('sa_ui') }}">
                @endif
                <label class="visually-hidden" for="sa-projects-domain">Поиск сайта</label>
                <input type="search"
                       class="form-control form-control-sm"
                       id="sa-projects-domain"
                       name="pdomain"
                       value="{{ $projectsDomainValue }}"
                       placeholder="Домен…"
                       autocomplete="off">
                <button type="submit" class="btn btn-sm btn-outline-secondary">Найти</button>
                @if($projectsDomainValue !== '')
                    <a href="{{ route('pages.site-audit', array_filter(['domain' => request('domain'), 'sa_ui' => request('sa_ui')])) }}#sa-projects"
                       class="btn btn-sm btn-link text-secondary px-1"
                       aria-label="Сбросить поиск">×</a>
                @endif
            </form>
            @if(!empty($teamAccessReady))
                <button type="button"
                        class="btn btn-sm btn-outline-primary"
                        data-bs-toggle="modal"
                        data-bs-target="#sa-team-create-modal">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Создать команду
                </button>
                @if(isset($checklistTeams) && $checklistTeams->isNotEmpty())
                    <button type="button"
                            class="btn btn-sm btn-outline-primary"
                            data-bs-toggle="modal"
                            data-bs-target="#sa-checklist-bulk-modal">
                        <i class="bi bi-diagram-3" aria-hidden="true"></i> Подключить команду к аудиту
                    </button>
                @endif
            @endif
            <a href="{{ route('profile.index') }}#team" class="cabinet-sa-sites__team-link">Моя команда</a>
        </div>
    </header>

    <div class="cabinet-sa-sites__list">
    @forelse($projects as $project)
        @php
            $last = $project->crawls->first();
            $sch = ($schedules ?? collect())->get($project->id);
            $schSettings = ($sch && is_array($sch->settings_json)) ? $sch->settings_json : [];
            $schMonthly = $sch && \App\SiteAuditSchedule::normalizeFrequency($sch->frequency) === 'monthly';
            $schMonthDay = $sch ? $sch->monthDay() : now()->day;
            $schWeekday = (int) ($schSettings['weekday'] ?? now()->dayOfWeekIso);
            $schHour = (int) ($schSettings['hour'] ?? 4);
            $schSpeed = (string) ($schSettings['crawl_speed'] ?? 'normal');
            $schConc = max(1, (int) ($schSettings['concurrency'] ?? 1));
            $schPages = (int) ($schSettings['pages_limit'] ?? ($pagesLimit ?? 100));
            $maxConc = max(1, (int) ($concurrencyLimit ?? 1));
            $maxPages = max(1, (int) ($pagesLimit ?? 100));
            $isProjectOwner = auth()->id() && (int) $project->user_id === (int) auth()->id();
            $teamTitle = !empty($project->team) ? $project->team->title : null;
            $schOn = $sch && $sch->enabled;
            $canEditSettings = $project->canEditSettingsBy((int) auth()->id());
            $maxConc = max(1, (int) \App\Support\SiteAuditLimits::concurrencyLimit($project->user));
            $maxPages = max(1, (int) \App\Support\SiteAuditLimits::pagesPerCrawlLimit($project->user));
            $projectCanSchedule = $project->user && \App\SiteAuditSchedule::allowedForUser($project->user);
            $hasManage = !empty($teamAccessReady) || $sch || $projectCanSchedule;
            $runChecklistLink = ($checklistLinksByProject ?? collect())->get($project->id);
            $runChecklistBoard = $runChecklistLink ? $runChecklistLink->checklistProject : null;
            $runChecklistLinked = $runChecklistLink && $runChecklistBoard && $runChecklistBoard->status !== 'archived';
        @endphp
        <article class="cabinet-sa-site" data-sa-project-card>
            <div class="cabinet-sa-site__row">
                <div class="cabinet-sa-site__main min-w-0">
                    <div class="cabinet-sa-site__domain text-truncate">{{ $project->domain }}</div>
                    <div class="cabinet-sa-site__meta">
                        @if($last)
                            <a href="{{ route('pages.site-audit.crawl.show', $last->id) }}">#{{ $last->id }}</a>
                            · {{ $last->statusLabelRu() }}
                            · {{ $last->pages_fetched }}/{{ $last->pages_total }}
                        @else
                            ещё не запускался
                        @endif
                    </div>
                </div>

                <div class="cabinet-sa-site__chips" data-sa-pro>
                    <span data-sa-settings-chips class="d-contents">
                    @if($teamTitle)
                        <span class="cabinet-sa-chip">{{ $teamTitle }}</span>
                    @elseif($isProjectOwner)
                        <span class="cabinet-sa-chip cabinet-sa-chip--muted">без команды</span>
                    @else
                        <span class="cabinet-sa-chip cabinet-sa-chip--muted">по команде</span>
                    @endif
                    @if($schOn && $sch->next_run_at)
                        <span class="cabinet-sa-chip cabinet-sa-chip--on">авто {{ $sch->next_run_at->format('d.m H:i') }}</span>
                    @elseif($projectCanSchedule)
                        <span class="cabinet-sa-chip cabinet-sa-chip--muted">авто выкл</span>
                    @endif
                    </span>
                </div>

                <div class="cabinet-sa-site__actions">
                    @if($canEditSettings)
                        <button type="button"
                                class="btn btn-sm btn-outline-primary"
                                data-sa-run-now
                                data-sa-run-url="{{ route('pages.site-audit.project.run-now', $project->id) }}"
                                data-sa-run-domain="{{ $project->domain }}"
                                data-sa-run-speed="{{ $schSpeed }}"
                                data-sa-run-conc="{{ min($schConc, $maxConc) }}"
                                data-sa-run-limit="{{ min($schPages, $maxPages) }}"
                                data-sa-run-checklist="{{ $runChecklistLinked ? '1' : '0' }}"
                                data-sa-run-checklist-on="{{ $runChecklistLinked && $runChecklistLink->enabled ? '1' : '0' }}">
                            <i class="bi bi-play-fill" aria-hidden="true"></i> Запустить сейчас
                        </button>
                        <span class="small text-danger" data-sa-run-status role="status" aria-live="polite"></span>
                    @endif
                    @if($last)
                        <a class="btn btn-sm btn-primary" href="{{ route('pages.site-audit.crawl.show', $last->id) }}">Отчёт</a>
                    @endif
                    @if($canEditSettings)
                        <form method="POST" action="{{ route('pages.site-audit.project.destroy', $project->id) }}" class="d-inline"
                              data-cabinet-confirm="Удалить проект {{ e($project->domain) }} и все проверки?"
                              data-cabinet-confirm-title="Удаление проекта"
                              data-cabinet-confirm-ok="Удалить"
                              data-cabinet-confirm-danger="1">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Удалить проект">
                                <i class="bi bi-trash" aria-hidden="true"></i>
                            </button>
                        </form>
                    @endif
                </div>
            </div>

            @if($hasManage)
                <details class="cabinet-sa-site__more" data-sa-pro>
                    <summary class="cabinet-sa-site__more-sum">
                        Команда и расписание
                        <i class="bi bi-chevron-down" aria-hidden="true"></i>
                    </summary>
                    <div class="cabinet-sa-site__more-body">
                        <form method="POST" action="{{ route('pages.site-audit.project.settings', $project->id) }}" data-sa-settings-form>
                            @csrf
                        @if($canEditSettings && !empty($teamAccessReady))
                            <div class="cabinet-sa-site__team" data-sa-settings-section="team">
                                <label class="form-label small mb-1" for="sa-team-{{ $project->id }}">Команда</label>
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <select name="team[team_id]" id="sa-team-{{ $project->id }}" class="form-select form-select-sm" style="min-width:12rem;max-width:18rem">
                                        <option value="0">Без команды</option>
                                        @foreach(($checklistTeams ?? []) as $team)
                                            <option value="{{ $team->id }}" @if((int) ($project->team_id ?? 0) === (int) $team->id) selected @endif>
                                                {{ $team->title }}
                                                @if(isset($team->members_count)) · {{ (int) $team->members_count }} чел.@endif
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="button"
                                            class="btn btn-sm btn-outline-secondary"
                                            data-bs-toggle="modal"
                                            data-bs-target="#sa-team-create-modal">
                                        Создать…
                                    </button>
                                </div>
                                @if(empty($checklistTeams) || (is_countable($checklistTeams) && count($checklistTeams) === 0))
                                    <div class="form-text">
                                        Команд пока нет —
                                        <button type="button" class="btn btn-link btn-sm p-0 align-baseline"
                                                data-bs-toggle="modal" data-bs-target="#sa-team-create-modal">
                                            создайте в окне
                                        </button>
                                        или в
                                        <a href="{{ route('profile.index') }}#team">Профиль → Моя команда</a>.
                                    </div>
                                @endif
                            </div>
                        @endif

                        @if($canEditSettings && $projectCanSchedule)
                            <div class="cabinet-sa-project__schedule cabinet-sa-site__schedule mt-3" data-sa-tour="schedule" data-sa-settings-section="schedule">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <div class="form-check mb-0">
                                        <input type="checkbox" class="form-check-input" id="sa-sch-{{ $project->id }}"
                                               name="schedule[enabled]" value="1" {{ $schOn ? 'checked' : '' }}>
                                        <label class="form-check-label fw-medium" for="sa-sch-{{ $project->id }}">Авторасписание</label>
                                    </div>
                                    <span data-sa-settings-next class="badge text-bg-primary" {{ !($schOn && $sch->next_run_at) ? 'hidden' : '' }}>@if($schOn && $sch->next_run_at)след. {{ $sch->next_run_at->format('d.m.Y H:i') }} МСК@endif</span>
                                </div>
                                <div class="cabinet-sa-project__schedule-body">
                                    <div class="row g-3 align-items-start mt-1">
                                        <div class="col-6 col-lg-4">
                                            <label class="form-label small mb-1" for="sa-sch-freq-{{ $project->id }}">Как часто</label>
                                            <select data-sa-frequency name="schedule[frequency]" id="sa-sch-freq-{{ $project->id }}" class="form-select form-select-sm">
                                                @foreach(($scheduleFrequencies ?? []) as $freqCode => $freqLabel)
                                                    <option value="{{ $freqCode }}"
                                                        {{ ($sch ? \App\SiteAuditSchedule::normalizeFrequency($sch->frequency) : 'weekly') === $freqCode ? 'selected' : '' }}>
                                                        {{ $freqLabel }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-6 col-lg-4" data-sa-weekday {{ $schMonthly ? 'hidden' : '' }}>
                                            <label class="form-label small mb-1" for="sa-sch-wd-{{ $project->id }}">День недели</label>
                                            <select name="schedule[weekday]" id="sa-sch-wd-{{ $project->id }}" class="form-select form-select-sm">
                                                @foreach(($scheduleWeekdays ?? []) as $wd => $wdLabel)
                                                    <option value="{{ $wd }}" {{ (int) $schWeekday === (int) $wd ? 'selected' : '' }}>{{ $wdLabel }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-6 col-lg-4" data-sa-month-day {{ !$schMonthly ? 'hidden' : '' }}>
                                            <label class="form-label small mb-1" for="sa-sch-day-{{ $project->id }}">Число месяца</label>
                                            <select name="schedule[month_day]" id="sa-sch-day-{{ $project->id }}" class="form-select form-select-sm">
                                                @for($day = 1; $day <= 31; $day++)
                                                    <option value="{{ $day }}" {{ $schMonthDay === $day ? 'selected' : '' }}>{{ $day }}</option>
                                                @endfor
                                            </select>
                                        </div>
                                        <div class="col-6 col-lg-4">
                                            <label class="form-label small mb-1" for="sa-sch-hour-{{ $project->id }}">Время, МСК</label>
                                            <select name="schedule[hour]" id="sa-sch-hour-{{ $project->id }}" class="form-select form-select-sm">
                                                @php
                                                    $peakHours = [11, 12, 13, 14];
                                                    if (in_array($schHour, $peakHours, true)) {
                                                        $schHour = 4;
                                                    }
                                                @endphp
                                                @for($h = 0; $h <= 23; $h++)
                                                    @if(in_array($h, $peakHours, true))
                                                        <option value="{{ $h }}" disabled>{{ sprintf('%02d:00', $h) }}</option>
                                                    @else
                                                        <option value="{{ $h }}" {{ $schHour === $h ? 'selected' : '' }}>{{ sprintf('%02d:00', $h) }}</option>
                                                    @endif
                                                @endfor
                                            </select>
                                        </div>
                                    </div>
                                    <p class="form-text mt-2 mb-0" data-sa-month-hint {{ !$schMonthly ? 'hidden' : '' }}>Если выбранного числа нет в месяце, проверка запустится в последний день месяца.</p>
                                    <div class="row g-3 mt-1">
                                        <div class="col-6 col-lg-4">
                                            <label class="form-label small mb-1" for="sa-sch-speed-{{ $project->id }}">Скорость</label>
                                            <select name="schedule[crawl_speed]" id="sa-sch-speed-{{ $project->id }}" class="form-select form-select-sm">
                                                <option value="slow" {{ $schSpeed === 'slow' ? 'selected' : '' }}>slow</option>
                                                <option value="normal" {{ $schSpeed === 'normal' ? 'selected' : '' }}>normal</option>
                                                <option value="fast" {{ $schSpeed === 'fast' ? 'selected' : '' }}>fast</option>
                                                <option value="turbo" {{ $schSpeed === 'turbo' ? 'selected' : '' }}>turbo</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-lg-4">
                                            <label class="form-label small mb-1" for="sa-sch-conc-{{ $project->id }}">Потоки</label>
                                            <select name="schedule[concurrency]" id="sa-sch-conc-{{ $project->id }}" class="form-select form-select-sm">
                                                @for($n = 1; $n <= $maxConc; $n++)
                                                    <option value="{{ $n }}" {{ $schConc === $n ? 'selected' : '' }}>{{ $n }}</option>
                                                @endfor
                                            </select>
                                        </div>
                                        <div class="col-6 col-lg-4">
                                            <label class="form-label small mb-1" for="sa-sch-limit-{{ $project->id }}">Лимит страниц</label>
                                            <input type="text" class="form-control form-control-sm sa-num-space" name="schedule[pages_limit]"
                                                   id="sa-sch-limit-{{ $project->id }}"
                                                   inputmode="numeric" autocomplete="off"
                                                   value="{{ number_format((int) min($schPages, $maxPages), 0, '', ' ') }}"
                                                   data-min="1" data-max="{{ $maxPages }}">
                                        </div>
                                    </div>

                                </div>
                            </div>
                        @elseif(!$canEditSettings)
                            <div class="small mt-3">
                                <div>Команда: {{ $teamTitle ?: 'Без команды' }}</div>
                                <div>Авторасписание: {{ $schOn ? 'включено' : 'выключено' }}</div>
                                @if($schOn)
                                    <div>{{ ($scheduleFrequencies ?? [])[$sch->frequency] ?? $sch->frequency }} · @if($schMonthly) {{ $schMonthDay }}-го числа @else {{ ($scheduleWeekdays ?? [])[$schWeekday] ?? '' }} @endif · {{ sprintf('%02d:00', $schHour) }} МСК</div>
                                    <div>Скорость: {{ $schSpeed }} · Потоки: {{ $schConc }} · Лимит страниц: {{ number_format($schPages, 0, '', ' ') }}</div>
                                    @if($sch->next_run_at)
                                        <div>Следующий запуск: {{ $sch->next_run_at->format('d.m.Y H:i') }} МСК</div>
                                    @endif
                                @endif
                                <div class="text-secondary mt-1">Изменять настройки могут владелец, PM и аудитор.</div>
                            </div>
                        @else
                            <div class="small text-secondary mt-2">Авторасписание недоступно на тарифе владельца проекта.</div>
                        @endif

                        @if($canEditSettings && ($manageableChecklists ?? collect())->isNotEmpty())
                            @php
                                $clLink = ($checklistLinksByProject ?? collect())->get($project->id);
                                $clEnabled = $clLink ? (bool) $clLink->enabled : false;
                                $clSevs = $clLink ? $clLink->severities() : \App\SiteAuditChecklistLink::DEFAULT_SEVERITIES;
                                $clMode = $clLink ? (string) ($clLink->stage_mode ?: 'smart') : 'smart';
                                $clRole = $clLink ? (string) ($clLink->default_role ?: 'owner') : 'owner';
                                $clSummary = ($clLink && is_array($clLink->last_sync_summary_json)) ? $clLink->last_sync_summary_json : null;
                                // Все доски, которыми пользователь может управлять; доски той же команды — первыми
                                $clOptions = ($manageableChecklists ?? collect())->sortBy(function ($cp) use ($project) {
                                    $sameTeam = (int) ($project->team_id ?? 0) > 0 && (int) ($cp->team_id ?? 0) === (int) $project->team_id;
                                    return ($sameTeam ? '0' : '1') . '|' . mb_strtolower((string) $cp->domain);
                                })->values();
                            @endphp
                            <div class="cabinet-sa-project__checklist mt-3 pt-3 border-top">
                                <div data-sa-settings-section="checklist">
                                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                                        <div class="form-check mb-0">
                                            <input type="checkbox" class="form-check-input" id="sa-cl-on-{{ $project->id }}"
                                                   name="checklist[enabled]" value="1" {{ ($clLink && $clEnabled) || !$clLink ? 'checked' : '' }}>
                                            <label class="form-check-label fw-medium" for="sa-cl-on-{{ $project->id }}">Автозадачи в SEO-чеклист</label>
                                        </div>
                                        @if($clLink && $clLink->last_synced_at)
                                            <span class="small text-secondary">
                                                синк {{ $clLink->last_synced_at->format('d.m H:i') }}
                                                @if($clSummary)
                                                    (+{{ (int) ($clSummary['created'] ?? 0) }} / обн. {{ (int) ($clSummary['updated'] ?? 0) }} / пров. {{ (int) ($clSummary['moved_to_review'] ?? 0) }})
                                                @endif
                                            </span>
                                        @endif
                                    </div>
                                    <div class="row g-2 align-items-end">
                                        <div class="col-12 col-md-6">
                                            <label class="form-label small mb-1" for="sa-cl-proj-{{ $project->id }}">Доска чеклиста</label>
                                            <select name="checklist[checklist_project_id]"
                                                    id="sa-cl-proj-{{ $project->id }}"
                                                    class="form-select form-select-sm"
                                                    data-sa-checklist-select
                                                    data-placeholder="Не привязано">
                                                <option value=""></option>
                                                @foreach($clOptions as $cp)
                                                    @php
                                                        $bName = ($cp->template && $cp->template->title) ? $cp->template->title : (($cp->title && $cp->title !== $cp->domain) ? $cp->title : null);
                                                    @endphp
                                                    <option value="{{ $cp->id }}" {{ $clLink && (int) $clLink->checklist_project_id === (int) $cp->id ? 'selected' : '' }}>
                                                        {{ $cp->domain }}@if($bName) · {{ $bName }}@endif
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label small mb-1" for="sa-cl-mode-{{ $project->id }}">Этапы</label>
                                            <select name="checklist[stage_mode]" id="sa-cl-mode-{{ $project->id }}" class="form-select form-select-sm">
                                                <option value="smart" {{ $clMode === 'smart' ? 'selected' : '' }}>По смыслу</option>
                                                <option value="single" {{ $clMode === 'single' ? 'selected' : '' }}>В «SEO-аудиты»</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label small mb-1" for="sa-cl-role-{{ $project->id }}">Роль</label>
                                            <select name="checklist[default_role]" id="sa-cl-role-{{ $project->id }}" class="form-select form-select-sm">
                                                <option value="owner" {{ $clRole === 'owner' ? 'selected' : '' }}>Ответственный</option>
                                                <option value="pm" {{ $clRole === 'pm' ? 'selected' : '' }}>PM</option>
                                                <option value="shared" {{ $clRole === 'shared' ? 'selected' : '' }}>Общая</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2">
                                        <div class="d-flex flex-wrap align-items-center gap-3 small">
                                            <label class="mb-0"><input type="checkbox" name="checklist[severities][]" value="critical" {{ in_array('critical', $clSevs, true) ? 'checked' : '' }}> Критичные</label>
                                            <label class="mb-0"><input type="checkbox" name="checklist[severities][]" value="important" {{ in_array('important', $clSevs, true) ? 'checked' : '' }}> Важные</label>
                                            <label class="mb-0"><input type="checkbox" name="checklist[severities][]" value="warning" {{ in_array('warning', $clSevs, true) ? 'checked' : '' }}> Предупреждения</label>
                                        </div>

                                    </div>
                                </div>

                            </div>
                        @endif
                            @if($canEditSettings)
                                <div class="d-flex flex-wrap align-items-center justify-content-end gap-3 mt-3 pt-3 border-top">
                                    <span class="small" data-sa-settings-status role="status" aria-live="polite"></span>
                                    <button type="submit" class="btn btn-sm btn-primary" data-sa-settings-save>Сохранить настройки</button>
                                </div>
                            @endif
                        </form>
                        @if($canEditSettings && ($manageableChecklists ?? collect())->isNotEmpty())
                                @if($clLink)
                                    <form method="POST" action="{{ route('pages.site-audit.checklist-sync', $project->id) }}" class="mt-2 d-flex align-items-center gap-2">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Синхронизировать последний аудит сейчас</button>
                                        <a href="{{ route('pages.seo-checklist.show', ['id' => $clLink->checklist_project_id]) }}" class="small">Открыть доску →</a>
                                    </form>
                                @endif
                        @endif
                    </div>
                </details>
            @endif
        </article>
    @empty
        <div class="cabinet-sa-sites__empty">
            @if($projectsDomainValue !== '')
                По запросу «{{ $projectsDomainValue }}» сайтов не найдено.
            @else
                Сайтов пока нет — запустите первую проверку слева.
            @endif
        </div>
    @endforelse
    </div>
    @if(method_exists($projects, 'hasPages') && $projects->hasPages())
        <div class="cabinet-sa-sites__pager">
            <nav aria-label="Страницы списка сайтов">{{ $projects->links('pagination::bootstrap-4') }}</nav>
        </div>
    @endif
</section>
