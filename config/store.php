<?php
const STORE_SCHEMA_VERSION = 3;

const REVIEW_STATUSES = ['pending', 'approved', 'rejected', 'hidden'];
const REVIEW_MAX_LENGTH = 1000;
const REVIEW_TITLE_MAX_LENGTH = 120;
const REVIEW_PHOTO_MAX_COUNT = 3;
const REVIEW_PHOTO_MAX_BYTES = 5242880;
const DISCOUNT_TYPES = ['percentage', 'fixed'];
const ADMIN_PAGE_SIZE = 10;

const MSG_PHONE_SHORT = 'Please enter a valid phone number.';
const MSG_CURRENT_PASSWORD = 'Your current password is incorrect.';
const MSG_PASSWORD_UNCHANGED = 'Your new password must be different from your current password.';
const MSG_RATING = 'Please select a star rating.';
const MSG_DISCOUNT_VALUE = 'Please enter a valid discount amount.';
const MSG_DISCOUNT_PERCENT = 'Discount percentage must be between 1% and 100%.';
const MSG_DISCOUNT_DATES = 'Please enter a valid discount date range.';
const MSG_DISCOUNT_EXPIRED = 'This discount has expired and can no longer be used.';
const MSG_DISCOUNT_UNAVAILABLE = 'This discount is not available for your order.';

const MAX_PRODUCT_ORDER_QUANTITY = 100000;

require_once __DIR__ . '/store/schema.php';
require_once __DIR__ . '/store/discounts.php';
require_once __DIR__ . '/store/pagination.php';
require_once __DIR__ . '/store/reviews.php';
require_once __DIR__ . '/store/saved_products.php';
require_once __DIR__ . '/store/support.php';
require_once __DIR__ . '/store/notifications.php';
