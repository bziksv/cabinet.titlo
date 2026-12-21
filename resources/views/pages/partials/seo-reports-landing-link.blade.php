{{--
  Кликабельная посадочная / URL в таблице отчёта.
  @param string|null $value  Текст (путь или полный URL)
  @param string|null $domain Домен проекта (для путей вида /services)
  @param string|null $empty  Заглушка, по умолчанию —
  @param bool $preferPath    Только путь/URL (когда рядом уже есть колонка Title)
--}}
@php
    $value = isset($value) ? trim((string) $value) : '';
    $empty = $empty ?? '—';
    $preferPath = !empty($preferPath);
    $titles = isset($landingTitles) && is_array($landingTitles) ? $landingTitles : [];
    $pageTitle = $preferPath
        ? null
        : \App\SeoReports\SeoReportLandingTitles::titleFor($value !== '' ? $value : null, $titles);
    $pathLabel = $value;
    if ($value !== '' && preg_match('#^https?://#i', $value) === 1) {
        $pathOnly = (string) (parse_url($value, PHP_URL_PATH) ?: '/');
        $pathLabel = $pathOnly !== '' ? $pathOnly : $value;
    }
    $href = \App\SeoReports\SeoReportLandingUrl::href(
        $value !== '' ? $value : null,
        $domain ?? null
    );
    $linkText = $preferPath
        ? ($pathLabel !== '' ? $pathLabel : ($value !== '' ? $value : $href))
        : ($pageTitle ?: ($value !== '' ? $value : $href));
@endphp
@if($href)
    <a class="cabinet-sr-url__link" href="{{ $href }}" target="_blank" rel="noopener noreferrer">{{ $linkText }}</a>
    @if($pageTitle)
        <span class="cabinet-sr-url__path">{{ $pathLabel }}</span>
    @endif
@elseif($value !== '')
    {{ $preferPath ? ($pathLabel !== '' ? $pathLabel : $value) : ($pageTitle ?: $value) }}
    @if($pageTitle)
        <span class="cabinet-sr-url__path">{{ $pathLabel }}</span>
    @endif
@else
    {{ $empty }}
@endif
