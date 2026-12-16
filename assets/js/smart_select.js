/**
 * ScholarLink SmartSelect — Predictive Searchable Dropdown
 * Progressively enhances standard <select> elements into fast, keyboard-friendly
 * predictive comboboxes while preserving native form values, onchange handlers,
 * programmatic select.value assignments, and dynamic option updates.
 */
(function () {
    'use strict';

    if (window.SmartSelect) return;

    const enhanced = new WeakMap();
    const nativeValueDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
    const nativeSelectedIndexDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex');
    let activeInstance = null;

    function normalizeText(str) {
        return String(str || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, ' ')
            .trim();
    }

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }

    function extractAcronyms(label) {
        const out = [];
        const re = /\(([A-Za-z0-9][A-Za-z0-9\-]{1,20})\)/g;
        let m;
        while ((m = re.exec(label)) !== null) {
            const full = m[1].toLowerCase();
            out.push(full);
            if (full.includes('-')) {
                out.push(full.replace(/-/g, ' '));
                out.push(full.replace(/-/g, ''));
                out.push(full.split('-')[0]);
            }
        }
        const prefix = label.match(/^([A-Za-z]{2,6})\s*[—–-]/);
        if (prefix) out.push(prefix[1].toLowerCase());
        return out;
    }

    function buildInitials(norm) {
        return norm.split(' ').filter(Boolean).map(w => w[0]).join('');
    }

    function fuzzySubsequenceScore(query, target) {
        let qi = 0;
        let consecutive = 0;
        let maxConsec = 0;
        let firstIdx = -1;
        for (let ti = 0; ti < target.length && qi < query.length; ti++) {
            if (target[ti] === query[qi]) {
                if (firstIdx === -1) firstIdx = ti;
                qi++;
                consecutive++;
                if (consecutive > maxConsec) maxConsec = consecutive;
            } else {
                consecutive = 0;
            }
        }
        if (qi !== query.length) return 0;
        return 220 + maxConsec * 18 - Math.min(firstIdx, 60);
    }

    /**
     * Predictive scoring: ranks exact matches, acronym matches (BSIT, BSESS, BSBA-FM, CEd),
     * word prefixes, multi-token matches (e.g. "bsba fin", "edu ict"), group matches (e.g. "ced"),
     * and fuzzy shorthand matches.
     */
    function scoreItem(item, rawQuery) {
        const q = rawQuery.trim().toLowerCase();
        const qNorm = normalizeText(rawQuery);
        if (!qNorm) return 1;

        const labelLower = item.labelLower;
        const labelNorm = item.labelNorm;
        const groupNorm = item.groupNorm;
        const combinedNorm = item.combinedNorm;
        const qCompact = qNorm.replace(/\s+/g, '');

        // 1. Exact label or exact acronym (e.g., "bsit", "bsess", "bsba-fm", "ced")
        if (labelLower === q || labelNorm === qNorm) return 1000;
        for (const acr of item.acronyms) {
            if (acr === q || acr === qNorm || acr === qCompact) return 960;
        }

        // 2. Prefix of label or acronym
        if (labelLower.startsWith(q) || labelNorm.startsWith(qNorm)) return 900;
        for (const acr of item.acronyms) {
            if (acr.startsWith(q) || acr.startsWith(qCompact)) return 860;
        }

        // 3. Word-boundary prefix inside label (e.g., "agri", "math", "vet", "psych")
        const words = labelNorm.split(' ');
        for (let i = 0; i < words.length; i++) {
            if (words[i].startsWith(qNorm)) return 800 - Math.min(i * 4, 40);
        }

        // 4. Contiguous substring inside label
        const subIdx = labelNorm.indexOf(qNorm);
        if (subIdx !== -1) return 720 - Math.min(subIdx, 60);

        // 5. All tokens match across label + optgroup (e.g., "ced math", "bsba fin", "btled ict")
        const tokens = qNorm.split(' ').filter(Boolean);
        if (tokens.length > 1) {
            let allMatched = true;
            let tokenBonus = 0;
            for (const tok of tokens) {
                if (combinedNorm.includes(tok) || item.acronyms.some(a => a.includes(tok))) {
                    tokenBonus += labelNorm.includes(tok) ? 35 : 18;
                } else {
                    allMatched = false;
                    break;
                }
            }
            if (allMatched) return 620 + Math.min(tokenBonus, 140);
        }

        // 6. Optgroup match (e.g., typing "ced" or "education" surfaces all CEd programs)
        if (groupNorm && groupNorm.includes(qNorm)) {
            return groupNorm.startsWith(qNorm) ? 560 : 500;
        }

        // 7. Initials or fuzzy subsequence (e.g., "devcom", "bspsych", "agrib")
        if (qCompact.length >= 2 && item.initials.includes(qCompact)) {
            return 420;
        }
        if (qCompact.length >= 3) {
            const compactLabel = labelNorm.replace(/\s+/g, '');
            const fuzzy = fuzzySubsequenceScore(qCompact, compactLabel);
            if (fuzzy > 0) return fuzzy;
        }

        return 0;
    }

    function highlightLabel(label, rawQuery) {
        const tokens = rawQuery
            .trim()
            .split(/\s+/)
            .map(t => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
            .filter(t => t.length >= 1);
        if (!tokens.length) return escapeHtml(label);

        const re = new RegExp('(' + tokens.join('|') + ')', 'ig');
        let result = '';
        let last = 0;
        let m;
        while ((m = re.exec(label)) !== null) {
            if (m.index > last) result += escapeHtml(label.slice(last, m.index));
            result += '<mark>' + escapeHtml(m[0]) + '</mark>';
            last = m.index + m[0].length;
            if (re.lastIndex === m.index) re.lastIndex++;
        }
        if (last < label.length) result += escapeHtml(label.slice(last));
        return result;
    }

    function shouldEnhance(select) {
        if (!select || select.tagName !== 'SELECT') return false;
        if (enhanced.has(select)) return false;
        if (select.multiple) return false;
        if (select.size && select.size > 1) return false;
        if (select.hasAttribute('data-no-smart-select')) return false;
        if (select.closest('template')) return false;
        return true;
    }

    function copyLayoutClasses(select, wrap, measuredWidth) {
        const cls = Array.from(select.classList || []);
        const layoutPatterns = [
            /^(?:(?:sm|md|lg|xl|2xl):)?w-/,
            /^(?:(?:sm|md|lg|xl|2xl):)?min-w-/,
            /^(?:(?:sm|md|lg|xl|2xl):)?max-w-/,
            /^(?:(?:sm|md|lg|xl|2xl):)?flex-/,
            /^(?:(?:sm|md|lg|xl|2xl):)?grow/,
            /^(?:(?:sm|md|lg|xl|2xl):)?shrink/,
            /^(?:(?:sm|md|lg|xl|2xl):)?col-span-/,
            /^(?:(?:sm|md|lg|xl|2xl):)?self-/,
            /^m[trblxy]?-/
        ];
        let hasExplicitWidth = false;
        cls.forEach(c => {
            if (layoutPatterns.some(re => re.test(c))) {
                wrap.classList.add(c);
                if (/(?:^|:)(?:w-|flex-1|grow)/.test(c)) hasExplicitWidth = true;
            }
        });
        // Full-width fallback for standalone block selects like .field-input
        if (cls.includes('field-input') || (!hasExplicitWidth && select.style.width === '100%')) {
            wrap.style.width = '100%';
        } else if (!hasExplicitWidth) {
            if (measuredWidth > 0) {
                // Preserve natural compact width for visible inline selects (e.g. 5/10/20/All, Status, Year)
                wrap.style.width = Math.max(82, Math.min(Math.ceil(measuredWidth) + 22, 320)) + 'px';
            } else {
                // Select was inside a hidden modal on load: let it flex naturally when shown
                wrap.style.minWidth = '140px';
            }
        }
    }

    function createSmartSelect(select) {
        const computed = window.getComputedStyle(select);
        const measuredRect = select.getBoundingClientRect();

        const wrap = document.createElement('div');
        wrap.className = 'ss-wrap';
        copyLayoutClasses(select, wrap, measuredRect.width || parseFloat(computed.width) || 0);

        const control = document.createElement('div');
        control.className = 'ss-control';

        // Match visual metrics from the original <select>
        if (computed.borderRadius && computed.borderRadius !== '0px') {
            control.style.borderRadius = computed.borderRadius;
        }
        if (computed.minHeight && computed.minHeight !== '0px') {
            control.style.minHeight = computed.minHeight;
        }
        if (computed.fontSize) control.style.fontSize = computed.fontSize;
        if (computed.fontWeight) control.style.fontWeight = computed.fontWeight;

        const stage = document.createElement('div');
        stage.className = 'ss-input-stage';

        const ghost = document.createElement('span');
        ghost.className = 'ss-ghost';
        ghost.setAttribute('aria-hidden', 'true');

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'ss-input';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'both');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-haspopup', 'listbox');
        if (select.getAttribute('aria-label')) {
            input.setAttribute('aria-label', select.getAttribute('aria-label'));
        }

        // Match padding inside input & ghost so text aligns identically (with safe fallback for hidden modals)
        const rawPadTop = computed.paddingTop;
        const rawPadBottom = computed.paddingBottom;
        const rawPadLeft = computed.paddingLeft;
        const padTop = (rawPadTop && rawPadTop !== '0px') ? rawPadTop : '0.5rem';
        const padBottom = (rawPadBottom && rawPadBottom !== '0px') ? rawPadBottom : '0.5rem';
        const padLeft = (rawPadLeft && rawPadLeft !== '0px') ? rawPadLeft : '0.75rem';
        input.style.padding = `${padTop} 0.25rem ${padBottom} ${padLeft}`;
        ghost.style.padding = `${padTop} 0.25rem ${padBottom} ${padLeft}`;

        stage.appendChild(ghost);
        stage.appendChild(input);

        const actions = document.createElement('div');
        actions.className = 'ss-actions';

        const clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'ss-clear';
        clearBtn.title = 'Clear selection';
        clearBtn.setAttribute('aria-label', 'Clear selection');
        clearBtn.innerHTML = '&times;';

        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'ss-toggle';
        toggleBtn.tabIndex = -1;
        toggleBtn.setAttribute('aria-label', 'Toggle options');
        toggleBtn.innerHTML = '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8l4 4 4-4"/></svg>';

        actions.appendChild(clearBtn);
        actions.appendChild(toggleBtn);
        control.appendChild(stage);
        control.appendChild(actions);
        wrap.appendChild(control);

        // Portal dropdown panel attached to body (avoids overflow-hidden clipping in modals/cards)
        const menu = document.createElement('div');
        menu.className = 'ss-menu';
        menu.innerHTML =
            '<div class="ss-menu-hint"><span>Type to search &amp; predict</span><span><kbd>↑↓</kbd> navigate · <kbd>Enter</kbd> / <kbd>Tab</kbd> select</span></div>' +
            '<ul class="ss-list" role="listbox"></ul>';
        const listEl = menu.querySelector('.ss-list');
        const hintEl = menu.querySelector('.ss-menu-hint');

        select.classList.add('ss-native-hidden');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        select.parentNode.insertBefore(wrap, select.nextSibling);

        let items = [];
        let filtered = [];
        let activeIdx = -1;
        let isOpen = false;
        let isTyping = false;
        let hasEmptyOption = false;
        let emptyLabel = 'Search or select...';

        function readOptions() {
            items = [];
            hasEmptyOption = false;
            emptyLabel = 'Search or select...';
            let order = 0;

            Array.from(select.children).forEach(node => {
                if (node.tagName === 'OPTGROUP') {
                    const gLabel = node.label || '';
                    const gNorm = normalizeText(gLabel);
                    Array.from(node.children).forEach(opt => {
                        if (opt.tagName !== 'OPTION') return;
                        pushOption(opt, gLabel, gNorm, order++);
                    });
                } else if (node.tagName === 'OPTION') {
                    pushOption(node, '', '', order++);
                }
            });
        }

        function pushOption(opt, groupLabel, groupNorm, order) {
            const label = (opt.textContent || '').trim();
            const value = opt.value;
            if (value === '' && !hasEmptyOption) {
                hasEmptyOption = true;
                emptyLabel = label || 'All';
            }
            const labelLower = label.toLowerCase();
            const labelNorm = normalizeText(label);
            items.push({
                value,
                label,
                labelLower,
                labelNorm,
                groupLabel,
                groupNorm,
                combinedNorm: (labelNorm + ' ' + groupNorm).trim(),
                acronyms: extractAcronyms(label),
                initials: buildInitials(labelNorm),
                disabled: opt.disabled,
                order
            });
        }

        function currentOption() {
            const val = nativeValueDesc.get.call(select);
            return items.find(i => i.value === val) || items[0] || null;
        }

        function updateGhost(query) {
            if (!isOpen || !isTyping || !query.trim() || !filtered.length) {
                ghost.innerHTML = '';
                return;
            }
            const top = filtered[Math.max(0, activeIdx)] || filtered[0];
            if (!top) {
                ghost.innerHTML = '';
                return;
            }
            if (top.labelLower.startsWith(query.toLowerCase())) {
                const typedPart = escapeHtml(query);
                const restPart = escapeHtml(top.label.slice(query.length));
                ghost.innerHTML = '<span class="ss-ghost-typed">' + typedPart + '</span>' + restPart;
            } else {
                ghost.innerHTML = '';
            }
        }

        function syncDisplay() {
            const cur = currentOption();
            wrap.classList.toggle('ss-disabled', select.disabled);
            input.disabled = select.disabled;

            if (!isTyping) {
                if (cur && cur.value !== '') {
                    input.value = cur.label;
                    input.placeholder = emptyLabel;
                } else {
                    input.value = '';
                    input.placeholder = cur ? cur.label : emptyLabel;
                }
            }
            const showClear = !select.disabled && ((isTyping && input.value.length > 0) || (hasEmptyOption && cur && cur.value !== ''));
            wrap.classList.toggle('ss-has-clear', !!showClear);
            ghost.innerHTML = '';
        }

        function positionMenu() {
            if (!isOpen) return;
            const rect = control.getBoundingClientRect();
            const vw = window.innerWidth;
            const vh = window.innerHeight;
            const longest = items.reduce((m, i) => Math.max(m, i.label.length), 0);
            const desiredMin = longest <= 14 ? 150 : (longest <= 28 ? 220 : 300);
            const width = Math.min(vw - 16, Math.max(rect.width, desiredMin));

            let left = rect.left;
            if (left + width > vw - 8) left = Math.max(8, vw - width - 8);

            const spaceBelow = vh - rect.bottom - 12;
            const spaceAbove = rect.top - 12;
            const menuMaxH = Math.min(340, Math.max(spaceBelow, spaceAbove, 180));
            listEl.style.maxHeight = Math.max(140, menuMaxH - 36) + 'px';

            menu.style.width = width + 'px';
            menu.style.left = left + 'px';

            if (spaceBelow >= 210 || spaceBelow >= spaceAbove) {
                menu.style.top = (rect.bottom + 6) + 'px';
                menu.style.bottom = 'auto';
            } else {
                menu.style.top = 'auto';
                menu.style.bottom = (vh - rect.top + 6) + 'px';
            }
        }

        function renderList(query) {
            const q = (query || '').trim();
            const curVal = nativeValueDesc.get.call(select);

            if (!q) {
                filtered = items.slice();
            } else {
                const scored = [];
                for (const item of items) {
                    const score = scoreItem(item, q);
                    if (score > 0) scored.push({ item, score });
                }
                scored.sort((a, b) => (b.score - a.score) || (a.item.order - b.item.order));
                filtered = scored.map(s => s.item);
            }

            hintEl.style.display = (!q && items.length <= 5) ? 'none' : '';

            if (q) {
                activeIdx = filtered.findIndex(i => !i.disabled);
                hintEl.firstElementChild.textContent = filtered.length
                    ? `${filtered.length} match${filtered.length === 1 ? '' : 'es'} · top prediction ready`
                    : 'No matching options';
            } else {
                const selIdx = filtered.findIndex(i => i.value === curVal && !i.disabled);
                activeIdx = selIdx >= 0 ? selIdx : filtered.findIndex(i => !i.disabled);
                hintEl.firstElementChild.textContent = 'Type to search & predict';
            }

            listEl.innerHTML = '';

            if (!filtered.length) {
                const empty = document.createElement('li');
                empty.className = 'ss-empty';
                empty.textContent = `No results for "${q}"`;
                listEl.appendChild(empty);
                updateGhost(q);
                return;
            }

            const frag = document.createDocumentFragment();
            let lastGroup = null;

            filtered.forEach((item, idx) => {
                // Show group headers while browsing (no query); while searching, show group as subtle subtitle to keep predictions strictly ranked
                if (!q && item.groupLabel && item.groupLabel !== lastGroup) {
                    const gl = document.createElement('li');
                    gl.className = 'ss-group-label';
                    gl.textContent = item.groupLabel;
                    frag.appendChild(gl);
                    lastGroup = item.groupLabel;
                }

                const li = document.createElement('li');
                li.className = 'ss-option';
                li.setAttribute('role', 'option');
                li.dataset.idx = String(idx);
                if (item.disabled) li.classList.add('ss-disabled-opt');
                if (item.value === curVal) {
                    li.classList.add('ss-selected');
                    li.setAttribute('aria-selected', 'true');
                }
                if (idx === activeIdx) li.classList.add('ss-active');

                const main = document.createElement('div');
                main.className = 'ss-option-main';
                const title = document.createElement('span');
                title.innerHTML = q ? highlightLabel(item.label, q) : escapeHtml(item.label);
                main.appendChild(title);

                if (q && item.groupLabel) {
                    const sub = document.createElement('span');
                    sub.className = 'ss-option-sub';
                    sub.textContent = item.groupLabel;
                    main.appendChild(sub);
                }

                li.appendChild(main);

                if (q && idx === 0 && !item.disabled) {
                    const badge = document.createElement('span');
                    badge.className = 'ss-badge';
                    badge.textContent = 'Top match';
                    li.appendChild(badge);
                } else if (item.value === curVal) {
                    const chk = document.createElement('span');
                    chk.className = 'ss-check';
                    chk.textContent = '✓';
                    li.appendChild(chk);
                }

                li.addEventListener('mousedown', e => {
                    e.preventDefault(); // Keep input focus until selection completes
                    if (!item.disabled) selectItem(item);
                });

                frag.appendChild(li);
            });

            listEl.appendChild(frag);
            updateGhost(q);
            scrollActiveIntoView();
        }

        function scrollActiveIntoView() {
            const el = listEl.querySelector('.ss-option.ss-active');
            if (el) el.scrollIntoView({ block: 'nearest' });
        }

        function setActive(newIdx) {
            if (!filtered.length) return;
            let idx = newIdx;
            if (idx < 0) idx = filtered.length - 1;
            if (idx >= filtered.length) idx = 0;

            // Skip disabled options
            let guard = 0;
            while (filtered[idx] && filtered[idx].disabled && guard < filtered.length) {
                idx = (idx + (newIdx >= activeIdx ? 1 : -1) + filtered.length) % filtered.length;
                guard++;
            }
            activeIdx = idx;

            listEl.querySelectorAll('.ss-option').forEach(el => {
                el.classList.toggle('ss-active', Number(el.dataset.idx) === activeIdx);
            });
            updateGhost(input.value);
            scrollActiveIntoView();
        }

        function selectItem(item) {
            const prev = nativeValueDesc.get.call(select);
            nativeValueDesc.set.call(select, item.value);
            input.setCustomValidity('');
            wrap.classList.remove('ss-invalid');
            isTyping = false;
            closeMenu();
            syncDisplay();

            if (prev !== item.value) {
                select.dispatchEvent(new Event('input', { bubbles: true }));
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }

        function openMenu(selectTextForTyping) {
            if (select.disabled) return;
            if (activeInstance && activeInstance !== instance) {
                activeInstance.close();
            }
            readOptions();
            if (!menu.parentNode) document.body.appendChild(menu);

            isOpen = true;
            isTyping = false;
            activeInstance = instance;
            wrap.classList.add('ss-open');
            input.setAttribute('aria-expanded', 'true');
            menu.classList.add('ss-menu-open');

            if (selectTextForTyping && input.value) {
                input.select();
            }
            // Show all options immediately on click/focus; typing replaces selected text and starts predictive filtering
            renderList('');
            positionMenu();
        }

        function closeMenu() {
            if (!isOpen) return;
            isOpen = false;
            isTyping = false;
            input.setCustomValidity('');
            if (activeInstance === instance) activeInstance = null;
            wrap.classList.remove('ss-open');
            input.setAttribute('aria-expanded', 'false');
            menu.classList.remove('ss-menu-open');
            ghost.innerHTML = '';
            syncDisplay();
        }

        // Input & control events
        input.addEventListener('focus', () => {
            if (!isOpen) openMenu(true);
        });

        input.addEventListener('click', () => {
            if (!isOpen) openMenu(true);
        });

        input.addEventListener('input', () => {
            isTyping = true;
            input.setCustomValidity('');
            wrap.classList.remove('ss-invalid');
            if (!isOpen) openMenu(false);
            renderList(input.value);
            positionMenu();
            wrap.classList.toggle('ss-has-clear', input.value.length > 0 || (hasEmptyOption && nativeValueDesc.get.call(select) !== ''));
        });

        input.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!isOpen) openMenu(false);
                else setActive(activeIdx + 1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!isOpen) openMenu(false);
                else setActive(activeIdx - 1);
            } else if (e.key === 'Enter') {
                if (isOpen && filtered.length && activeIdx >= 0 && filtered[activeIdx] && !filtered[activeIdx].disabled) {
                    e.preventDefault();
                    selectItem(filtered[activeIdx]);
                }
            } else if (e.key === 'Tab') {
                // Predictive Tab completion when user typed a query
                if (isOpen && isTyping && input.value.trim() && filtered.length && activeIdx >= 0 && filtered[activeIdx] && !filtered[activeIdx].disabled) {
                    selectItem(filtered[activeIdx]);
                } else {
                    closeMenu();
                }
            } else if (e.key === 'Escape') {
                if (isOpen) {
                    e.preventDefault();
                    e.stopPropagation();
                    closeMenu();
                    input.blur();
                }
            }
        });

        input.addEventListener('blur', () => {
            setTimeout(() => {
                if (isOpen && document.activeElement !== input && !menu.contains(document.activeElement)) {
                    closeMenu();
                }
            }, 120);
        });

        toggleBtn.addEventListener('mousedown', e => {
            e.preventDefault();
            if (isOpen) {
                closeMenu();
                input.blur();
            } else {
                input.focus();
                openMenu(true);
            }
        });

        clearBtn.addEventListener('mousedown', e => {
            e.preventDefault();
            e.stopPropagation();
            if (isTyping && input.value.length > 0) {
                input.value = '';
                renderList('');
                syncDisplay();
                input.focus();
                return;
            }
            const emptyOpt = items.find(i => i.value === '');
            if (emptyOpt) {
                selectItem(emptyOpt);
            }
        });

        // Stay synchronized when native select changes programmatically, fails required validation, or form resets
        select.addEventListener('change', () => {
            input.setCustomValidity('');
            wrap.classList.remove('ss-invalid');
            readOptions();
            syncDisplay();
        });
        select.addEventListener('invalid', e => {
            e.preventDefault();
            wrap.classList.add('ss-invalid');
            input.setCustomValidity('Please select an item from the list.');
            input.focus();
            openMenu(false);
            input.reportValidity();
        });
        if (select.form) {
            select.form.addEventListener('reset', () => {
                setTimeout(() => {
                    input.setCustomValidity('');
                    wrap.classList.remove('ss-invalid');
                    readOptions();
                    syncDisplay();
                }, 0);
            });
        }

        // Intercept programmatic `select.value = ...` and `select.selectedIndex = ...`
        Object.defineProperty(select, 'value', {
            configurable: true,
            get() { return nativeValueDesc.get.call(this); },
            set(v) {
                nativeValueDesc.set.call(this, v);
                if (!isTyping) {
                    readOptions();
                    syncDisplay();
                }
            }
        });

        Object.defineProperty(select, 'selectedIndex', {
            configurable: true,
            get() { return nativeSelectedIndexDesc.get.call(this); },
            set(v) {
                nativeSelectedIndexDesc.set.call(this, v);
                if (!isTyping) {
                    readOptions();
                    syncDisplay();
                }
            }
        });

        // Watch dynamic <option> repopulation (e.g., Region -> City/Municipality cascading selects)
        const optObserver = new MutationObserver(() => {
            readOptions();
            syncDisplay();
            if (isOpen) renderList(isTyping ? input.value : '');
        });
        optObserver.observe(select, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled'] });

        const instance = {
            select,
            wrap,
            menu,
            refresh() {
                readOptions();
                syncDisplay();
                if (isOpen) renderList(isTyping ? input.value : '');
            },
            close: closeMenu,
            reposition: positionMenu
        };

        readOptions();
        syncDisplay();
        enhanced.set(select, instance);
        return instance;
    }

    function enhanceAll(root) {
        const scope = root && root.querySelectorAll ? root : document;
        if (scope.tagName === 'SELECT' && shouldEnhance(scope)) {
            createSmartSelect(scope);
            return;
        }
        scope.querySelectorAll('select').forEach(sel => {
            if (shouldEnhance(sel)) createSmartSelect(sel);
        });
    }

    // Global repositioning & outside-click dismissal
    window.addEventListener('resize', () => {
        if (activeInstance) activeInstance.reposition();
    }, { passive: true });

    window.addEventListener('scroll', e => {
        if (!activeInstance) return;
        if (e.target && activeInstance.menu.contains(e.target)) return;
        activeInstance.reposition();
    }, true);

    document.addEventListener('mousedown', e => {
        if (!activeInstance) return;
        if (!activeInstance.wrap.contains(e.target) && !activeInstance.menu.contains(e.target)) {
            activeInstance.close();
        }
    });

    function boot() {
        enhanceAll(document);

        // Enhance selects added dynamically later (modals, AJAX panels)
        const bodyObs = new MutationObserver(mutations => {
            for (const m of mutations) {
                for (const node of m.addedNodes) {
                    if (node.nodeType === 1 && !node.classList?.contains('ss-wrap') && !node.classList?.contains('ss-menu')) {
                        if (node.tagName === 'SELECT' || node.querySelector?.('select')) {
                            enhanceAll(node);
                        }
                    }
                }
            }
        });
        if (document.body) bodyObs.observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.SmartSelect = {
        init: enhanceAll,
        enhance(sel) { return shouldEnhance(sel) ? createSmartSelect(sel) : enhanced.get(sel) || null; },
        refresh(sel) {
            const inst = enhanced.get(sel);
            if (inst) inst.refresh();
        }
    };
})();
