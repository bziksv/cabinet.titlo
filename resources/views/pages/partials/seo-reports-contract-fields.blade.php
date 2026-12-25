@php
    $contract = \App\SeoReports\SeoReportContract::fromSettings(is_array($settings ?? null) ? $settings : []);
    $contractType = \App\SeoReports\SeoReportContract::normalizeType(old('contract_type', $contract['type']));
    $terms = $contract['traffic'];
    $numIn = static function ($v, int $decimals = 0): string {
        $v = (float) $v;
        if ($v <= 0) {
            return '';
        }
        $decimals = fmod($v, 1.0) > 0 ? max($decimals, 2) : 0;

        return number_format($v, $decimals, ',', ' ');
    };
    $idPrefix = $idPrefix ?? 'srContract';
@endphp
<div class="cabinet-sr-contract" data-sr-contract>
    <label class="form-label mb-1">{{ __('SEO report contract type') }}</label>
    <div class="cabinet-sr-contract__types">
        @foreach(\App\SeoReports\SeoReportContract::TYPES as $type)
            <label class="cabinet-sr-toggle-row">
                <input type="radio" name="contract_type" value="{{ $type }}"
                       data-sr-contract-type
                       @if($contractType === $type) checked @endif>
                <span>
                    <strong>{{ \App\SeoReports\SeoReportContract::typeLabel($type) }}</strong>
                    <small class="d-block text-secondary">{{ \App\SeoReports\SeoReportContract::typeHint($type) }}</small>
                </span>
            </label>
        @endforeach
    </div>

    <div class="cabinet-sr-contract__terms" data-sr-contract-panel="traffic" @if($contractType !== 'traffic') hidden @endif>
        <div class="row g-2">
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="{{ $idPrefix }}Baseline">{{ __('SEO report traffic baseline') }}</label>
                <input type="text" inputmode="numeric" class="form-control form-control-sm sa-num-space"
                       id="{{ $idPrefix }}Baseline" name="contract_traffic_baseline"
                       value="{{ old('contract_traffic_baseline', $numIn($terms['baseline'])) }}" placeholder="0">
            </div>
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="{{ $idPrefix }}Rate">{{ __('SEO report traffic rate') }}, ₽</label>
                <input type="text" inputmode="decimal" class="form-control form-control-sm sa-num-space"
                       id="{{ $idPrefix }}Rate" name="contract_traffic_rate" data-sr-decimal
                       value="{{ old('contract_traffic_rate', $numIn($terms['rate'])) }}" placeholder="10">
            </div>
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="{{ $idPrefix }}Min">{{ __('SEO report traffic min') }}, ₽</label>
                <input type="text" inputmode="numeric" class="form-control form-control-sm sa-num-space"
                       id="{{ $idPrefix }}Min" name="contract_traffic_min"
                       value="{{ old('contract_traffic_min', $numIn($terms['min'])) }}" placeholder="{{ __('SEO report no limit') }}">
            </div>
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="{{ $idPrefix }}Max">{{ __('SEO report traffic max') }}, ₽</label>
                <input type="text" inputmode="numeric" class="form-control form-control-sm sa-num-space"
                       id="{{ $idPrefix }}Max" name="contract_traffic_max"
                       value="{{ old('contract_traffic_max', $numIn($terms['max'])) }}" placeholder="{{ __('SEO report no limit') }}">
            </div>
        </div>
        <div class="form-text">{{ __('SEO report traffic terms hint') }}</div>
    </div>

    <div class="form-text" data-sr-contract-panel="positions" @if($contractType !== 'positions') hidden @endif>
        {{ __('SEO report positions terms hint') }}
    </div>
    <div class="form-text" data-sr-contract-panel="hours" @if($contractType !== 'hours') hidden @endif>
        {{ __('SEO report hours terms hint') }}
    </div>
</div>

    <script>
        (function () {
            function groupDigits(raw, allowDecimal) {
                var s = String(raw || '').replace(/[\s\u00A0\u202F]/g, '').replace('.', ',');
                var parts = s.split(',');
                var intPart = parts[0].replace(/\D/g, '');
                var out = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
                if (allowDecimal && parts.length > 1) {
                    out += ',' + parts.slice(1).join('').replace(/\D/g, '').slice(0, 2);
                }
                return out;
            }
            document.addEventListener('input', function (e) {
                var el = e.target;
                if (!el.matches || !el.matches('[data-sr-contract] .sa-num-space')) return;
                el.value = groupDigits(el.value, el.hasAttribute('data-sr-decimal'));
            });
            document.addEventListener('change', function (e) {
                var el = e.target;
                if (!el.matches || !el.matches('[data-sr-contract-type]')) return;
                var box = el.closest('[data-sr-contract]');
                box.querySelectorAll('[data-sr-contract-panel]').forEach(function (panel) {
                    panel.hidden = panel.getAttribute('data-sr-contract-panel') !== el.value;
                });
                box.dispatchEvent(new CustomEvent('sr:contract-type', { bubbles: true, detail: { type: el.value } }));
            });
        })();
    </script>
