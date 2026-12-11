(function () {
    'use strict';

    var MSG = {
        required: 'This field is required.',
        empty: 'This field cannot be empty.',
        email: 'Please enter a valid email address.',
        phone: 'Please enter a valid phone number using numbers only. (7 to 15 digits)',
        phoneKey: 'Only numbers (0-9) are allowed.',
        passwordShort: 'Password must be at least 8 characters long.',
        passwordWeak: 'Use 8+ characters with uppercase and lowercase letters, a number, and one of ! @ # $ % ^ & * _ -. Avoid common words and sequences.',
        mismatch: 'Passwords do not match. Please try again.',
        tooLong: 'Your message exceeds the maximum allowed character limit.',
        number: 'Please enter a valid number.',
        wholeNumber: 'Please enter a whole number.',
        choice: 'Please select a valid option.',
        fileType: 'Invalid file format. Please upload an accepted file type.',
        fileSize: 'File size exceeds the maximum allowed limit.',
        duplicate: 'This request has already been submitted.',
        processing: 'Processing...'
    };

    var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
    var COMMON_PASSWORD_PATTERNS = ['password', 'qwerty', 'qwer', 'asdf', 'zxcv', 'letmein', 'welcome', 'admin', 'iloveyou', 'smiski'];

    function passwordHasWeakPattern(value) {
        var lowercase = value.toLowerCase().replace(/[01345@$!]/g, function (character) {
            return { '0': 'o', '1': 'i', '3': 'e', '4': 'a', '5': 's', '@': 'a', '$': 's', '!': 'i' }[character];
        });
        if (COMMON_PASSWORD_PATTERNS.some(function (pattern) { return lowercase.indexOf(pattern) !== -1; })) return true;
        if (/(.)\1{3}/i.test(value)) return true;

        for (var index = 0; index <= value.length - 4; index++) {
            var sequence = value.slice(index, index + 4).toLowerCase();
            if (!/^(?:[a-z]{4}|[0-9]{4})$/.test(sequence)) continue;
            var step = sequence.charCodeAt(1) - sequence.charCodeAt(0);
            if (Math.abs(step) === 1
                && sequence.charCodeAt(2) - sequence.charCodeAt(1) === step
                && sequence.charCodeAt(3) - sequence.charCodeAt(2) === step) return true;
        }
        return false;
    }

    function passwordRuleState(value) {
        return {
            length: value.length >= 8,
            uppercase: /[A-Z]/.test(value),
            lowercase: /[a-z]/.test(value),
            number: /[0-9]/.test(value),
            symbol: /[!@#$%^&*_-]/.test(value),
            allowed: /^[A-Za-z0-9!@#$%^&*_-]*$/.test(value),
            weak: value !== '' && !passwordHasWeakPattern(value)
        };
    }

    function setupPasswordRules(el) {
        var selector = el.dataset.passwordRules;
        if (!selector || el._fvPasswordRules) return;
        var list = document.querySelector(selector);
        if (!list) return;

        el._fvPasswordRules = true;
        var update = function () {
            var state = passwordRuleState(el.value);
            var current = el.dataset.notMatch ? document.querySelector(el.dataset.notMatch) : null;
            state.different = el.value !== '' && (!current || el.value !== current.value);
            Array.prototype.forEach.call(list.querySelectorAll('li[data-rule]'), function (item) {
                var met = !!state[item.dataset.rule];
                item.classList.toggle('met', met);
                var icon = item.querySelector('i');
                if (icon) icon.className = met ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle';
            });
        };

        el.addEventListener('input', update);
        var current = el.dataset.notMatch ? document.querySelector(el.dataset.notMatch) : null;
        if (current) current.addEventListener('input', update);
        update();
    }

    function isCheckable(el) { return el.type === 'checkbox' || el.type === 'radio'; }

    function fields(form) {
        return Array.prototype.filter.call(form.elements, function (el) {
            if (!el.name && !el.id) return false;
            if (el.disabled || el.readOnly && el.type !== 'file') return false;
            var tag = el.tagName;
            if (tag === 'BUTTON' || tag === 'FIELDSET' || tag === 'OBJECT' || tag === 'OUTPUT') return false;
            return ['hidden', 'submit', 'button', 'reset', 'image'].indexOf(el.type) === -1;
        });
    }

    function anchorFor(el) {
        if (el.dataset.errorTarget) {
            var target = document.querySelector(el.dataset.errorTarget);
            if (target) return target;
        }
        var parent = el.parentElement;
        if (parent && parent.classList.contains('input-wrap')) return parent;
        if (parent && parent.children.length > 1 && /relative/.test(parent.getAttribute('style') || '') && parent.tagName === 'DIV') {
            return parent;
        }
        if (isCheckable(el) && parent && parent.tagName === 'LABEL') return parent;
        return el;
    }

    function errorElFor(el) {
        if (el._fvError && el._fvError.isConnected) return el._fvError;
        var anchor = anchorFor(el);
        var next = anchor.nextElementSibling;
        if (next && next.classList.contains('field-error')) {
            el._fvError = next;
            return next;
        }
        return null;
    }

    function showError(el, message) {
        var box = errorElFor(el);
        if (!box) {
            box = document.createElement('div');
            box.className = 'field-error';
            box.setAttribute('role', 'alert');
            var anchor = anchorFor(el);
            anchor.insertAdjacentElement('afterend', box);
            el._fvError = box;
        }
        box.innerHTML = '';
        var icon = document.createElement('i');
        icon.className = 'fa-solid fa-circle-exclamation';
        var text = document.createElement('span');
        text.textContent = message;
        box.appendChild(icon);
        box.appendChild(document.createTextNode(' '));
        box.appendChild(text);
        box.style.display = '';
        el.classList.add('is-invalid');
        el.setAttribute('aria-invalid', 'true');
    }

    function clearError(el) {
        var box = errorElFor(el);
        if (box) box.remove();
        el._fvError = null;
        el.classList.remove('is-invalid');
        el.removeAttribute('aria-invalid');
    }

    function messageFor(el) {
        var value = isCheckable(el) ? '' : String(el.value || '');
        var trimmed = value.trim();
        var tag = el.tagName;

        if (el.type === 'file') {
            var file = el.files && el.files[0];
            if (!file) return el.required ? (el.dataset.msgRequired || MSG.required) : '';
            var maxSize = parseInt(el.dataset.maxSize || '0', 10);
            if (maxSize && file.size > maxSize) {
                return MSG.fileSize + ' (Maximum ' + Math.round(maxSize / 1048576) + ' MB.)';
            }
            var accept = (el.getAttribute('accept') || '').toLowerCase();
            if (accept) {
                var ok = accept.split(',').some(function (rule) {
                    rule = rule.trim();
                    if (!rule) return false;
                    if (rule.charAt(0) === '.') return file.name.toLowerCase().slice(-rule.length) === rule;
                    if (rule.slice(-2) === '/*') return (file.type || '').indexOf(rule.slice(0, -1)) === 0;
                    return file.type === rule;
                });
                if (!ok && file.type) return el.dataset.msgType || MSG.fileType;
            }
            return '';
        }

        if (isCheckable(el)) {
            if (el.required && el.type === 'checkbox' && !el.checked) return el.dataset.msgRequired || MSG.required;
            if (el.required && el.type === 'radio') {
                var group = el.form ? el.form.querySelectorAll('input[type="radio"][name="' + el.name + '"]') : [el];
                var any = Array.prototype.some.call(group, function (r) { return r.checked; });
                if (!any) return el.dataset.msgRequired || MSG.choice;
            }
            return '';
        }

        if (trimmed === '') {
            if (el.required) {
                if (tag === 'SELECT') return el.dataset.msgRequired || MSG.choice;
                return el.dataset.msgRequired || (tag === 'TEXTAREA' ? MSG.empty : MSG.required);
            }
            return '';
        }

        if (el.dataset.phoneInput !== undefined) {
            if (!/^[0-9]{7,15}$/.test(trimmed)) return MSG.phone;
        }

        if (el.type === 'email' && !EMAIL_RE.test(trimmed)) return MSG.email;

        var minLen = parseInt(el.getAttribute('minlength') || '0', 10);
        var lenValue = el.type === 'password' ? value : trimmed;
        if (minLen && lenValue.length < minLen) {
            if (el.dataset.msgMinlength) return el.dataset.msgMinlength;
            if (el.type === 'password') return MSG.passwordShort;
            return 'This field must be at least ' + minLen + ' characters long.';
        }
        var maxLen = parseInt(el.getAttribute('maxlength') || '0', 10);
        if (maxLen && lenValue.length > maxLen) {
            if (el.dataset.msgMaxlength) return el.dataset.msgMaxlength;
            if (tag === 'TEXTAREA') return MSG.tooLong + ' (Maximum ' + maxLen + ' characters.)';
            return 'This field must not exceed ' + maxLen + ' characters.';
        }

        if (el.dataset.passwordStrength !== undefined) {
            var passwordRules = passwordRuleState(value);
            if (!passwordRules.length || !passwordRules.uppercase || !passwordRules.lowercase
                || !passwordRules.number || !passwordRules.symbol || !passwordRules.allowed || !passwordRules.weak) {
                return el.dataset.msgPasswordWeak || MSG.passwordWeak;
            }
        }

        if (el.dataset.after) {
            var earlier = document.querySelector(el.dataset.after);
            if (earlier && earlier.value !== '' && value < earlier.value) return el.dataset.msgAfter || 'Please enter a valid date range.';
        }
        if (el.dataset.notMatch) {
            var current = document.querySelector(el.dataset.notMatch);
            if (current && current.value !== '' && current.value === value) return el.dataset.msgNotMatch || 'Your new password must be different from your current password.';
        }

        if (el.dataset.match) {
            var other = document.querySelector(el.dataset.match);
            if (other && other.value !== value) return el.dataset.msgMatch || MSG.mismatch;
        }

        if (el.type === 'number') {
            if (el.validity && el.validity.badInput) return el.dataset.msgNumber || MSG.number;
            if (!/^-?\d+(\.\d+)?$/.test(trimmed)) return el.dataset.msgNumber || MSG.number;
            var num = parseFloat(trimmed);
            var step = el.getAttribute('step');
            if ((!step || step === '1') && !/^-?\d+$/.test(trimmed)) return el.dataset.msgNumber || MSG.wholeNumber;
            if (step && step !== 'any' && step !== '1') {
                var decimals = (step.split('.')[1] || '').length;
                var parts = trimmed.split('.');
                if (parts[1] && parts[1].length > decimals) {
                    return el.dataset.msgNumber || ('Please enter a valid amount with up to ' + decimals + ' decimal places.');
                }
            }
            var min = el.getAttribute('min');
            var max = el.getAttribute('max');
            if (min !== null && min !== '' && num < parseFloat(min)) return el.dataset.msgMin || ('Value must be at least ' + min + '.');
            if (max !== null && max !== '' && num > parseFloat(max)) return el.dataset.msgMax || ('Value must not be greater than ' + max + '.');
        }

        var pattern = el.getAttribute('pattern');
        if (pattern && el.dataset.phoneInput === undefined) {
            var re;
            try { re = new RegExp('^(?:' + pattern + ')$', 'u'); } catch (e) { re = null; }
            if (re && !re.test(trimmed)) return el.dataset.msgPattern || el.title || 'Please match the requested format.';
        }

        if (tag === 'SELECT' && el.required && el.selectedIndex >= 0 && el.options[el.selectedIndex].disabled) {
            return MSG.choice;
        }
        return '';
    }

    function validateField(el) {
        var message = messageFor(el);
        if (message) showError(el, message); else clearError(el);
        return !message;
    }

    function setupPhone(el) {
        if (el._fvPhone) return;
        el._fvPhone = true;
        el.setAttribute('inputmode', 'numeric');
        if (!el.getAttribute('maxlength')) el.setAttribute('maxlength', '15');
        el.addEventListener('keydown', function (e) {
            if (e.ctrlKey || e.metaKey || e.altKey || !e.key || e.key.length !== 1) return;
            if (!/[0-9]/.test(e.key)) {
                e.preventDefault();
                showError(el, MSG.phoneKey);
            }
        });
        el.addEventListener('input', function () {
            var digits = el.value.replace(/[^0-9]/g, '').slice(0, 15);
            if (digits !== el.value) {
                el.value = digits;
                showError(el, MSG.phoneKey);
            }
        });
    }

    function setupInputMask(el) {
        var mask = el.dataset.inputMask;
        if (!mask || el._fvInputMask) return;

        var maxDigits = mask === 'card-number' ? 19
            : mask === 'card-expiry' ? 4
                : parseInt(el.dataset.maskMax || el.getAttribute('maxlength') || '0', 10);
        if (!['digits', 'card-number', 'card-expiry'].includes(mask)) return;
        el._fvInputMask = true;
        el.setAttribute('inputmode', 'numeric');

        var maskInput = function () {
            var oldValue = el.value;
            var oldCaret = typeof el.selectionStart === 'number' ? el.selectionStart : oldValue.length;
            var digitsBeforeCaret = oldValue.slice(0, oldCaret).replace(/\D/g, '').length;
            var digits = oldValue.replace(/\D/g, '');
            if (maxDigits > 0) digits = digits.slice(0, maxDigits);

            var formatted = digits;
            if (mask === 'card-number') {
                formatted = digits.replace(/(.{4})/g, '$1 ').trim();
            } else if (mask === 'card-expiry' && digits.length >= 2) {
                formatted = digits.slice(0, 2) + '/' + digits.slice(2);
            }

            if (formatted === oldValue) return;
            el.value = formatted;
            if (typeof el.setSelectionRange !== 'function') return;

            var caret = 0;
            var digitsAtCaret = 0;
            while (caret < formatted.length && digitsAtCaret < digitsBeforeCaret) {
                if (/[0-9]/.test(formatted.charAt(caret))) digitsAtCaret++;
                caret++;
            }
            el.setSelectionRange(caret, caret);
        };
        el.addEventListener('input', maskInput);
        maskInput();
    }

    function setupCounter(el) {
        var max = parseInt(el.getAttribute('maxlength') || '0', 10);
        if (!max || el._fvCounter) return;
        var counter = document.createElement('small');
        counter.className = 'char-counter';
        el.insertAdjacentElement('afterend', counter);
        el._fvCounter = counter;
        var update = function () {
            var len = el.value.length;
            counter.textContent = len + ' / ' + max + ' characters';
            counter.classList.toggle('over', len >= max);
        };
        el.addEventListener('input', update);
        update();
    }

    function lockForm(form) {
        form.dataset.submitting = '1';
        var buttons = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
        Array.prototype.forEach.call(buttons, function (btn) {
            if (btn.name) {
                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = btn.name;
                hidden.value = btn.value;
                form.appendChild(hidden);
            }
            btn._fvHtml = btn.innerHTML;
            btn.disabled = true;
            btn.classList.add('btn-loading');
            if (btn.tagName === 'BUTTON') {
                btn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span>' + MSG.processing;
            } else {
                btn.value = MSG.processing;
            }
        });
    }

    function unlockForm(form) {
        delete form.dataset.submitting;
        var buttons = form.querySelectorAll('.btn-loading');
        Array.prototype.forEach.call(buttons, function (btn) {
            btn.disabled = false;
            btn.classList.remove('btn-loading');
            if (btn._fvHtml !== undefined) btn.innerHTML = btn._fvHtml;
        });
    }

    function setupForm(form) {
        if (form._fvReady) return;
        form._fvReady = true;
        form.noValidate = true;

        fields(form).forEach(function (el) {
            if (el.dataset.phoneInput !== undefined) setupPhone(el);
            if (el.dataset.inputMask !== undefined) setupInputMask(el);
            if (el.dataset.passwordStrength !== undefined) setupPasswordRules(el);
            if (el.tagName === 'TEXTAREA' && el.dataset.counter !== undefined) setupCounter(el);

            var evt = (el.tagName === 'SELECT' || el.type === 'file' || isCheckable(el)) ? 'change' : 'input';
            el.addEventListener(evt, function () {
                if (el.classList.contains('is-invalid') || errorElFor(el)) validateField(el);
                if (form.querySelector('[data-match="#' + el.id + '"]')) {
                    var confirmEl = form.querySelector('[data-match="#' + el.id + '"]');
                    if (confirmEl.value !== '' && (confirmEl.classList.contains('is-invalid') || confirmEl.value.length >= el.value.length)) validateField(confirmEl);
                }
            });
            el.addEventListener('blur', function () {
                if (el.value !== '' || el.classList.contains('is-invalid')) validateField(el);
            });
        });

        form.addEventListener('submit', function (e) {
            if (e.defaultPrevented) return;
            if (form.dataset.submitting) {
                e.preventDefault();
                return;
            }
            var firstInvalid = null;
            fields(form).forEach(function (el) {
                if (el.offsetParent === null && el.type !== 'hidden' && !el.closest('[data-validate-hidden]')) {
                    var style = window.getComputedStyle(el);
                    if (style.position !== 'fixed') { clearError(el); return; }
                }
                if (!validateField(el) && !firstInvalid) firstInvalid = el;
            });
            if (firstInvalid) {
                e.preventDefault();
                firstInvalid.focus({ preventScroll: true });
                firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            if (form.dataset.noLock === undefined) lockForm(form);
        });

        form.addEventListener('reset', function () {
            setTimeout(function () { clearErrors(form); }, 0);
        });
    }

    function clearErrors(form) {
        if (!form) return;
        fields(form).forEach(clearError);
        Array.prototype.forEach.call(form.querySelectorAll('.field-error'), function (box) { box.remove(); });
    }

    function init(root) {
        var scope = root || document;
        Array.prototype.forEach.call(scope.querySelectorAll('form'), function (form) {
            var method = (form.getAttribute('method') || 'get').toLowerCase();
            if (method === 'post' || form.dataset.validate !== undefined) setupForm(form);
        });
        Array.prototype.forEach.call(scope.querySelectorAll('input[data-phone-input]'), setupPhone);
        Array.prototype.forEach.call(scope.querySelectorAll('input[data-input-mask]'), setupInputMask);
    }

    window.addEventListener('pageshow', function (e) {
        if (e.persisted) Array.prototype.forEach.call(document.querySelectorAll('form[data-submitting]'), unlockForm);
    });

    window.FormValidation = {
        init: init,
        validateField: validateField,
        clearErrors: clearErrors,
        showError: showError,
        clearError: clearError,
        unlock: unlockForm,
        messages: MSG
    };
    window.clearPhoneError = function (input) { if (input) clearError(input); };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { init(); });
    } else {
        init();
    }
})();
