@php
    $returnTo = 'profile';
    $teams = $teams ?? collect();
    $authUserId = (int) ($authUserId ?? auth()->id());
    $checklistProjects = $checklistProjects ?? collect();
    $seoReportProjects = $seoReportProjects ?? collect();
    $siteAuditProjects = $siteAuditProjects ?? collect();
    $rows = collect();
    foreach ($checklistProjects as $p) {
        $tpl = trim((string) (optional($p->template)->title ?? ''));
        if ($tpl === '') {
            $tpl = trim((string) ($p->title ?? ''));
            if ($tpl !== '' && mb_strtolower($tpl) === mb_strtolower((string) $p->domain)) {
                $tpl = '';
            }
        }
        $rows->push([
            'module' => __('SEO Checklist'),
            'module_class' => 'checklist',
            'domain' => $p->domain,
            'template_title' => $tpl,
            'url' => route('pages.seo-checklist.show', ['id' => $p->id]),
            'action' => route('pages.seo-checklist.assign-team', ['id' => $p->id]),
            'team_id' => (int) ($p->team_id ?? 0),
            'team_title' => optional($p->team)->title,
            'search' => mb_strtolower(trim($p->domain . ' checklist ' . $tpl . ' ' . (optional($p->team)->title ?? ''))),
        ]);
    }
    foreach ($seoReportProjects as $p) {
        $tpl = trim((string) (optional($p->reportTemplate)->title ?? ''));
        $rows->push([
            'module' => __('SEO Reports'),
            'module_class' => 'reports',
            'domain' => $p->domain,
            'template_title' => $tpl,
            'url' => route('pages.seo-reports.show', ['id' => $p->id]),
            'action' => route('pages.seo-reports.assign-team', ['id' => $p->id]),
            'team_id' => (int) ($p->team_id ?? 0),
            'team_title' => optional($p->team)->title,
            'search' => mb_strtolower(trim($p->domain . ' reports ' . $tpl . ' ' . (optional($p->team)->title ?? ''))),
        ]);
    }
    foreach ($siteAuditProjects as $p) {
        $rows->push([
            'module' => __('Site audit'),
            'module_class' => 'audit',
            'domain' => $p->domain,
            'template_title' => '',
            'url' => route('pages.site-audit'),
            'action' => route('pages.site-audit.project.team', ['id' => $p->id]),
            'team_id' => (int) ($p->team_id ?? 0),
            'team_title' => optional($p->team)->title,
            'search' => mb_strtolower(trim($p->domain . ' audit ' . (optional($p->team)->title ?? ''))),
        ]);
    }
    $rows = $rows->sortBy('domain')->values();
@endphp

@if($rows->isNotEmpty() && $teams->isNotEmpty())
    <div class="cabinet-sc-section-label mt-3">
        <span>{{ __('Connect team to modules') }}</span>
        <span class="cabinet-sc-section-label__count">{{ $rows->count() }}</span>
    </div>
    <div class="cabinet-sc-panel cabinet-sc-panel--assign" data-sc-assign-panel>
        <div class="cabinet-sc-panel__head">
            <p class="small text-secondary mb-0">{{ __('Profile team modules hint') }}</p>
            <div class="cabinet-sc-toolbar cabinet-sc-toolbar--compact">
                <input type="search"
                       class="form-control form-control-sm cabinet-sc-search"
                       placeholder="{{ __('Search projects') }}…"
                       data-sc-assign-project-search
                       autocomplete="off">
            </div>
        </div>
        <div class="cabinet-sc-assign-list" data-sc-assign-list>
            @foreach($rows as $row)
                <form method="post"
                      action="{{ $row['action'] }}"
                      class="cabinet-sc-assign-row cabinet-sc-assign-row--team"
                      data-ajax-form
                      data-ajax-no-redirect="1"
                      data-sc-assign-row
                      data-search="{{ e($row['search']) }}">
                    @csrf
                    <input type="hidden" name="return_to" value="{{ $returnTo }}">
                    <div class="cabinet-sc-assign-row__domain">
                        <a href="{{ $row['url'] }}">{{ $row['domain'] }}</a>
                        <span class="cabinet-sc-role cabinet-sc-role--shared" data-sc-assign-module-label>{{ $row['module'] }}</span>
                        @if($row['template_title'] !== '')
                            <span class="cabinet-sc-role cabinet-sc-role--shared" data-sc-assign-template-label>{{ $row['template_title'] }}</span>
                        @endif
                        @if($row['team_title'])
                            <span class="cabinet-sc-role cabinet-sc-role--any" data-sc-assign-team-label>{{ $row['team_title'] }}</span>
                        @else
                            <span class="cabinet-sc-role cabinet-sc-role--shared" data-sc-assign-team-label>{{ __('No team') }}</span>
                        @endif
                    </div>
                    <label>
                        <span>{{ __('Team') }}</span>
                        <select name="team_id" class="form-select form-select-sm">
                            <option value="0" data-team-title="">{{ __('No team') }}</option>
                            @foreach($teams as $team)
                                <option value="{{ $team->id }}"
                                        data-team-title="{{ $team->title }}"
                                        @if($row['team_id'] === (int) $team->id) selected @endif>
                                    {{ $team->title }}@if((int) $team->user_id !== $authUserId) ({{ __('Team member badge') }})@endif
                                </option>
                            @endforeach
                        </select>
                    </label>
                    <button type="submit" class="btn btn-sm btn-primary">{{ __('Save') }}</button>
                </form>
            @endforeach
        </div>
        <p class="cabinet-sc-empty-filter small text-secondary d-none mb-0 mt-2" data-sc-assign-empty>{{ __('No projects match filters') }}</p>
    </div>
@elseif($teams->isNotEmpty())
    <div class="cabinet-sc-empty mb-0 mt-3">
        <p class="small text-secondary mb-0">{{ __('Profile team modules empty') }}</p>
    </div>
@endif
