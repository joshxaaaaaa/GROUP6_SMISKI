(function () {
    var root = document.documentElement;
    var intro = document.getElementById('loginIntro');
    var reduced = root.classList.contains('login-intro-reduced');
    var pending = root.classList.contains('login-intro-pending');

    if (!pending && !reduced) return;

    var finished = false;
    var fading = false;
    var introTimer = null;
    var finishTimer = null;

    function removeSkipListeners() {
        document.removeEventListener('click', skipIntro, true);
        document.removeEventListener('keydown', skipIntro, true);
    }

    function revealLogin() {
        if (finished) return;
        finished = true;
        window.clearTimeout(introTimer);
        window.clearTimeout(finishTimer);
        removeSkipListeners();

        if (intro) intro.remove();

        root.classList.remove('login-intro-pending', 'login-intro-reduced');
        root.classList.add('login-intro-revealing');

        var card = document.querySelector('.login-page .auth-card');
        if (!card) {
            root.classList.remove('login-intro-revealing');
            return;
        }

        var clearRevealState = function () {
            root.classList.remove('login-intro-revealing');
        };
        card.addEventListener('animationend', clearRevealState, { once: true });
        window.setTimeout(clearRevealState, 600);
    }

    function finishBeforeLeaving() {
        if (finished) return;
        finished = true;
        window.clearTimeout(introTimer);
        window.clearTimeout(finishTimer);
        removeSkipListeners();
        if (intro) intro.remove();
        root.classList.remove('login-intro-pending', 'login-intro-reduced', 'login-intro-revealing');
    }

    function beginFade(skipped) {
        if (finished || fading) return;
        fading = true;
        window.clearTimeout(introTimer);

        if (!intro) {
            revealLogin();
            return;
        }

        if (skipped) intro.classList.add('is-skipping');
        intro.classList.add('is-fading');
        finishTimer = window.setTimeout(revealLogin, skipped ? 250 : 500);
    }

    function skipIntro() {
        if (reduced) {
            revealLogin();
        } else {
            beginFade(true);
        }
    }

    document.addEventListener('click', skipIntro, true);
    document.addEventListener('keydown', skipIntro, true);
    window.addEventListener('pagehide', finishBeforeLeaving, { once: true });

    if (reduced) {
        finishTimer = window.setTimeout(revealLogin, 320);
    } else {
        introTimer = window.setTimeout(function () {
            beginFade(false);
        }, 4700);
    }
})();
