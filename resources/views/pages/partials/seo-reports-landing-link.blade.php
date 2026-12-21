{{--
  Кликабельная посадочная / URL в таблице отчёта.
  @param string|null $value  Текст (путь или полный URL)
  @param string|null $domain Домен проекта (для путей вида /services)
  @param string|null $empty  Заглушка, по умолчанию —
--}}
@php
    $value = isset($value) ? trim((string) $value) : '';
    $empty = $empty ?? '—';
    $titles = isset($landingTitles) && is_array($landingTitles) ? $landingTitles : [];
    $pageTitle = \App\SeoReports\SeoReportLandingTitles::titleFor($value !== '' ? $value : null, $titles);
    $pathLabel = $value;
    if ($value !== '' && preg_match('#^https?://#i', $value) === 1) {
        $pathOnly = (string) (parse_url($value, PHP_URL_PATH) ?: '/');
        $pathLabel = $pathOnly !== '' ? $pathOnly : $value;
    }
    $href = \App\SeoReports\SeoReportLandingUrl::href(
        $value !== '' ? $value : null,
        $domain ?? null
    );
@endphp
@if($href)
    <a class="cabinet-sr-url__link" href="{{ $href }}" target="_blank" rel="noopener noreferrer">{{ $pageTitle ?: ($value !== '' ? $value : $href) }}</a>
    @if($pageTitle)
        <span class="cabinet-sr-url__path">{{ $pathLabel }}</span>
    @endif
@elseif($value !== '')
    {{ $pageTitle ?: $value }}
    @if($pageTitle)
        <span class="cabinet-sr-url__path">{{ $pathLabel }}</span>
    @endif
@else
    {{ $empty }}
@endif
