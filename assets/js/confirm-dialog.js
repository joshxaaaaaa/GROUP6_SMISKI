(function () {
    var modal = document.getElementById('appConfirmModal');
    var message = document.getElementById('appConfirmMessage');
    var confirmButton = document.getElementById('appConfirmAccept');
    var cancelButton = document.getElementById('appConfirmCancel');
    if (!modal || !message || !confirmButton || !cancelButton) return;

    var finishConfirmation = null;
    var restoreFocusTo = null;
    var pendingAction = null;

    function close(result) {
        if (!finishConfirmation) return;
        modal.classList.remove('active');
        document.removeEventListener('keydown', onKeyDown);
        var finish = finishConfirmation;
        finishConfirmation = null;
        var action = result ? pendingAction : null;
        pendingAction = null;
        finish(result);
        if (action) action();
        if (restoreFocusTo && typeof restoreFocusTo.focus === 'function') restoreFocusTo.focus();
        restoreFocusTo = null;
    }

    function onKeyDown(event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            close(false);
        } else if (event.key === 'Tab') {
            event.preventDefault();
            (document.activeElement === confirmButton ? cancelButton : confirmButton).focus();
        }
    }

    function request(messageText, action) {
        if (finishConfirmation) close(false);
        message.textContent = messageText;
        restoreFocusTo = document.activeElement;
        pendingAction = action || null;
        modal.classList.add('active');
        cancelButton.focus();
        document.addEventListener('keydown', onKeyDown);
        return new Promise(function (resolve) {
            finishConfirmation = resolve;
        });
    }

    cancelButton.addEventListener('click', function () { close(false); });
    confirmButton.addEventListener('click', function () { close(true); });
    modal.addEventListener('click', function (event) {
        if (event.target === modal) close(false);
    });

    window.requestAppConfirmation = function (messageText) {
        return request(messageText, null);
    };

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.confirm) return;
        if (form._appConfirmApproved) {
            form._appConfirmApproved = false;
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        var submitter = event.submitter;
        request(form.dataset.confirm, function () {
            form._appConfirmApproved = true;
            if (typeof form.requestSubmit === 'function') {
                if (submitter && submitter.form === form) form.requestSubmit(submitter);
                else form.requestSubmit();
                window.setTimeout(function () { form._appConfirmApproved = false; }, 0);
            } else {
                form.submit();
            }
        });
    }, true);

    document.addEventListener('click', function (event) {
        var link = event.target.closest('a[data-confirm]');
        if (!link || event.defaultPrevented) return;
        event.preventDefault();
        request(link.dataset.confirm, function () {
            window.location.assign(link.href);
        });
    });
})();
