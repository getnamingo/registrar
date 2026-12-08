-- Apply to the ONE database after its normal schema migration.
-- These tables contain private registration and correspondence data.

CREATE TABLE IF NOT EXISTS one_registrar_domains (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    object_type ENUM('domain', 'contact', 'host') NOT NULL DEFAULT 'domain',
    domain_name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    creation_date DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NOT NULL COMMENT 'Registrar registration expiration in UTC',
    registrant_name VARCHAR(255) NOT NULL,
    registrant_organization VARCHAR(255) NOT NULL DEFAULT '',
    registrant_street VARCHAR(1000) NOT NULL,
    registrant_city VARCHAR(128) NOT NULL,
    registrant_state VARCHAR(128) NOT NULL DEFAULT '',
    registrant_postal_code VARCHAR(32) NOT NULL DEFAULT '',
    registrant_country CHAR(2) NOT NULL,
    registrant_phone VARCHAR(32) NOT NULL,
    registrant_email VARCHAR(254) NOT NULL,
    domain_statuses TEXT NOT NULL,
    nameservers TEXT NOT NULL,
    dnssec_elements TEXT NOT NULL,
    UNIQUE KEY one_registrar_domain_owner (registry_id, object_type, domain_name),
    CONSTRAINT one_registrar_domain_type CHECK (object_type = 'domain'),
    CONSTRAINT one_registrar_domain_ownership
        FOREIGN KEY (registry_id, object_type, domain_name)
        REFERENCES object_ownership (registry_id, object_type, object_name)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS one_registrar_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    domain_id BIGINT UNSIGNED NULL,
    domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    type VARCHAR(40) NOT NULL,
    recipient VARCHAR(255) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    metadata JSON NOT NULL,
    sent_at DATETIME(6) NOT NULL,
    INDEX one_notice_domain (domain_id, type, sent_at),
    INDEX one_notice_type (type, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
