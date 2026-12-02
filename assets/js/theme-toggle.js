(function () {
    const buttons = document.querySelectorAll('[data-theme-toggle]');
    if (!buttons.length) return;

    const root = document.documentElement;
    function sync() {
        const dark = root.getAttribute('data-theme') === 'glow';
        const action = dark ? 'Switch to Light Mode' : 'Switch to Dark Mode';
        buttons.forEach(function (button) {
            const icon = button.querySelector('.theme-toggle-icon');
            if (icon) {
                icon.classList.toggle('fa-sun', !dark);
                icon.classList.toggle('fa-moon', dark);
            }
            button.setAttribute('aria-pressed', dark ? 'true' : 'false');
            button.setAttribute('aria-label', action);
            button.setAttribute('title', action);
        });
    }

    sync();
    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            const dark = root.getAttribute('data-theme') === 'glow';
            if (dark) {
                root.removeAttribute('data-theme');
            } else {
                root.setAttribute('data-theme', 'glow');
            }
            try {
                localStorage.setItem('smiski-theme', dark ? 'day' : 'glow');
            } catch (e) {}
            sync();
        });
    });
})();
