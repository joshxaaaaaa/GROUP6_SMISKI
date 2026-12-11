<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$validator = new Validator($_GET);
$customerId = $validator->id('id');
if ($customerId === null) {
    abortRequest(400, MSG_INVALID_OPERATION, 'customers.php');
}

$db = getDB();
$stmt = $db->prepare("
    SELECT id, full_name, email
    FROM users
    WHERE id = ?
      AND role = 'customer'
");
$stmt->execute([$customerId]);
$customer = $stmt->fetch();
if (!$customer) {
    abortRequest(404, 'This customer record no longer exists.', 'customers.php');
}

$stmt = $db->prepare("
    SELECT terms_version, privacy_version, accepted_at, consent_method,
           terms_document_hash, privacy_document_hash
    FROM user_consents
    WHERE user_id = ?
    ORDER BY accepted_at DESC, id DESC
");
$stmt->execute([$customerId]);
$consents = $stmt->fetchAll();
$consentQ = isset($_GET['q']) && is_string($_GET['q']) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $_GET['q'])) : '';
if (mb_strlen($consentQ, 'UTF-8') > 100) {
    $consentQ = mb_substr($consentQ, 0, 100, 'UTF-8');
}
if ($consentQ !== '') {
    $consents = array_values(array_filter($consents, function ($consent) use ($consentQ) {
        $searchable = implode(' ', [
            $consent['terms_version'] ?? '',
            $consent['privacy_version'] ?? '',
            $consent['accepted_at'] ?? '',
            $consent['consent_method'] ?? '',
            $consent['terms_document_hash'] ?? '',
            $consent['privacy_document_hash'] ?? '',
        ]);
        return mb_stripos($searchable, $consentQ, 0, 'UTF-8') !== false;
    }));
}
$displayTimezone = new DateTimeZone('Asia/Manila');
$utcTimezone = new DateTimeZone('UTC');

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/filter-bar.php';
?>
<div class="a-head">
    <div>
        <h1>Consent history</h1>
        <p>Customer #<?= (int)$customer['id'] ?> · <?= htmlspecialchars($customer['full_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($customer['email'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <a class="btn btn-secondary aqua-back-button" href="customers.php"><i class="fa-solid fa-arrow-left"></i> Back to customers</a>
</div>

<form method="get" action="customer_consents.php" class="filter-bar" role="search" aria-label="Search consent history">
    <input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
    <?= adminFilterSearch('consentSearch', 'q', $consentQ, 'Version, method, date or document hash') ?>
    <?= adminFilterActions('customer_consents.php?id=' . (int)$customer['id'], $consentQ !== '') ?>
</form>

<div class="admin-filter-results" data-admin-filter-results>
<div class="a-card flush">
    <div class="a-card-bar" data-admin-result-count><?= count($consents) ?> consent record<?= count($consents) === 1 ? '' : 's' ?> found</div>
    <div class="a-table-wrap">
        <table class="a-table">
            <thead>
                <tr>
                    <th>Accepted at (Philippine time)</th>
                    <th>Terms version</th>
                    <th>Privacy version</th>
                    <th>Method</th>
                    <th>Document hashes</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$consents): ?>
                    <tr><td colspan="5" class="empty-row"><?= $consentQ !== '' ? 'No consent records match your search.' : 'No consent history is available for this customer.' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($consents as $consent): ?>
                        <?php
                        $acceptedAt = (new DateTimeImmutable($consent['accepted_at'], $utcTimezone))
                            ->setTimezone($displayTimezone);
                        ?>
                        <tr>
                            <td><?= htmlspecialchars($acceptedAt->format('M j, Y g:i:s A') . ' PHT (UTC+8)', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($consent['terms_version'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($consent['privacy_version'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(str_replace('_', ' ', $consent['consent_method']), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <div><strong>Terms:</strong> <code><?= htmlspecialchars($consent['terms_document_hash'] ?? 'Not recorded', ENT_QUOTES, 'UTF-8') ?></code></div>
                                <div><strong>Privacy:</strong> <code><?= htmlspecialchars($consent['privacy_document_hash'] ?? 'Not recorded', ENT_QUOTES, 'UTF-8') ?></code></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
