(function () {
    'use strict';

    var reduceMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    var revealTargets = Array.prototype.slice.call(document.querySelectorAll(
        '.about-page > .about-hero, .about-page > .about-story, .about-page > .about-section, .about-page > .about-contact, .about-page .about-benefit-card, .about-page .about-team .team-card'
    ));
    var observer = null;

    function clearReveals() {
        if (observer) {
            observer.disconnect();
            observer = null;
        }
        document.documentElement.classList.remove('about-motion-ready');
        revealTargets.forEach(function (element) {
            element.classList.remove('about-reveal', 'is-visible');
            element.style.removeProperty('--about-reveal-delay');
        });
    }

    function updateReveals() {
        if (reduceMotionQuery.matches || !('IntersectionObserver' in window)) {
            clearReveals();
            return;
        }
        if (observer) {
            return;
        }

        observer = new IntersectionObserver(function (entries, currentObserver) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    currentObserver.unobserve(entry.target);
                }
            });
        }, { threshold: 0.12 });

        revealTargets.forEach(function (element, index) {
            element.classList.add('about-reveal');
            element.style.setProperty('--about-reveal-delay', (index * 40) + 'ms');
            observer.observe(element);
        });
        document.documentElement.classList.add('about-motion-ready');
    }

    updateReveals();
    if (typeof reduceMotionQuery.addEventListener === 'function') {
        reduceMotionQuery.addEventListener('change', updateReveals);
    } else if (typeof reduceMotionQuery.addListener === 'function') {
        reduceMotionQuery.addListener(updateReveals);
    }
})();
