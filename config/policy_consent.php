<?php

require_once __DIR__ . '/db.php';

function getActivePolicyVersions(): array
{
    static $versions = null;
    if ($versions === null) {
        $versions = require __DIR__ . '/policy_versions.php';
        foreach (['terms', 'privacy'] as $document) {
            if (
                !isset($versions[$document]['version'], $versions[$document]['effective_date'])
                || !isset($versions[$document]['history'][$versions[$document]['version']])
                || !preg_match('/^\d+\.\d+$/', $versions[$document]['version'])
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $versions[$document]['effective_date'])
                || $versions[$document]['history'][$versions[$document]['version']]
                    !== $versions[$document]['effective_date']
            ) {
                throw new RuntimeException('Active policy version configuration is invalid.');
            }
        }
    }

    return $versions;
}

function getPolicyDocumentHashes(): array
{
    $termsContent = file_get_contents(__DIR__ . '/../customer/terms.php');
    $privacyContent = file_get_contents(__DIR__ . '/../customer/privacy.php');

    if (
        $termsContent === false
        || $privacyContent === false
        || !preg_match('/<main\b[^>]*>(.*?)<\/main>/si', $termsContent, $termsMatch)
        || !preg_match('/<main\b[^>]*>(.*?)<\/main>/si', $privacyContent, $privacyMatch)
    ) {
        throw new RuntimeException('Policy document hash could not be calculated.');
    }

    return [
        'terms' => hash('sha256', trim($termsMatch[1])),
        'privacy' => hash('sha256', trim($privacyMatch[1]))
    ];
}

function getPolicyRevisionSnapshot(): array
{
    $versions = getActivePolicyVersions();
    $hashes = getPolicyDocumentHashes();

    return [
        'terms_version' => $versions['terms']['version'],
        'privacy_version' => $versions['privacy']['version'],
        'terms_effective_date' => $versions['terms']['effective_date'],
        'privacy_effective_date' => $versions['privacy']['effective_date'],
        'terms_hash' => $hashes['terms'],
        'privacy_hash' => $hashes['privacy']
    ];
}

function isCurrentPolicyRevisionSnapshot($snapshot): bool
{
    if (!is_array($snapshot)) {
        return false;
    }

    return $snapshot === getPolicyRevisionSnapshot();
}

function hasCurrentPolicyConsent(PDO $db, int $userId): bool
{
    $versions = getActivePolicyVersions();
    $stmt = $db->prepare("
        SELECT 1
        FROM user_consents
        WHERE user_id = ?
          AND terms_version = ?
          AND privacy_version = ?
        LIMIT 1
    ");
    $stmt->execute([
        $userId,
        $versions['terms']['version'],
        $versions['privacy']['version']
    ]);

    return $stmt->fetchColumn() !== false;
}

function hasAnyPolicyConsent(PDO $db, int $userId): bool
{
    $stmt = $db->prepare("
        SELECT 1
        FROM user_consents
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);

    return $stmt->fetchColumn() !== false;
}

function getLatestPolicyConsent(PDO $db, int $userId): ?array
{
    $stmt = $db->prepare("
        SELECT terms_version, privacy_version, accepted_at, consent_method,
               terms_document_hash, privacy_document_hash
        FROM user_consents
        WHERE user_id = ?
        ORDER BY accepted_at DESC, id DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $consent = $stmt->fetch();

    return $consent ?: null;
}

function recordPolicyConsent(PDO $db, int $userId, string $method): bool
{
    if (!in_array($method, ['website_registration', 'updated_policy_acknowledgment'], true)) {
        throw new InvalidArgumentException('Invalid policy consent method.');
    }

    $versions = getActivePolicyVersions();
    $hashes = getPolicyDocumentHashes();
    $ownsTransaction = !$db->inTransaction();

    if ($ownsTransaction) {
        $db->beginTransaction();
    }

    try {
        $stmt = $db->prepare("
            SELECT id
            FROM users
            WHERE id = ?
              AND role = 'customer'
            FOR UPDATE
        ");
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Customer account is unavailable for consent recording.');
        }

        $stmt = $db->prepare("
            SELECT id
            FROM user_consents
            WHERE user_id = ?
              AND terms_version = ?
              AND privacy_version = ?
              AND terms_document_hash = ?
              AND privacy_document_hash = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([
            $userId,
            $versions['terms']['version'],
            $versions['privacy']['version'],
            $hashes['terms'],
            $hashes['privacy']
        ]);
        if ($stmt->fetchColumn()) {
            if ($ownsTransaction) {
                $db->commit();
            }
            return false;
        }

        $stmt = $db->prepare("
            INSERT INTO user_consents
                (user_id, terms_version, privacy_version, accepted_at,
                 consent_method, terms_document_hash, privacy_document_hash)
            VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, ?, ?)
        ");
        $stmt->execute([
            $userId,
            $versions['terms']['version'],
            $versions['privacy']['version'],
            $method,
            $hashes['terms'],
            $hashes['privacy']
        ]);

        $stmt = $db->prepare("
            UPDATE users
            SET terms_accepted_at = UTC_TIMESTAMP(),
                terms_version = ?,
                privacy_policy_version = ?
            WHERE id = ?
              AND role = 'customer'
        ");
        $stmt->execute([
            $versions['terms']['version'],
            $versions['privacy']['version'],
            $userId
        ]);

        if ($ownsTransaction) {
            $db->commit();
        }

        return true;
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
