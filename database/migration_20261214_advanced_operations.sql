-- Additive, repeatable migration for medicine profiles and sale tax snapshots.
-- Back up the database before applying this migration.

DROP PROCEDURE IF EXISTS migrate_advanced_operations_20261214;
DELIMITER //
CREATE PROCEDURE migrate_advanced_operations_20261214()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'medicines'
          AND column_name = 'generic_name'
    ) THEN
        ALTER TABLE medicines ADD COLUMN generic_name VARCHAR(150) NULL AFTER name;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'medicines'
          AND column_name = 'brand_name'
    ) THEN
        ALTER TABLE medicines ADD COLUMN brand_name VARCHAR(150) NULL AFTER generic_name;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'medicines'
          AND column_name = 'description'
    ) THEN
        ALTER TABLE medicines ADD COLUMN description TEXT NULL AFTER brand_name;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'medicines'
          AND column_name = 'image_path'
    ) THEN
        ALTER TABLE medicines ADD COLUMN image_path VARCHAR(255) NULL AFTER description;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'sales'
          AND column_name = 'tax_rate'
    ) THEN
        ALTER TABLE sales ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER discount;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'sales'
          AND column_name = 'tax_amount'
    ) THEN
        ALTER TABLE sales ADD COLUMN tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER tax_rate;
    END IF;
END//
DELIMITER ;

CALL migrate_advanced_operations_20261214();
DROP PROCEDURE migrate_advanced_operations_20261214;

INSERT IGNORE INTO app_settings (setting_key, setting_value)
VALUES ('tax_rate', '0');
