/**
 * Transleti Translator — Visual Translation Editor
 *
 * Main sidebar logic: language selector, string list, edit panel,
 * save via AJAX, keyboard shortcuts, postMessage with preview iframe.
 *
 * Depends on transletiEditor object (wp_localize_script).
 */
(function () {
    'use strict';

    // --- Config from PHP ---
    var config = window.transletiEditor || {};
    var ajaxUrl = config.ajaxUrl || '/wp-admin/admin-ajax.php';
    var nonce = config.nonce || '';
    var defaultLang = config.defaultLanguage || 'en_US';
    var secondaryLangs = config.secondaryLanguages || [];
    var languages = config.languages || {};
    var urlSlugs = config.urlSlugs || {};
    var previewUrl = config.previewUrl || '/';
    var homeUrl = config.homeUrl || '/';
    var strings = config.strings || {};

    // --- State ---
    // Prefer the language PHP detected from the request URL (e.g. /ar/foo/ →
    // 'ar') so the editor opens with the same target the user navigated to.
    var initialLang = config.initialLanguage || '';
    var currentLang = (initialLang && secondaryLangs.indexOf(initialLang) !== -1)
        ? initialLang
        : (secondaryLangs[0] || '');
    // Deep-link to a specific string from the admin notice (consumed once on
    // first page-strings event).
    var pendingTargetString = config.targetString || '';
    var pageStrings = [];       // [{translateId, group, original}]
    var translationCache = {};  // {original: {translated, status, id}}
    var currentIndex = -1;
    var isDirty = false;
    var isSaving = false;

    // --- DOM refs ---
    var langSelect, urlInput, urlGoBtn;
    var stringSelect, stringCounter, prevBtn, nextBtn;
    var editPanel, emptyState;
    var originalText, originalLang, translationLang, translationStatus;
    var translationInput, saveBtn, discardBtn, autoBtn;
    var iframe;

    // ========================================================================
    // Initialization
    // ========================================================================

    function init() {
        cacheDom();
        populateLanguages();
        bindEvents();
        loadPreview(previewUrl);
    }

    function cacheDom() {
        langSelect     = document.getElementById('transleti-language-select');
        urlInput       = document.getElementById('transleti-url-input');
        urlGoBtn       = document.getElementById('transleti-url-go');
        stringSelect   = document.getElementById('transleti-string-select');
        stringCounter  = document.getElementById('transleti-string-counter');
        prevBtn        = document.getElementById('transleti-prev-string');
        nextBtn        = document.getElementById('transleti-next-string');
        editPanel      = document.getElementById('transleti-edit-panel');
        emptyState     = document.getElementById('transleti-empty-state');
        originalText   = document.getElementById('transleti-original-text');
        originalLang   = document.getElementById('transleti-original-lang');
        translationLang   = document.getElementById('transleti-translation-lang');
        translationStatus = document.getElementById('transleti-translation-status');
        translationInput  = document.getElementById('transleti-translation-input');
        saveBtn        = document.getElementById('transleti-save-translation');
        discardBtn     = document.getElementById('transleti-discard-translation');
        autoBtn        = document.getElementById('transleti-auto-translate');
        iframe         = document.getElementById('transleti-preview-iframe');
    }

    /**
     * Populate language dropdown with secondary languages.
     */
    function populateLanguages() {
        if (!langSelect) return;
        langSelect.innerHTML = '';

        secondaryLangs.forEach(function (lang) {
            var data = languages[lang] || {};
            var opt = document.createElement('option');
            opt.value = lang;
            opt.textContent = (data.english_name || lang) +
                (data.native_name && data.native_name !== data.english_name
                    ? ' (' + data.native_name + ')'
                    : '');
            langSelect.appendChild(opt);
        });

        if (currentLang) {
            langSelect.value = currentLang;
        }

        updateLangBadges();
    }

    function updateLangBadges() {
        var defData = languages[defaultLang] || {};
        var curData = languages[currentLang] || {};
        if (originalLang)    originalLang.textContent = defData.iso || 'EN';
        if (translationLang) translationLang.textContent = curData.iso || '??';
    }

    // ========================================================================
    // Events
    // ========================================================================

    function bindEvents() {
        // Language change
        if (langSelect) {
            langSelect.addEventListener('change', function () {
                confirmDiscard(function () {
                    currentLang = langSelect.value;
                    updateLangBadges();
                    navigateToLang(currentLang);
                });
            });
        }

        // URL bar
        if (urlGoBtn) {
            urlGoBtn.addEventListener('click', function () {
                navigateToPath(urlInput.value);
            });
        }
        if (urlInput) {
            urlInput.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') navigateToPath(urlInput.value);
            });
        }

        // String select
        if (stringSelect) {
            stringSelect.addEventListener('change', function () {
                var idx = parseInt(stringSelect.value, 10);
                if (!isNaN(idx)) {
                    confirmDiscard(function () {
                        selectString(idx);
                    });
                }
            });
        }

        // Prev / Next
        if (prevBtn) prevBtn.addEventListener('click', function () { navigateString(-1); });
        if (nextBtn) nextBtn.addEventListener('click', function () { navigateString(1); });

        // Save / Discard / Auto
        if (saveBtn)    saveBtn.addEventListener('click', saveTranslation);
        if (discardBtn) discardBtn.addEventListener('click', function () { discardChanges(); });
        if (autoBtn)    autoBtn.addEventListener('click', autoTranslate);

        // Track dirty state
        if (translationInput) {
            translationInput.addEventListener('input', function () {
                isDirty = true;
            });
        }

        // Keyboard shortcuts
        document.addEventListener('keydown', function (e) {
            // Ctrl+S — save
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                e.preventDefault();
                if (currentIndex >= 0) saveTranslation();
            }
            // Ctrl+Alt+ArrowDown — next string
            if ((e.ctrlKey || e.metaKey) && e.altKey && e.key === 'ArrowDown') {
                e.preventDefault();
                navigateString(1);
            }
            // Ctrl+Alt+ArrowUp — prev string
            if ((e.ctrlKey || e.metaKey) && e.altKey && e.key === 'ArrowUp') {
                e.preventDefault();
                navigateString(-1);
            }
        });

        // PostMessage from iframe
        window.addEventListener('message', handleIframeMessage);
    }

    // ========================================================================
    // Iframe communication
    // ========================================================================

    function handleIframeMessage(e) {
        if (!e.data || e.data.source !== 'transleti-preview') return;

        switch (e.data.type) {
            case 'page-strings':
                onPageStrings(e.data.data);
                break;
            case 'string-selected':
                onStringSelected(e.data.data);
                break;
            case 'navigate':
                onIframeNavigate(e.data.data);
                break;
        }
    }

    function sendToIframe(type, data) {
        if (iframe && iframe.contentWindow) {
            iframe.contentWindow.postMessage({
                source: 'transleti-editor',
                type: type,
                data: data
            }, '*');
        }
    }

    /**
     * Handle page strings received from iframe.
     */
    function onPageStrings(data) {
        pageStrings = data.strings || [];
        if (data.url) {
            urlInput.value = data.url;
        }

        populateStringDropdown();

        // If we were asked to jump to a specific string (admin notice deep-link),
        // resolve it now while pageStrings is fresh. fetchTranslations()
        // re-selects currentIndex once translation cache loads, so the badge
        // and translation field populate correctly.
        if (pendingTargetString) {
            var targetIdx = findStringIndexByOriginal(pendingTargetString);
            if (targetIdx >= 0) {
                currentIndex = targetIdx;
                if (stringSelect) stringSelect.value = targetIdx;
            }
            pendingTargetString = '';
        }

        fetchTranslations();
    }

    function findStringIndexByOriginal(text) {
        var needle = (text || '').trim();
        if (!needle) return -1;
        // 1) exact match (after trim).
        for (var i = 0; i < pageStrings.length; i++) {
            if ((pageStrings[i].original || '').trim() === needle) return i;
        }
        // 2) substring fallback — the dictionary stores segment-level strings
        //    (split on <br>, sentence boundaries) while the preview iframe
        //    collects whole paragraphs. Land the editor on the parent block
        //    so the admin sees the offending text in context. Prefer the
        //    shortest containing block to avoid matching huge sections that
        //    happen to embed the needle.
        var bestIdx = -1, bestLen = Infinity;
        for (var j = 0; j < pageStrings.length; j++) {
            var hay = (pageStrings[j].original || '').trim();
            if (hay.length >= needle.length && hay.indexOf(needle) !== -1 && hay.length < bestLen) {
                bestIdx = j;
                bestLen = hay.length;
            }
        }
        return bestIdx;
    }

    /**
     * Handle string selected by clicking in iframe.
     *
     * Two lookups: first by translateId, then by original text. The iframe
     * dedups pageStrings by text to keep the dropdown clean, so when the same
     * string appears multiple times in the DOM (e.g. an <h1>INICIO</h1> and a
     * menu <a>INICIO</a>) only the first instance's translateId lives in the
     * editor's array. Clicking the second instance sends an unknown id; the
     * fallback resolves it to the surviving entry so editing still works.
     */
    function onStringSelected(data) {
        var idx = findStringIndex(data.translateId);
        if (idx < 0 && data.original) {
            idx = findStringIndexByOriginal(data.original);
        }
        if (idx >= 0) {
            confirmDiscard(function () {
                selectString(idx);
            });
        }
    }

    /**
     * Handle navigation within iframe.
     */
    function onIframeNavigate(data) {
        if (data.url) {
            urlInput.value = data.url.replace(/[?&]transleti-edit=preview/, '');
        }
    }

    // ========================================================================
    // Preview navigation
    // ========================================================================

    function loadPreview(url) {
        if (!iframe) return;
        // Ensure preview flag
        var u;
        try {
            u = new URL(url, location.origin);
        } catch (ex) {
            u = new URL(homeUrl, location.origin);
        }
        u.searchParams.set('transleti-edit', 'preview');
        iframe.src = u.href;
    }

    function navigateToLang(lang) {
        var slug = urlSlugs[lang] || '';
        var path = urlInput.value || '/';
        // Strip existing language slug from path
        for (var code in urlSlugs) {
            if (urlSlugs.hasOwnProperty(code)) {
                var s = urlSlugs[code];
                if (path.indexOf('/' + s + '/') === 0) {
                    path = path.substring(('/' + s).length);
                    break;
                }
            }
        }
        var newPath = slug ? '/' + slug + path : path;
        loadPreview(homeUrl + newPath);
    }

    function navigateToPath(path) {
        if (!path) path = '/';
        var slug = urlSlugs[currentLang] || '';
        // Prepend language slug if not present
        if (slug && path.indexOf('/' + slug + '/') !== 0 && path.indexOf('/' + slug) !== 0) {
            path = '/' + slug + (path.startsWith('/') ? path : '/' + path);
        }
        loadPreview(homeUrl + path);
    }

    // ========================================================================
    // String list management
    // ========================================================================

    function populateStringDropdown() {
        if (!stringSelect) return;
        stringSelect.innerHTML = '';

        if (pageStrings.length === 0) {
            var opt = document.createElement('option');
            opt.value = '';
            opt.textContent = strings.noStrings || 'No translatable strings found';
            stringSelect.appendChild(opt);
            updateCounter();
            showEmptyState();
            return;
        }

        var defaultOpt = document.createElement('option');
        defaultOpt.value = '';
        defaultOpt.textContent = '— Select a string —';
        stringSelect.appendChild(defaultOpt);

        pageStrings.forEach(function (str, i) {
            var opt = document.createElement('option');
            opt.value = i;
            var label = str.original;
            if (label.length > 80) label = label.substring(0, 77) + '...';
            opt.textContent = (i + 1) + '. ' + label;
            stringSelect.appendChild(opt);
        });

        updateCounter();
    }

    function findStringIndex(translateId) {
        for (var i = 0; i < pageStrings.length; i++) {
            if (pageStrings[i].translateId === translateId) return i;
        }
        return -1;
    }

    function selectString(index) {
        if (index < 0 || index >= pageStrings.length) return;

        currentIndex = index;
        isDirty = false;
        var str = pageStrings[index];

        // Update dropdown
        if (stringSelect) stringSelect.value = index;
        updateCounter();

        // Show edit panel
        showEditPanel();

        // Fill original text
        if (originalText) {
            originalText.textContent = str.original;
        }

        // Fill translation
        var cached = translationCache[str.original];
        if (translationInput) {
            translationInput.value = cached ? cached.translated : '';
        }

        // Status badge
        updateStatusBadge(cached ? cached.status : 0);

        // Tell iframe to highlight this element
        sendToIframe('select-string', { translateId: str.translateId });

        // Focus translation input
        if (translationInput) {
            translationInput.focus();
        }
    }

    function navigateString(delta) {
        if (pageStrings.length === 0) return;

        confirmDiscard(function () {
            var newIndex = currentIndex + delta;
            if (newIndex < 0) newIndex = pageStrings.length - 1;
            if (newIndex >= pageStrings.length) newIndex = 0;
            selectString(newIndex);
        });
    }

    function updateCounter() {
        if (!stringCounter) return;
        if (pageStrings.length === 0) {
            stringCounter.textContent = '0/0';
        } else {
            stringCounter.textContent = (currentIndex + 1) + '/' + pageStrings.length;
        }
    }

    function updateStatusBadge(status) {
        if (!translationStatus) return;
        translationStatus.className = 'transleti-edit-status';
        switch (status) {
            case 2:
                translationStatus.textContent = 'Human reviewed';
                translationStatus.classList.add('transleti-status-human');
                break;
            case 1:
                translationStatus.textContent = 'Machine translated';
                translationStatus.classList.add('transleti-status-machine');
                break;
            default:
                translationStatus.textContent = 'Not translated';
                translationStatus.classList.add('transleti-status-new');
        }
    }

    function showEditPanel() {
        if (editPanel) editPanel.style.display = '';
        if (emptyState) emptyState.style.display = 'none';
    }

    function showEmptyState() {
        if (editPanel) editPanel.style.display = 'none';
        if (emptyState) emptyState.style.display = '';
        currentIndex = -1;
    }

    // ========================================================================
    // Fetch translations from server
    // ========================================================================

    function fetchTranslations() {
        if (pageStrings.length === 0) return;

        var originals = pageStrings.map(function (s) { return s.original; });

        ajax('transleti_get_translations', {
            language: currentLang,
            originals: originals
        }, function (data) {
            translationCache = {};
            if (data && Array.isArray(data)) {
                data.forEach(function (item) {
                    translationCache[item.original] = {
                        translated: item.translated || '',
                        status: item.status || 0,
                        id: item.id || 0
                    };
                });
            }

            // Update dropdown labels with translation status
            updateDropdownLabels();

            // If a string was selected, refresh it
            if (currentIndex >= 0 && currentIndex < pageStrings.length) {
                selectString(currentIndex);
            }
        });
    }

    function updateDropdownLabels() {
        if (!stringSelect) return;
        var options = stringSelect.options;
        for (var i = 1; i < options.length; i++) { // skip first "select" option
            var str = pageStrings[i - 1];
            if (!str) continue;
            var cached = translationCache[str.original];
            var prefix = '';
            if (cached && cached.status === 2) prefix = '\u2714 '; // checkmark
            else if (cached && cached.status === 1) prefix = '\u25CB '; // circle
            else prefix = '\u25CF '; // filled circle (untranslated)

            var label = str.original;
            if (label.length > 75) label = label.substring(0, 72) + '...';
            options[i].textContent = prefix + (i) + '. ' + label;
        }
    }

    // ========================================================================
    // Save translation
    // ========================================================================

    function saveTranslation() {
        if (currentIndex < 0 || isSaving) return;

        var str = pageStrings[currentIndex];
        var translated = translationInput ? translationInput.value : '';

        isSaving = true;
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.textContent = strings.saving || 'Saving...';
        }

        var cached = translationCache[str.original] || {};

        ajax('transleti_save_translation', {
            language: currentLang,
            original: str.original,
            translated: translated,
            type: (str.group === 'gettext') ? 'gettext' : 'regular',
            domain: '',
            string_id: cached.id || 0
        }, function () {
            // Update cache
            translationCache[str.original] = {
                translated: translated,
                status: 2, // human reviewed
                id: cached.id || 0
            };

            isDirty = false;
            isSaving = false;

            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = strings.saved || 'Saved!';
                setTimeout(function () {
                    saveBtn.textContent = strings.save || 'Save';
                }, 1500);
            }

            updateStatusBadge(2);
            updateDropdownLabels();

            // Update in iframe
            sendToIframe('update-translation', {
                translateId: str.translateId,
                translated: translated
            });

            showNotice('success', strings.saved || 'Saved!');
        }, function (err) {
            isSaving = false;
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = strings.save || 'Save';
            }
            showNotice('error', 'Error: ' + (err || 'Save failed'));
        });
    }

    function discardChanges() {
        if (currentIndex < 0) return;
        var str = pageStrings[currentIndex];
        var cached = translationCache[str.original];
        if (translationInput) {
            translationInput.value = cached ? cached.translated : '';
        }
        isDirty = false;
    }

    function confirmDiscard(callback) {
        if (!isDirty) {
            callback();
            return;
        }
        if (confirm('You have unsaved changes. Discard them?')) {
            isDirty = false;
            callback();
        }
    }

    // ========================================================================
    // Auto-translate
    // ========================================================================

    function autoTranslate() {
        if (currentIndex < 0) return;

        var str = pageStrings[currentIndex];
        if (autoBtn) {
            autoBtn.disabled = true;
            autoBtn.innerHTML = '<span class="transleti-loading"></span> Translating...';
        }

        ajax('transleti_auto_translate_string', {
            language: currentLang,
            original: str.original
        }, function (data) {
            if (autoBtn) {
                autoBtn.disabled = false;
                autoBtn.innerHTML = '&#9881; ' + (strings.machineTranslate || 'Auto');
            }
            if (data && data.translated && translationInput) {
                translationInput.value = data.translated;
                isDirty = true;
            }
        }, function (err) {
            if (autoBtn) {
                autoBtn.disabled = false;
                autoBtn.innerHTML = '&#9881; ' + (strings.machineTranslate || 'Auto');
            }
            showNotice('error', 'Auto-translate failed: ' + (err || 'Unknown error'));
        });
    }

    // ========================================================================
    // Notifications
    // ========================================================================

    function showNotice(type, message) {
        // Remove existing
        var existing = document.querySelector('.transleti-save-notice');
        if (existing) existing.remove();

        var el = document.createElement('div');
        el.className = 'transleti-save-notice transleti-notice-' + type;
        el.textContent = message;
        document.body.appendChild(el);

        // Trigger reflow then show
        void el.offsetWidth;
        el.classList.add('transleti-notice-show');

        setTimeout(function () {
            el.classList.remove('transleti-notice-show');
            setTimeout(function () { el.remove(); }, 300);
        }, 2000);
    }

    // ========================================================================
    // AJAX helper
    // ========================================================================

    function ajax(action, data, onSuccess, onError) {
        var formData = new FormData();
        formData.append('action', action);
        formData.append('nonce', nonce);

        for (var key in data) {
            if (!data.hasOwnProperty(key)) continue;
            var val = data[key];
            if (Array.isArray(val)) {
                val.forEach(function (v, i) {
                    formData.append(key + '[' + i + ']', v);
                });
            } else {
                formData.append(key, val);
            }
        }

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
        .then(function (r) { return r.json(); })
        .then(function (response) {
            if (response.success) {
                if (onSuccess) onSuccess(response.data);
            } else {
                if (onError) onError(response.data || 'Request failed');
            }
        })
        .catch(function (err) {
            if (onError) onError(err.message || 'Network error');
        });
    }

    // ========================================================================
    // Boot
    // ========================================================================

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
