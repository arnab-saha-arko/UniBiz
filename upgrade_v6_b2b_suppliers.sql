-- =====================================================================
-- UNIBIZ v6 SCHEMA UPGRADES:
--   1. Link supplier table to real businesses (supplier_business_id FK + contacts)
--   2. Add b2b_order table for two-way product-first PO -> Supplier Confirmation -> Shipment
-- =====================================================================
USE unibiz_supplychain_db;

ALTER TABLE supplier
    ADD COLUMN IF NOT EXISTS supplier_business_id INT NULL AFTER business_id,
    ADD COLUMN IF NOT EXISTS contact VARCHAR(100) NULL AFTER name,
    ADD COLUMN IF NOT EXISTS email VARCHAR(120) NULL AFTER contact,
    ADD COLUMN IF NOT EXISTS address VARCHAR(150) NULL AFTER email;

CREATE TABLE IF NOT EXISTS b2b_order (
    b2b_order_id INT AUTO_INCREMENT PRIMARY KEY,
    buyer_business_id INT NOT NULL,
    buyer_branch_id INT NOT NULL,
    item_id INT NOT NULL,
    sku VARCHAR(50) NOT NULL,
    item_name VARCHAR(100) NOT NULL,
    supplier_business_id INT NOT NULL,
    quantity INT NOT NULL,
    eta DATE NOT NULL,
    status ENUM('Pending Supplier Confirmation', 'Confirmed by Supplier', 'In-Transit', 'Received', 'Rejected') NOT NULL DEFAULT 'Pending Supplier Confirmation',
    tracking_no VARCHAR(30) NULL,
    issued_by VARCHAR(20) NOT NULL,
    confirmed_by VARCHAR(20) NULL,
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_b2b_buyer_biz FOREIGN KEY (buyer_business_id) REFERENCES business(business_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_b2b_buyer_branch FOREIGN KEY (buyer_branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_b2b_item FOREIGN KEY (item_id) REFERENCES item(item_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_b2b_supplier_biz FOREIGN KEY (supplier_business_id) REFERENCES business(business_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_b2b_issued_by FOREIGN KEY (issued_by) REFERENCES employee(employee_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_b2b_qty CHECK (quantity > 0)
) ENGINE=InnoDB;
