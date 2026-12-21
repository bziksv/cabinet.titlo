@php
    $code = (string) ($row['code'] ?? '');
    $defaultTitle = (string) ($row['default_title'] ?? $code);
    $displayTitle = trim((string) ($row['title'] ?? '')) !== '' ? (string) $row['title'] : $defaultTitle;
    $hasCustom = !empty($row['has_custom']);
    $search = mb_strtolower(trim(implode(' ', array_filter([
        $displayTitle,
        $defaultTitle,
        $code,
        $row['severity'] ?? null,
        $row['severity_label'] ?? null,
        $row['group'] ?? null,
        $row['help'] ?? null,
        $row['client_help'] ?? null,
    ]))));
@endphp
<div id="sa-copy-{{ $code }}"
     class="cabinet-sa-copy-row{{ $hasCustom ? ' is-custom' : '' }}"
     data-sa-copy-row
     data-code="{{ $code }}"
     data-default-title="{{ e($defaultTitle) }}"
     data-search="{{ e($search) }}">
    <button type="button"
            class="cabinet-sa-copy-row__head"
            data-sa-copy-toggle
            aria-expanded="false">
        <span class="cabinet-sa-copy-row__main">
            <span class="cabinet-sa-copy-row__title" data-sa-copy-compact-title>{{ $displayTitle }}</span>
            <span class="cabinet-sa-copy-row__code">{{ $code }}</span>
            <span class="cabinet-sa-copy-row__badge" data-sa-copy-custom-badge @if(!$hasCustom) hidden @endif>своё</span>
        </span>
        <span class="cabinet-sa-copy-row__chev" aria-hidden="true"></span>
    </button>
    <div class="cabinet-sa-copy-row__body">
        <form method="post"
              action="{{ route('pages.site-audit.copy.update', ['code' => $code]) }}"
              class="cabinet-sa-copy-form"
              data-ajax-form
              data-ajax-silent="0">
            @csrf
            <label class="cabinet-sa-copy-field">
                <span class="cabinet-sa-copy-field__label">Название</span>
                <input type="text"
                       name="title"
                       class="form-control form-control-sm"
                       maxlength="255"
                       value="{{ $row['title'] ?? '' }}"
                       placeholder="{{ $defaultTitle }}">
            </label>
            <label class="cabinet-sa-copy-field">
                <span class="cabinet-sa-copy-field__label">Подсказка сотруднику</span>
                <textarea name="help"
                          class="form-control form-control-sm"
                          rows="3"
                          maxlength="5000"
                          placeholder="{{ $row['default_help'] ?? '' }}">{{ $row['help'] ?? '' }}</textarea>
            </label>
            <label class="cabinet-sa-copy-field">
                <span class="cabinet-sa-copy-field__label">Подсказка для клиента</span>
                <textarea name="client_help"
                          class="form-control form-control-sm"
                          rows="2"
                          maxlength="5000"
                          placeholder="{{ $row['default_client_help'] ?? '' }}">{{ $row['client_help'] ?? '' }}</textarea>
            </label>
            <div class="cabinet-sa-copy-form__footer">
                <button type="submit" class="btn btn-sm btn-primary">Сохранить</button>
            </div>
        </form>
    </div>
</div>
