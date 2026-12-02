(function () {
    'use strict';

    var otpInput = document.querySelector('input[autocomplete="one-time-code"]');
    if (otpInput) {
        otpInput.addEventListener('input', function () {
            var digits = otpInput.value.replace(/[^0-9]/g, '').slice(0, 6);
            if (otpInput.value !== digits) otpInput.value = digits;
        });
    }

    var expiry = document.getElementById('otpExpiryCountdown');
    if (expiry) {
        var expiryRemaining = parseInt(expiry.dataset.seconds || '0', 10);
        function updateExpiry() {
            if (expiryRemaining <= 0) {
                expiry.textContent = 'If you need a new verification code, request one below.';
                return;
            }

            var minutes = Math.floor(expiryRemaining / 60);
            var seconds = expiryRemaining % 60;
            expiry.textContent = 'Verification code expires in '
                + minutes + ':' + String(seconds).padStart(2, '0') + '.';
            expiryRemaining--;
            window.setTimeout(updateExpiry, 1000);
        }
        updateExpiry();
    }

    var resendButton = document.getElementById('resendButton');
    var resendMessage = document.getElementById('resendCountdown');
    if (resendButton && resendMessage) {
        var resendRemaining = parseInt(resendButton.dataset.seconds || '0', 10);
        function updateResend() {
            if (resendRemaining <= 0) {
                resendButton.disabled = false;
                resendButton.textContent = 'Resend verification code';
                resendMessage.textContent = '';
                return;
            }

            resendButton.disabled = true;
            resendButton.textContent = 'Resend code in ' + resendRemaining + 's';
            resendMessage.textContent = 'Please wait before requesting another code.';
            resendRemaining--;
            window.setTimeout(updateResend, 1000);
        }
        updateResend();
    }
})();
