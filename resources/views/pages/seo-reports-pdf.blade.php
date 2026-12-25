<!DOCTYPE html>
<html lang="ru">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $project->domain }} — SEO-отчёт</title>
    @php
        $pdfBrand = \App\SeoReports\SeoReportBrandColor::normalize(
            $snapshot['cover']['agency']['brand_color'] ?? ($project->brand_color ?: '#1d4ed8')
        );
        $pdfDomain = (string) ($project->domain ?? '');
        $landingTitles = \App\SeoReports\SeoReportLandingTitles::forSnapshot(
            is_array($snapshot) ? $snapshot : [],
            $pdfDomain,
            (int) ($project->user_id ?? 0)
        );
        $pdfLanding = static function ($value) use ($pdfDomain, $landingTitles) {
            $value = trim((string) ($value ?? ''));
            $href = \App\SeoReports\SeoReportLandingUrl::href($value !== '' ? $value : null, $pdfDomain);
            $pathKey = \App\SeoReports\SeoReportLandingTitles::pathKey($value !== '' ? $value : ($href ?: ''));
            $title = $pathKey !== '' ? ($landingTitles[$pathKey] ?? null) : null;
            if ($href) {
                $label = e($title ?: ($value !== '' ? $value : $href));
                $extra = ($title && $value !== '' && $title !== $value)
                    ? '<div class="path">' . e($value) . '</div>'
                    : '';

                return '<a href="' . e($href) . '">' . $label . '</a>' . $extra;
            }

            return e($title ?: ($value !== '' ? $value : '—'));
        };
        $fmt = static function ($v, $d = 0) {
            return number_format((float) $v, $d, ',', ' ');
        };
        $deltaClass = static function ($d) {
            if ($d === null) {
                return '';
            }

            return ((float) $d) >= 0 ? 'up' : 'down';
        };
        $deltaText = static function ($d, $suffix = '%') use ($fmt) {
            if ($d === null) {
                return '';
            }
            $n = (float) $d;

            return ($n > 0 ? '+' : '') . $fmt($n, 1) . $suffix;
        };
    @endphp
    <style>
        @page { margin: 18mm 14mm 16mm; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10px;
            color: #0f172a;
            line-height: 1.4;
        }
        a { color: {{ $pdfBrand }}; text-decoration: none; }
        .cover {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-left: 5px solid {{ $pdfBrand }};
            padding: 12px 14px 11px;
            margin: 0 0 12px;
        }
        .logo { max-height: 34px; margin-bottom: 8px; }
        h1 {
            font-size: 18px;
            font-weight: bold;
            margin: 0 0 4px;
            color: #0f172a;
        }
        .meta {
            color: #64748b;
            font-size: 9px;
            margin: 0;
        }
        .meta strong { color: #334155; font-weight: bold; }
        .chip {
            display: inline-block;
            margin-top: 6px;
            padding: 2px 7px;
            border-radius: 999px;
            background: {{ $pdfBrand }};
            color: #fff;
            font-size: 8px;
            font-weight: bold;
        }
        h2 {
            font-size: 12.5px;
            font-weight: bold;
            margin: 16px 0 7px;
            padding: 0 0 0 9px;
            border-left: 3px solid {{ $pdfBrand }};
            color: #0f172a;
            page-break-after: avoid;
        }
        h3 {
            font-size: 10.5px;
            font-weight: bold;
            margin: 10px 0 4px;
            color: #334155;
        }
        .lead {
            color: #475569;
            font-size: 9.5px;
            margin: 0 0 8px;
        }
        .note {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 6px;
            padding: 7px 9px;
            margin: 0 0 8px;
            color: #1e3a8a;
            font-size: 9px;
        }
        .section { page-break-inside: avoid; margin-bottom: 4px; }
        .kpis { width: 100%; border-collapse: separate; border-spacing: 5px 0; margin: 0 0 8px -5px; }
        .kpis td {
            width: 25%;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-top: 3px solid {{ $pdfBrand }};
            border-radius: 6px;
            padding: 7px 8px;
            vertical-align: top;
        }
        .kpi-label {
            color: #64748b;
            font-size: 7.5px;
            text-transform: uppercase;
            letter-spacing: 0.02em;
            font-weight: bold;
        }
        .kpi-value {
            font-size: 14px;
            font-weight: bold;
            margin-top: 2px;
            color: #0f172a;
        }
        .kpi-delta { font-size: 8.5px; color: #64748b; margin-top: 1px; }
        .up { color: #15803d; }
        .down { color: #b91c1c; }
        table.data {
            width: 100%;
            border-collapse: collapse;
            margin: 2px 0 8px;
            font-size: 9px;
        }
        table.data th, table.data td {
            text-align: left;
            padding: 5px 6px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
        }
        table.data th {
            color: #64748b;
            font-weight: bold;
            font-size: 8px;
            text-transform: uppercase;
            background: #f8fafc;
            border-bottom: 1px solid #cbd5e1;
        }
        table.data tr:nth-child(even) td { background: #fafbfc; }
        /* Журнал работ бывает длиннее страницы: блоку разрешаем разрыв, строке — нет. */
        .section--flow { page-break-inside: auto; }
        table.work-log { table-layout: fixed; font-size: 7.5px; }
        table.work-log th { font-size: 6.5px; text-transform: none; padding: 4px; }
        table.work-log td { padding: 4px; word-wrap: break-word; }
        table.work-log tr { page-break-inside: avoid; }
        .path { color: #94a3b8; font-size: 7.5px; margin-top: 1px; }
        .prose { white-space: pre-wrap; font-size: 9.5px; color: #334155; }
        ul.bullets { margin: 2px 0 8px 0; padding: 0 0 0 14px; }
        ul.bullets li { margin: 0 0 3px; }
        .pay-grid { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 0 8px -6px; }
        .pay-grid td {
            width: 50%;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 6px;
            padding: 8px 9px;
            vertical-align: top;
        }
        .pay-label { color: #166534; font-size: 8px; font-weight: bold; text-transform: uppercase; }
        .pay-value { font-size: 15px; font-weight: bold; color: #14532d; margin: 2px 0 4px; }
        .pay-meta { color: #4d7c0f; font-size: 8.5px; }
        .bar {
            width: 100%;
            border-collapse: collapse;
            height: 7px;
            margin: 4px 0;
        }
        .bar td { padding: 0; height: 7px; }
        .bar-fill { background: {{ $pdfBrand }}; height: 7px; }
        .bar-empty { background: #e2e8f0; height: 7px; }
        .footer {
            margin-top: 18px;
            padding-top: 8px;
            border-top: 1px solid #e2e8f0;
            color: #94a3b8;
            font-size: 8px;
        }
        .agency { margin-top: 4px; color: #475569; font-size: 9px; }
    </style>
</head>
<body>
@php
    $cover = $snapshot['cover'] ?? [];
    $traffic = $snapshot['traffic'] ?? null;
    $positions = $snapshot['positions'] ?? null;
    $conversions = $snapshot['conversions'] ?? null;
    $direct = $snapshot['direct'] ?? null;
    $ecommerce = $snapshot['ecommerce'] ?? null;
    $calls = $snapshot['calls'] ?? null;
    $scorecard = $snapshot['scorecard'] ?? [];
    $insights = $snapshot['insights'] ?? [];
    $recommendations = $snapshot['recommendations'] ?? [];
    $contractType = \App\SeoReports\SeoReportContract::typeFromSnapshot(is_array($snapshot) ? $snapshot : []);
    $contractTraffic = $contractType === \App\SeoReports\SeoReportContract::TYPE_TRAFFIC && is_array($snapshot['contract']['traffic'] ?? null)
        ? $snapshot['contract']['traffic'] : null;
    $contractWorkLog = $contractType === \App\SeoReports\SeoReportContract::TYPE_HOURS && is_array($snapshot['contract']['work_log'] ?? null)
        ? $snapshot['contract']['work_log'] : [];
    $billing = $contractType === \App\SeoReports\SeoReportContract::TYPE_POSITIONS && is_array($positions['billing'] ?? null)
        ? $positions['billing'] : null;
    $trafficLead = \App\SeoReports\SeoReportClientCopy::trafficLead(is_array($traffic) ? $traffic : null);
@endphp

<div class="cover">
    @if(!empty($cover['agency']['logo_url']))
        <img class="logo" src="{{ $cover['agency']['logo_url'] }}" alt="">
    @endif
    <h1>{{ $cover['title'] ?? ('SEO-отчёт · ' . $project->domain) }}</h1>
    <p class="meta">
        <strong>{{ $project->domain }}</strong>
        @if(!empty($cover['period_label']))
            · {{ $cover['period_label'] }}
        @endif
        @if(!empty($cover['compare_label']))
            · сравнение: {{ $cover['compare_label'] }}
        @endif
        · данные на {{ $generatedAt }}
    </p>
    @if(!empty($cover['agency']['name']) || !empty($cover['manager']['name']))
        <div class="agency">
            @if(!empty($cover['agency']['name'])){{ $cover['agency']['name'] }}@endif
            @if(!empty($cover['manager']['name']))
                · менеджер: {{ $cover['manager']['name'] }}
                @if(!empty($cover['manager']['phone'])) {{ $cover['manager']['phone'] }}@endif
            @endif
        </div>
    @endif
    <div class="chip">SEO-отчёт Titlo</div>
</div>

@if(!empty($scorecard))
    <table class="kpis">
        <tr>
            @foreach(array_slice($scorecard, 0, 4) as $card)
                <td>
                    <div class="kpi-label">{{ $card['label'] }}</div>
                    <div class="kpi-value">{{ $card['value'] }}</div>
                    @if(!empty($card['delta']))
                        <div class="kpi-delta">{{ $card['delta'] }}</div>
                    @endif
                </td>
            @endforeach
        </tr>
    </table>
@endif

@if($report->summary_text || !empty($insights))
    <div class="section">
        <h2>Резюме и выводы</h2>
        @if($report->summary_text)
            <div class="prose">{{ \App\SeoReports\SeoReportMetrikaLabels::localizeText((string) $report->summary_text) }}</div>
        @else
            <ul class="bullets">
                @foreach($insights as $b)
                    <li>{{ \App\SeoReports\SeoReportMetrikaLabels::localizeText((string) $b) }}</li>
                @endforeach
            </ul>
        @endif
    </div>
@endif

@if(is_array($contractTraffic))
    @php
        $tb = $contractTraffic;
        $tbRateDec = fmod((float) ($tb['rate'] ?? 0), 1.0) > 0 ? 2 : 0;
        $tbReason = [
            'rate' => __('SEO report traffic reason rate'),
            'min' => __('SEO report traffic reason min'),
            'max' => __('SEO report traffic reason max'),
        ][$tb['reason'] ?? 'rate'] ?? '';
    @endphp
    <div class="section">
        <h2>{{ \App\SeoReports\SeoReportContract::sectionTitle($contractType) }}</h2>
        <p class="lead">{{ __('SEO report traffic pay rule') }}</p>
        <table class="data">
            <tr><td>{{ __('SEO report search visitors metrika') }}</td><td>{{ $fmt($tb['search_users'] ?? 0) }}</td></tr>
            <tr><td>{{ __('SEO report traffic baseline') }}</td><td>{{ $fmt($tb['baseline'] ?? 0) }}</td></tr>
            <tr><td>{{ __('SEO report counted search visitors') }}</td><td><strong>{{ $fmt($tb['counted'] ?? 0) }}</strong></td></tr>
            <tr><td>{{ __('SEO report traffic rate') }}</td><td>{{ $fmt($tb['rate'] ?? 0, $tbRateDec) }} ₽</td></tr>
            <tr><td>{{ __('SEO report traffic amount') }}</td><td>{{ $fmt($tb['amount'] ?? 0) }} ₽</td></tr>
            @if((float) ($tb['min'] ?? 0) > 0)
                <tr><td>{{ __('SEO report traffic min') }}</td><td>{{ $fmt($tb['min']) }} ₽</td></tr>
            @endif
            @if((float) ($tb['max'] ?? 0) > 0)
                <tr><td>{{ __('SEO report traffic max') }}</td><td>{{ $fmt($tb['max']) }} ₽</td></tr>
            @endif
            <tr><td><strong>{{ __('SEO report traffic pay due') }}</strong></td><td><strong>{{ $fmt($tb['pay'] ?? 0) }} ₽</strong></td></tr>
        </table>
        <p class="lead">{{ $tbReason }}</p>
    </div>
@endif

@if($contractWorkLog !== [])
    <div class="section section--flow">
        <h2>{{ \App\SeoReports\SeoReportContract::sectionTitle($contractType) }}</h2>
        <table class="data work-log">
            <thead>
            <tr>
                <th style="width: 4%;">№</th>
                <th style="width: 20%;">{{ __('SEO report work log task') }}</th>
                <th style="width: 10%;">{{ __('SEO report work log date') }}</th>
                <th style="width: 11%;">{{ __('Status') }}</th>
                <th style="width: 11%;">{{ __('SEO report work log assignee') }}</th>
                <th style="width: 24%;">{{ __('SEO report work log specialist comment') }}</th>
                <th style="width: 8%;">{{ __('SEO report work log needs approval') }}</th>
                <th style="width: 12%;">{{ __('SEO report work log client comment') }}</th>
            </tr>
            </thead>
            @foreach($contractWorkLog as $row)
                <tr>
                    <td>{{ $row['n'] ?? '' }}</td>
                    <td>{{ $row['title'] ?? '' }}</td>
                    <td>{{ !empty($row['date']) ? \Carbon\Carbon::parse($row['date'])->format('d.m.Y') : '—' }}</td>
                    <td>{{ $row['status_label'] ?? '' }}</td>
                    <td>{{ $row['assignee'] ?? '—' }}</td>
                    <td>{!! !empty($row['specialist_comment']) ? nl2br(e($row['specialist_comment'])) : '—' !!}</td>
                    <td>{{ !empty($row['needs_client_approval']) ? __('Yes') : __('No') }}</td>
                    <td>{!! !empty($row['client_comment']) ? nl2br(e($row['client_comment'])) : '—' !!}</td>
                </tr>
            @endforeach
        </table>
    </div>
@endif

@if(is_array($billing))
    @php
        $billBudget = (float) ($billing['budget'] ?? 0);
        $billPaid = (float) ($billing['paid'] ?? 0);
        $billPct = $billBudget > 0 ? min(100, round(100 * $billPaid / $billBudget)) : 0;
        $billWords = max(1, (int) ($billing['words'] ?? 0));
        $billTop = (int) ($billing['top10_now'] ?? 0);
        $billTopPct = round(100 * $billTop / $billWords, 1);
        $billEngine = trim(($billing['engine'] ?? '') === 'yandex' ? 'Яндекса' : (string) ($billing['engine'] ?? ''));
        $billRegion = trim((string) ($billing['region'] ?? ''));
    @endphp
    <div class="section">
        <h2>Оплата за ТОП-10</h2>
        <p class="lead">
            {{ __('TOP-10 payment rule', [
                'engine' => $billEngine !== '' ? $billEngine : __('search engine'),
                'region' => $billRegion !== '' ? $billRegion : __('the selected region'),
            ]) }}
            <strong>{{ $fmt($billBudget) }} ₽</strong>.
        </p>
        <table class="pay-grid">
            <tr>
                <td>
                    <div class="pay-label">{{ __('TOP-10 payment for period') }}</div>
                    <div class="pay-value">{{ $fmt($billPaid) }} ₽</div>
                    <table class="bar"><tr>
                        <td class="bar-fill" style="width: {{ max(1, $billPct) }}%;"></td>
                        <td class="bar-empty" style="width: {{ max(0, 100 - $billPct) }}%;"></td>
                    </tr></table>
                    <div class="pay-meta">{{ $fmt($billPct) }}% {{ __('of month limit') }}</div>
                </td>
                <td>
                    <div class="pay-label">{{ __('Queries in TOP-10 now') }}</div>
                    <div class="pay-value">{{ $fmt($billTop) }} из {{ $fmt($billing['words'] ?? 0) }}</div>
                    <table class="bar"><tr>
                        <td class="bar-fill" style="width: {{ max(1, min(100, $billTopPct)) }}%;"></td>
                        <td class="bar-empty" style="width: {{ max(0, 100 - min(100, $billTopPct)) }}%;"></td>
                    </tr></table>
                    <div class="pay-meta">{{ $fmt($billTopPct, 1) }}% · {{ __('Payment now') }} — {{ $fmt($billing['now_pay'] ?? 0) }} ₽ {{ __('per day') }}</div>
                </td>
            </tr>
        </table>
        <table class="kpis">
            <tr>
                <td>
                    <div class="kpi-label">{{ __('Days in TOP-10') }}</div>
                    <div class="kpi-value">{{ $fmt($billing['days10'] ?? 0) }}</div>
                </td>
                <td>
                    <div class="kpi-label">{{ __('Average per day') }}</div>
                    <div class="kpi-value">{{ $fmt($billing['avg_day'] ?? 0) }} ₽</div>
                </td>
                <td>
                    <div class="kpi-label">{{ __('Month limit') }}</div>
                    <div class="kpi-value">{{ $fmt($billBudget) }} ₽</div>
                </td>
            </tr>
        </table>
    </div>
@endif

@if(is_array($positions))
    <div class="section">
        <h2>Позиции</h2>
        @php $sum = $positions['summary'] ?? []; $dyn = $positions['dynamics'] ?? []; @endphp
        <table class="kpis">
            <tr>
                @foreach(['top3' => 'ТОП-3', 'top10' => 'ТОП-10', 'top100' => 'ТОП-100'] as $k => $label)
                    <td>
                        <div class="kpi-label">{{ $label }}</div>
                        <div class="kpi-value">{{ $sum[$k] ?? '—' }}</div>
                    </td>
                @endforeach
                <td>
                    <div class="kpi-label">Динамика</div>
                    <div class="kpi-value"><span class="up">↑{{ (int) ($dyn['improved'] ?? 0) }}</span> <span class="down">↓{{ (int) ($dyn['worsened'] ?? 0) }}</span></div>
                </td>
            </tr>
        </table>

        @if(!empty($positions['phrases']['improved']))
            <h3>Рост позиций</h3>
            <table class="data">
                <thead><tr><th>Запрос</th><th>Было</th><th>Стало</th><th>URL</th></tr></thead>
                <tbody>
                @foreach(array_slice($positions['phrases']['improved'], 0, 12) as $row)
                    <tr>
                        <td>{{ $row['query'] }}</td>
                        <td>{{ $row['pos_from'] }}</td>
                        <td class="up">{{ $row['pos_to'] }}</td>
                        <td>{!! $pdfLanding($row['url'] ?? null) !!}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if(!empty($positions['phrases']['worsened']))
            <h3>Падение позиций</h3>
            <table class="data">
                <thead><tr><th>Запрос</th><th>Было</th><th>Стало</th></tr></thead>
                <tbody>
                @foreach(array_slice($positions['phrases']['worsened'], 0, 12) as $row)
                    <tr>
                        <td>{{ $row['query'] }}</td>
                        <td>{{ $row['pos_from'] }}</td>
                        <td class="down">{{ $row['pos_to'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endif

@if(is_array($traffic))
    <div class="section">
        <h2>Трафик</h2>
        @if(!empty($traffic['exclude_direct']))
            <div class="note">
                <strong>{{ __('Direct visits are excluded from traffic stats') }}</strong>
                {{ __('Direct visits exclusion hint') }}
            </div>
        @endif
        @if($trafficLead)
            <p class="lead">{{ $trafficLead }}</p>
        @endif
        <table class="kpis">
            <tr>
                @foreach(['users' => 'Посетители', 'visits' => (!empty($traffic['exclude_direct']) ? 'Визиты без прямых' : 'Визиты'), 'pageviews' => 'Просмотры', 'bounce_rate' => 'Отказы'] as $metric => $label)
                    @php $kpi = $traffic['kpis'][$metric] ?? null; @endphp
                    <td>
                        <div class="kpi-label">{{ $label }}</div>
                        <div class="kpi-value">
                            @if($kpi && $kpi['value'] !== null)
                                {{ $metric === 'bounce_rate' ? $fmt($kpi['value'], 1) . '%' : $fmt($kpi['value']) }}
                            @else
                                —
                            @endif
                        </div>
                        @if($kpi && ($kpi['delta_pct'] ?? null) !== null)
                            <div class="kpi-delta {{ $deltaClass($kpi['delta_pct']) }}">{{ $deltaText($kpi['delta_pct']) }}</div>
                        @endif
                    </td>
                @endforeach
            </tr>
        </table>

        @if(!empty($traffic['channels']))
            <h3>Каналы</h3>
            <table class="data">
                <thead><tr><th>Канал</th><th>Визиты</th><th>Отказы</th><th>Глубина</th></tr></thead>
                <tbody>
                @foreach(array_slice($traffic['channels'], 0, 12) as $row)
                    <tr>
                        <td>{{ \App\SeoReports\SeoReportMetrikaLabels::label($row['name'] ?? '', $row['id'] ?? null) }}</td>
                        <td>{{ $fmt($row['visits'] ?? 0) }}</td>
                        <td>{{ $fmt($row['bounce_rate'] ?? 0, 1) }}%</td>
                        <td>{{ $fmt($row['page_depth'] ?? 0, 2) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if(!empty($traffic['search']['engines']))
            <h3>Поисковые системы</h3>
            <table class="data">
                <thead><tr><th>ПС</th><th>Визиты</th><th>Δ</th></tr></thead>
                <tbody>
                @foreach($traffic['search']['engines'] as $row)
                    <tr>
                        <td>{{ $row['name'] }}</td>
                        <td>{{ $fmt($row['visits'] ?? 0) }}</td>
                        <td class="{{ $deltaClass($row['visits_delta_pct'] ?? null) }}">
                            {{ ($row['visits_delta_pct'] ?? null) !== null ? $deltaText($row['visits_delta_pct']) : '—' }}
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if(!empty($traffic['landings']))
            <h3>Страницы входа</h3>
            <table class="data">
                <thead><tr><th>Страница</th><th>Визиты</th><th>Δ</th></tr></thead>
                <tbody>
                @foreach(array_slice($traffic['landings'], 0, 15) as $row)
                    <tr>
                        <td>{!! $pdfLanding($row['name'] ?? null) !!}</td>
                        <td>{{ $fmt($row['visits'] ?? 0) }}</td>
                        <td class="{{ $deltaClass($row['visits_delta_pct'] ?? null) }}">
                            {{ ($row['visits_delta_pct'] ?? null) !== null ? $deltaText($row['visits_delta_pct']) : '—' }}
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if(!empty($traffic['devices']))
            <h3>Устройства</h3>
            <table class="data">
                <thead><tr><th>Устройство</th><th>Визиты</th></tr></thead>
                <tbody>
                @foreach(array_slice($traffic['devices'], 0, 8) as $row)
                    <tr><td>{{ $row['name'] }}</td><td>{{ $fmt($row['visits'] ?? 0) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if(!empty($traffic['geo']))
            <h3>География</h3>
            <table class="data">
                <thead><tr><th>Регион</th><th>Визиты</th></tr></thead>
                <tbody>
                @foreach(array_slice($traffic['geo'], 0, 10) as $row)
                    <tr><td>{{ $row['name'] }}</td><td>{{ $fmt($row['visits'] ?? 0) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endif

@if(is_array($conversions) && !empty($conversions['goals']))
    <div class="section">
        <h2>Конверсии</h2>
        <table class="data">
            <thead><tr><th>Цель</th><th>Достижения</th><th>Конверсия %</th><th>Δ</th></tr></thead>
            <tbody>
            @foreach($conversions['goals'] as $goal)
                <tr>
                    <td>{{ $goal['name'] ?? '—' }}</td>
                    <td>{{ isset($goal['reaches']['value']) ? $fmt($goal['reaches']['value']) : '—' }}</td>
                    <td>{{ isset($goal['conversion_rate']['value']) ? $fmt($goal['conversion_rate']['value'], 2) . '%' : '—' }}</td>
                    <td class="{{ $deltaClass($goal['reaches']['delta_pct'] ?? null) }}">
                        {{ ($goal['reaches']['delta_pct'] ?? null) !== null ? $deltaText($goal['reaches']['delta_pct']) : '—' }}
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

@if(is_array($direct) && (!empty($direct['landings']) || !empty($direct['fix'])))
    <div class="section">
        <h2>Реклама</h2>
        @if(!empty($direct['note']))<p class="lead">{{ $direct['note'] }}</p>@endif
        @if(!empty($direct['landings']))
            <table class="data">
                <thead><tr><th>URL</th><th>Визиты</th></tr></thead>
                <tbody>
                @foreach(array_slice($direct['landings'], 0, 12) as $row)
                    <tr><td>{!! $pdfLanding($row['name'] ?? null) !!}</td><td>{{ $fmt($row['visits'] ?? 0) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
        @if(!empty($direct['fix']))
            <ul class="bullets">@foreach($direct['fix'] as $h)<li>{{ $h }}</li>@endforeach</ul>
        @endif
    </div>
@endif

@if(is_array($ecommerce) && !empty($ecommerce['available']))
    <div class="section">
        <h2>Электронная коммерция</h2>
        <table class="kpis">
            <tr>
                <td><div class="kpi-label">Покупки</div><div class="kpi-value">{{ $fmt($ecommerce['purchases'] ?? 0) }}</div></td>
                <td><div class="kpi-label">Доход</div><div class="kpi-value">{{ $fmt($ecommerce['revenue'] ?? 0, 2) }}</div></td>
                <td><div class="kpi-label">CR</div><div class="kpi-value">{{ $fmt($ecommerce['cr'] ?? 0, 2) }}%</div></td>
                <td><div class="kpi-label">Средний чек</div><div class="kpi-value">{{ $fmt($ecommerce['aov'] ?? 0, 2) }}</div></td>
            </tr>
        </table>
    </div>
@endif

@if(is_array($calls))
    <div class="section">
        <h2>Звонки</h2>
        <table class="kpis">
            <tr>
                <td><div class="kpi-label">Всего</div><div class="kpi-value">{{ $fmt($calls['total'] ?? 0) }}</div></td>
                <td><div class="kpi-label">Первичные</div><div class="kpi-value">{{ $fmt($calls['first'] ?? 0) }}</div></td>
                <td><div class="kpi-label">Пропущенные</div><div class="kpi-value">{{ $fmt($calls['missed'] ?? 0) }}</div></td>
            </tr>
        </table>
    </div>
@endif

@php
    $workDoneItems = is_array($snapshot['work_done']['from_checklist'] ?? null) ? $snapshot['work_done']['from_checklist'] : [];
    $workPlanItems = is_array($snapshot['work_plan']['from_checklist'] ?? null) ? $snapshot['work_plan']['from_checklist'] : [];
@endphp

@if($workDoneItems !== [] || $report->work_done_text)
    <div class="section">
        <h2>Выполненные работы</h2>
        @if($workDoneItems !== [])
            <ul class="bullets">
                @foreach($workDoneItems as $item)
                    <li>
                        <strong>{{ $item['title'] ?? '—' }}</strong>
                        @if(!empty($item['client_help']))
                            <div class="lead" style="margin:2px 0 0;">{{ $item['client_help'] }}</div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if($report->work_done_text)
            <div class="prose">{{ $report->work_done_text }}</div>
        @endif
    </div>
@endif

@if($workPlanItems !== [] || $report->work_plan_text)
    <div class="section">
        <h2>Задачи по Плану следующие</h2>
        @if($workPlanItems !== [])
            <ul class="bullets">
                @foreach($workPlanItems as $item)
                    <li>
                        <strong>{{ $item['title'] ?? '—' }}</strong>
                        @if(!empty($item['client_help']))
                            <div class="lead" style="margin:2px 0 0;">{{ $item['client_help'] }}</div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if($report->work_plan_text)
            <div class="prose">{{ $report->work_plan_text }}</div>
        @endif
    </div>
@endif

@if(!empty($snapshot['titlo_audit']))
    @php
        $audit = $snapshot['titlo_audit'];
        $b = is_array($audit['buckets'] ?? null) ? $audit['buckets'] : [];
        $topIssues = is_array($audit['top_issues'] ?? null) ? array_slice($audit['top_issues'], 0, 10) : [];
        $auditLead = \App\SeoReports\SeoReportClientCopy::auditLead(is_array($audit) ? $audit : []);
        $auditFinished = \App\SeoReports\SeoReportClientCopy::auditFinishedLabel(is_array($audit) ? $audit : []);
    @endphp
    <div class="section">
        <h2>Аудит сайта</h2>
        @if($auditLead !== '')
            <p class="lead">{{ $auditLead }}</p>
        @endif
        @if(\App\SeoReports\SeoReportClientCopy::auditTasksInPlan($workPlanItems))
            <p class="lead">{{ \App\SeoReports\SeoReportClientCopy::auditPlanNote() }}</p>
        @endif
        @if($auditFinished)
            <p class="meta">Проверка завершена: {{ $auditFinished }}</p>
        @endif
        <table class="kpis">
            <tr>
                <td><div class="kpi-label">Страниц</div><div class="kpi-value">{{ $fmt($audit['pages_fetched'] ?? 0) }}</div></td>
                <td><div class="kpi-label">Грубые</div><div class="kpi-value">{{ $fmt($b['critical'] ?? 0) }}</div></td>
                <td><div class="kpi-label">Прочие</div><div class="kpi-value">{{ $fmt($b['other'] ?? 0) }}</div></td>
                <td><div class="kpi-label">Предупреждения</div><div class="kpi-value">{{ $fmt($b['warning'] ?? 0) }}</div></td>
            </tr>
        </table>
        @if($topIssues !== [])
            <h3>Что чинить в первую очередь</h3>
            <table class="data">
                <thead><tr><th>Проблема</th><th>Важность</th><th>Кол-во</th></tr></thead>
                <tbody>
                @foreach($topIssues as $issue)
                    <tr>
                        <td>{{ $issue['title'] ?? $issue['code'] ?? '—' }}</td>
                        <td>{{ $issue['severity_label'] ?? ($issue['severity'] ?? '') }}</td>
                        <td>{{ $fmt($issue['count'] ?? 0) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endif

@if(!empty($snapshot['titlo_uptime']))
    @php $u = $snapshot['titlo_uptime']; @endphp
    <div class="section">
        <h2>Доступность сайта</h2>
        <table class="kpis">
            <tr>
                <td>
                    <div class="kpi-label">Доступность</div>
                    <div class="kpi-value">{{ ($u['uptime_percent'] ?? null) !== null ? $fmt($u['uptime_percent'], 1) . '%' : '—' }}</div>
                </td>
                <td>
                    <div class="kpi-label">Домен, дней</div>
                    <div class="kpi-value">{{ $u['domain_days_left'] !== null ? $fmt($u['domain_days_left']) : '—' }}</div>
                </td>
            </tr>
        </table>
        <p class="lead">{{ __('Uptime below 92 hint') }}</p>
    </div>
@endif

@if(!empty($recommendations))
    <div class="section">
        <h2>Рекомендации</h2>
        <ul class="bullets">
            @foreach($recommendations as $r)
                <li><strong>{{ $r['priority'] ?? 'P3' }}</strong> — {{ $r['text'] ?? '' }}</li>
            @endforeach
        </ul>
    </div>
@endif

@php
    $auditPageGroups = $report->include_audit_pages
        ? \App\Services\SeoReports\SeoReportAuditPages::groups([$workDoneItems, $workPlanItems], \App\Services\SeoReports\SeoReportAuditPages::URLS_LIMIT_PDF)
        : [];
@endphp
@if($auditPageGroups !== [])
    <div class="section">
        <h2>Страницы по задачам аудита</h2>
        @foreach($auditPageGroups as $g)
            <h3>{{ $g['title'] }}</h3>
            <ul class="bullets">
                @foreach($g['urls'] as $u)
                    <li>{{ $u }}</li>
                @endforeach
            </ul>
            @if($g['total'] > count($g['urls']))
                <p class="meta">… полный список — в Excel-файле пакета</p>
            @endif
        @endforeach
    </div>
@endif

<div class="footer">SEO-отчёт Titlo · {{ $project->domain }} · {{ $generatedAt }}</div>
</body>
</html>
