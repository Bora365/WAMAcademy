/**
 * WAM Akademi — eğitim detay ve yönetim ekranları (Kurs R1).
 *
 * Yalnızca lib.php'deki local_wamakademi_course_page_kind() eşleşen sayfalarda yüklenir.
 * Moodle'ın gezinme, filtre ve form davranışlarını değiştirmez; mevcut bileşenleri
 * (datafilter, dinamik tablo, kayıt penceresi) belgelenmiş veri öznitelikleri üzerinden kullanır.
 */
(function() {
    'use strict';

    var body = document.body;
    if (!body || body.dataset.wamCourseUi === '1') {
        return;
    }
    body.dataset.wamCourseUi = '1';

    var cfg = window.wamCourseConfig || {};
    var str = cfg.strings || {};
    var uid = 0;

    function nextId(prefix) {
        uid += 1;
        return prefix + '-' + uid;
    }

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function(key) {
            if (key === 'text') {
                node.textContent = attrs[key];
            } else if (key === 'className') {
                node.className = attrs[key];
            } else {
                node.setAttribute(key, attrs[key]);
            }
        });
        (children || []).forEach(function(child) {
            node.appendChild(child);
        });
        return node;
    }

    function waitFor(test, timeout) {
        return new Promise(function(resolve) {
            var started = Date.now();
            (function poll() {
                var value = test();
                if (value || Date.now() - started > (timeout || 4000)) {
                    resolve(value || null);
                    return;
                }
                window.setTimeout(poll, 60);
            })();
        });
    }

    /* ---------- Mobil kurs dizini düğmesi: görünür etiket ---------- */

    function labelCourseIndexToggle() {
        var button = document.querySelector('.drawer-toggles .drawer-left-toggle .btn');
        if (!button || button.querySelector('.wam-course-toggle__label') || !str.courseindexshort) {
            return;
        }
        // Erişilebilir ad Moodle'ın gizli metninden gelir; görünür etiket yalnızca görsel tekrarıdır.
        var label = el('span', {className: 'wam-course-toggle__label', 'aria-hidden': 'true', text: str.courseindexshort});
        button.insertBefore(label, button.firstChild);
    }

    /* ---------- Katılımcılar ---------- */

    var FILTER = {
        row: '[data-filterregion="filter"]',
        type: '[data-filterfield="type"]',
        values: '[data-filterregion="value"]',
        remove: '[data-filteraction="remove"]',
        add: '[data-filteraction="add"]',
        apply: '[data-filteraction="apply"]'
    };

    function withJquery(callback) {
        if (typeof window.require === 'function') {
            window.require(['jquery'], callback);
        }
    }

    function activeRows(filterSet) {
        return Array.prototype.filter.call(filterSet.querySelectorAll(FILTER.row), function(row) {
            var type = row.dataset.filterType || '';
            return type !== '' && type !== 'courseid' && !row.querySelector('[data-required="1"]');
        });
    }

    function keywordRow(filterSet) {
        return filterSet.querySelector(FILTER.row + '[data-filter-type="keywords"]');
    }

    function keywordValues(filterSet) {
        var row = keywordRow(filterSet);
        var select = row && row.querySelector(FILTER.values + ' select');
        if (!select) {
            return [];
        }
        return Array.prototype.map.call(select.querySelectorAll(':checked'), function(option) {
            return option.value;
        });
    }

    async function ensureKeywordRow(filterSet) {
        var row = keywordRow(filterSet);
        if (row) {
            return row;
        }
        var empty = filterSet.querySelector(FILTER.row + '[data-filter-type=""]');
        if (!empty) {
            var add = filterSet.querySelector(FILTER.add);
            if (!add) {
                return null;
            }
            add.click();
            empty = await waitFor(function() {
                return filterSet.querySelector(FILTER.row + '[data-filter-type=""]');
            });
        }
        var type = empty && empty.querySelector(FILTER.type);
        if (!type || !type.querySelector('option[value="keywords"]')) {
            return null;
        }
        type.value = 'keywords';
        type.dispatchEvent(new Event('change', {bubbles: true}));
        return waitFor(function() {
            var r = keywordRow(filterSet);
            return r && r.querySelector(FILTER.values + ' input[data-fieldtype="autocomplete"]') ? r : null;
        });
    }

    async function applyKeyword(filterSet, term) {
        var row = await ensureKeywordRow(filterSet);
        if (!row) {
            return false;
        }
        var select = row.querySelector(FILTER.values + ' select');
        var input = row.querySelector(FILTER.values + ' input[data-fieldtype="autocomplete"]');
        if (!select || !input) {
            return false;
        }
        Array.prototype.slice.call(select.options).forEach(function(option) {
            option.remove();
        });
        await new Promise(function(resolve) {
            withJquery(function($) {
                input.value = term;
                // form-autocomplete: Enter ile serbest anahtar kelime ekler (tags modu).
                $(input).trigger($.Event('keydown', {keyCode: 13, which: 13}));
                resolve();
            });
        });
        await waitFor(function() {
            return keywordValues(filterSet).indexOf(term) !== -1;
        }, 2000);
        var apply = filterSet.querySelector(FILTER.apply);
        if (apply) {
            apply.click();
        }
        return true;
    }

    function clearKeyword(filterSet) {
        var row = keywordRow(filterSet);
        var remove = row && row.querySelector(FILTER.remove);
        if (remove) {
            remove.click();
        }
    }

    function enhanceEnrolButtons() {
        if (!str.courseaddparticipants) {
            return;
        }
        document.querySelectorAll('.enrolusersbutton.enrol_manual_plugin').forEach(function(wrap) {
            var control = wrap.querySelector('input[type="submit"], button[type="submit"]');
            if (!control || control.dataset.wamLabelled === '1') {
                return;
            }
            control.dataset.wamLabelled = '1';
            if (control.tagName === 'INPUT') {
                control.value = str.courseaddparticipants;
            } else {
                control.textContent = str.courseaddparticipants;
            }
        });
    }

    /**
     * Sağ üst master Düzenle / Kaydet ikonları (rol ve grup satır içi düzenleme).
     *
     * @param {HTMLElement} host
     */
    function appendMasterEditBar(host) {
        if (!host || host.querySelector('[data-region="wam-cp-editbar"]')) {
            return;
        }
        var editLabel = str.participantsedit || 'Düzenle';
        var saveLabel = str.participantssave || 'Kaydet';
        var editingLabel = str.participantsediting || '';

        var pencil = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>';
        var check = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

        var editBtn = el('button', {
            type: 'button',
            className: 'wam-cp-editbar__btn wam-cp-editbar__btn--edit',
            'aria-pressed': 'false',
            'aria-label': editLabel,
            title: editLabel
        });
        editBtn.innerHTML = pencil + '<span class="wam-cp-editbar__text">' + editLabel + '</span>';

        var saveBtn = el('button', {
            type: 'button',
            className: 'wam-cp-editbar__btn wam-cp-editbar__btn--save',
            'aria-label': saveLabel,
            title: saveLabel,
            disabled: 'disabled'
        });
        saveBtn.innerHTML = check + '<span class="wam-cp-editbar__text">' + saveLabel + '</span>';

        var bar = el('div', {
            className: 'wam-cp-editbar',
            'data-region': 'wam-cp-editbar',
            role: 'group',
            'aria-label': editLabel
        }, [editBtn, saveBtn]);
        if (editingLabel) {
            bar.setAttribute('data-editing-label', editingLabel);
        }
        host.appendChild(bar);
    }

    function clarifyBulkAction() {
        var label = document.querySelector('label[for="formactionid"]');
        if (label && str.participantswithselected) {
            label.textContent = str.participantswithselected;
        }
        var select = document.getElementById('formactionid');
        if (!select || !str.participantschooseaction) {
            return;
        }
        var empty = select.querySelector('option[value=""]');
        if (empty) {
            empty.textContent = str.participantschooseaction;
        }
    }

    function enhanceParticipants() {
        enhanceEnrolButtons();
        clarifyBulkAction();

        var filterSet = document.querySelector('.filter-group[id^="core-filter"]');
        var filterForm = filterSet && filterSet.closest('form');
        var userlist = document.querySelector('.userlist');
        if (!userlist) {
            return;
        }

        var existingTools = document.querySelector('.wam-cp-tools');
        if (existingTools) {
            appendMasterEditBar(existingTools);
            return;
        }

        if (!filterSet || !filterForm) {
            var fallback = el('div', {className: 'wam-cp-tools wam-cp-tools--editonly'});
            appendMasterEditBar(fallback);
            userlist.parentNode.insertBefore(fallback, userlist);
            return;
        }

        var searchId = nextId('wam-cp-search');
        var advancedId = nextId('wam-cp-advanced');

        var input = el('input', {
            type: 'search',
            id: searchId,
            className: 'form-control',
            autocomplete: 'off',
            placeholder: str.coursesearchplaceholder || ''
        });
        var submit = el('button', {type: 'submit', className: 'btn btn-primary', text: str.coursesearchsubmit || ''});
        var clear = el('button', {type: 'button', className: 'btn btn-secondary', text: str.coursesearchclear || ''});
        clear.hidden = true;

        var search = el('form', {className: 'wam-cp-search', role: 'search'}, [
            el('div', {className: 'wam-cp-search__field'}, [
                el('label', {'for': searchId, text: str.coursesearchlabel || ''}),
                input
            ]),
            submit,
            clear
        ]);

        var countBadge = el('span', {className: 'wam-cp-toggle__count'});
        countBadge.hidden = true;
        var advancedToggle = el('button', {
            type: 'button',
            className: 'wam-cp-toggle',
            'aria-expanded': 'false',
            'aria-controls': advancedId
        }, [
            el('span', {text: str.courseadvancedfilters || ''}),
            countBadge,
            el('i', {className: 'icon fa fa-chevron-down fa-fw wam-cp-toggle__icon', 'aria-hidden': 'true'})
        ]);

        var initialsToggle = el('button', {type: 'button', className: 'wam-cp-toggle', 'aria-expanded': 'false'}, [
            el('span', {text: str.courseinitials || ''}),
            el('i', {className: 'icon fa fa-chevron-down fa-fw wam-cp-toggle__icon', 'aria-hidden': 'true'})
        ]);

        var tools = el('div', {className: 'wam-cp-tools'}, [search, advancedToggle, initialsToggle]);
        var advanced = el('div', {className: 'wam-cp-advanced', id: advancedId});
        appendMasterEditBar(tools);

        filterForm.parentNode.insertBefore(tools, filterForm);
        tools.parentNode.insertBefore(advanced, tools.nextSibling);
        advanced.appendChild(filterForm);

        function setAdvanced(open) {
            advanced.hidden = !open;
            advancedToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        function setInitials(open) {
            body.classList.toggle('wam-cp-initials-open', open);
            initialsToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        function initialsActive() {
            return Array.prototype.some.call(userlist.querySelectorAll('.initialbar'), function(bar) {
                var items = bar.querySelectorAll('.page-item');
                var active = bar.querySelector('.page-item.active');
                return active && items.length && active !== items[0];
            });
        }

        function sync() {
            var count = activeRows(filterSet).filter(function(row) {
                return row.dataset.filterType !== 'keywords';
            }).length;
            countBadge.hidden = count === 0;
            countBadge.textContent = count ? String(count) : '';
            var words = keywordValues(filterSet);
            if (document.activeElement !== input) {
                input.value = words.join(' ');
            }
            clear.hidden = words.length === 0;
            if (initialsActive()) {
                setInitials(true);
            }
        }

        setAdvanced(activeRows(filterSet).some(function(row) {
            return row.dataset.filterType !== 'keywords';
        }));
        setInitials(initialsActive());
        sync();

        advancedToggle.addEventListener('click', function() {
            setAdvanced(advanced.hidden);
        });
        initialsToggle.addEventListener('click', function() {
            setInitials(!body.classList.contains('wam-cp-initials-open'));
        });

        search.addEventListener('submit', function(e) {
            e.preventDefault();
            var term = input.value.trim();
            if (term === '') {
                clearKeyword(filterSet);
                return;
            }
            submit.disabled = true;
            applyKeyword(filterSet, term).then(function(ok) {
                submit.disabled = false;
                if (!ok) {
                    setAdvanced(true);
                }
                sync();
                return ok;
            }).catch(function() {
                submit.disabled = false;
                setAdvanced(true);
            });
        });

        clear.addEventListener('click', function() {
            input.value = '';
            clearKeyword(filterSet);
            input.focus();
        });

        var timer = null;
        var observer = new MutationObserver(function() {
            window.clearTimeout(timer);
            timer = window.setTimeout(function() {
                enhanceEnrolButtons();
                sync();
            }, 120);
        });
        observer.observe(filterSet, {childList: true, subtree: true, attributes: true, attributeFilter: ['data-filter-type']});
        observer.observe(userlist, {childList: true, subtree: true});
    }

    /* ---------- Eğitim sayfasında içerik ekle / ayarlar (yetki PHP'de) ---------- */

    function buildActionUrl(action, sectionNum) {
        var url = String(action.url || '');
        var param = String(action.sectionparam || 'section');
        if (!url) {
            return '';
        }
        var joiner = url.indexOf('?') === -1 ? '?' : '&';
        return url + joiner + encodeURIComponent(param) + '=' + encodeURIComponent(String(sectionNum));
    }

    function injectCourseShortcuts() {
        var editurl = cfg.editurl || '';
        var editlabel = str.menueditcourse || '';
        var addactions = Array.isArray(cfg.addactions) ? cfg.addactions : [];
        var sections = Array.isArray(cfg.sections) ? cfg.sections : [];

        // Yükleme sayfasının kendisinde ve katılımcılarda kısayol gösterme.
        if (body.classList.contains('wam-course-participants') || body.classList.contains('wam-content')) {
            return;
        }
        if ((!editurl || !editlabel) && addactions.length === 0) {
            return;
        }
        if (document.querySelector('[data-region="wam-upload-shortcut"]')) {
            return;
        }
        var host = document.querySelector(
            '.tertiary-navigation .navitem-inner, .tertiary-navigation, #page-header .header-actions-container, #region-main'
        );
        if (!host) {
            return;
        }

        var wrap = el('div', {
            className: 'wam-upload-shortcut',
            'data-region': 'wam-upload-shortcut'
        });

        if (editurl && editlabel) {
            wrap.appendChild(el('a', {
                className: 'btn btn-secondary btn-sm',
                href: editurl,
                text: editlabel
            }));
        }

        if (addactions.length > 0) {
            wrap.appendChild(buildAddContentMenu(addactions, sections));
        }

        if (host.id === 'region-main') {
            host.insertBefore(wrap, host.firstChild);
        } else {
            host.appendChild(wrap);
        }
    }

    function buildAddContentMenu(addactions, sections) {
        var menuId = nextId('wam-add-menu');
        var root = el('div', {className: 'wam-add-content', 'data-region': 'wam-add-content'});
        var toggle = el('button', {
            type: 'button',
            className: 'btn btn-primary btn-sm wam-add-content__toggle',
            'aria-haspopup': 'menu',
            'aria-expanded': 'false',
            'aria-controls': menuId,
            text: '＋ ' + (str.menuaddcontent || 'İçerik ekle')
        });
        var panel = el('div', {
            id: menuId,
            className: 'wam-add-content__panel',
            role: 'menu',
            hidden: 'hidden'
        });

        var actionsView = el('div', {
            className: 'wam-add-content__view',
            'data-view': 'actions'
        });
        var sectionsView = el('div', {
            className: 'wam-add-content__view',
            'data-view': 'sections',
            hidden: 'hidden'
        });

        var pendingAction = null;

        function placePanel() {
            var rect = toggle.getBoundingClientRect();
            var width = Math.max(panel.offsetWidth || 220, 220);
            var height = panel.offsetHeight || 160;
            var left = rect.right - width;
            left = Math.max(8, Math.min(left, window.innerWidth - width - 8));
            var top = rect.bottom + 8;
            if (top + height > window.innerHeight - 8 && rect.top > height + 16) {
                top = rect.top - height - 8;
            }
            panel.style.position = 'fixed';
            panel.style.top = top + 'px';
            panel.style.left = left + 'px';
            panel.style.right = 'auto';
            panel.style.zIndex = '2000';
        }

        function setOpen(open) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            root.classList.toggle('is-open', open);
            if (open) {
                panel.removeAttribute('hidden');
                placePanel();
            } else {
                panel.setAttribute('hidden', 'hidden');
                showActionsView();
            }
        }

        function showActionsView() {
            pendingAction = null;
            sectionsView.setAttribute('hidden', 'hidden');
            actionsView.removeAttribute('hidden');
        }

        function showSectionsView(action) {
            pendingAction = action;
            actionsView.setAttribute('hidden', 'hidden');
            sectionsView.removeAttribute('hidden');
            placePanel();
            var first = sectionsView.querySelector('[role="menuitem"]');
            if (first) {
                first.focus();
            }
        }

        function goToAction(action, sectionNum) {
            var target = buildActionUrl(action, sectionNum);
            if (target) {
                window.location.href = target;
            }
        }

        function onActionChoose(action) {
            if (sections.length <= 1) {
                var only = sections.length === 1 ? sections[0].num : 0;
                goToAction(action, only);
                return;
            }
            showSectionsView(action);
        }

        addactions.forEach(function(action) {
            var item = el('button', {
                type: 'button',
                className: 'wam-add-content__item',
                role: 'menuitem',
                text: action.label || ''
            });
            item.addEventListener('click', function() {
                onActionChoose(action);
            });
            actionsView.appendChild(item);
        });

        var prompt = el('div', {
            className: 'wam-add-content__prompt',
            text: str.menuaddsectionprompt || 'Hangi bölüme eklensin?'
        });
        sectionsView.appendChild(prompt);

        var back = el('button', {
            type: 'button',
            className: 'wam-add-content__item wam-add-content__item--back',
            role: 'menuitem',
            text: str.menuaddsectionback || 'Geri'
        });
        back.addEventListener('click', function() {
            showActionsView();
            toggle.focus();
        });
        sectionsView.appendChild(back);

        sections.forEach(function(section) {
            var item = el('button', {
                type: 'button',
                className: 'wam-add-content__item',
                role: 'menuitem',
                text: section.name || ('#' + section.num)
            });
            item.addEventListener('click', function() {
                if (pendingAction) {
                    goToAction(pendingAction, section.num);
                }
            });
            sectionsView.appendChild(item);
        });

        panel.appendChild(actionsView);
        panel.appendChild(sectionsView);
        root.appendChild(toggle);
        document.body.appendChild(panel);

        toggle.addEventListener('click', function(event) {
            event.preventDefault();
            event.stopPropagation();
            setOpen(toggle.getAttribute('aria-expanded') !== 'true');
        });

        document.addEventListener('click', function(event) {
            if (!root.contains(event.target) && !panel.contains(event.target)) {
                setOpen(false);
            }
        });

        window.addEventListener('resize', function() {
            if (toggle.getAttribute('aria-expanded') === 'true') {
                placePanel();
            }
        });
        window.addEventListener('scroll', function() {
            if (toggle.getAttribute('aria-expanded') === 'true') {
                placePanel();
            }
        }, true);

        function onMenuKey(event) {
            var activeView = sectionsView.hasAttribute('hidden') ? actionsView : sectionsView;
            var items = Array.prototype.slice.call(
                activeView.querySelectorAll('[role="menuitem"]')
            );
            var active = document.activeElement;
            var index = items.indexOf(active);

            if (event.key === 'Escape') {
                event.preventDefault();
                if (!sectionsView.hasAttribute('hidden')) {
                    showActionsView();
                    toggle.focus();
                    return;
                }
                setOpen(false);
                toggle.focus();
                return;
            }

            if (toggle.getAttribute('aria-expanded') !== 'true') {
                if ((event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ')
                        && event.target === toggle) {
                    event.preventDefault();
                    setOpen(true);
                    var first = panel.querySelector('[role="menuitem"]');
                    if (first) {
                        first.focus();
                    }
                }
                return;
            }

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (items.length) {
                    items[(index + 1) % items.length].focus();
                }
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (items.length) {
                    items[(index - 1 + items.length) % items.length].focus();
                }
            } else if (event.key === 'Home') {
                event.preventDefault();
                if (items.length) {
                    items[0].focus();
                }
            } else if (event.key === 'End') {
                event.preventDefault();
                if (items.length) {
                    items[items.length - 1].focus();
                }
            }
        }

        root.addEventListener('keydown', onMenuKey);
        panel.addEventListener('keydown', onMenuKey);

        return root;
    }

    /* ---------- Eğitim ayarları: native select → Eğitim biçimi choicedropdown ---------- */

    function selectedOptionLabel(select) {
        var opt = select.options[select.selectedIndex];
        return opt ? (opt.textContent || '').trim() : '';
    }

    function isAutocompleteField(select) {
        var felement = select.closest('.felement');
        return !!(felement && felement.getAttribute('data-fieldtype') === 'autocomplete');
    }

    function prepareAutocompleteSelect(select) {
        var felement = select.closest('.felement');
        if (!felement) {
            return;
        }
        felement.querySelectorAll(
            '.form-autocomplete-selection, .form-autocomplete-input, .form-autocomplete-suggestions, .form-autocomplete-downarrow, .form-autocomplete-no-selection'
        ).forEach(function(node) {
            node.remove();
        });
        select.classList.remove('d-none');
        select.style.removeProperty('visibility');
        select.style.removeProperty('display');
        select.removeAttribute('aria-hidden');
        select.removeAttribute('tabindex');
        delete select.dataset.wamChoiceReady;
        var existing = select.nextElementSibling;
        if (existing && existing.classList.contains('wam-choice-select')) {
            existing.remove();
        }
    }

    function shouldEnhanceSelect(select) {
        if (!select || select.tagName !== 'SELECT') {
            return false;
        }
        if (select.dataset.wamChoiceReady === '1') {
            return false;
        }
        if (select.multiple || (select.size && Number(select.size) > 1)) {
            return false;
        }
        if (select.closest('.editor_atto, .tox, .filemanager, .filepicker')) {
            return false;
        }
        if (select.dataset.region === 'choice-select') {
            return false;
        }
        if (select.closest('[data-form-controls]') && !select.closest('.wam-choice-select')) {
            // Moodle'ın kendi Eğitim biçimi choicedropdown'u.
            return false;
        }
        if (select.nextElementSibling && select.nextElementSibling.classList.contains('wam-choice-select')) {
            return false;
        }
        if (!select.options || select.options.length < 2 || select.options.length > 400) {
            return false;
        }
        // Autocomplete tek seçim alanlarını (Departman vb.) aynı liste UI'sına çevir.
        if (isAutocompleteField(select)) {
            return select.options.length <= 40;
        }
        if (select.classList.contains('d-none') || select.getAttribute('aria-hidden') === 'true') {
            return false;
        }
        return true;
    }

    function buildChoiceOption(option, selectId, selected) {
        var row = el('div', {
            className: 'd-flex flex-row align-items-start p-2 mb-1 position-relative rounded dropdown-item-outline'
                + (selected ? ' border bg-primary-light selected' : ''),
            'data-selected': selected ? '1' : '',
            'data-selected-classes': 'border bg-primary-light selected'
        });
        var indicator = el('div', {className: 'option-select-indicator'}, [
            el('span', {
                className: selected ? '' : 'd-none',
                'data-for': 'checkedIcon'
            }, [
                el('i', {
                    className: 'icon fa fa-circle-check fa-fw',
                    title: 'Seçili',
                    role: 'img',
                    'aria-label': 'Seçili'
                })
            ]),
            el('span', {
                className: selected ? 'd-none' : '',
                'data-for': 'uncheckedIcon'
            }, [
                el('i', {
                    className: 'icon fa-regular fa-circle fa-fw',
                    'aria-hidden': 'true'
                })
            ])
        ]);
        var link = el('a', {
            className: 'stretched-link text-wrap fw-bold text-dark' + (selected ? ' selected' : ''),
            role: 'option',
            'aria-selected': selected ? 'true' : 'false',
            'data-value': option.value,
            href: '#'
        });
        link.textContent = (option.textContent || '').trim();
        var name = el('div', {className: 'option-name'}, [link]);
        row.appendChild(indicator);
        row.appendChild(name);
        return row;
    }

    function syncChoiceSelect(select, root) {
        var button = root.querySelector('[data-for="dropdowndialog_button"]');
        var rows = root.querySelectorAll('.dropdown-item-outline');
        var value = select.value;
        var label = selectedOptionLabel(select);
        if (button) {
            button.textContent = label;
            button.disabled = !!select.disabled;
        }
        rows.forEach(function(row) {
            var link = row.querySelector('[role="option"]');
            var selected = link && link.getAttribute('data-value') === value;
            var selectedClasses = (row.getAttribute('data-selected-classes') || '').split(/\s+/).filter(Boolean);
            selectedClasses.forEach(function(cls) {
                row.classList.toggle(cls, !!selected);
            });
            row.setAttribute('data-selected', selected ? '1' : '');
            if (link) {
                link.setAttribute('aria-selected', selected ? 'true' : 'false');
                link.classList.toggle('selected', !!selected);
            }
            var checked = row.querySelector('[data-for="checkedIcon"]');
            var unchecked = row.querySelector('[data-for="uncheckedIcon"]');
            if (checked) {
                checked.classList.toggle('d-none', !selected);
            }
            if (unchecked) {
                unchecked.classList.toggle('d-none', !!selected);
            }
        });
    }

    function enhanceSelect(select) {
        if (!shouldEnhanceSelect(select)) {
            return;
        }
        if (isAutocompleteField(select)) {
            prepareAutocompleteSelect(select);
        }
        var selectId = select.id || nextId('wam-choice');
        if (!select.id) {
            select.id = selectId;
        }
        var buttonId = nextId('wam-choice-btn');
        var list = el('div', {className: 'd-flex flex-column choicelist p-1', role: 'listbox'});
        Array.prototype.forEach.call(select.options, function(option) {
            if (option.disabled && option.value === '') {
                return;
            }
            list.appendChild(buildChoiceOption(option, selectId, option.value === select.value && option.selected));
        });
        if (!list.children.length) {
            return;
        }
        var menu = el('div', {
            className: 'dropdown-menu dropdown-menu-start dialog-small',
            'aria-labelledby': buttonId,
            'data-for': 'dropdowndialog_dialog'
        }, [
            el('div', {className: 'p-2', 'data-for': 'dropdowndialog_content'}, [list])
        ]);
        var button = el('button', {
            className: 'form-select dropdown-toggle',
            type: 'button',
            id: buttonId,
            role: 'button',
            'data-bs-toggle': 'dropdown',
            'data-bs-auto-close': 'true',
            'aria-haspopup': 'true',
            'aria-expanded': 'false',
            'data-for': 'dropdowndialog_button',
            text: selectedOptionLabel(select)
        });
        if (select.disabled) {
            button.disabled = true;
        }
        var root = el('div', {
            className: 'dropdown wam-choice-select',
            'data-form-controls': selectId,
            'data-wam-choice-select': '1'
        }, [button, menu]);

        select.classList.add('d-none');
        select.dataset.wamChoiceReady = '1';
        select.setAttribute('aria-hidden', 'true');
        select.tabIndex = -1;
        select.insertAdjacentElement('afterend', root);

        list.addEventListener('click', function(event) {
            var link = event.target.closest('[role="option"]');
            if (!link || !list.contains(link)) {
                return;
            }
            event.preventDefault();
            var next = link.getAttribute('data-value');
            if (select.value !== next) {
                select.value = next;
                select.dispatchEvent(new Event('change', {bubbles: true}));
                select.dispatchEvent(new Event('input', {bubbles: true}));
            }
            syncChoiceSelect(select, root);
            if (window.bootstrap && window.bootstrap.Dropdown) {
                var instance = window.bootstrap.Dropdown.getInstance(button);
                if (instance) {
                    instance.hide();
                } else {
                    button.click();
                }
            } else {
                button.setAttribute('aria-expanded', 'false');
                menu.classList.remove('show');
                root.classList.remove('show');
            }
        });

        select.addEventListener('change', function() {
            syncChoiceSelect(select, root);
        });
        syncChoiceSelect(select, root);
    }

    function enhanceChoiceSelects(root) {
        if (!body.classList.contains('wam-course-settings')) {
            return;
        }
        var scope = root || document.querySelector('#region-main form.mform') || document;
        scope.querySelectorAll('select.form-select, select.custom-select, .felement select').forEach(enhanceSelect);
    }

    function observeChoiceSelects() {
        if (!body.classList.contains('wam-course-settings')) {
            return;
        }
        var form = document.querySelector('#region-main form.mform');
        if (!form || form.dataset.wamChoiceObserve === '1') {
            return;
        }
        form.dataset.wamChoiceObserve = '1';
        var timer = null;
        var observer = new MutationObserver(function(mutations) {
            var interesting = mutations.some(function(mutation) {
                return Array.prototype.some.call(mutation.addedNodes || [], function(node) {
                    return node.nodeType === 1 && (
                        node.matches?.('select, .felement, .fitem, fieldset')
                        || node.querySelector?.('select')
                        || node.classList?.contains('form-autocomplete-selection')
                        || node.classList?.contains('form-autocomplete-input')
                    );
                });
            });
            if (!interesting) {
                return;
            }
            window.clearTimeout(timer);
            timer = window.setTimeout(function() {
                enhanceChoiceSelects(form);
            }, 80);
        });
        observer.observe(form, {childList: true, subtree: true});
    }

    function run() {
        labelCourseIndexToggle();
        injectCourseShortcuts();
        if (body.classList.contains('wam-course-participants')) {
            enhanceParticipants();
        }
        enhanceChoiceSelects();
        // Autocomplete AMD geç yüklenebilir; Departman alanını sonra da yakala.
        window.setTimeout(function() {
            enhanceChoiceSelects();
        }, 400);
        window.setTimeout(function() {
            enhanceChoiceSelects();
        }, 1200);
        observeChoiceSelects();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
