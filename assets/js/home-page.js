(function () {
    'use strict';

    var reduceMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    var prefersReducedMotion = reduceMotionQuery.matches;

    function bindPausedTimer(region, delay, callback) {
        var timer = null;
        var hovered = region.matches(':hover');
        var focused = region.contains(document.activeElement);

        function clear() {
            if (timer !== null) {
                window.clearTimeout(timer);
                timer = null;
            }
        }

        function schedule() {
            clear();
            if (prefersReducedMotion || hovered || focused) return;
            timer = window.setTimeout(function () {
                callback();
                schedule();
            }, delay);
        }

        region.addEventListener('mouseenter', function () {
            hovered = true;
            schedule();
        });
        region.addEventListener('mouseleave', function () {
            hovered = false;
            focused = region.contains(document.activeElement);
            schedule();
        });
        region.addEventListener('focusin', function () {
            focused = true;
            schedule();
        });
        region.addEventListener('focusout', function () {
            window.setTimeout(function () {
                focused = region.contains(document.activeElement);
                schedule();
            }, 0);
        });

        schedule();
        return {
            schedule: schedule,
            clear: clear
        };
    }

    var hero = document.querySelector('.home-page .hero');
    if (hero) {
        var slides = Array.prototype.slice.call(hero.querySelectorAll('.carousel-slide'));
        var dots = Array.prototype.slice.call(hero.querySelectorAll('.carousel-dots .dot'));
        var activeSlide = 0;

        function showSlide(index) {
            activeSlide = (index + slides.length) % slides.length;
            slides.forEach(function (slide, slideIndex) {
                var active = slideIndex === activeSlide;
                slide.classList.toggle('is-active', active);
                slide.setAttribute('aria-hidden', active ? 'false' : 'true');
                if ('inert' in slide) {
                    slide.inert = !active;
                } else if (active) {
                    slide.removeAttribute('inert');
                } else {
                    slide.setAttribute('inert', '');
                }
            });
            dots.forEach(function (dot, dotIndex) {
                var active = dotIndex === activeSlide;
                dot.classList.toggle('active', active);
                if (active) {
                    dot.setAttribute('aria-current', 'true');
                } else {
                    dot.removeAttribute('aria-current');
                }
            });
        }

        var heroTimer = bindPausedTimer(hero, 6000, function () {
            showSlide(activeSlide + 1);
        });

        dots.forEach(function (dot) {
            dot.addEventListener('click', function () {
                showSlide(Number(dot.getAttribute('data-slide')));
                heroTimer.schedule();
            });
        });

        var touchStart = null;
        hero.addEventListener('touchstart', function (event) {
            if (event.touches.length === 1) {
                touchStart = {
                    x: event.touches[0].clientX,
                    y: event.touches[0].clientY
                };
            }
        }, { passive: true });
        hero.addEventListener('touchend', function (event) {
            if (!touchStart || !event.changedTouches.length) return;
            var deltaX = event.changedTouches[0].clientX - touchStart.x;
            var deltaY = event.changedTouches[0].clientY - touchStart.y;
            if (Math.abs(deltaX) > 44 && Math.abs(deltaX) > Math.abs(deltaY)) {
                showSlide(activeSlide + (deltaX < 0 ? 1 : -1));
                heroTimer.schedule();
            }
            touchStart = null;
        }, { passive: true });
    }

    var faqButtons = Array.prototype.slice.call(document.querySelectorAll('.home-faq-question'));
    faqButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            var shouldOpen = button.getAttribute('aria-expanded') !== 'true';
            faqButtons.forEach(function (item) {
                var open = item === button && shouldOpen;
                var answer = document.getElementById(item.getAttribute('aria-controls'));
                item.setAttribute('aria-expanded', String(open));
                item.closest('.home-faq-item').classList.toggle('is-open', open);
                answer.setAttribute('aria-hidden', String(!open));
                if (open) {
                    answer.removeAttribute('inert');
                } else {
                    answer.setAttribute('inert', '');
                }
            });
        });
    });

    var seriesToggle = document.getElementById('homeSeriesToggle');
    if (seriesToggle) {
        seriesToggle.addEventListener('click', function () {
            var expanded = seriesToggle.getAttribute('aria-expanded') === 'true';
            document.querySelectorAll('#homeSeriesGrid .series-tile').forEach(function (tile, index) {
                if (index >= 6) tile.hidden = expanded;
            });
            seriesToggle.setAttribute('aria-expanded', String(!expanded));
            seriesToggle.textContent = expanded
                ? 'View all ' + document.querySelectorAll('#homeSeriesGrid .series-tile').length + ' series'
                : 'Show fewer series';
        });
    }

    var revealObserver = null;
    function updateReveals() {
        var revealGroups = [
            '.home-featured .product-card',
            '.home-series .series-tile',
            '.home-trust-item'
        ];
        if (prefersReducedMotion || !('IntersectionObserver' in window)) {
            if (revealObserver) revealObserver.disconnect();
            revealObserver = null;
            document.documentElement.classList.remove('home-motion-ready');
            document.querySelectorAll('.home-reveal').forEach(function (element) {
                element.classList.remove('home-reveal', 'is-visible');
                element.style.removeProperty('--home-reveal-delay');
            });
            return;
        }

        if (revealObserver) return;
        revealObserver = new IntersectionObserver(function (entries, observer) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.12 });
        document.documentElement.classList.add('home-motion-ready');
        revealGroups.forEach(function (selector) {
            document.querySelectorAll(selector).forEach(function (element, index) {
                element.classList.add('home-reveal');
                element.style.setProperty('--home-reveal-delay', (index * 40) + 'ms');
                revealObserver.observe(element);
            });
        });
    }

    updateReveals();
    function onMotionPreferenceChange(event) {
        prefersReducedMotion = event.matches;
        if (hero) heroTimer.schedule();
        if (shelf && bundleData) shelfTimer.schedule();
        updateReveals();
    }
    if (typeof reduceMotionQuery.addEventListener === 'function') {
        reduceMotionQuery.addEventListener('change', onMotionPreferenceChange);
    } else if (typeof reduceMotionQuery.addListener === 'function') {
        reduceMotionQuery.addListener(onMotionPreferenceChange);
    }
})();
