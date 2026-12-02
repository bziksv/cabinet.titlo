/** Free text in task suggestions is a draft value, not an Enter-only tag. */
(function () {
    'use strict';
    if (!window.jQuery || !jQuery.fn.select2) return;
    var selector = '[data-sc-task-title], [data-sc-board-task-title]';
    jQuery(document).on('select2:open', selector, function () {
        var select = this;
        var instance = jQuery(select).data('select2');
        var search = instance && instance.dropdown && instance.dropdown.$search;
        if (!search || !search.length) return;
        search.off('input.scTaskDraft').on('input.scTaskDraft', function () {
            var title = this.value.trim();
            // Commit the draft without closing or clearing the search dropdown.
            if (!title) return;
            var option = Array.prototype.find.call(select.options, function (o) { return o.value === title; });
            if (!option) {
                option = new Option(title, title, false, false);
                option.setAttribute('data-sc-draft-option', '1');
                select.add(option);
            }
            select.value = title;
            jQuery(select).trigger('change.select2');
            Array.prototype.slice.call(select.querySelectorAll('[data-sc-draft-option]')).forEach(function (o) {
                if (!o.selected) o.remove();
            });
        });
    });
}());
