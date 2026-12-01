(function () {
    'use strict';
    function update(select) {
        var form = select.closest('form');
        if (!form) return;
        var monthly = select.value === 'monthly';
        var weekday = form.querySelector('[data-sa-weekday]');
        var monthDay = form.querySelector('[data-sa-month-day]');
        if (weekday) weekday.hidden = monthly;
        if (monthDay) monthDay.hidden = !monthly;
    }
    function initDaySelects(root) {
        if (!window.jQuery || !window.jQuery.fn.select2) return;
        window.jQuery(root).find('[data-sa-month-day] select').each(function () {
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
}());
