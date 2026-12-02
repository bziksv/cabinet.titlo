(function () {
    'use strict';
    function update(select) {
        var form = select.closest('form');
        if (!form) return;
        var monthly = select.value === 'monthly';
        var weekday = form.querySelector('[data-sa-weekday]');
        var monthDay = form.querySelector('[data-sa-month-day]');
        var hint = form.querySelector('[data-sa-month-hint]');
        if (hint) hint.hidden = !monthly;
        if (weekday) weekday.hidden = monthly;
        if (monthDay) monthDay.hidden = !monthly;
    }
    function initDaySelects(root) {
        if (!window.jQuery || !window.jQuery.fn.select2) return;
        window.jQuery(root).find('[data-sa-month-day] select, [data-sa-settings-section="team"] select').each(function () {
            var select = window.jQuery(this);
            if (!select.data('select2')) select.select2({ theme: 'bootstrap4', width: '100%' });
        });
    }
    document.addEventListener('toggle', function (event) {
        if (event.target.open) initDaySelects(event.target);
    }, true);
    document.querySelectorAll('details[open]').forEach(initDaySelects);
    document.addEventListener('change', function (event) {
        if (event.target.matches('[data-sa-frequency]')) update(event.target);
    });
    document.querySelectorAll('[data-sa-frequency]').forEach(update);

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches('[data-sa-settings-form]')) return;
        event.preventDefault();
        if (form.dataset.saving === '1') return;
        if (!form.querySelector('[data-sa-settings-save]')) return;
        if (!form.reportValidity()) return;
        var button = form.querySelector('[data-sa-settings-save]');
        var status = form.querySelector('[data-sa-settings-status]');
        var data = new FormData(form);
        var controls = Array.prototype.slice.call(form.querySelectorAll('input, select, textarea, button'));
        var disabledBefore = controls.map(function (control) { return control.disabled; });
        form.querySelectorAll('input[type="checkbox"][name$="[enabled]"]').forEach(function (input) {
            data.set(input.name, input.checked ? '1' : '0');
        });
        form.querySelectorAll('.sa-num-space[name]').forEach(function (input) {
            data.set(input.name, input.value.replace(/[\s\u00a0\u202f]/g, ''));
        });
        controls.forEach(function (control) { control.disabled = true; });
        form.dataset.saving = '1';
        button.disabled = true;
        button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Сохраняем…';
        status.className = 'small text-secondary';
        status.textContent = '';
        form.setAttribute('aria-busy', 'true');
        fetch(form.action, {
            method: 'POST', body: data, credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            return response.json().catch(function () {
                throw new Error(response.status === 419 ? 'Сессия истекла. Обновите страницу перед сохранением.' : 'Не удалось сохранить настройки. Повторите попытку.');
            }).then(function (result) {
                if (!response.ok || result.ok === false) {
                    var errors = result.errors ? Object.keys(result.errors).map(function (key) { return result.errors[key].join(' '); }).join(' ') : '';
                    throw new Error(errors || result.message || result.error || 'Не удалось сохранить настройки.');
                }
                return result;
            });
        }).then(function (result) {
            var card = form.closest('[data-sa-project-card]');
            var next = form.querySelector('[data-sa-settings-next]');
            if (next) {
                next.hidden = !result.schedule_enabled || !result.next_run_at;
                next.textContent = result.next_run_at ? 'след. ' + result.next_run_at + ' МСК' : '';
            }
            var chips = card && card.querySelector('[data-sa-settings-chips]');
            if (chips) {
                chips.textContent = '';
                var teamChip = document.createElement('span');
                teamChip.className = 'cabinet-sa-chip' + (result.team_title ? '' : ' cabinet-sa-chip--muted');
                teamChip.textContent = result.team_title || 'без команды';
                chips.appendChild(teamChip);
                var autoChip = document.createElement('span');
                autoChip.className = 'cabinet-sa-chip ' + (result.schedule_enabled ? 'cabinet-sa-chip--on' : 'cabinet-sa-chip--muted');
                autoChip.textContent = result.schedule_enabled && result.next_run_at ? 'авто ' + result.next_run_at.replace(/\.\d{4}(?= )/, '') : 'авто выкл';
                chips.appendChild(autoChip);
            }
            status.className = 'small text-success';
            status.textContent = result.message || 'Настройки сохранены';
            form.dispatchEvent(new CustomEvent('sa:settings-saved', { bubbles: true, detail: result }));
        }).catch(function (error) {
            status.className = 'small text-danger';
            status.textContent = error.message || 'Ошибка соединения. Повторите попытку.';
        }).finally(function () {
            form.dataset.saving = '0';
            form.removeAttribute('aria-busy');
            controls.forEach(function (control, index) { control.disabled = disabledBefore[index]; });
            if (window.jQuery) window.jQuery(form).find('select').trigger('change.select2');
            button.disabled = false;
            button.textContent = 'Сохранить настройки';
        });
    });
}());
