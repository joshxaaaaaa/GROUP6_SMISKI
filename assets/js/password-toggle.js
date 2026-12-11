(function () {
    function updateToggle(button, input, visible) {
        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
        button.setAttribute('aria-pressed', visible ? 'true' : 'false');
        button.title = visible ? 'Hide password' : 'Show password';

        const icon = button.querySelector('i');
        if (icon) {
            icon.classList.toggle('fa-eye', !visible);
            icon.classList.toggle('fa-eye-slash', visible);
        }
    }

    function inputFor(button) {
        const id = button.getAttribute('aria-controls');
        const byId = id ? document.getElementById(id) : null;
        if (byId instanceof HTMLInputElement) return byId;
        const wrap = button.parentElement;
        return wrap ? wrap.querySelector('input') : null;
    }

    function hideShownPasswords(root) {
        root.querySelectorAll('button.input-eye[aria-pressed="true"]').forEach(function (button) {
            const input = inputFor(button);
            if (input instanceof HTMLInputElement) {
                updateToggle(button, input, false);
            }
        });
    }

    document.addEventListener('click', function (event) {
        if (!(event.target instanceof Element)) return;

        const button = event.target.closest('button.input-eye');
        if (!button) return;

        const input = inputFor(button);
        if (!(input instanceof HTMLInputElement) || (input.type !== 'password' && input.type !== 'text')) return;

        const selectionStart = input.selectionStart;
        const selectionEnd = input.selectionEnd;
        const selectionDirection = input.selectionDirection;
        const visible = input.type === 'password';

        updateToggle(button, input, visible);
        input.focus({ preventScroll: true });

        if (selectionStart !== null && selectionEnd !== null) {
            input.setSelectionRange(selectionStart, selectionEnd, selectionDirection || 'none');
        }
    });

    document.addEventListener('submit', function (event) {
        if (event.target instanceof HTMLFormElement) {
            hideShownPasswords(event.target);
        }
    }, true);

    window.addEventListener('pagehide', function () {
        hideShownPasswords(document);
    });
})();
