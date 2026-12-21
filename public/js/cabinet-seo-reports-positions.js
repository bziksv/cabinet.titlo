(function () {
    var dataEl = document.getElementById('sr-pd-data');
    var dlg = document.getElementById('sr-pd');
    if (!dataEl || !dlg) return;

    var D = {};
    try { D = JSON.parse(dataEl.textContent || '{}'); } catch (e) { return; }
    if (!D.rows || !D.rows.length) return;

    var labels = {};
    try { labels = JSON.parse(dlg.getAttribute('data-pd-labels') || '{}'); } catch (e) { labels = {}; }

    var tbl = document.getElementById('sr-pd-table');
    var q = document.getElementById('sr-pd-search');
    var gsel = document.getElementById('sr-pd-group');
    var seg = document.getElementById('sr-pd-seg');
    var tip = document.getElementById('sr-pd-tip');
    var state = { f: 'all', g: '', s: '', sort: 'cur', asc: true };
    var days = D.days || [];
    var nd = days.length;

    function known(pos) {
        var first = null;
        var cur = null;
        (pos || []).forEach(function (p) {
            if (p === null || p === undefined || p === '') return;
            if (first === null) first = p;
            cur = p;
        });
        return { first: first, cur: cur };
    }

    D.rows.forEach(function (r) {
        var k = known(r.pos);
        r.first = k.first;
        r.cur = k.cur;
        r.delta = (k.first !== null && k.cur !== null) ? (k.first - k.cur) : 0;
    });

    var groups = [];
    D.rows.forEach(function (r) {
        if (r.g && groups.indexOf(r.g) < 0) groups.push(r.g);
    });
    groups.forEach(function (g) {
        var o = document.createElement('option');
        o.value = g;
        o.textContent = g;
        gsel.appendChild(o);
    });

    function cls(p) {
        if (p === null || p === undefined) return '';
        return p <= 3 ? 'pd-c1' : p <= 10 ? 'pd-c2' : p <= 30 ? 'pd-c3' : 'pd-c4';
    }
    function esc(t) {
        return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
        });
    }
    function money(n) {
        return Number(n || 0).toLocaleString('ru-RU') + '\u00a0₽';
    }
    function dayLabel(iso) {
        var p = String(iso || '').split('-');
        return p.length === 3 ? String(parseInt(p[2], 10)) : iso;
    }
    function pageHref(page) {
        var path = String(page || '');
        if (!path) return '';
        if (/^https?:\/\//i.test(path)) return path;
        var domain = String(D.domain || '').replace(/^https?:\/\//i, '');
        if (!domain) return path;
        return 'https://' + domain + (path.charAt(0) === '/' ? path : '/' + path);
    }
    function pass(r, f) {
        if (f === 'in') return r.cur !== null && r.cur <= 10;
        if (f === 'out') return r.cur === null || r.cur > 10;
        if (f === 'up') return r.delta > 0;
        if (f === 'down') return r.delta < 0;
        return true;
    }
    function base() {
        var s = state.s.trim().toLowerCase();
        return D.rows.filter(function (r) {
            return (!state.g || r.g === state.g) && (!s || String(r.q || '').toLowerCase().indexOf(s) >= 0);
        });
    }
    function sortValue(row, key) {
        if (key === 'cur') return row.cur == null ? 9999 : row.cur;
        if (key === 'paid' || key === 'rate' || key === 'days10' || key === 'delta') return Number(row[key] || 0);
        return row[key] == null ? '' : row[key];
    }
    function render() {
        var b = base();
        ['all', 'in', 'out', 'up', 'down'].forEach(function (f) {
            var el = seg.querySelector('[data-c="' + f + '"]');
            if (el) el.textContent = b.filter(function (r) { return pass(r, f); }).length;
        });
        var rows = b.filter(function (r) { return pass(r, state.f); });
        var k = state.sort;
        var dir = state.asc ? 1 : -1;
        rows.sort(function (a, c) {
            var x = sortValue(a, k);
            var y = sortValue(c, k);
            if (typeof x === 'string' || typeof y === 'string') {
                return String(x).localeCompare(String(y), 'ru') * dir;
            }
            return (x - y) * dir || String(a.q).localeCompare(String(c.q), 'ru');
        });
        var th = function (key, label, extra) {
            var on = state.sort === key;
            return '<th data-sort="' + key + '" class="' + (extra || '') + (on ? ' is-sorted' + (state.asc ? ' is-asc' : '') : '') + '">' + label + '</th>';
        };
        var html = '<thead><tr>' + th('q', labels.query || 'Запрос', 'pd-q') + th('delta', labels.move || '', 'pd-chg');
        days.forEach(function (d) { html += '<th class="pd-day">' + esc(dayLabel(d)) + '</th>'; });
        html += th('days10', labels.days10 || '', 'pd-num');
        if (D.hasRates) {
            html += th('rate', labels.rate || '', 'pd-num') + th('paid', labels.paid || '', 'pd-num');
        }
        html += th('page', labels.page || '', '') + '</tr></thead><tbody>';
        rows.forEach(function (r) {
            var mv = r.delta > 0
                ? '<span class="pd-up">▲\u00a0' + r.delta + '</span>'
                : r.delta < 0
                    ? '<span class="pd-down">▼\u00a0' + (-r.delta) + '</span>'
                    : '<span class="pd-eq">' + esc(labels.unchanged || '') + '</span>';
            var first = r.first == null ? '—' : r.first;
            var cur = r.cur == null ? '—' : r.cur;
            var dl = '<span class="pd-path">' + first + '\u00a0→\u00a0<b>' + cur + '</b></span>' + mv;
            html += '<tr><td class="pd-q">' + esc(r.q) + '</td><td class="pd-chg">' + dl + '</td>';
            (r.pos || []).forEach(function (p, i) {
                if (p === null || p === undefined) {
                    html += '<td class="pd-day">—</td>';
                    return;
                }
                html += '<td class="pd-day"><span class="pd-cell ' + cls(p) + '" data-d="' + esc(days[i]) + '" data-p="' + p + '">' + p + '</span></td>';
            });
            html += '<td class="pd-num">' + (r.days10 || 0) + ' ' + esc(labels.of || 'из') + ' ' + nd + '</td>';
            if (D.hasRates) {
                html += '<td class="pd-num">' + money(r.rate) + '</td><td class="pd-num"><b>' + money(r.paid) + '</b></td>';
            }
            var href = pageHref(r.page);
            html += '<td class="pd-url">' + (href
                ? '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer">' + esc(r.page) + '</a>'
                : '—') + '</td></tr>';
        });
        html += '</tbody>';
        tbl.innerHTML = rows.length ? html : '<tbody><tr><td class="cabinet-sr-pd__empty">' + esc(labels.empty || '') + '</td></tr></tbody>';
        var count = document.getElementById('sr-pd-count');
        if (count) count.textContent = (labels.shown || '') + ': ' + rows.length + ' ' + (labels.of || 'из') + ' ' + D.rows.length;
    }

    tbl.addEventListener('click', function (e) {
        var h = e.target.closest('th[data-sort]');
        if (!h) return;
        var key = h.getAttribute('data-sort');
        if (state.sort === key) state.asc = !state.asc;
        else {
            state.sort = key;
            state.asc = !(key === 'delta' || key === 'days10' || key === 'paid' || key === 'rate');
        }
        render();
    });
    tbl.addEventListener('mouseover', function (e) {
        var c = e.target.closest('.pd-cell');
        if (!c || !tip) {
            if (tip) tip.style.display = 'none';
            return;
        }
        tip.textContent = c.getAttribute('data-d') + ': ' + c.getAttribute('data-p') + ' ' + (labels.place || '');
        var r = c.getBoundingClientRect();
        tip.style.display = 'block';
        tip.style.left = Math.min(r.left + r.width / 2 - tip.offsetWidth / 2, window.innerWidth - tip.offsetWidth - 8) + 'px';
        tip.style.top = (r.top - tip.offsetHeight - 6) + 'px';
    });
    tbl.addEventListener('mouseleave', function () { if (tip) tip.style.display = 'none'; });
    q.addEventListener('input', function () { state.s = q.value; render(); });
    gsel.addEventListener('change', function () { state.g = gsel.value; render(); });
    seg.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-f]');
        if (!b) return;
        state.f = b.getAttribute('data-f');
        seg.querySelectorAll('button').forEach(function (x) { x.classList.toggle('is-on', x === b); });
        render();
    });
    document.getElementById('sr-pd-xls').addEventListener('click', function () {
        var head = [labels.query || 'Запрос', 'Группа'].concat(days, [labels.days10 || 'Дней в ТОП-10']);
        if (D.hasRates) head.push(labels.rate || 'Ставка', labels.paid || 'Начислено');
        head.push(labels.page || 'Страница');
        var lines = [head].concat(D.rows.map(function (r) {
            var line = [r.q, r.g].concat((r.pos || []).map(function (p) { return p == null ? '' : p; }), [r.days10 || 0]);
            if (D.hasRates) line.push(r.rate || 0, r.paid || 0);
            line.push(pageHref(r.page));
            return line;
        }));
        var csv = '\ufeff' + lines.map(function (l) {
            return l.map(function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; }).join(';');
        }).join('\r\n');
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
        a.download = (D.domain || 'report') + ' — ' + (labels.download || 'positions') + '.csv';
        a.click();
    });
    function open(g) {
        state.g = g || '';
        gsel.value = state.g;
        render();
        if (typeof dlg.showModal === 'function') dlg.showModal();
    }
    document.querySelectorAll('[data-pd-open]').forEach(function (b) {
        b.addEventListener('click', function () { open(b.getAttribute('data-pd-open')); });
    });
    dlg.addEventListener('click', function (e) {
        if (e.target === dlg || e.target.closest('[data-pd-close]')) dlg.close();
    });
    dlg.addEventListener('close', function () { if (tip) tip.style.display = 'none'; });
})();
