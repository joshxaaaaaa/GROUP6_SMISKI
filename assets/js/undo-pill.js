(function () {
    'use strict';

    var activeController = null;

    function initialize(notice) {
        if (!notice || notice.dataset.undoInitialized === 'true') return;
        if (activeController) activeController.dismiss(true);

        notice.dataset.undoInitialized = 'true';
        var timer = null;
        var remaining = 5000;
        var startedAt = 0;
        var dismissed = false;

        var controller = {
            dismiss: function (immediate) {
                if (dismissed) return;
                dismissed = true;
                if (timer !== null) window.clearTimeout(timer);
                notice.classList.add('is-fading');
                if (activeController === controller) activeController = null;
                if (immediate) {
                    notice.remove();
                } else {
                    window.setTimeout(function () { notice.remove(); }, 200);
                }
            }
        };

        function startTimer() {
            if (dismissed || timer !== null) return;
            startedAt = Date.now();
            timer = window.setTimeout(function () {
                timer = null;
                controller.dismiss(false);
            }, remaining);
        }

        function pauseTimer() {
            if (timer === null) return;
            window.clearTimeout(timer);
            timer = null;
            remaining = Math.max(0, remaining - (Date.now() - startedAt));
        }

        function resumeTimer() {
            if (remaining <= 0) {
                controller.dismiss(false);
                return;
            }
            startTimer();
        }

        notice.addEventListener('mouseenter', pauseTimer);
        notice.addEventListener('mouseleave', resumeTimer);
        notice.addEventListener('focusin', pauseTimer);
        notice.addEventListener('focusout', function (event) {
            if (!(event.relatedTarget instanceof Node) || !notice.contains(event.relatedTarget)) resumeTimer();
        });

        activeController = controller;
        startTimer();
    }

    window.showUndoPill = function (message, csrfToken, endpoint, returnTo) {
        var notice = document.createElement('div');
        notice.className = 'cart-undo';
        notice.setAttribute('data-undo-pill', '');
        notice.setAttribute('role', 'status');
        notice.setAttribute('aria-live', 'polite');

        var copy = document.createElement('span');
        copy.className = 'cart-undo-copy';
        copy.textContent = message;
        notice.appendChild(copy);

        var form = document.createElement('form');
        form.method = 'POST';
        form.action = endpoint;
        var fields = [
            ['csrf_token', csrfToken],
            ['action', 'undo_remove'],
            ['return_to', returnTo || endpoint]
        ];
        fields.forEach(function (field) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = field[0];
            input.value = field[1];
            form.appendChild(input);
        });

        var button = document.createElement('button');
        button.className = 'cart-undo-restore';
        button.type = 'submit';
        var buttonText = document.createElement('span');
        buttonText.textContent = 'Undo';
        button.appendChild(buttonText);
        form.appendChild(button);
        notice.appendChild(form);

        document.body.appendChild(notice);
        initialize(notice);
        return notice;
    };

    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        if (activeController) activeController.dismiss(true);
        document.querySelectorAll('[data-undo-pill]').forEach(function (notice) {
            notice.remove();
        });
    });

    function initializeExisting() {
        document.querySelectorAll('[data-undo-pill]').forEach(initialize);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeExisting);
    } else {
        initializeExisting();
    }
})();
