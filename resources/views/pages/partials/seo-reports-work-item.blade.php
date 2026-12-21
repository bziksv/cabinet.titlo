{{--
  Пункт «Выполненные работы» / «Задачи по Плану»: короткое название + пояснение для клиента.
  @param array $item
--}}
@php
    $title = trim((string) ($item['title'] ?? ''));
    $help = trim((string) ($item['client_help'] ?? ''));
@endphp
<li class="cabinet-sr-plan__item{{ $help !== '' ? ' has-help' : '' }}">
    <div class="cabinet-sr-plan__title">{{ $title !== '' ? $title : '—' }}</div>
    @if($help !== '')
        <div class="cabinet-sr-plan__help">{{ $help }}</div>
    @endif
</li>
