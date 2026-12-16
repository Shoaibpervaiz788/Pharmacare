-- Additive migration for the existing PharmaCare schema.
-- Back up the database before applying. Existing sales and purchase rows are retained.

CREATE TABLE IF NOT EXISTS customers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    address VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_customers_name (name),
    INDEX idx_customers_phone (phone)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS medicine_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    medicine_id INT UNSIGNED NOT NULL,
    batch_number VARCHAR(100) NOT NULL,
    manufacturing_date DATE NULL,
    expiry_date DATE NULL,
    unit_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
    quantity INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_medicine_batches_medicine
        FOREIGN KEY (medicine_id) REFERENCES medicines(id),
    INDEX idx_medicine_batch_number (medicine_id, batch_number),
    INDEX idx_medicine_batches_fefo (medicine_id, expiry_date, id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    medicine_id INT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NULL,
    movement_type ENUM('opening', 'purchase', 'sale', 'adjustment', 'return') NOT NULL,
    quantity_delta INT NOT NULL,
    reference_type VARCHAR(40) NULL,
    reference_id BIGINT UNSIGNED NULL,
    reason VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inventory_movements_medicine
        FOREIGN KEY (medicine_id) REFERENCES medicines(id),
    CONSTRAINT fk_inventory_movements_batch
        FOREIGN KEY (batch_id) REFERENCES medicine_batches(id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_movements_user
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_inventory_movements_created (created_at),
    INDEX idx_inventory_movements_medicine (medicine_id, created_at),
    INDEX idx_inventory_movements_reference (reference_type, reference_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    details TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_activity_logs_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_activity_logs_created (created_at),
    INDEX idx_activity_logs_entity (entity_type, entity_id)
) ENGINE=InnoDB;

ALTER TABLE medicines
    ADD COLUMN barcode VARCHAR(100) NULL,
    ADD COLUMN manufacturing_date DATE NULL,
    ADD UNIQUE KEY uq_medicines_barcode (barcode);

ALTER TABLE sales
    ADD COLUMN customer_id INT UNSIGNED NULL,
    ADD INDEX idx_sales_customer (customer_id),
    ADD CONSTRAINT fk_sales_customer
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL;

ALTER TABLE sale_items
    ADD COLUMN batch_id BIGINT UNSIGNED NULL,
    ADD COLUMN unit_cost_at_sale DECIMAL(10,2) NULL,
    ADD INDEX idx_sale_items_batch (batch_id),
    ADD CONSTRAINT fk_sale_items_batch
        FOREIGN KEY (batch_id) REFERENCES medicine_batches(id) ON DELETE SET NULL;

ALTER TABLE purchase_items
    ADD COLUMN batch_id BIGINT UNSIGNED NULL,
    ADD INDEX idx_purchase_items_batch (batch_id),
    ADD CONSTRAINT fk_purchase_items_batch
        FOREIGN KEY (batch_id) REFERENCES medicine_batches(id) ON DELETE SET NULL;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
    ('pharmacy_name', 'PharmaCare'),
    ('pharmacy_address', ''),
    ('pharmacy_phone', ''),
    ('pharmacy_logo_path', ''),
    ('currency', 'PKR'),
    ('invoice_footer', 'Thank you for choosing PharmaCare.'),
    ('receipt_format', 'standard');

INSERT INTO medicine_batches (
    medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity
)
SELECT
    m.id,
    CONCAT('OPENING-', m.id),
    m.manufacturing_date,
    m.expiry_date,
    m.purchase_price,
    m.quantity
FROM medicines AS m
WHERE NOT EXISTS (
    SELECT 1
    FROM medicine_batches AS b
    WHERE b.medicine_id = m.id
      AND b.batch_number = CONCAT('OPENING-', m.id)
);

INSERT INTO inventory_movements (
    medicine_id, batch_id, movement_type, quantity_delta,
    reference_type, reference_id, reason
)
SELECT
    b.medicine_id, b.id, 'opening', b.quantity,
    'legacy_opening', b.medicine_id, 'Opening balance carried forward from existing medicine stock.'
FROM medicine_batches AS b
WHERE b.batch_number = CONCAT('OPENING-', b.medicine_id)
  AND NOT EXISTS (
      SELECT 1
      FROM inventory_movements AS movement
      WHERE movement.reference_type = 'legacy_opening'
        AND movement.reference_id = b.medicine_id
        AND movement.medicine_id = b.medicine_id
  );
