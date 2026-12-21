@php
    $active = $active ?? 'module';
    $canSa = auth()->check() && auth()->user()->can('Site audit');
    $canSaAdmin = $canSa && auth()->user()->hasAnyRole(['Super Admin', 'admin']);
@endphp
@if($canSa)
    <div class="card shadow-sm cabinet-sa-nav-card mb-3">
        <div class="card-header p-0 border-bottom-0">
            <ul class="nav nav-pills p-2 cabinet-sa-module-nav mb-0 flex-wrap">
                <li class="nav-item">
                    <a href="{{ route('pages.site-audit') }}"
                       class="nav-link{{ $active === 'module' ? ' active' : '' }}">Аудит сайта</a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('pages.site-audit.copy') }}"
                       class="nav-link{{ $active === 'copy' ? ' active' : '' }}">Названия и подсказки</a>
                </li>
                @if($canSaAdmin)
                    <li class="nav-item">
                        <a href="{{ route('pages.site-audit.admin') }}"
                           class="nav-link{{ $active === 'admin' ? ' active' : '' }}">{{ __('Module administration') }}</a>
                    </li>
                @endif
            </ul>
        </div>
    </div>
@endif
