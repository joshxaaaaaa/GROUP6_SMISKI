CREATE TABLE IF NOT EXISTS user_consents (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    terms_version VARCHAR(20) NOT NULL,
    privacy_version VARCHAR(20) NOT NULL,
    accepted_at DATETIME NOT NULL,
    consent_method ENUM('website_registration', 'updated_policy_acknowledgment', 'legacy_import') NOT NULL,
    terms_document_hash CHAR(64) NULL,
    privacy_document_hash CHAR(64) NULL,
    UNIQUE KEY uq_user_consent_revision (user_id, terms_version, privacy_version, terms_document_hash, privacy_document_hash),
    INDEX idx_user_consents_accepted_at (user_id, accepted_at),
    CONSTRAINT fk_user_consents_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO user_consents
    (user_id, terms_version, privacy_version, accepted_at, consent_method)
SELECT id,
       terms_version,
       privacy_policy_version,
       CONVERT_TZ(terms_accepted_at, @@session.time_zone, '+00:00'),
       'legacy_import'
FROM users
WHERE role = 'customer'
  AND terms_accepted_at IS NOT NULL
  AND terms_version IS NOT NULL
  AND privacy_policy_version IS NOT NULL
  AND NOT EXISTS (
      SELECT 1
      FROM user_consents AS existing
      WHERE existing.user_id = users.id
        AND existing.terms_version = users.terms_version
        AND existing.privacy_version = users.privacy_policy_version
  );
