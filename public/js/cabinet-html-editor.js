/**
 * HTML-редактор — список проектов, поиск, split CKEditor/HTML, пресеты.
 */
(function (window, document) {
    'use strict';

    function debounce(fn, ms) {
        var timer;
        return function () {
            var args = arguments;
            var ctx = this;
            clearTimeout(timer);
            timer = setTimeout(function () {
                fn.apply(ctx, args);
            }, ms);
        };
    }

    function plainTextLength(html) {
        var div = document.createElement('div');
        div.innerHTML = html || '';
        return (div.textContent || '').replace(/\s+/g, ' ').trim().length;
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function initProjectTabs(root) {
        var tabs = root.querySelectorAll('[data-he-project-tab]');
        var panels = root.querySelectorAll('[data-he-project-panel]');
        if (!tabs.length || !panels.length) {
            return null;
        }

        function activate(projectId) {
            tabs.forEach(function (tab) {
                var active = tab.getAttribute('data-he-project-tab') === String(projectId);
                tab.classList.toggle('active', active);
                tab.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panels.forEach(function (panel) {
                var show = panel.getAttribute('data-he-project-panel') === String(projectId);
                panel.hidden = !show;
            });
        }

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                activate(tab.getAttribute('data-he-project-tab'));
            });
        });

        var initial = root.querySelector('[data-he-project-tab].active:not([hidden])')
            || root.querySelector('[data-he-project-tab]:not([hidden])');
        var params = new URLSearchParams(window.location.search);
        var urlProjectId = params.get('project');
        if (urlProjectId && root.querySelector('[data-he-project-tab="' + urlProjectId + '"]')) {
            activate(urlProjectId);
        } else if (initial) {
            if (!initial.classList.contains('active')) {
                initial.classList.add('active');
            }
            activate(initial.getAttribute('data-he-project-tab'));
        }

        return activate;
    }

    function initSearch(root, activateProject) {
        var projectInput = root.querySelector('[data-he-search-projects]');
        var textInput = root.querySelector('[data-he-search-texts]');
        if (!projectInput && !textInput) {
            return;
        }

        var tabs = root.querySelectorAll('[data-he-project-tab]');
        var rows = root.querySelectorAll('[data-he-text-row]');
        var emptyNote = root.querySelector('[data-he-search-empty]');
        var layout = root.querySelector('.cabinet-he-layout');

        function applyFilters() {
            var projectQ = projectInput ? projectInput.value.trim().toLowerCase() : '';
            var textQ = textInput ? textInput.value.trim().toLowerCase() : '';
            var projectsWithTextMatch = {};
            var anyVisibleTab = false;
            var anyVisibleRow = false;

            rows.forEach(function (row) {
                var haystack = row.getAttribute('data-he-text-search') || '';
                var textMatch = !textQ || haystack.indexOf(textQ) !== -1;
                row.hidden = !textMatch;
                if (textMatch) {
                    anyVisibleRow = true;
                    projectsWithTextMatch[row.getAttribute('data-he-text-project')] = true;
                }
            });

            tabs.forEach(function (tab) {
                var name = tab.getAttribute('data-he-project-name') || '';
                var note = tab.getAttribute('data-he-project-note') || '';
                var projectId = tab.getAttribute('data-he-project-tab');
                var projectMatch = !projectQ || name.indexOf(projectQ) !== -1 || note.indexOf(projectQ) !== -1;
                var textMatch = !textQ || !!projectsWithTextMatch[projectId];
                var show = projectMatch && textMatch;
                tab.hidden = !show;
                if (show) {
                    anyVisibleTab = true;
                }
            });

            if (typeof activateProject === 'function') {
                var activeVisible = root.querySelector('[data-he-project-tab].active:not([hidden])');
                if (!activeVisible) {
                    var firstVisible = root.querySelector('[data-he-project-tab]:not([hidden])');
                    if (firstVisible) {
                        activateProject(firstVisible.getAttribute('data-he-project-tab'));
                    }
                }
            }

            if (emptyNote) {
                var showEmpty = (projectQ || textQ) && (!anyVisibleTab || (textQ && !anyVisibleRow));
                emptyNote.classList.toggle('d-none', !showEmpty);
            }

            if (layout) {
                layout.classList.toggle('cabinet-he-search-no-results', (projectQ || textQ) && !anyVisibleTab);
            }
        }

        if (projectInput) {
            projectInput.addEventListener('input', debounce(applyFilters, 120));
        }
        if (textInput) {
            textInput.addEventListener('input', debounce(applyFilters, 120));
        }
    }

    function initPresets(root, editorApi) {
        var wrap = root.querySelector('[data-he-presets]');
        if (!wrap || !editorApi) {
            return;
        }

        var jsonEl = wrap.querySelector('[data-he-presets-json]');
        if (!jsonEl) {
            return;
        }

        var payload;
        try {
            payload = JSON.parse(jsonEl.textContent || '{}');
        } catch (e) {
            return;
        }

        var presets = payload.presets || [];
        var builtinList = wrap.querySelector('[data-he-preset-list="builtin"]');
        var userList = wrap.querySelector('[data-he-preset-list="user"]');
        var userWrap = wrap.querySelector('[data-he-user-presets-wrap]');
        var userEmpty = wrap.querySelector('[data-he-user-presets-empty]');
        var storeUrl = wrap.getAttribute('data-he-presets-store-url');
        var destroyTemplate = wrap.getAttribute('data-he-presets-destroy-url') || '';
        var confirmReplace = wrap.getAttribute('data-he-presets-confirm') || 'Replace current content?';
        var confirmAppend = wrap.getAttribute('data-he-presets-confirm-append') || 'Append preset?';
        var savedLabel = wrap.getAttribute('data-he-presets-saved') || 'Saved';
        var deletedLabel = wrap.getAttribute('data-he-presets-deleted') || 'Deleted';
        var deleteConfirmLabel = wrap.getAttribute('data-he-presets-delete-confirm') || 'Delete preset';

        function userPresets() {
            return presets.filter(function (item) {
                return !item.builtin;
            });
        }

        function builtinPresets() {
            return presets.filter(function (item) {
                return item.builtin;
            });
        }

        function insertPreset(html, append) {
            var current = editorApi.getHtml();
            if (!append && current.trim() && !window.confirm(confirmReplace)) {
                return;
            }
            if (append && current.trim() && !window.confirm(confirmAppend)) {
                return;
            }
            editorApi.setHtml(append ? current + html : html);
        }

        function updateSaveLimitUi() {
            var max = payload.max_user_presets || 20;
            var count = userPresets().length;
            payload.user_preset_count = count;
            payload.can_save_preset = count < max;
        }

        function createPresetButton(preset, deletable) {
            var group = document.createElement('div');
            group.className = 'cabinet-he-preset-item';

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-outline-secondary btn-sm';
            btn.textContent = preset.name;
            btn.addEventListener('click', function (event) {
                insertPreset(preset.html, event.shiftKey);
            });
            group.appendChild(btn);

            if (deletable) {
                var del = document.createElement('button');
                del.type = 'button';
                del.className = 'btn btn-outline-danger btn-sm cabinet-he-preset-delete';
                del.title = 'Delete';
                del.innerHTML = '<i class="bi bi-trash3" aria-hidden="true"></i>';
                del.addEventListener('click', function (event) {
                    event.stopPropagation();
                    var numericId = String(preset.id).replace(/^user:/, '');
                    if (!window.confirm(deleteConfirmLabel + ' «' + preset.name + '»?')) {
                        return;
                    }
                    fetch(destroyTemplate.replace('__ID__', numericId), {
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': csrfToken(),
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    }).then(function (response) {
                        if (!response.ok) {
                            return response.json().then(function (data) {
                                throw new Error(data.message || 'delete failed');
                            });
                        }
                        presets = presets.filter(function (item) {
                            return item.id !== preset.id;
                        });
                        updateSaveLimitUi();
                        renderLists();
                    }).catch(function (error) {
                        window.alert(error.message || 'Error');
                    });
                });
                group.appendChild(del);
            }

            return group;
        }

        function renderLists() {
            if (builtinList) {
                builtinList.innerHTML = '';
                builtinPresets().forEach(function (preset) {
                    builtinList.appendChild(createPresetButton(preset, false));
                });
            }

            if (userList) {
                userList.innerHTML = '';
                userPresets().forEach(function (preset) {
                    userList.appendChild(createPresetButton(preset, true));
                });
            }

            var hasUser = userPresets().length > 0;
            if (userWrap) {
                userWrap.hidden = !hasUser;
            }
            if (userEmpty) {
                userEmpty.hidden = hasUser;
            }
        }

        renderLists();

        var saveModal = root.querySelector('#cabinet-he-save-preset-modal');
        var saveBtn = root.querySelector('[data-he-preset-save-submit]');
        var nameInput = root.querySelector('#cabinet-he-preset-name');
        var saveError = root.querySelector('[data-he-preset-save-error]');
        var nameRequiredLabel = wrap.getAttribute('data-he-preset-name-required') || 'Enter preset name';

        if (saveBtn && storeUrl) {
            saveBtn.addEventListener('click', function () {
                var name = nameInput ? nameInput.value.trim() : '';
                if (!name) {
                    if (saveError) {
                        saveError.textContent = nameRequiredLabel;
                        saveError.classList.remove('d-none');
                    }
                    return;
                }

                saveBtn.disabled = true;
                fetch(storeUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        name: name,
                        html: editorApi.getHtml(),
                    }),
                }).then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (data) {
                        if (!response.ok) {
                            throw new Error(data.message || 'save failed');
                        }
                        return data;
                    });
                }).then(function (data) {
                    if (data.preset) {
                        presets.push(data.preset);
                        updateSaveLimitUi();
                        renderLists();
                    }
                    if (nameInput) {
                        nameInput.value = '';
                    }
                    if (saveError) {
                        saveError.classList.add('d-none');
                    }
                    if (saveModal && window.bootstrap && window.bootstrap.Modal) {
                        window.bootstrap.Modal.getOrCreateInstance(saveModal).hide();
                    }
                }).catch(function (error) {
                    if (saveError) {
                        saveError.textContent = error.message || 'Error';
                        saveError.classList.remove('d-none');
                    }
                }).finally(function () {
                    saveBtn.disabled = false;
                });
            });

            if (nameInput) {
                nameInput.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        saveBtn.click();
                    }
                });
            }
        }
    }

    var CODE_MIRROR_PHRASES_RU = {
        'Search:': 'Найти:',
        '(Use /re/ syntax for regexp search)': '(/выражение/ — поиск регуляркой)',
        'Replace:': 'Заменить:',
        'Replace all:': 'Заменить все:',
        'With:': 'На:',
        'Replace?': 'Заменить?',
        'Yes': 'Да',
        'No': 'Нет',
        'All': 'Все',
        'Stop': 'Стоп',
        'Jump to line:': 'Строка:',
        '(Use line:column or scroll% syntax)': '(строка:столбец или процент%)',
    };

    var CODE_FONT_MIN = 11;
    var CODE_FONT_MAX = 20;

    function readStored(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (e) {
            return null;
        }
    }

    function writeStored(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (e) {
            // ignore
        }
    }

    function initCodeToolbar(split, codeMirror) {
        var toolbar = split.querySelector('[data-he-code-toolbar]');
        if (!toolbar || !codeMirror) {
            return;
        }

        var wrapper = codeMirror.getWrapperElement();
        var wrapBtn = toolbar.querySelector('[data-he-code-tool="wrap"]');

        function setWrap(on) {
            codeMirror.setOption('lineWrapping', on);
            if (wrapBtn) {
                wrapBtn.classList.toggle('active', on);
                wrapBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
            }
            writeStored('cabinet-he-code-wrap', on ? '1' : '0');
        }

        var baseFont = parseFloat(window.getComputedStyle(wrapper).fontSize) || 13;
        var fontSize = parseInt(readStored('cabinet-he-code-font'), 10) || Math.round(baseFont);

        function setFont(size) {
            fontSize = Math.min(CODE_FONT_MAX, Math.max(CODE_FONT_MIN, size));
            wrapper.style.fontSize = fontSize + 'px';
            toolbar.querySelector('[data-he-code-tool="fontDown"]').disabled = fontSize <= CODE_FONT_MIN;
            toolbar.querySelector('[data-he-code-tool="fontUp"]').disabled = fontSize >= CODE_FONT_MAX;
            codeMirror.refresh();
            writeStored('cabinet-he-code-font', String(fontSize));
        }

        function reindentAll() {
            codeMirror.operation(function () {
                for (var line = codeMirror.firstLine(); line <= codeMirror.lastLine(); line++) {
                    codeMirror.indentLine(line, 'smart');
                }
            });
        }

        var actions = {
            undo: function () { codeMirror.undo(); },
            redo: function () { codeMirror.redo(); },
            find: function () { codeMirror.execCommand('find'); },
            replace: function () { codeMirror.execCommand('replace'); },
            jump: function () { codeMirror.execCommand('jumpToLine'); },
            foldAll: function () { codeMirror.execCommand('foldAll'); },
            unfoldAll: function () { codeMirror.execCommand('unfoldAll'); },
            indent: reindentAll,
            wrap: function () { setWrap(!codeMirror.getOption('lineWrapping')); },
            fontDown: function () { setFont(fontSize - 1); },
            fontUp: function () { setFont(fontSize + 1); },
        };

        toolbar.addEventListener('click', function (event) {
            var btn = event.target.closest('[data-he-code-tool]');
            if (!btn || btn.disabled) {
                return;
            }
            var action = actions[btn.getAttribute('data-he-code-tool')];
            if (!action) {
                return;
            }
            codeMirror.focus();
            action();
        });

        setWrap(readStored('cabinet-he-code-wrap') !== '0');
        setFont(fontSize);
    }

    function initHtmlCodeMirror(textarea) {
        if (!textarea || typeof window.CodeMirror === 'undefined') {
            return null;
        }

        return window.CodeMirror.fromTextArea(textarea, {
            mode: 'htmlmixed',
            theme: 'neo',
            lineNumbers: true,
            lineWrapping: true,
            indentUnit: 2,
            tabSize: 2,
            indentWithTabs: false,
            matchBrackets: true,
            autoCloseBrackets: true,
            autoCloseTags: false,
            matchTags: { bothTags: true },
            foldGutter: true,
            gutters: ['CodeMirror-linenumbers', 'CodeMirror-foldgutter'],
            styleActiveLine: true,
            autoRefresh: true,
            phrases: CODE_MIRROR_PHRASES_RU,
            extraKeys: {
                Tab: function (cm) {
                    if (cm.somethingSelected()) {
                        cm.indentSelection('add');
                    } else {
                        cm.replaceSelection('  ', 'end');
                    }
                },
            },
        });
    }

    function initSplitLayout(split, editor, codeMirror) {
        var wrap = split.closest('[data-he-split-wrap]');
        if (!wrap) {
            return;
        }

        var storageKey = split.getAttribute('data-he-layout-storage-key') || 'cabinet-he-editor-layout';
        var buttons = wrap.querySelectorAll('[data-he-layout-mode]');
        var fullscreenBtn = wrap.querySelector('[data-he-fullscreen]');
        var heights = { side: 360, stacked: 440, stackedCode: 360 };
        var currentMode = 'side';
        var fullscreen = false;
        var visualPane = split.querySelector('.cabinet-he-split-col--visual .cabinet-he-pane');
        var codePane = split.querySelector('.cabinet-he-split-col--code .cabinet-he-pane');

        function paneChrome(pane) {
            var head = pane.querySelector('.cabinet-he-pane-head');
            return (head ? head.offsetHeight : 0) + 2;
        }

        var codeToolbar = codePane ? codePane.querySelector('[data-he-code-toolbar]') : null;

        function codeChrome() {
            var meta = codePane.querySelector('[data-he-html-meta]');
            // + вертикальный padding .cabinet-he-pane-body (0.75rem × 2)
            return paneChrome(codePane) + (codeToolbar ? codeToolbar.offsetHeight : 0)
                + (meta ? meta.offsetHeight + 8 : 0) + 24;
        }

        // В «Рядом» первая строка кода должна стоять вровень с началом текста в CKEditor:
        // панель кода тянется по высоте до низа тулбара CKEditor.
        function alignCodeToolbar() {
            if (!codeToolbar) {
                return;
            }
            codeToolbar.style.minHeight = '';
            var ckRoot = editor && editor.container ? editor.container.$ : null;
            var ckContents = ckRoot ? ckRoot.querySelector('.cke_contents') : null;
            if (currentMode === 'stacked' || !ckContents || !codeMirror) {
                return;
            }
            var natural = codeToolbar.offsetHeight;
            var diff = ckContents.getBoundingClientRect().top - codeMirror.getWrapperElement().getBoundingClientRect().top;
            if (diff > 0) {
                codeToolbar.style.minHeight = Math.round(natural + diff) + 'px';
            }
        }

        // Код не растёт под длину HTML: в «Рядом» он ровно по высоте визуального окна
        // (и тянется за его уголком resize), в «Код снизу» — фиксированная высота.
        function syncCodeHeight() {
            if (fullscreen || !codeMirror || !visualPane || !codePane) {
                return;
            }
            if (currentMode === 'stacked') {
                codePane.style.height = '';
                alignCodeToolbar();
                codeMirror.setSize('100%', heights.stackedCode);
                codeMirror.refresh();
                return;
            }
            var ckRoot = editor && editor.container ? editor.container.$ : null;
            if (!ckRoot) {
                return;
            }
            var target = Math.round(ckRoot.offsetHeight + paneChrome(visualPane));
            codePane.style.height = target + 'px';
            alignCodeToolbar();
            codeMirror.setSize('100%', Math.max(120, target - codeChrome()));
            codeMirror.refresh();
        }

        function sizeEditors() {
            var stacked = currentMode === 'stacked';
            if (visualPane && codePane) {
                visualPane.style.height = '';
                codePane.style.height = '';
            }
            if (fullscreen && visualPane && codePane) {
                var gap = 16;
                var available = Math.max(320, wrap.getBoundingClientRect().bottom - split.getBoundingClientRect().top - gap);
                var visualHeight = stacked ? Math.round((available - gap) * 0.58) : available;
                var codeHeight = stacked ? available - gap - visualHeight : available;
                visualPane.style.height = visualHeight + 'px';
                codePane.style.height = codeHeight + 'px';
                if (editor && typeof editor.resize === 'function') {
                    var ckRoot = editor.container ? editor.container.$ : null;
                    var ckTop = ckRoot ? ckRoot.querySelector('.cke_top') : null;
                    var ckBottom = ckRoot ? ckRoot.querySelector('.cke_bottom') : null;
                    var ckChrome = (ckTop ? ckTop.offsetHeight : 0) + (ckBottom ? ckBottom.offsetHeight : 0) + 2;
                    var contentsHeight = Math.max(120, Math.round(visualHeight - paneChrome(visualPane) - ckChrome));
                    var contents = editor.ui.space('contents');
                    if (contents) {
                        contents.setStyle('height', contentsHeight + 'px');
                    }
                }
                alignCodeToolbar();
                if (codeMirror) {
                    codeMirror.setSize('100%', Math.max(120, codeHeight - codeChrome()));
                    codeMirror.refresh();
                }
                return;
            }
            if (editor && typeof editor.resize === 'function') {
                editor.resize('100%', stacked ? heights.stacked : heights.side);
            }
            syncCodeHeight();
        }

        function setFullscreen(on) {
            fullscreen = !!on;
            wrap.classList.toggle('cabinet-he-split-wrap--fullscreen', fullscreen);
            document.documentElement.classList.toggle('cabinet-he-fullscreen-open', fullscreen);
            document.body.classList.toggle('cabinet-he-fullscreen-open', fullscreen);
            if (fullscreenBtn) {
                fullscreenBtn.classList.toggle('active', fullscreen);
                fullscreenBtn.setAttribute('aria-pressed', fullscreen ? 'true' : 'false');
                var label = fullscreenBtn.querySelector('[data-he-fullscreen-label]');
                if (label) {
                    label.textContent = fullscreenBtn.getAttribute(fullscreen ? 'data-he-label-exit' : 'data-he-label-enter') || '';
                }
                var icon = fullscreenBtn.querySelector('.bi');
                if (icon) {
                    icon.className = 'bi ' + (fullscreen ? 'bi-fullscreen-exit' : 'bi-arrows-fullscreen') + ' me-1';
                }
            }
            var maximize = editor && editor.getCommand && editor.getCommand('maximize');
            if (maximize && window.CKEDITOR) {
                maximize.setState(fullscreen ? window.CKEDITOR.TRISTATE_ON : window.CKEDITOR.TRISTATE_OFF);
            }
            sizeEditors();
            // Тема анимирует отступы — досчитываем после перехода.
            setTimeout(sizeEditors, 350);
        }

        function applyLayout(mode) {
            currentMode = mode === 'stacked' ? 'stacked' : 'side';
            var stacked = currentMode === 'stacked';
            split.classList.toggle('cabinet-he-split--stacked', stacked);
            split.classList.toggle('cabinet-he-split--side', !stacked);
            buttons.forEach(function (btn) {
                var active = btn.getAttribute('data-he-layout-mode') === mode;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            sizeEditors();
            try {
                window.localStorage.setItem(storageKey, mode);
            } catch (e) {
                // ignore
            }
        }

        var saved = 'side';
        try {
            saved = window.localStorage.getItem(storageKey) || 'side';
        } catch (e) {
            saved = 'side';
        }
        if (saved !== 'stacked') {
            saved = 'side';
        }
        applyLayout(saved);

        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                applyLayout(btn.getAttribute('data-he-layout-mode') || 'side');
            });
        });

        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', function () {
                setFullscreen(!fullscreen);
            });
        }

        // Родной maximize CKEditor разворачивает только визуальное окно — заменяем своим на всю связку.
        if (editor) {
            editor.on('resize', syncCodeHeight);
            editor.on('beforeCommandExec', function (evt) {
                if (evt.data && evt.data.name === 'maximize') {
                    evt.cancel();
                    setFullscreen(!fullscreen);
                }
            });
            editor.on('key', function (evt) {
                if (fullscreen && evt.data && evt.data.keyCode === 27) {
                    setFullscreen(false);
                }
            });
        }

        document.addEventListener('keydown', function (event) {
            var dialogOpen = window.CKEDITOR && window.CKEDITOR.dialog && window.CKEDITOR.dialog.getCurrent && window.CKEDITOR.dialog.getCurrent();
            if (fullscreen && event.key === 'Escape' && !dialogOpen) {
                setFullscreen(false);
            }
        });

        window.addEventListener('resize', debounce(function () {
            if (fullscreen) {
                sizeEditors();
            }
        }, 120));
    }

    var SYNC_HIGHLIGHT = 'cabinet-he-sync';
    var WORD_RE;
    try {
        WORD_RE = new RegExp('[\\p{L}\\p{N}]+', 'gu');
    } catch (e) {
        WORD_RE = /[A-Za-zА-Яа-яЁё0-9]+/g;
    }

    function tokenize(text, offset, out) {
        WORD_RE.lastIndex = 0;
        var m;
        while ((m = WORD_RE.exec(text)) !== null) {
            out.push({ word: m[0].toLowerCase(), start: offset + m.index, end: offset + m.index + m[0].length });
        }
        return out;
    }

    // Слова видимого текста в HTML-коде: вне тегов, комментариев, script/style; сущности не считаем словами.
    function codeTokens(code) {
        var tokens = [];
        var i = 0;
        var n = code.length;
        var lower = code.toLowerCase();
        while (i < n) {
            var lt = code.indexOf('<', i);
            if (lt === -1) {
                lt = n;
            }
            if (lt > i) {
                var text = code.slice(i, lt).replace(/&[#a-zA-Z0-9]+;/g, function (ent) {
                    return new Array(ent.length + 1).join(' ');
                });
                tokenize(text, i, tokens);
            }
            if (lt >= n) {
                break;
            }
            var end;
            if (code.substr(lt, 4) === '<!--') {
                end = code.indexOf('-->', lt + 4);
                end = end === -1 ? n : end + 3;
            } else {
                end = code.indexOf('>', lt + 1);
                end = end === -1 ? n : end + 1;
                var raw = /^<(script|style)\b/.exec(lower.substr(lt, 8));
                if (raw) {
                    var close = lower.indexOf('</' + raw[1], end);
                    end = close === -1 ? n : close;
                }
            }
            i = end;
        }
        return tokens;
    }

    function textNodes(body) {
        var doc = body.ownerDocument;
        var walker = doc.createTreeWalker(body, 4, {
            acceptNode: function (node) {
                var parent = node.parentNode && node.parentNode.nodeName;
                return parent === 'SCRIPT' || parent === 'STYLE' ? 2 : 1;
            },
        });
        var nodes = [];
        var node;
        while ((node = walker.nextNode())) {
            nodes.push(node);
        }
        return nodes;
    }

    function occurrenceIndex(tokens, target) {
        var count = 0;
        for (var i = 0; i < tokens.length && tokens[i] !== target; i++) {
            if (tokens[i].word === target.word) {
                count++;
            }
        }
        return count;
    }

    function initPaneSync(split, editor, codeMirror) {
        var wrap = split.closest('[data-he-split-wrap]');
        var toggle = wrap ? wrap.querySelector('[data-he-sync-toggle]') : null;
        if (!codeMirror || !toggle) {
            return;
        }

        var storageKey = 'cabinet-he-pane-sync';
        try {
            if (window.localStorage.getItem(storageKey) === '0') {
                toggle.checked = false;
            }
        } catch (e) {
            // ignore
        }

        var ignoreUntil = { code: 0, visual: 0 };
        var codeMark = null;

        function enabled() {
            return toggle.checked && editor.mode === 'wysiwyg' && !!editor.document;
        }

        function visualWindow() {
            return editor.document ? editor.document.getWindow().$ : null;
        }

        function visualBody() {
            return editor.document ? editor.document.getBody().$ : null;
        }

        function clearMarks() {
            if (codeMark) {
                codeMark.clear();
                codeMark = null;
            }
            var win = visualWindow();
            if (win && win.CSS && win.CSS.highlights) {
                win.CSS.highlights.delete(SYNC_HIGHLIGHT);
            }
        }

        function scrollRatio(top, scrollHeight, clientHeight) {
            var max = scrollHeight - clientHeight;
            return max > 0 ? Math.min(1, Math.max(0, top / max)) : 0;
        }

        function scrollVisualTo(ratio) {
            var win = visualWindow();
            if (!win) {
                return;
            }
            var el = win.document.scrollingElement || win.document.documentElement;
            ignoreUntil.visual = Date.now() + 120;
            win.scrollTo(0, ratio * Math.max(0, el.scrollHeight - win.innerHeight));
        }

        codeMirror.on('scroll', function () {
            if (!enabled() || Date.now() < ignoreUntil.code) {
                return;
            }
            var info = codeMirror.getScrollInfo();
            scrollVisualTo(scrollRatio(info.top, info.height, info.clientHeight));
        });

        function onVisualScroll() {
            if (!enabled() || Date.now() < ignoreUntil.visual) {
                return;
            }
            var win = visualWindow();
            var el = win.document.scrollingElement || win.document.documentElement;
            var ratio = scrollRatio(win.scrollY, el.scrollHeight, win.innerHeight);
            var info = codeMirror.getScrollInfo();
            ignoreUntil.code = Date.now() + 120;
            codeMirror.scrollTo(null, ratio * Math.max(0, info.height - info.clientHeight));
        }

        function highlightInVisual(target, nth) {
            var body = visualBody();
            var win = visualWindow();
            if (!body || !win) {
                return;
            }
            var nodes = textNodes(body);
            var seen = 0;
            for (var i = 0; i < nodes.length; i++) {
                var tokens = tokenize(nodes[i].data, 0, []);
                for (var j = 0; j < tokens.length; j++) {
                    if (tokens[j].word !== target || seen++ < nth) {
                        continue;
                    }
                    var range = win.document.createRange();
                    range.setStart(nodes[i], tokens[j].start);
                    range.setEnd(nodes[i], tokens[j].end);
                    if (win.CSS && win.CSS.highlights && typeof win.Highlight === 'function') {
                        win.CSS.highlights.set(SYNC_HIGHLIGHT, new win.Highlight(range));
                    }
                    var rect = range.getBoundingClientRect();
                    if (rect.top < 0 || rect.bottom > win.innerHeight) {
                        ignoreUntil.visual = Date.now() + 200;
                        win.scrollBy(0, rect.top - win.innerHeight / 3);
                    }
                    return;
                }
            }
        }

        function highlightInCode(target, nth) {
            var tokens = codeTokens(codeMirror.getValue());
            var seen = 0;
            for (var i = 0; i < tokens.length; i++) {
                if (tokens[i].word !== target || seen++ < nth) {
                    continue;
                }
                var from = codeMirror.posFromIndex(tokens[i].start);
                var to = codeMirror.posFromIndex(tokens[i].end);
                codeMark = codeMirror.markText(from, to, { className: 'cabinet-he-sync-mark' });
                ignoreUntil.code = Date.now() + 200;
                codeMirror.scrollIntoView({ from: from, to: to }, 80);
                return;
            }
        }

        var fromCode = debounce(function () {
            if (!enabled() || !codeMirror.hasFocus() || codeMirror.somethingSelected()) {
                return;
            }
            clearMarks();
            var index = codeMirror.indexFromPos(codeMirror.getCursor());
            var tokens = codeTokens(codeMirror.getValue());
            for (var i = 0; i < tokens.length; i++) {
                if (tokens[i].start <= index && index <= tokens[i].end) {
                    highlightInVisual(tokens[i].word, occurrenceIndex(tokens, tokens[i]));
                    return;
                }
            }
        }, 150);

        var fromVisual = debounce(function () {
            if (!enabled()) {
                return;
            }
            var win = visualWindow();
            var sel = win && win.getSelection();
            if (!sel || !sel.isCollapsed || !sel.focusNode || sel.focusNode.nodeType !== 3) {
                return;
            }
            clearMarks();
            var nodes = textNodes(visualBody());
            var before = [];
            for (var i = 0; i < nodes.length; i++) {
                var tokens = tokenize(nodes[i].data, 0, []);
                if (nodes[i] !== sel.focusNode) {
                    before = before.concat(tokens);
                    continue;
                }
                for (var j = 0; j < tokens.length; j++) {
                    if (tokens[j].start <= sel.focusOffset && sel.focusOffset <= tokens[j].end) {
                        var all = before.concat(tokens.slice(0, j + 1));
                        highlightInCode(tokens[j].word, occurrenceIndex(all, all[all.length - 1]));
                        return;
                    }
                }
                return;
            }
        }, 150);

        codeMirror.on('cursorActivity', fromCode);

        function bindVisual() {
            var win = visualWindow();
            if (!win) {
                return;
            }
            // setData переписывает iframe через document.open: объект document тот же,
            // но слушатели и <head> стёрты. Повторный addEventListener с той же функцией — no-op.
            var doc = win.document;
            if (doc.head && !doc.getElementById('cabinet-he-sync-style')) {
                var style = doc.createElement('style');
                style.id = 'cabinet-he-sync-style';
                style.textContent = '::highlight(' + SYNC_HIGHLIGHT + '){background-color:#fde68a;color:inherit;}';
                doc.head.appendChild(style);
            }
            doc.addEventListener('scroll', onVisualScroll, { passive: true });
            doc.addEventListener('mouseup', fromVisual);
            doc.addEventListener('keyup', fromVisual);
        }

        editor.on('contentDom', bindVisual);
        bindVisual();

        toggle.addEventListener('change', function () {
            try {
                window.localStorage.setItem(storageKey, toggle.checked ? '1' : '0');
            } catch (e) {
                // ignore
            }
            if (!toggle.checked) {
                clearMarks();
            }
        });
    }

    function initSplitEditor(root) {
        var split = root.querySelector('[data-he-split-editor]');
        if (!split) {
            return;
        }

        if (typeof window.jQuery === 'undefined' || !window.jQuery.fn.ckeditor || typeof window.CKEDITOR === 'undefined') {
            return;
        }

        var editorId = split.getAttribute('data-he-editor-id') || 'description';
        var lang = root.getAttribute('data-he-lang') || 'ru';
        var sourceEl = split.querySelector('[data-he-html-source]');
        var metaEl = split.querySelector('[data-he-html-meta]');
        var copyBtn = split.querySelector('[data-he-copy-html]');
        var $textarea = window.jQuery('#' + editorId);

        if (!sourceEl || !$textarea.length) {
            return;
        }

        var codeMirror = initHtmlCodeMirror(sourceEl);
        initCodeToolbar(split, codeMirror);

        $textarea.ckeditor({
            language: lang,
            height: 360,
        });

        var editor = window.CKEDITOR.instances[editorId];
        if (!editor) {
            return;
        }

        initPaneSync(split, editor, codeMirror);

        var syncingFromSource = false;
        var syncingFromEditor = false;
        // Источник правды при сохранении — окно, где правили последним: код догоняет визуал с debounce.
        var lastEdited = null;

        function currentHtml() {
            if (!codeMirror || lastEdited === 'visual') {
                return editor.getData();
            }
            return codeMirror.getValue();
        }

        editor.on('change', function () {
            if (!syncingFromSource && editor.focusManager && editor.focusManager.hasFocus) {
                lastEdited = 'visual';
            }
        });
        if (codeMirror) {
            codeMirror.on('change', function (cm, change) {
                if (!syncingFromEditor && change.origin !== 'setValue') {
                    lastEdited = 'code';
                }
            });
        }

        function updateMeta(html) {
            if (!metaEl) {
                return;
            }
            var htmlLen = (html || '').length;
            var textLen = plainTextLength(html);
            metaEl.textContent = htmlLen.toLocaleString('ru-RU') + ' ' + (metaEl.getAttribute('data-he-html-chars-label') || 'chars HTML')
                + ' · ' + textLen.toLocaleString('ru-RU') + ' ' + (metaEl.getAttribute('data-he-text-chars-label') || 'chars text');
        }

        // CKEditor нормализует недописанный HTML (<p>&nbsp;</p>, закрывающие теги) —
        // нельзя писать его обратно в код, пока пользователь там печатает.
        function codeHasFocus() {
            return !!(codeMirror && codeMirror.hasFocus());
        }

        function readHtmlSource() {
            return codeMirror ? codeMirror.getValue() : sourceEl.value;
        }

        function writeHtmlSource(html) {
            html = html || '';
            if (codeMirror) {
                if (codeMirror.getValue() === html) {
                    updateMeta(html);
                    return;
                }
                // setValue генерирует change → раньше это через debounce звало editor.setData
                // и сбрасывало курсор в визуальном редакторе при паузе в наборе.
                syncingFromEditor = true;
                try {
                    var scrollInfo = codeMirror.getScrollInfo();
                    var cursor = codeMirror.getCursor();
                    codeMirror.setValue(html);
                    codeMirror.setCursor(cursor);
                    codeMirror.scrollTo(scrollInfo.left, scrollInfo.top);
                } finally {
                    syncingFromEditor = false;
                }
                updateMeta(html);
                return;
            }
            if (sourceEl.value !== html) {
                sourceEl.value = html;
            }
            updateMeta(html);
        }

        var syncToSource = debounce(function () {
            if (syncingFromSource || syncingFromEditor || codeHasFocus()) {
                return;
            }
            writeHtmlSource(editor.getData());
        }, 200);

        var editorApi = {
            getHtml: function () {
                return editor.getData();
            },
            setHtml: function (html) {
                syncingFromSource = true;
                editor.setData(html || '', {
                    callback: function () {
                        syncingFromSource = false;
                        writeHtmlSource(editor.getData());
                    },
                });
            },
        };

        editor.on('instanceReady', function () {
            writeHtmlSource(editor.getData());
            initSplitLayout(split, editor, codeMirror);
            initPresets(root, editorApi);
            initPublicShare(root, editorApi);
        });
        editor.on('change', syncToSource);
        editor.on('mode', syncToSource);
        editor.on('blur', function () {
            if (syncingFromSource || syncingFromEditor || codeHasFocus()) {
                return;
            }
            writeHtmlSource(editor.getData());
        });

        var syncToEditor = debounce(function () {
            if (syncingFromEditor || syncingFromSource) {
                return;
            }
            var html = readHtmlSource();
            // setData всегда сбрасывает selection — не трогаем CKEditor без реальной правки HTML.
            if (editor.getData() === html) {
                updateMeta(html);
                return;
            }
            syncingFromSource = true;
            editor.setData(html, {
                callback: function () {
                    syncingFromSource = false;
                    updateMeta(html);
                },
            });
        }, 450);

        if (codeMirror) {
            codeMirror.on('change', function () {
                if (syncingFromEditor) {
                    return;
                }
                syncToEditor();
            });
        } else {
            sourceEl.addEventListener('input', syncToEditor);
        }

        if (copyBtn) {
            copyBtn.addEventListener('click', function () {
                var html = readHtmlSource() || editor.getData();
                if (!html) {
                    return;
                }

                function markCopied() {
                    var original = copyBtn.innerHTML;
                    copyBtn.disabled = true;
                    copyBtn.innerHTML = '<i class="bi bi-check-lg me-1" aria-hidden="true"></i>' + (copyBtn.getAttribute('data-he-copied-label') || 'Copied');
                    setTimeout(function () {
                        copyBtn.disabled = false;
                        copyBtn.innerHTML = original;
                    }, 2000);
                }

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(html).then(markCopied).catch(function () {
                        sourceEl.select();
                        document.execCommand('copy');
                        markCopied();
                    });
                } else if (codeMirror) {
                    var ta = document.createElement('textarea');
                    ta.value = html;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'absolute';
                    ta.style.left = '-9999px';
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                    markCopied();
                } else {
                    sourceEl.select();
                    document.execCommand('copy');
                    markCopied();
                }
            });
        }

        var form = root.querySelector('form');
        if (form) {
            initSaving(root, form, editor, codeMirror, $textarea, currentHtml);
        }
    }

    function initSaving(root, form, editor, codeMirror, $textarea, currentHtml) {
        var bar = root.querySelector('[data-he-save-bar]');
        var statusEl = bar ? bar.querySelector('[data-he-save-status]') : null;
        var ajaxEnabled = form.hasAttribute('data-he-save-form') && typeof window.fetch === 'function';
        var saving = false;
        var savedHtml = null;
        var leaving = false;

        function label(name, fallback) {
            return (bar && bar.getAttribute('data-he-label-' + name)) || fallback;
        }

        function setStatus(text, tone) {
            if (!statusEl) {
                return;
            }
            statusEl.textContent = text || '';
            statusEl.classList.remove('text-muted', 'text-success', 'text-danger', 'text-warning');
            statusEl.classList.add(tone ? 'text-' + tone : 'text-muted');
        }

        var titleInput = form.querySelector('[data-he-text-title]');
        var savedTitle = titleInput ? titleInput.value : '';

        function isDirty() {
            if (titleInput && titleInput.value !== savedTitle) {
                return true;
            }
            return savedHtml !== null && currentHtml() !== savedHtml;
        }

        function refreshDirty() {
            if (!saving && isDirty()) {
                setStatus(label('dirty', 'Unsaved changes'), 'warning');
            }
        }

        var kbd = bar ? bar.querySelector('.cabinet-he-save-kbd') : null;
        if (kbd && /Mac|iPhone|iPad/.test(navigator.platform || '')) {
            kbd.textContent = '⌘S';
        }

        editor.on('instanceReady', function () {
            savedHtml = currentHtml();
        });
        editor.on('change', debounce(refreshDirty, 300));
        if (codeMirror) {
            codeMirror.on('change', debounce(refreshDirty, 300));
        }
        if (titleInput) {
            titleInput.addEventListener('input', debounce(refreshDirty, 300));
        }

        function firstError(data) {
            if (data && data.errors) {
                var keys = Object.keys(data.errors);
                if (keys.length && data.errors[keys[0]] && data.errors[keys[0]][0]) {
                    return data.errors[keys[0]][0];
                }
            }
            return data && data.message;
        }

        function saveInBackground() {
            if (saving) {
                return;
            }
            var html = currentHtml();
            var title = titleInput ? titleInput.value : '';
            saving = true;
            setStatus(label('saving', 'Saving…'));
            var body = new FormData(form);
            body.set('description', html);
            body.delete('exit');

            fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            }).then(function (response) {
                return response.json().catch(function () {
                    return {};
                }).then(function (data) {
                    if (!response.ok || !data.ok) {
                        throw new Error(firstError(data) || ('HTTP ' + response.status));
                    }
                    return data;
                });
            }).then(function (data) {
                savedHtml = html;
                savedTitle = title;
                // Первое сохранение нового текста: дальше обновляем его, а не создаём копии.
                if (data.update_url && data.id) {
                    form.action = data.update_url;
                    var idInput = form.querySelector('[data-he-description-id]');
                    if (!idInput) {
                        idInput = document.createElement('input');
                        idInput.type = 'hidden';
                        idInput.name = 'description_id';
                        idInput.setAttribute('data-he-description-id', '');
                        form.appendChild(idInput);
                    }
                    idInput.value = data.id;
                    if (data.edit_url && window.history && window.history.replaceState) {
                        window.history.replaceState(null, '', data.edit_url);
                    }
                }
                setStatus(label('saved', 'Saved at') + ' ' + (data.saved_at || ''), 'success');
            }).catch(function (error) {
                setStatus(label('error', 'Not saved') + ': ' + (error.message || 'Error'), 'danger');
            }).finally(function () {
                saving = false;
                refreshDirty();
            });
        }

        function prepareNativeSubmit() {
            var html = currentHtml();
            if (typeof editor.updateElement === 'function') {
                editor.updateElement();
            }
            if ($textarea && $textarea.length) {
                $textarea.val(html);
            }
            leaving = true;
        }

        form.addEventListener('submit', function (event) {
            var exit = event.submitter && event.submitter.hasAttribute('data-he-save-exit');
            if (!ajaxEnabled || exit) {
                prepareNativeSubmit();
                return;
            }
            event.preventDefault();
            saveInBackground();
        });

        // Кнопка «Сохранить» в тулбаре CKEditor делает form.submit() в обход submit-события.
        editor.on('beforeCommandExec', function (evt) {
            if (evt.data && evt.data.name === 'save') {
                evt.cancel();
                if (ajaxEnabled) {
                    saveInBackground();
                } else {
                    prepareNativeSubmit();
                    form.submit();
                }
            }
        });

        function isSaveShortcut(event) {
            return (event.ctrlKey || event.metaKey) && !event.altKey && (event.key === 's' || event.key === 'S' || event.key === 'ы' || event.key === 'Ы' || event.keyCode === 83);
        }

        document.addEventListener('keydown', function (event) {
            if (ajaxEnabled && isSaveShortcut(event)) {
                event.preventDefault();
                saveInBackground();
            }
        }, true);

        // Внутри iframe визуального окна document-слушатель не видит нажатий — отдаём Ctrl/⌘+S самому CKEditor.
        editor.on('instanceReady', function () {
            if (window.CKEDITOR && editor.getCommand('save')) {
                editor.setKeystroke(window.CKEDITOR.CTRL + 83, 'save');
            }
        });

        window.addEventListener('beforeunload', function (event) {
            if (!leaving && isDirty()) {
                event.preventDefault();
                event.returnValue = label('leave', '');
                return event.returnValue;
            }
        });
    }

    function initPublicShare(root, editorApi) {
        var panel = root.querySelector('#cabinet-he-public-share');
        if (!panel || !editorApi) {
            return;
        }

        var descriptionId = panel.getAttribute('data-description-id');
        var createUrl = panel.getAttribute('data-create-url');
        var revokeUrl = panel.getAttribute('data-revoke-url');
        var revokeConfirm = panel.getAttribute('data-revoke-confirm') || '';
        var copiedLabel = panel.getAttribute('data-copied-label') || 'Copied';
        var validUntilLabel = panel.getAttribute('data-valid-until-label') || '';
        var createLabelText = panel.getAttribute('data-create-label') || 'Create public link';
        var refreshLabelText = panel.getAttribute('data-refresh-label') || 'Refresh public link';
        var urlInput = panel.querySelector('#cabinet-he-public-share-url');
        var expiresBadge = panel.querySelector('#cabinet-he-public-share-expires');
        var copyBtn = panel.querySelector('#cabinet-he-public-share-copy');
        var createBtn = panel.querySelector('#cabinet-he-public-share-create');
        var revokeBtn = panel.querySelector('#cabinet-he-public-share-revoke');

        function setCreateButtonLabel(isRefresh) {
            if (!createBtn) {
                return;
            }
            var label = isRefresh ? refreshLabelText : createLabelText;
            createBtn.innerHTML = '<i class="bi bi-link-45deg me-1" aria-hidden="true"></i>' + label;
        }

        function setControlsEnabled(hasLink) {
            if (copyBtn) {
                copyBtn.disabled = !hasLink;
            }
            if (revokeBtn) {
                revokeBtn.disabled = !hasLink;
            }
        }

        if (copyBtn && urlInput) {
            copyBtn.addEventListener('click', function () {
                if (!urlInput.value) {
                    return;
                }
                urlInput.select();
                urlInput.setSelectionRange(0, urlInput.value.length);
                var done = function () {
                    var original = copyBtn.innerHTML;
                    copyBtn.innerHTML = '<i class="bi bi-check2 me-1" aria-hidden="true"></i>' + copiedLabel;
                    setTimeout(function () {
                        copyBtn.innerHTML = original;
                    }, 1600);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(urlInput.value).then(done).catch(function () {
                        document.execCommand('copy');
                        done();
                    });
                } else {
                    document.execCommand('copy');
                    done();
                }
            });
        }

        if (createBtn && createUrl && descriptionId) {
            createBtn.addEventListener('click', function () {
                createBtn.disabled = true;
                fetch(createUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        description_id: parseInt(descriptionId, 10),
                        html: editorApi.getHtml(),
                    }),
                }).then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (data) {
                        if (!response.ok || !data.success) {
                            throw new Error(data.message || 'Error');
                        }
                        if (urlInput) {
                            urlInput.value = data.url || '';
                        }
                        if (expiresBadge) {
                            expiresBadge.textContent = (validUntilLabel ? validUntilLabel + ' ' : '') + (data.expires_at || '');
                            expiresBadge.classList.remove('d-none', 'text-bg-secondary');
                            expiresBadge.classList.add('text-bg-success');
                        }
                        setControlsEnabled(true);
                        setCreateButtonLabel(true);
                    });
                }).catch(function (error) {
                    window.alert(error.message || 'Error');
                }).finally(function () {
                    createBtn.disabled = false;
                });
            });
        }

        if (revokeBtn && revokeUrl && descriptionId) {
            revokeBtn.addEventListener('click', function () {
                if (!window.confirm(revokeConfirm)) {
                    return;
                }
                revokeBtn.disabled = true;
                fetch(revokeUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        description_id: parseInt(descriptionId, 10),
                    }),
                }).then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (data) {
                        if (!response.ok || !data.success) {
                            throw new Error(data.message || 'Error');
                        }
                        if (urlInput) {
                            urlInput.value = '';
                        }
                        if (expiresBadge) {
                            expiresBadge.textContent = '';
                            expiresBadge.classList.add('d-none');
                        }
                        setControlsEnabled(false);
                        setCreateButtonLabel(false);
                    });
                }).catch(function (error) {
                    window.alert(error.message || 'Error');
                }).finally(function () {
                    revokeBtn.disabled = false;
                });
            });
        }
    }

    function initListShare(root) {
        var buttons = root.querySelectorAll('[data-he-list-share]');
        var modalEl = root.querySelector('#cabinet-he-list-share-modal');
        if (!buttons.length || !modalEl) {
            return;
        }

        var createUrl = root.getAttribute('data-he-list-share-create-url') || '';
        var copiedLabel = root.getAttribute('data-he-list-share-copied') || 'Copied';
        var validUntilLabel = root.getAttribute('data-he-list-share-valid-until') || '';
        var errorFallback = root.getAttribute('data-he-list-share-error') || 'Error';
        var urlInput = modalEl.querySelector('[data-he-list-share-url]');
        var expiresBadge = modalEl.querySelector('[data-he-list-share-expires]');
        var copyBtn = modalEl.querySelector('[data-he-list-share-copy]');
        var modal = null;

        if (window.bootstrap && window.bootstrap.Modal) {
            modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
        }

        function showModal() {
            if (modal) {
                modal.show();
                return;
            }
            modalEl.classList.add('show');
            modalEl.style.display = 'block';
            modalEl.removeAttribute('aria-hidden');
        }

        function copyUrl() {
            if (!urlInput || !urlInput.value) {
                return;
            }
            urlInput.select();
            urlInput.setSelectionRange(0, urlInput.value.length);
            var done = function () {
                if (!copyBtn) {
                    return;
                }
                var original = copyBtn.innerHTML;
                copyBtn.innerHTML = '<i class="bi bi-check2 me-1" aria-hidden="true"></i>' + copiedLabel;
                setTimeout(function () {
                    copyBtn.innerHTML = original;
                }, 1600);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(urlInput.value).then(done).catch(function () {
                    document.execCommand('copy');
                    done();
                });
            } else {
                document.execCommand('copy');
                done();
            }
        }

        if (copyBtn) {
            copyBtn.addEventListener('click', copyUrl);
        }

        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var descriptionId = parseInt(btn.getAttribute('data-description-id') || '0', 10);
                if (!descriptionId || !createUrl) {
                    return;
                }

                btn.disabled = true;
                fetch(createUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        description_id: descriptionId,
                    }),
                }).then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (data) {
                        if (!response.ok || !data.success) {
                            throw new Error(data.message || errorFallback);
                        }
                        if (urlInput) {
                            urlInput.value = data.url || '';
                        }
                        if (expiresBadge) {
                            if (data.expires_at) {
                                expiresBadge.textContent = (validUntilLabel ? validUntilLabel + ' ' : '') + data.expires_at;
                                expiresBadge.classList.remove('d-none');
                            } else {
                                expiresBadge.classList.add('d-none');
                            }
                        }
                        showModal();
                        copyUrl();
                    });
                }).catch(function (error) {
                    window.alert(error.message || errorFallback);
                }).finally(function () {
                    btn.disabled = false;
                });
            });
        });
    }

    document.querySelectorAll('.cabinet-html-editor-page').forEach(function (root) {
        if (window.bootstrap && window.bootstrap.Tooltip) {
            root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
                new window.bootstrap.Tooltip(el);
            });
        }

        var activateProject = initProjectTabs(root);
        initSearch(root, activateProject);
        initSplitEditor(root);
        initListShare(root);
    });
}(window, document));
