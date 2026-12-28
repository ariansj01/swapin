CREATE TABLE IF NOT EXISTS remembered_devices (
    family CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    verifier CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    issued_at BIGINT UNSIGNED NOT NULL,
    idle_end BIGINT UNSIGNED NOT NULL,
    absolute_end BIGINT UNSIGNED NOT NULL,
    revoked_at BIGINT UNSIGNED NULL,
    KEY device_owner (user_id, revoked_at, idle_end),
    KEY device_expiry (absolute_end)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS remembered_spent (
    verifier CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    family CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    CONSTRAINT remembered_spent_device FOREIGN KEY (family) REFERENCES remembered_devices(family) ON DELETE CASCADE
) ENGINE=InnoDB;
