<?php
require_once __DIR__ . '/../config/db.php';

if (isAdminLoggedIn()) {
    header("Location: index.php", true, 303);
} elseif (isCustomerLoggedIn()) {
    header("Location: ../customer/index.php", true, 303);
} else {
    header("Location: ../customer/login.php", true, 303);
}
exit;
