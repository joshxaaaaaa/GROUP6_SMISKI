(function () {
    var PAGE_SIZE = 10;
    var tables = [];

    function ready(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    function text(el) {
        return (el.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function updateBrowserUrl(url, replace) {
        var target = url.pathname + url.search + url.hash;
        if (replace) history.replaceState(null, '', target);
        else history.pushState(null, '', target);
    }

    function initSidebar() {
        var sidebar = document.getElementById('adminSidebar');
        var scrim = document.getElementById('adminScrim');
        var toggle = document.querySelector('.sidebar-toggle-btn');
        if (!sidebar || !toggle || typeof window.toggleSidebar !== 'function') return;

        function sync() {
            var open = window.innerWidth <= 992 && sidebar.classList.contains('active');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
            if (scrim) scrim.hidden = !open;
            document.body.style.overflow = open ? 'hidden' : '';
        }

        var original = window.toggleSidebar;
        window.toggleSidebar = function () {
            original();
            sync();
            if (window.innerWidth <= 992 && sidebar.classList.contains('active')) {
                var first = sidebar.querySelector('.sidebar-nav-item');
                if (first) first.focus();
            }
        };

        if (scrim) {
            scrim.addEventListener('click', function () {
                sidebar.classList.remove('active');
                sync();
                toggle.focus();
            });
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && sidebar.classList.contains('active') && window.innerWidth <= 992) {
                sidebar.classList.remove('active');
                sync();
                toggle.focus();
            }
        });
        window.addEventListener('resize', sync);
        sync();
    }

    function iconFor(pill) {
        var c = pill.className;
        if (/st-shipped/.test(c)) return 'fa-truck';
        if (/st-processing/.test(c)) return 'fa-gear';
        if (/st-delivered|pill-ok/.test(c)) return 'fa-circle-check';
        if (/st-cancelled|pill-bad/.test(c)) return 'fa-circle-xmark';
        if (/st-pending|pill-warn/.test(c)) return 'fa-clock';
        if (/pill-info/.test(c)) return 'fa-circle-info';
        return 'fa-circle-minus';
    }

    function initBadges(root) {
        var pills = (root || document).querySelectorAll('.status-pill');
        Array.prototype.forEach.call(pills, function (pill) {
            if (pill.querySelector('i')) return;
            if (!text(pill)) return;
            var i = document.createElement('i');
            i.className = 'fa-solid ' + iconFor(pill);
            i.setAttribute('aria-hidden', 'true');
            pill.insertBefore(i, pill.firstChild);
        });
    }

    function cellValue(row, index) {
        var cell = row.cells[index];
        if (!cell) return '';
        var v = cell.getAttribute('data-sort');
        return v !== null ? v : text(cell);
    }

    function compare(a, b) {
        var numRe = /^[^\d\-]*-?[\d,]*\.?\d+\s*%?$/;
        if (numRe.test(a) && numRe.test(b)) {
            return parseFloat(a.replace(/[^\d.\-]/g, '')) - parseFloat(b.replace(/[^\d.\-]/g, ''));
        }
        var dateRe = /^[A-Za-z]{3,9} \d{1,2}, \d{4}/;
        if (dateRe.test(a) && dateRe.test(b)) {
            return Date.parse(a) - Date.parse(b);
        }
        return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
    }

    function decorateEmpty(cell) {
        if (cell.querySelector('.empty-ico')) return;
        var message = text(cell);
        cell.textContent = '';
        var ico = document.createElement('span');
        ico.className = 'empty-ico';
        ico.innerHTML = '<i class="fa-regular fa-folder-open" aria-hidden="true"></i>';
        var t = document.createElement('span');
        t.className = 'empty-text';
        t.textContent = message;
        cell.appendChild(ico);
        cell.appendChild(t);
    }

    function setupTable(table) {
        if (table.closest('.modal-overlay, .modal-card')) return;
        var head = table.tHead;
        var body = table.tBodies[0];
        if (!head || !head.rows.length || !body) return;

        var headers = Array.prototype.slice.call(head.rows[0].cells);
        var labels = headers.map(text);
        var rows = [];
        var emptyRow = null;

        Array.prototype.forEach.call(body.rows, function (row) {
            if (row.cells.length === 1 && row.cells[0].colSpan > 1) {
                emptyRow = row;
                decorateEmpty(row.cells[0]);
                return;
            }
            Array.prototype.forEach.call(row.cells, function (cell, i) {
                cell.setAttribute('data-label', labels[i] || '');
                if (/^actions?$/i.test(labels[i] || '')) cell.classList.add('col-actions');
                var body = document.createElement('div');
                body.className = 'cell-body';
                while (cell.firstChild) body.appendChild(cell.firstChild);
                cell.appendChild(body);
            });
            rows.push(row);
        });

        var state = { table: table, body: body, rows: rows, page: 1, matched: null, emptyRow: emptyRow, pager: null, matchRow: null, serverPaged: false, sortIndex: -1, sortDir: 1 };

        var card = table.closest('.a-card') || table.parentNode;
        state.serverPaged = !!card.querySelector('a[href*="page="]');

        function applySort(index, direction, saveToUrl) {
            state.sortDir = direction;
            state.sortIndex = index;
            headers.forEach(function (header) {
                if (!header.classList.contains('th-sortable')) return;
                header.setAttribute('aria-sort', 'none');
                var icon = header.querySelector('.sort-ico');
                if (icon) icon.className = 'fa-solid fa-sort sort-ico';
            });
            var selectedHeader = headers[index];
            selectedHeader.setAttribute('aria-sort', direction === 1 ? 'ascending' : 'descending');
            selectedHeader.querySelector('.sort-ico').className = 'fa-solid ' + (direction === 1 ? 'fa-sort-up' : 'fa-sort-down') + ' sort-ico';
            state.rows.sort(function (a, b) {
                return direction * compare(cellValue(a, index), cellValue(b, index));
            });
            state.rows.forEach(function (row) { body.appendChild(row); });
            if (state.emptyRow) body.appendChild(state.emptyRow);
            state.page = 1;
            if (saveToUrl) {
                var url = new URL(window.location.href);
                url.searchParams.set('sort', String(index));
                url.searchParams.set('direction', direction === 1 ? 'asc' : 'desc');
                url.searchParams.delete('page');
                updateBrowserUrl(url, false);
            }
        }

        headers.forEach(function (th, i) {
            var label = labels[i];
            if (/^actions?$/i.test(label || '')) th.classList.add('col-actions');
            if (!label || /^(actions?|image|photo|thumbnail|preview)$/i.test(label) || !rows.length) return;
            th.classList.add('th-sortable');
            th.setAttribute('aria-sort', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'th-sort-btn';
            btn.innerHTML = '<span></span><i class="fa-solid fa-sort sort-ico" aria-hidden="true"></i>';
            btn.firstChild.textContent = label;
            while (th.firstChild) th.removeChild(th.firstChild);
            th.appendChild(btn);
            btn.addEventListener('click', function () {
                applySort(i, state.sortIndex === i ? -state.sortDir : 1, true);
                render(state);
            });
        });

        var url = new URL(window.location.href);
        var sortValue = url.searchParams.get('sort');
        var requestedSort = sortValue === null ? -1 : Number(sortValue);
        if (Number.isInteger(requestedSort) && headers[requestedSort] && headers[requestedSort].classList.contains('th-sortable')) {
            applySort(requestedSort, url.searchParams.get('direction') === 'desc' ? -1 : 1, false);
        }

        if (rows.length && !state.serverPaged) {
            var pager = document.createElement('div');
            pager.className = 'table-pager';
            pager.setAttribute('role', 'navigation');
            pager.setAttribute('aria-label', 'Table pages');
            var wrap = table.closest('.a-table-wrap') || table;
            wrap.parentNode.insertBefore(pager, wrap.nextSibling);
            state.pager = pager;
        }

        tables.push(state);
        render(state);
    }

    function render(state) {
        var visible = state.rows.filter(function (r) { return !r._filtered; });
        var total = visible.length;
        var pages = state.pager ? Math.max(1, Math.ceil(total / PAGE_SIZE)) : 1;
        if (state.page > pages) state.page = pages;
        var start = state.pager ? (state.page - 1) * PAGE_SIZE : 0;
        var end = state.pager ? start + PAGE_SIZE : total;

        state.rows.forEach(function (r) { r.hidden = true; });
        visible.forEach(function (r, i) { r.hidden = !(i >= start && i < end); });

        if (state.emptyRow) state.emptyRow.hidden = false;

        if (state.rows.length && total === 0) {
            if (!state.matchRow) {
                var tr = document.createElement('tr');
                var td = document.createElement('td');
                td.className = 'empty-row';
                td.colSpan = state.table.tHead.rows[0].cells.length;
                td.innerHTML = '<span class="empty-ico"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span><span class="empty-text">No matching rows</span><span class="empty-sub">Try a different search.</span>';
                tr.appendChild(td);
                state.matchRow = tr;
                state.body.appendChild(tr);
            }
            state.matchRow.hidden = false;
        } else if (state.matchRow) {
            state.matchRow.hidden = true;
        }

        if (!state.pager) return;
        var pager = state.pager;
        pager.textContent = '';
        pager.hidden = total === 0;
        var info = document.createElement('span');
        var shownFrom = total === 0 ? 0 : start + 1;
        var shownTo = Math.min(end, total);
        info.textContent = 'Showing ' + shownFrom + '–' + shownTo + ' of ' + total;
        pager.appendChild(info);
        if (pages < 2) return;

        var nav = document.createElement('div');
        nav.className = 'table-pager-nav';
        function add(label, page, opts) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'pager-btn';
            b.innerHTML = label;
            if (opts && opts.aria) b.setAttribute('aria-label', opts.aria);
            if (opts && opts.disabled) b.disabled = true;
            if (opts && opts.current) b.setAttribute('aria-current', 'page');
            b.addEventListener('click', function () {
                state.page = page;
                render(state);
                var again = state.pager.querySelector('[aria-current="page"]') || state.pager.querySelector('.pager-btn:not([disabled])');
                if (again) again.focus();
            });
            nav.appendChild(b);
        }
        add('<i class="fa-solid fa-chevron-left" aria-hidden="true"></i>', state.page - 1, { aria: 'Previous page', disabled: state.page === 1 });
        var from = Math.max(1, state.page - 2);
        var to = Math.min(pages, from + 4);
        from = Math.max(1, to - 4);
        for (var p = from; p <= to; p++) {
            add(String(p), p, { aria: 'Page ' + p, current: p === state.page });
        }
        add('<i class="fa-solid fa-chevron-right" aria-hidden="true"></i>', state.page + 1, { aria: 'Next page', disabled: state.page === pages });
        pager.appendChild(nav);
    }

    var filterRequest = null;
    var filterRequestId = 0;

    function hasActiveFilters(url) {
        var active = false;
        url.searchParams.forEach(function (value, key) {
            if (['id', 'page', 'sort', 'direction'].indexOf(key) === -1 && value.trim() !== '') active = true;
        });
        return active;
    }

    function filterStatus(form) {
        var status = form.nextElementSibling;
        if (!status || !status.classList.contains('admin-filter-status')) {
            status = document.createElement('div');
            status.className = 'admin-filter-status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            form.parentNode.insertBefore(status, form.nextSibling);
        }
        return status;
    }

    function buildFilterUrl(form) {
        var url = new URL(window.location.href);
        Array.prototype.forEach.call(form.elements, function (control) {
            if (!control.name || control.disabled || ['submit', 'button', 'reset'].indexOf(control.type) !== -1) return;
            url.searchParams.delete(control.name);
            if (control.value !== '') url.searchParams.append(control.name, control.value);
        });
        url.searchParams.delete('page');
        url.hash = '';
        return url;
    }

    function syncFormFromDocument(form, nextForm) {
        Array.prototype.forEach.call(form.elements, function (control) {
            if (!control.name) return;
            if (control === document.activeElement && control.matches('input[type="search"]')) return;
            var nextControl = nextForm.elements.namedItem(control.name);
            if (nextControl && typeof nextControl.value === 'string') control.value = nextControl.value;
        });
        var actions = form.querySelector('.fb-actions');
        var nextActions = nextForm.querySelector('.fb-actions');
        if (actions && nextActions) actions.replaceWith(nextActions.cloneNode(true));
    }

    function syncFilterChips(nextDocument) {
        var currentChips = document.querySelector('.mini-stats a');
        var nextChips = nextDocument.querySelector('.mini-stats a');
        if (!currentChips || !nextChips) return;
        currentChips.closest('.mini-stats').replaceWith(nextChips.closest('.mini-stats').cloneNode(true));
    }

    function resetHref(form, url) {
        var reset = form && form.querySelector('.fb-actions a');
        if (reset) return reset.href;
        var target = new URL(url.href);
        Array.prototype.forEach.call(Array.from(target.searchParams.keys()), function (key) {
            if (key !== 'id') target.searchParams.delete(key);
        });
        return target.pathname + target.search;
    }

    function ensureEmptyReset(results, form, url) {
        var active = hasActiveFilters(url);
        Array.prototype.forEach.call(results.querySelectorAll('.admin-filter-empty-reset'), function (link) {
            link.remove();
        });
        if (!active) return;
        var empty = results.querySelector('.empty-row');
        if (!empty) return;
        var reset = document.createElement('a');
        reset.className = 'btn btn-secondary btn-sm admin-filter-empty-reset';
        reset.href = resetHref(form, url);
        reset.textContent = 'Reset';
        empty.appendChild(reset);
    }

    function refreshResults(results, form, url) {
        closeMenu(false);
        tables = tables.filter(function (state) { return !results.contains(state.table); });
        Array.prototype.forEach.call(results.querySelectorAll('.a-table'), setupTable);
        Array.prototype.forEach.call(results.querySelectorAll('.a-table .row-actions'), setupActions);
        initBadges(results);
        ensureEmptyReset(results, form, url);
    }

    function fetchFilterResults(url, pushHistory) {
        var results = document.querySelector('[data-admin-filter-results]');
        var form = document.querySelector('.filter-bar');
        if (!results || !form) return;

        if (filterRequest) filterRequest.abort();
        var requestId = ++filterRequestId;
        var controller = new AbortController();
        filterRequest = controller;
        var status = filterStatus(form);
        results.classList.add('is-loading');
        results.setAttribute('aria-busy', 'true');
        status.textContent = 'Updating results…';

        fetch(url.href, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal
        }).then(function (response) {
            if (!response.ok) throw new Error('The filtered results could not be loaded.');
            return response.text();
        }).then(function (html) {
            if (requestId !== filterRequestId) return;
            var nextDocument = new DOMParser().parseFromString(html, 'text/html');
            var nextResults = nextDocument.querySelector('[data-admin-filter-results]');
            var nextForm = nextDocument.querySelector('.filter-bar');
            if (!nextResults || !nextForm) throw new Error('The filtered results response was incomplete.');

            if (pushHistory) updateBrowserUrl(url, false);
            results.innerHTML = nextResults.innerHTML;
            syncFormFromDocument(form, nextForm);
            syncFilterChips(nextDocument);
            refreshResults(results, form, url);
            status.textContent = 'Results updated.';
            window.setTimeout(function () {
                if (requestId === filterRequestId) status.textContent = '';
            }, 900);
        }).catch(function (error) {
            if (error.name === 'AbortError' || requestId !== filterRequestId) return;
            console.error(error);
            status.textContent = 'Could not update results. Please try again.';
        }).finally(function () {
            if (requestId !== filterRequestId) return;
            results.classList.remove('is-loading');
            results.removeAttribute('aria-busy');
            filterRequest = null;
        });
    }

    function linkUrl(link, keepPage) {
        var url = new URL(link.href, window.location.href);
        var current = new URL(window.location.href);
        ['sort', 'direction'].forEach(function (key) {
            if (current.searchParams.has(key) && !url.searchParams.has(key)) {
                url.searchParams.set(key, current.searchParams.get(key));
            }
        });
        if (!keepPage) url.searchParams.delete('page');
        return url;
    }

    function initFilterForms() {
        var form = document.querySelector('.filter-bar');
        var results = document.querySelector('[data-admin-filter-results]');
        if (!form || !results) return;

        var searchTimer = null;
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            window.clearTimeout(searchTimer);
            fetchFilterResults(buildFilterUrl(form), true);
        });
        form.addEventListener('change', function (event) {
            if (event.target.matches('select, input[type="date"]')) {
                window.clearTimeout(searchTimer);
                fetchFilterResults(buildFilterUrl(form), true);
            }
        });
        form.addEventListener('input', function (event) {
            if (!event.target.matches('input[type="search"]')) return;
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(function () {
                fetchFilterResults(buildFilterUrl(form), true);
            }, 300);
        });
        form.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' || !event.target.matches('input[type="search"]')) return;
            event.preventDefault();
            window.clearTimeout(searchTimer);
            fetchFilterResults(buildFilterUrl(form), true);
        });

        document.addEventListener('click', function (event) {
            var chip = event.target.closest('.mini-stats a[href]');
            if (chip) {
                event.preventDefault();
                fetchFilterResults(linkUrl(chip, false), true);
                return;
            }
            var reset = event.target.closest('.fb-actions a[href], .admin-filter-empty-reset[href]');
            if (reset) {
                event.preventDefault();
                fetchFilterResults(linkUrl(reset, false), true);
                return;
            }
            var pageLink = event.target.closest('[data-admin-filter-results] a[href*="page="]');
            if (pageLink) {
                event.preventDefault();
                fetchFilterResults(linkUrl(pageLink, true), true);
            }
        });

        window.addEventListener('popstate', function () {
            var url = new URL(window.location.href);
            fetchFilterResults(url, false);
        });

        ensureEmptyReset(results, form, new URL(window.location.href));
    }

    var openMenu = null;

    function closeMenu(returnFocus) {
        if (!openMenu) return;
        openMenu.list.hidden = true;
        openMenu.btn.setAttribute('aria-expanded', 'false');
        if (returnFocus) openMenu.btn.focus();
        openMenu = null;
    }

    function placeMenu(btn, list) {
        list.hidden = false;
        var r = btn.getBoundingClientRect();
        var h = list.offsetHeight;
        var w = list.offsetWidth;
        var top = r.bottom + 6;
        if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 6);
        var left = Math.min(Math.max(8, r.right - w), window.innerWidth - w - 8);
        list.style.top = top + 'px';
        list.style.left = left + 'px';
    }

    function setupActions(box) {
        var kids = Array.prototype.slice.call(box.children);
        if (kids.length < 2) return;
        var primary = box.querySelector('[data-row-primary]');
        while (primary && primary.parentNode !== box) primary = primary.parentNode;
        kids.forEach(function (k) {
            if (primary) return;
            if (k.classList.contains('btn-primary') || k.querySelector('.btn-primary')) primary = k;
        });
        if (!primary) primary = kids[0];

        var menu = document.createElement('div');
        menu.className = 'row-menu';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'row-menu-btn';
        btn.setAttribute('aria-haspopup', 'menu');
        btn.setAttribute('aria-expanded', 'false');
        btn.setAttribute('aria-label', 'More actions');
        btn.title = 'More actions';
        btn.innerHTML = '<i class="fa-solid fa-ellipsis" aria-hidden="true"></i>';
        var list = document.createElement('div');
        list.className = 'row-menu-list';
        list.setAttribute('role', 'menu');
        list.hidden = true;

        kids.forEach(function (k) {
            if (k === primary) return;
            list.appendChild(k);
            Array.prototype.forEach.call(k.matches('button, a') ? [k] : k.querySelectorAll('button, a'), function (b) {
                b.setAttribute('role', 'menuitem');
                if (!text(b)) {
                    var label = b.getAttribute('aria-label') || b.getAttribute('title') || '';
                    if (label) {
                        var s = document.createElement('span');
                        s.textContent = label;
                        b.appendChild(s);
                    }
                }
            });
        });
        menu.appendChild(btn);
        box.appendChild(menu);
        document.body.appendChild(list);

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            if (openMenu && openMenu.btn === btn) { closeMenu(true); return; }
            closeMenu(false);
            placeMenu(btn, list);
            btn.setAttribute('aria-expanded', 'true');
            openMenu = { btn: btn, list: list };
            var first = list.querySelector('button:not([disabled]), a');
            if (first) first.focus();
        });
        list.addEventListener('keydown', function (e) {
            var items = Array.prototype.slice.call(list.querySelectorAll('button:not([disabled]), a'));
            var idx = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); items[(idx + 1) % items.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); items[(idx - 1 + items.length) % items.length].focus(); }
            else if (e.key === 'Tab') { closeMenu(false); }
        });
        list.addEventListener('click', function () {
            setTimeout(function () { closeMenu(false); }, 0);
        });
    }

    document.addEventListener('click', function (e) {
        if (openMenu && !openMenu.list.contains(e.target)) closeMenu(false);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && openMenu) closeMenu(true);
    });
    window.addEventListener('resize', function () { closeMenu(false); });
    window.addEventListener('scroll', function () { closeMenu(false); }, true);

    ready(function () {
        initSidebar();
        Array.prototype.forEach.call(document.querySelectorAll('.a-table'), setupTable);
        Array.prototype.forEach.call(document.querySelectorAll('.a-table .row-actions'), setupActions);
        initBadges();
        initFilterForms();
    });
})();
