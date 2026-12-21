@php
    $detail = is_array($detail ?? null) ? $detail : [];
    $days = is_array($detail['days'] ?? null) ? $detail['days'] : [];
    $rows = is_array($detail['rows'] ?? null) ? $detail['rows'] : [];
    $engineName = (($detail['engine'] ?? '') === 'yandex') ? 'Яндекс' : (string) ($detail['engine'] ?? '');
    $regionName = trim((string) ($detail['region'] ?? ''));
    $fromLabel = $days !== [] ? \Carbon\Carbon::parse($days[0])->format('d.m') : '';
    $toLabel = $days !== [] ? \Carbon\Carbon::parse($days[count($days) - 1])->format('d.m') : '';
    $billing = is_array($detail['billing'] ?? null) ? $detail['billing'] : null;
    $payload = [
        'days' => $days,
        'rows' => $rows,
        'hasRates' => !empty($detail['has_rates']),
        'domain' => (string) ($reportDomain ?? ''),
        'paid' => $billing['paid'] ?? null,
        'budget' => $billing['budget'] ?? null,
    ];
@endphp
<dialog class="cabinet-sr-pd" id="sr-pd" aria-labelledby="sr-pd-title"
        data-pd-labels='@json([
            "query" => __("Query"),
            "move" => $fromLabel . " → " . $toLabel,
            "days10" => __("Days in TOP-10"),
            "rate" => __("Daily rate"),
            "paid" => __("Accrued"),
            "page" => __("Page"),
            "empty" => __("No queries match the filter"),
            "shown" => __("Queries shown"),
            "unchanged" => __("No change"),
            "place" => __("position"),
            "of" => __("of"),
            "download" => __("positions"),
        ])'>
    <div class="cabinet-sr-pd__wrap">
        <div class="cabinet-sr-pd__top">
            <div>
                <h2 class="cabinet-sr-pd__title" id="sr-pd-title">{{ __('Position movement by query') }}</h2>
                <div class="cabinet-sr-pd__sub">
                    {{ trim($engineName . ($regionName !== '' ? ', ' . $regionName : '')) }}
                    @if($fromLabel !== '')
                        · {{ $fromLabel }}–{{ $toLabel }}
                    @endif
                    · {{ __('Site position in search results for each day') }}
                </div>
            </div>
            <button type="button" class="cabinet-sr-pd__close" data-pd-close aria-label="{{ __('Close') }}">×</button>
        </div>
        <div class="cabinet-sr-pd__bar">
            <input type="search" id="sr-pd-search" placeholder="{{ __('Find a query') }}" aria-label="{{ __('Find a query') }}">
            <select id="sr-pd-group" aria-label="{{ __('Keyword group') }}">
                <option value="">{{ __('All groups') }}</option>
            </select>
            <div class="cabinet-sr-pd__seg" id="sr-pd-seg" role="group" aria-label="{{ __('Filter by position') }}">
                <button type="button" data-f="all" class="is-on">{{ __('All') }}<b data-c="all"></b></button>
                <button type="button" data-f="in">{{ __('In TOP-10') }}<b data-c="in"></b></button>
                <button type="button" data-f="out">{{ __('Outside TOP-10') }}<b data-c="out"></b></button>
                <button type="button" data-f="up">{{ __('Grew') }}<b data-c="up"></b></button>
                <button type="button" data-f="down">{{ __('Fell') }}<b data-c="down"></b></button>
            </div>
            <button type="button" class="cabinet-sr-pd__xls" id="sr-pd-xls">{{ __('Download Excel') }}</button>
        </div>
        <div class="cabinet-sr-pd__legend">
            <span><i class="pd-c1"></i>ТОП-3</span>
            <span><i class="pd-c2"></i>ТОП-4–10</span>
            <span><i class="pd-c3"></i>ТОП-11–30</span>
            <span><i class="pd-c4"></i>{{ __('Below 30') }}</span>
            <span>{{ __('Hover a cell to see the date and position') }}</span>
        </div>
        <div class="cabinet-sr-pd__scroll"><table id="sr-pd-table"></table></div>
        <div class="cabinet-sr-pd__foot">
            <span id="sr-pd-count"></span>
            @if($billing)
                <span>{{ __('Accrued with month limit', ['limit' => number_format((float) $billing['budget'], 0, ',', ' ') . ' ₽', 'total' => number_format((float) $billing['paid'], 0, ',', ' ') . ' ₽']) }}</span>
            @endif
        </div>
    </div>
</dialog>
<div class="cabinet-sr-pd-tip" id="sr-pd-tip"></div>
<script type="application/json" id="sr-pd-data">@json($payload)</script>
