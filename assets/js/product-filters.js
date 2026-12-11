(function () {
    'use strict';

    var form = document.getElementById('productFilters');
    var results = document.getElementById('productResults');
    var count = document.getElementById('productCount');
    var error = document.getElementById('filterError');
    if (!form || !results || !count || !error || !window.fetch || !window.AbortController) {
        return;
    }

    var search = document.getElementById('productSearch');
    var sort = document.getElementById('productSort');
    var searchTimer = null;
    var activeRequest = null;
    var requestId = 0;

    function revealProductCards() {
        if (typeof window.refreshAquaReveals === 'function') {
            window.refreshAquaReveals(results);
        }
    }

    function buildUrl() {
        var url = new URL(form.action, window.location.href);
        var params = new URLSearchParams();
        new FormData(form).forEach(function (value, key) {
            if (value !== '') {
                params.set(key, value);
            }
        });
        if (params.get('sort') === 'popular') {
            params.delete('sort');
        }
        url.search = params.toString();
        return url;
    }

    function loadResults(url) {
        if (activeRequest) {
            activeRequest.abort();
        }
        var controller = new AbortController();
        activeRequest = controller;
        var currentRequestId = ++requestId;
        results.setAttribute('aria-busy', 'true');
        error.hidden = true;

        fetch(url.href, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
            signal: controller.signal
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Product filtering request failed.');
                }
                return response.text();
            })
            .then(function (html) {
                if (currentRequestId !== requestId) {
                    return;
                }
                var page = new DOMParser().parseFromString(html, 'text/html');
                var nextResults = page.getElementById('productResults');
                var nextCount = page.getElementById('productCount');
                if (!nextResults || !nextCount) {
                    throw new Error('Product results could not be loaded.');
                }
                results.innerHTML = nextResults.innerHTML;
                count.textContent = nextCount.textContent;
                revealProductCards();
                window.history.replaceState(null, '', url.pathname + url.search);
            })
            .catch(function (requestError) {
                if (requestError.name === 'AbortError' || currentRequestId !== requestId) {
                    return;
                }
                error.textContent = 'Filters could not be updated. Check your connection and try again.';
                error.hidden = false;
            })
            .then(function () {
                if (currentRequestId === requestId) {
                    results.setAttribute('aria-busy', 'false');
                    activeRequest = null;
                }
            });
    }

    form.addEventListener('change', function (event) {
        if (event.target !== search) {
            loadResults(buildUrl());
        }
    });

    form.addEventListener('input', function (event) {
        if (event.target === search) {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(function () {
                loadResults(buildUrl());
            }, 200);
        }
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        window.clearTimeout(searchTimer);
        loadResults(buildUrl());
    });

    document.addEventListener('click', function (event) {
        var target = event.target;
        var clearButton = target.closest ? target.closest('.clear-filters') : null;
        if (!clearButton || !results.contains(clearButton)) {
            return;
        }
        event.preventDefault();
        form.reset();
        if (search) {
            search.value = '';
        }
        var series = document.getElementById('productSeries');
        if (series) {
            series.value = '';
        }
        if (sort) {
            sort.value = 'popular';
        }
        loadResults(new URL(form.action, window.location.href));
    });

    revealProductCards();
})();
