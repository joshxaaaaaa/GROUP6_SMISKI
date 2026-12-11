(function () {
    'use strict';

    var reduceMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    var selector = '.product-card, .team-card, .about-benefit-card, .cart-recommendation, .account-activity-shell .orders-search, .account-activity-shell .order-list-card, .account-activity-shell .order-detail-pane, .account-activity-shell .account-empty-state, .account-activity-shell .customer-review-card, .account-activity-shell .sp-ticket, .account-activity-shell .saved-toolbar, .account-activity-shell .saved-item';
    var observer = null;
    var root = document.documentElement;

    function clearReveals() {
        if (observer) {
            observer.disconnect();
            observer = null;
        }
        root.classList.remove('aqua-motion-ready');
        document.querySelectorAll('.aqua-reveal').forEach(function (element) {
            element.classList.remove('aqua-reveal', 'is-visible');
            element.style.removeProperty('--aqua-reveal-delay');
        });
    }

    function ensureObserver() {
        if (observer || !('IntersectionObserver' in window)) return;
        observer = new IntersectionObserver(function (entries, currentObserver) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                entry.target.classList.add('is-visible');
                currentObserver.unobserve(entry.target);
            });
        }, { threshold: 0.12 });
    }

    function refreshReveals(container) {
        if (reduceMotionQuery.matches || !('IntersectionObserver' in window)) {
            clearReveals();
            return;
        }

        ensureObserver();
        if (!observer) return;
        root.classList.add('aqua-motion-ready');

        var scope = container || document;
        var targets = [];
        if (scope instanceof Element && scope.matches(selector)) targets.push(scope);
        if (scope.querySelectorAll) {
            targets = targets.concat(Array.prototype.slice.call(scope.querySelectorAll(selector)));
        }

        var groupIndices = new Map();
        targets.forEach(function (element) {
            if (element.closest('.home-page, .about-page') || element.classList.contains('aqua-reveal')) return;

            var group = element.parentElement;
            var index = groupIndices.get(group) || 0;
            groupIndices.set(group, index + 1);
            var gridColumns = getComputedStyle(group).gridTemplateColumns.split(/\s+/).length;
            var columns = gridColumns > 0 ? gridColumns : 1;
            var revealOrder = element.closest('.account-activity-shell') ? index : index % columns;
            element.style.setProperty('--aqua-reveal-delay', (revealOrder * 40) + 'ms');
            element.classList.add('aqua-reveal');
            observer.observe(element);
        });
    }

    window.refreshAquaReveals = refreshReveals;

    function handleMotionPreferenceChange() {
        if (reduceMotionQuery.matches) clearReveals();
        else refreshReveals(document);
    }

    if (typeof reduceMotionQuery.addEventListener === 'function') {
        reduceMotionQuery.addEventListener('change', handleMotionPreferenceChange);
    } else if (typeof reduceMotionQuery.addListener === 'function') {
        reduceMotionQuery.addListener(handleMotionPreferenceChange);
    }

    refreshReveals(document);
})();
