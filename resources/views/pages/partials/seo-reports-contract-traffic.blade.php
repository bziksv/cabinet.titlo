@php
    $rateDecimals = fmod((float) ($bill["rate"] ?? 0), 1.0) > 0 ? 2 : 0;
    $reasonText = [
        'rate' => __('SEO report traffic reason rate'),
        'min' => __('SEO report traffic reason min'),
        'max' => __('SEO report traffic reason max'),
    ][$bill['reason'] ?? 'rate'] ?? '';
    $billMonth = !empty($bill['period_to'])
        ? \Carbon\Carbon::parse($bill['period_to'])->locale('ru')->translatedFormat('F Y')
        : '';
@endphp
<p class="cabinet-sr-pay-rule">{{ __('SEO report traffic pay rule') }}</p>
<div class="cabinet-sr-goals-strip--pay">
    <div class="cabinet-sr-goal-card cabinet-sr-goal-card--green">
        <div class="cabinet-sr-goal-card__label">{{ __('SEO report traffic pay due') }}@if($billMonth !== '') · {{ $billMonth }}@endif</div>
        <div class="cabinet-sr-goal-card__pct">{{ $fmtNum($bill['pay'] ?? 0) }} ₽</div>
        <div class="cabinet-sr-goal-card__why">{{ $reasonText }}</div>
    </div>
    <div class="cabinet-sr-goal-card cabinet-sr-goal-card--green">
        <div class="cabinet-sr-goal-card__label">{{ __('SEO report counted search visitors') }}</div>
        <div class="cabinet-sr-goal-card__pct">{{ $fmtNum($bill['counted'] ?? 0) }}</div>
        <div class="cabinet-sr-goal-card__meta">{{ $fmtNum($bill['counted'] ?? 0) }} × {{ $fmtNum($bill["rate"] ?? 0, $rateDecimals) }} ₽ = {{ $fmtNum($bill['amount'] ?? 0) }} ₽</div>
    </div>
</div>
<div class="table-responsive">
    <table class="cabinet-sr-data-table">
        <tbody>
        <tr><td>{{ __('SEO report search visitors metrika') }}</td><td>{{ $fmtNum($bill['search_users'] ?? 0) }}</td></tr>
        <tr><td>{{ __('SEO report traffic baseline') }}</td><td>{{ $fmtNum($bill['baseline'] ?? 0) }}</td></tr>
        <tr><td>{{ __('SEO report counted search visitors') }}</td><td><b>{{ $fmtNum($bill['counted'] ?? 0) }}</b></td></tr>
        <tr><td>{{ __('SEO report traffic rate') }}</td><td>{{ $fmtNum($bill["rate"] ?? 0, $rateDecimals) }} ₽</td></tr>
        <tr><td>{{ __('SEO report traffic amount') }}</td><td>{{ $fmtNum($bill['amount'] ?? 0) }} ₽</td></tr>
        @if((float) ($bill['min'] ?? 0) > 0)
            <tr><td>{{ __('SEO report traffic min') }}</td><td>{{ $fmtNum($bill['min']) }} ₽</td></tr>
        @endif
        @if((float) ($bill['max'] ?? 0) > 0)
            <tr><td>{{ __('SEO report traffic max') }}</td><td>{{ $fmtNum($bill['max']) }} ₽</td></tr>
        @endif
        <tr><td><b>{{ __('SEO report traffic pay due') }}</b></td><td><b>{{ $fmtNum($bill['pay'] ?? 0) }} ₽</b></td></tr>
        </tbody>
    </table>
</div>
