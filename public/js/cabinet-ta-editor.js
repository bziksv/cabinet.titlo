/** Analyzer editor: the active pane owns the submitted HTML. */
(function (window, document) {
    'use strict';
    window.cabinetTaInitEditor = function (onChange) {
        var root = document.querySelector('[data-ta-editor]');
        var textarea = document.getElementById('cabinet-ta-textarea');
        if (!root || !textarea) return null;
        var html = textarea.value, view = 'split', owner = 'code', syncing = false;
        var ck = null, ckHeight = 320, lastSplitCodeH = 0, mirrors = {}, plain = root.querySelector('[data-ta-plain]');
        function plainHtml(text) {
            return text.split(/\r?\n/).map(function (line) {
                return '<p>' + line.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;') + '</p>';
            }).join('');
        }
        function textFromHtml(value) {
            var doc = new DOMParser().parseFromString(value, 'text/html');
            doc.querySelectorAll('script,style').forEach(function (el) { el.remove(); });
            doc.querySelectorAll('br').forEach(function (el) { el.replaceWith(doc.createTextNode('\n')); });
            doc.querySelectorAll('p,div,h1,h2,h3,h4,h5,h6,li,tr').forEach(function (el) { el.appendChild(doc.createTextNode('\n')); });
            return (doc.body.textContent || '').replace(/\n{3,}/g, '\n\n').trim();
        }
        function readCode(key) {
            return mirrors[key] ? mirrors[key].getValue() : root.querySelector('[data-ta-code="' + key + '"]').value;
        }
        function notify() {
            textarea.value = html;
            if (onChange) onChange();
        }
        function syncSplitHeight() {
            if (!mirrors.split || view !== 'split') return;
            var split = root.querySelector('[data-ta-split]');
            if (!split) return;
            if (split.classList.contains('cabinet-esenin-split--stacked')) {
                if (lastSplitCodeH !== 320) {
                    lastSplitCodeH = 320;
                    mirrors.split.setSize(null, 320);
                }
                return;
            }
            var vPane = split.querySelector('.cabinet-esenin-split-col--visual .cabinet-esenin-pane');
            var cPane = split.querySelector('.cabinet-esenin-split-col--code .cabinet-esenin-pane');
            if (!vPane || !cPane) return;
            var vHead = vPane.querySelector('.cabinet-esenin-pane-head');
            var vContent = vPane.querySelector('.cke') || textarea;
            var cHead = cPane.querySelector('.cabinet-esenin-pane-head');
            var cBody = cPane.querySelector('.cabinet-esenin-pane-body');
            if (!vContent || !cHead || !cBody) return;
            var vContentH = vContent.getBoundingClientRect().height;
            if (vContentH < 1) return;
            var vTotalH = (vHead ? vHead.getBoundingClientRect().height : 0) + vContentH;
            var cStyle = window.getComputedStyle(cBody);
            var padY = (parseFloat(cStyle.paddingTop) || 0) + (parseFloat(cStyle.paddingBottom) || 0);
            var target = Math.max(240, Math.floor(vTotalH - cHead.getBoundingClientRect().height - padY));
            if (Math.abs(target - lastSplitCodeH) >= 1) {
                lastSplitCodeH = target;
                mirrors.split.setSize(null, target);
            }
        }
        function refresh() {
            window.setTimeout(function () {
                if (ck && ck.status === 'ready') ck.resize('100%', ckHeight);
                syncSplitHeight();
                Object.keys(mirrors).forEach(function (key) { mirrors[key].refresh(); });
            }, 0);
        }
        function syncPanels(source) {
            syncing = true;
            Object.keys(mirrors).forEach(function (key) {
                if (source !== key && mirrors[key].getValue() !== html) mirrors[key].setValue(html);
            });
            root.querySelectorAll('[data-ta-code]').forEach(function (el) {
                if (source !== el.dataset.taCode) el.value = html;
            });
            if (source !== 'plain') plain.value = textFromHtml(html);
            syncing = false;
            if (source !== 'visual' && ck && ck.status === 'ready' && ck.getData() !== html) {
                // CKEditor may normalize HTML: keep source authoritative until visual editing.
                var expected = html;
                ck.setData(html, { callback: function () {
                    if (html !== expected && owner !== 'visual') syncPanels('code');
                }});
            }
            notify();
        }
        root.querySelectorAll('[data-ta-code]').forEach(function (el) {
            var key = el.dataset.taCode;
            function changed() {
                if (syncing) return;
                owner = 'code'; html = readCode(key); syncPanels(key);
            }
            if (window.CodeMirror) {
                mirrors[key] = window.CodeMirror.fromTextArea(el, {
                    mode: 'htmlmixed', theme: 'neo', lineNumbers: true, lineWrapping: true,
                    matchBrackets: true, autoCloseTags: true, autoRefresh: true
                });
                mirrors[key].setSize(null, key === 'html' ? 380 : 320);
                mirrors[key].on('change', changed);
            } else el.addEventListener('input', changed);
        });
        if (window.CKEDITOR) {
            ck = window.CKEDITOR.replace(textarea, {
                language: 'ru', height: 320, autoUpdateElement: false,
                toolbar: [
                    { name: 'basicstyles', items: ['Bold', 'Italic', 'Underline', 'Strike'] },
                    { name: 'paragraph', items: ['NumberedList', 'BulletedList', '-', 'Outdent', 'Indent'] },
                    { name: 'links', items: ['Link', 'Unlink'] },
                    { name: 'insert', items: ['Table', 'HorizontalRule'] },
                    { name: 'styles', items: ['Format'] }
                ]
            });
            ck.on('instanceReady', function () {
                syncPanels('code');
                syncSplitHeight();
                if (window.ResizeObserver && ck.container && ck.container.$) {
                    new window.ResizeObserver(syncSplitHeight).observe(ck.container.$);
                }
            });
            ck.on('resize', function (evt) {
                if (evt && evt.data && evt.data.outerHeight > 0) ckHeight = evt.data.outerHeight;
                syncSplitHeight();
            });
            ck.on('change', function () {
                if (syncing || !ck.focusManager.hasFocus) return;
                owner = 'visual'; html = ck.getData(); syncPanels('visual');
            });
            ck.on('contentDom', function () {
                var editable = ck.editable();
                editable.attachListener(editable, 'keydown', function (evt) {
                    var event = evt.data.$;
                    if ((event.ctrlKey || event.metaKey) && event.keyCode === 65) {
                        evt.stop(); ck.execCommand('selectAll');
                    }
                }, null, null, 1);
            });
        } else {
            textarea.addEventListener('input', function () { owner = 'visual'; html = textarea.value; syncPanels('visual'); });
        }
        plain.addEventListener('input', function () { owner = 'plain'; html = plainHtml(plain.value); syncPanels('plain'); });
        root.querySelectorAll('[data-ta-view]').forEach(function (button) {
            button.addEventListener('click', function () {
                view = button.dataset.taView;
                root.querySelectorAll('[data-ta-view]').forEach(function (b) {
                    b.classList.toggle('active', b === button); b.setAttribute('aria-pressed', b === button ? 'true' : 'false');
                });
                root.querySelectorAll('[data-ta-panel]').forEach(function (panel) { panel.classList.toggle('d-none', panel.dataset.taPanel !== view); });
                syncPanels('code'); refresh();
            });
        });
        function layout(value) {
            var stacked = value === 'stacked', split = root.querySelector('[data-ta-split]');
            split.classList.toggle('cabinet-esenin-split--side', !stacked);
            split.classList.toggle('cabinet-esenin-split--stacked', stacked);
            split.querySelectorAll('.cabinet-esenin-split-col').forEach(function (col) { col.classList.toggle('col-lg-6', !stacked); });
            root.querySelectorAll('[data-ta-layout]').forEach(function (b) {
                b.classList.toggle('active', b.dataset.taLayout === value); b.setAttribute('aria-pressed', b.dataset.taLayout === value ? 'true' : 'false');
            });
            refresh();
        }
        root.querySelectorAll('[data-ta-layout]').forEach(function (button) {
            button.addEventListener('click', function () {
                layout(button.dataset.taLayout);
                try { localStorage.setItem('cabinet-ta-editor-layout', button.dataset.taLayout); } catch (ignore) {}
            });
        });
        try { layout(localStorage.getItem('cabinet-ta-editor-layout') || 'side'); } catch (ignore) {}
        root.querySelectorAll('[data-ta-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var status = root.querySelector('[data-ta-editor-status]');
                if (!navigator.clipboard) { status.textContent = 'Выделите HTML и скопируйте его вручную.'; return; }
                navigator.clipboard.writeText(html).then(function () { status.textContent = 'HTML скопирован'; }, function () { status.textContent = 'Не удалось скопировать HTML. Выделите и скопируйте его вручную.'; });
            });
        });
        // Capture runs before existing jQuery submit/progress handlers and native serialization.
        textarea.form.addEventListener('submit', function () { textarea.value = html; }, true);
        window.addEventListener('resize', syncSplitHeight);
        syncPanels('code');
        return { getData: function () { return html; }, refresh: refresh };
    };
}(window, document));
