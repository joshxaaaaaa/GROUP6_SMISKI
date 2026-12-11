(function () {
    'use strict';

    function revealActiveTab() {
        var activeTab = document.querySelector('.account-nav .pill.active');
        var row = activeTab ? activeTab.parentNode : null;
        if (!row || row.scrollWidth <= row.clientWidth) {
            return;
        }
        var tabBox = activeTab.getBoundingClientRect();
        var rowBox = row.getBoundingClientRect();
        row.scrollLeft += (tabBox.left - rowBox.left) - (rowBox.width - tabBox.width) / 2;
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', revealActiveTab);
        document.addEventListener('DOMContentLoaded', initializeSavedControls);
    } else {
        revealActiveTab();
        initializeSavedControls();
    }

    function notify(title, message, ok) {
        var toast = document.getElementById('cartToast');
        var titleEl = document.getElementById('cartToastTitle');
        var subEl = document.getElementById('cartToastSub');
        var icon = document.getElementById('cartToastIcon');
        var action = document.getElementById('cartToastAction');
        if (!toast || !titleEl) {
            return;
        }
        titleEl.textContent = title;
        if (subEl) {
            subEl.textContent = message || '';
        }
        if (icon) {
            icon.innerHTML = ok ? '<i class="fa-solid fa-heart"></i>' : '<i class="fa-solid fa-xmark"></i>';
        }
        toast.classList.toggle('is-error', !ok);
        toast.classList.remove('has-action');
        toast.classList.add('is-visible');
        toast.setAttribute('aria-hidden', 'false');
        if (action) {
            action.tabIndex = -1;
        }
        clearTimeout(window.cartToastTimer);
        window.cartToastTimer = setTimeout(function () {
            toast.classList.remove('is-visible');
            toast.setAttribute('aria-hidden', 'true');
            if (action) {
                action.tabIndex = -1;
            }
        }, 3200);
    }

    function setSavedState(productId, saved) {
        var forms = document.querySelectorAll('.save-form[data-product-id="' + productId + '"]:not(.saved-remove-form)');
        Array.prototype.forEach.call(forms, function (form) {
            var input = form.querySelector('input[name="action"]');
            var button = form.querySelector('.save-btn');
            if (input) {
                input.value = saved ? 'remove' : 'save';
            }
            if (button) {
                button.classList.toggle('is-saved', saved);
                button.setAttribute('aria-pressed', saved ? 'true' : 'false');
                var productName = form.getAttribute('data-product-name') || 'product';
                button.setAttribute('aria-label', saved ? 'Remove ' + productName + ' from saved list' : 'Save ' + productName);
                if (button.classList.contains('save-btn-icon')) {
                    button.setAttribute('title', saved ? 'Remove from saved list' : 'Save to list');
                }
                if (saved) {
                    button.classList.remove('just-saved');
                    void button.offsetWidth;
                    button.classList.add('just-saved');
                }
            }
        });
    }

    function updateSavedPage(form, count) {
        var page = document.getElementById('savedPage');
        if (!page) {
            return;
        }
        var item = form.closest('.saved-item');
        var grid = document.getElementById('savedGrid');
        var countEl = document.getElementById('savedCount');
        var toolbar = page.querySelector('.saved-toolbar');
        var empty = document.getElementById('savedEmpty');
        var browsePill = document.getElementById('savedBrowsePill');
        var focusTarget = null;
        if (item) {
            var next = item.nextElementSibling;
            while (next && next.hidden) next = next.nextElementSibling;
            if (!next) {
                next = item.previousElementSibling;
                while (next && next.hidden) next = next.previousElementSibling;
            }
            if (next) {
                focusTarget = next.querySelector('.saved-remove') || next.querySelector('a, button');
            }
            item.style.height = item.getBoundingClientRect().height + 'px';
            item.style.overflow = 'hidden';
            window.requestAnimationFrame(function () {
                item.classList.add('is-removing');
            });
            var removalDelay = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 260;
            setTimeout(function () {
                if (item.parentNode) {
                    item.parentNode.removeChild(item);
                }
                var remaining = grid ? grid.querySelectorAll('.saved-item').length : 0;
                var total = typeof count === 'number' ? count : remaining;
                if (countEl) {
                    countEl.textContent = total + ' saved product' + (total === 1 ? '' : 's');
                }
                page.setAttribute('data-count', String(total));
                if (browsePill) {
                    browsePill.hidden = total === 0;
                }
                if (remaining === 0) {
                    if (grid && grid.parentNode) {
                        grid.parentNode.removeChild(grid);
                    }
                    if (toolbar) {
                        toolbar.hidden = true;
                    }
                    if (empty) {
                        empty.hidden = false;
                        var cta = empty.querySelector('a');
                        if (cta) {
                            cta.focus();
                        }
                    }
                } else if (focusTarget) {
                    focusTarget.focus();
                }
                applySavedControls();
            }, removalDelay);
        }
    }

    function applySavedControls() {
        var page = document.getElementById('savedPage');
        var grid = document.getElementById('savedGrid');
        var seriesFilter = document.getElementById('savedSeriesFilter');
        var sortSelect = document.getElementById('savedSort');
        var filterEmpty = document.getElementById('savedFilterEmpty');
        if (!page || !grid) return;

        var selectedSeries = seriesFilter ? seriesFilter.value : 'all';
        var sortOrder = sortSelect ? sortSelect.value : 'newest';
        var cards = Array.prototype.slice.call(grid.querySelectorAll('.saved-item'));
        cards.sort(function (a, b) {
            if (sortOrder === 'price_asc' || sortOrder === 'price_desc') {
                var priceDifference = parseFloat(a.dataset.price || '0') - parseFloat(b.dataset.price || '0');
                if (priceDifference !== 0) return sortOrder === 'price_asc' ? priceDifference : -priceDifference;
            }
            return (parseInt(b.dataset.savedAt || '0', 10) - parseInt(a.dataset.savedAt || '0', 10))
                || (parseInt(b.dataset.savedId || '0', 10) - parseInt(a.dataset.savedId || '0', 10));
        });

        cards.forEach(function (card) {
            grid.appendChild(card);
            card.hidden = selectedSeries !== 'all' && card.dataset.series !== selectedSeries;
        });

        var visibleCards = cards.filter(function (card) { return !card.hidden; });
        if (filterEmpty) filterEmpty.hidden = visibleCards.length > 0;
    }

    function initializeSavedControls() {
        var seriesFilter = document.getElementById('savedSeriesFilter');
        var sortSelect = document.getElementById('savedSort');
        var clearButton = document.getElementById('savedClearFilters');

        if (seriesFilter) seriesFilter.addEventListener('change', applySavedControls);
        if (sortSelect) sortSelect.addEventListener('change', applySavedControls);
        if (clearButton) {
            clearButton.addEventListener('click', function () {
                if (seriesFilter) seriesFilter.value = 'all';
                if (sortSelect) sortSelect.value = 'newest';
                applySavedControls();
                if (seriesFilter) seriesFilter.focus();
            });
        }
        applySavedControls();
    }

    function showRemovedPill(form, data, productName) {
        var csrfInput = form.querySelector('input[name="csrf_token"]');
        if (data.undoMessage && csrfInput && window.showUndoPill) {
            window.showUndoPill(data.undoMessage, csrfInput.value, 'saved.php', 'saved.php');
            return;
        }
        notify('Removed from saved list', data.productName || productName, true);
    }

    var promptReturnFocus = null;

    function openLoginPrompt(productName, trigger) {
        var modal = document.getElementById('savePromptModal');
        if (!modal) {
            window.location.href = 'login.php';
            return;
        }
        var nameEl = document.getElementById('savePromptProduct');
        if (nameEl) {
            nameEl.textContent = productName ? '"' + productName + '"' : 'this product';
        }
        promptReturnFocus = trigger || document.activeElement;
        modal.classList.add('active');
        var primary = modal.querySelector('.btn-primary');
        if (primary) {
            setTimeout(function () { primary.focus(); }, 30);
        }
    }

    window.closeSavePrompt = function () {
        var modal = document.getElementById('savePromptModal');
        if (!modal || !modal.classList.contains('active')) {
            return;
        }
        modal.classList.remove('active');
        if (promptReturnFocus && typeof promptReturnFocus.focus === 'function') {
            promptReturnFocus.focus();
        }
        promptReturnFocus = null;
    };

    document.addEventListener('keydown', function (e) {
        var modal = document.getElementById('savePromptModal');
        if (!modal || !modal.classList.contains('active')) {
            return;
        }
        if (e.key === 'Escape') {
            window.closeSavePrompt();
            return;
        }
        if (e.key === 'Tab') {
            var items = Array.prototype.filter.call(modal.querySelectorAll('a[href], button:not([disabled])'), function (el) {
                return el.offsetParent !== null;
            });
            if (!items.length) {
                return;
            }
            var first = items[0];
            var last = items[items.length - 1];
            if (!modal.contains(document.activeElement)) {
                e.preventDefault();
                first.focus();
            } else if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.classList || !form.classList.contains('save-form') || !window.fetch || !window.FormData) {
            return;
        }
        e.preventDefault();
        var button = form.querySelector('button[type="submit"]');
        if (button && button.getAttribute('aria-busy') === 'true') {
            return;
        }
        var productId = form.getAttribute('data-product-id');
        var productName = form.getAttribute('data-product-name') || '';
        var isRemoveForm = form.classList.contains('saved-remove-form');
        if (button) {
            button.setAttribute('aria-busy', 'true');
            button.classList.add('is-busy');
        }

        fetch(form.getAttribute('action') || 'saved.php', {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
            .then(function (res) {
                return res.json().catch(function () {
                    return { success: false, message: 'Something went wrong. Please try again later.' };
                }).then(function (data) {
                    data.status = res.status;
                    return data;
                });
            })
            .then(function (data) {
                if (data.loginRequired) {
                    openLoginPrompt(productName, button);
                    return;
                }
                if (!data.success) {
                    notify('Could not update your saved list', data.message || 'Something went wrong. Please try again later.', false);
                    return;
                }
                if (isRemoveForm) {
                    setSavedState(productId, false);
                    updateSavedPage(form, data.count);
                    showRemovedPill(form, data, productName);
                    return;
                }
                setSavedState(productId, !!data.saved);
                if (data.saved) {
                    notify(data.changed ? 'Saved to your list' : 'Already in your saved list', data.productName || productName, true);
                } else {
                    if (document.getElementById('savedPage')) {
                        updateSavedPage(form, data.count);
                        showRemovedPill(form, data, productName);
                        return;
                    }
                    notify('Removed from saved list', data.productName || productName, true);
                }
            })
            .catch(function () {
                notify('Could not update your saved list', 'Something went wrong. Please check your connection and try again.', false);
            })
            .then(function () {
                if (button) {
                    button.removeAttribute('aria-busy');
                    button.classList.remove('is-busy');
                }
            });
    }, true);
})();
