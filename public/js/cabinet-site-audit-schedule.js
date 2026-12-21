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

    // «Запустить сейчас»: проверка с настройками расписания этого сайта, сразу.
    function runSettings(card, button) {
        var form = card.querySelector('[data-sa-settings-form]');
        var field = function (name) {
            var el = form && form.querySelector('[name="schedule[' + name + ']"]');
            return el && el.value !== '' ? el.value : null;
        };
        var digits = function (value) { return String(value || '').replace(/[\s\u00a0\u202f]/g, ''); };
        return {
            crawl_speed: field('crawl_speed') || button.getAttribute('data-sa-run-speed') || 'normal',
            concurrency: digits(field('concurrency') || button.getAttribute('data-sa-run-conc') || '1'),
            pages_limit: digits(field('pages_limit') || button.getAttribute('data-sa-run-limit') || '')
        };
    }
    function formatNum(value) {
        return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    }
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-sa-run-now]');
        if (!button || button.disabled) return;
        var card = button.closest('[data-sa-project-card]');
        var status = card && card.querySelector('[data-sa-run-status]');
        var settings = runSettings(card, button);
        var domain = button.getAttribute('data-sa-run-domain') || 'сайт';
        var text = 'Запустить проверку ' + domain + ' прямо сейчас? Скорость: ' + settings.crawl_speed
            + ', потоков: ' + settings.concurrency
            + (settings.pages_limit ? ', лимит страниц: ' + formatNum(settings.pages_limit) : '')
            + '. Настройки взяты из «Команда и расписание». Дата следующего автозапуска не изменится.';
        var checklistLinked = button.getAttribute('data-sa-run-checklist') === '1';
        var checklistForm = card && card.querySelector('[data-sa-settings-form]');
        var checklistToggle = checklistForm && checklistForm.querySelector('[name="checklist[enabled]"]');
        var checklistDefault = checklistLinked && (checklistToggle
            ? checklistToggle.checked
            : button.getAttribute('data-sa-run-checklist-on') === '1');
        if (!checklistLinked) {
            text += ' Доска чеклиста не привязана, задачи не добавятся.';
        }
        var launch = function (choice) {
            var syncChecklist = checklistLinked && !!(choice && choice.checked);
            var token = document.querySelector('meta[name="csrf-token"]');
            var data = new FormData();
            data.set('crawl_speed', settings.crawl_speed);
            data.set('concurrency', settings.concurrency);
            data.set('checklist_sync', syncChecklist ? '1' : '0');
            if (settings.pages_limit) data.set('pages_limit', settings.pages_limit);
            button.disabled = true;
            var label = button.innerHTML;
            button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Запускаем…';
            if (status) status.textContent = '';
            fetch(button.getAttribute('data-sa-run-url'), {
                method: 'POST', body: data, credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': token ? token.getAttribute('content') : ''
                }
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (result) {
                    if (!response.ok || result.ok === false) {
                        var errors = result.errors ? Object.keys(result.errors).map(function (key) { return result.errors[key].join(' '); }).join(' ') : '';
                        throw new Error(errors || result.message || 'Не удалось запустить проверку.');
                    }
                    return result;
                });
            }).then(function (result) {
                var crawlId = result.crawl_id;
                if (status) {
                    status.className = 'small text-success';
                    status.textContent = result.message || ('Проверка #' + crawlId + ' запущена. Прогресс — в истории проверок.');
                }
                button.disabled = false;
                button.innerHTML = label;
                var meta = card && card.querySelector('.cabinet-sa-site__meta');
                if (meta && crawlId && result.crawl_url) {
                    meta.textContent = '';
                    var link = document.createElement('a');
                    link.href = result.crawl_url;
                    link.textContent = '#' + crawlId;
                    meta.appendChild(link);
                    meta.appendChild(document.createTextNode(
                        ' · ' + (result.status_label || 'запущена')
                        + ' · ' + formatNum(result.pages_fetched || 0)
                        + '/' + formatNum(result.pages_total || 0)
                    ));
                }
                var actions = card && card.querySelector('.cabinet-sa-site__actions');
                if (actions && result.crawl_url && !actions.querySelector('a.btn-primary')) {
                    var report = document.createElement('a');
                    report.className = 'btn btn-sm btn-primary';
                    report.href = result.crawl_url;
                    report.textContent = 'Отчёт';
                    var trash = actions.querySelector('form');
                    if (trash) actions.insertBefore(report, trash);
                    else actions.appendChild(report);
                }
                if (typeof window.cabinetSaRevealStartedCrawl === 'function') {
                    window.cabinetSaRevealStartedCrawl(crawlId, domain);
                }
            }).catch(function (error) {
                if (status) {
                    status.className = 'small text-danger';
                    status.textContent = error.message || 'Ошибка соединения. Повторите попытку.';
                }
                button.disabled = false;
                button.innerHTML = label;
            });
        };
        if (window.CabinetConfirm && typeof window.CabinetConfirm.show === 'function') {
            var confirmOpts = { title: 'Запуск проверки', text: text, okLabel: 'Запустить', onConfirm: launch };
            if (checklistLinked) {
                confirmOpts.checkbox = {
                    label: 'После проверки добавить задачи в SEO-чеклист',
                    checked: checklistDefault
                };
            }
            window.CabinetConfirm.show(confirmOpts);
        } else {
            launch({ checked: checklistDefault });
        }
    });
}());
