-- Optional. Run once in the existing FOSSBilling or WHMCS database.
CREATE TABLE IF NOT EXISTS namingo_reseller_rdds (
    domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    iana_id INT UNSIGNED NOT NULL,
    reseller_id BIGINT UNSIGNED DEFAULT NULL,
    mapping_id BIGINT UNSIGNED DEFAULT NULL,
    registrar_expires_at CHAR(20) DEFAULT NULL,
    public_rdds JSON NOT NULL,
    synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
