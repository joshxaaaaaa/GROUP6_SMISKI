<?php

const MSG_REQUIRED          = 'This field is required.';
const MSG_EMPTY             = 'This field cannot be empty.';
const MSG_EMAIL             = 'Please enter a valid email address.';
const MSG_EMAIL_TAKEN       = 'This email address is already registered.';
const MSG_PHONE             = 'Please enter a valid phone number using numbers only.';
const MSG_PASSWORD_SHORT    = 'Password must be at least 8 characters long.';
const MSG_PASSWORD_LONG     = 'Password must not exceed 12 characters.';
const MSG_PASSWORD_WEAK     = 'Use 8+ characters with uppercase and lowercase letters, a number, and one of ! @ # $ % ^ & * _ -. Avoid common words and sequences.';
const MSG_PASSWORD_MISMATCH = 'Passwords do not match. Please try again.';
const MSG_LOGIN_FAILED      = 'Invalid email or password.';
const MSG_QUANTITY          = 'Please enter a valid quantity greater than zero.';
const MSG_TOO_LONG_MESSAGE  = 'Your message exceeds the maximum allowed character limit.';
const MSG_FILE_TYPE         = 'Invalid file format. Please upload an accepted file type.';
const MSG_FILE_SIZE         = 'File size exceeds the maximum allowed limit.';
const MSG_DUPLICATE         = 'This request has already been submitted.';
const MSG_UNAUTHORIZED      = 'You are not authorized to perform this action.';
const MSG_INVALID_OPERATION = 'This operation cannot be completed. Please check your input.';
const MSG_SERVER_ERROR      = 'Something went wrong. Please try again later.';
const MSG_SESSION_EXPIRED   = 'Your session has expired or this form is no longer valid. Please refresh the page and try again.';
const MSG_NOT_FOUND         = 'The requested record could not be found.';
const MSG_FORM_ERRORS       = 'Please correct the highlighted fields and try again.';
const MSG_INVALID_CHOICE    = 'Please select a valid option.';
const MSG_NAME              = 'Please enter a valid name using letters, spaces, periods, apostrophes or hyphens only.';
const MSG_RATE_LIMITED      = 'You are sending messages too quickly. Please wait a few minutes and try again.';

require_once __DIR__ . '/validation/requests.php';
require_once __DIR__ . '/validation/forms.php';
require_once __DIR__ . '/validation/validator.php';
require_once __DIR__ . '/validation/uploads.php';
require_once __DIR__ . '/validation/rate_limits.php';
