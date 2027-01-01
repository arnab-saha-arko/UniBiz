-- =====================================================================
-- UNIBIZ LOGISTICS & SUPPLY CHAIN SYSTEM (CSE370)
-- Compiled Database Schema & Sample Data (Features 1-10)
-- Database Name: unibiz_supplychain_db
-- =====================================================================

DROP DATABASE IF EXISTS unibiz_supplychain_db;
CREATE DATABASE unibiz_supplychain_db;
USE unibiz_supplychain_db;

-- =====================================================================
-- FEATURE 1 & 2: Role-Based Sign-In & Business/Branch Workspaces
-- Entities: business, branch, employee
-- FEATURE 10 (Extension): Optional NID Verification (nid_no, nid_verified)
-- =====================================================================
CREATE TABLE business (
    business_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    business_type ENUM('Retail', 'Hospitality', 'Factory') NOT NULL,
    business_role ENUM('Receiver', 'Supplier', 'Both') NOT NULL DEFAULT 'Receiver',
    bin_no VARCHAR(50) NULL UNIQUE,
    etin_no VARCHAR(50) NULL UNIQUE,
    trade_id VARCHAR(50) NULL UNIQUE,
    location VARCHAR(150) NULL,
    contact VARCHAR(100) NULL,
    has_branch TINYINT(1) NOT NULL DEFAULT 1,
    business_password VARCHAR(255) NOT NULL       -- staff join code, password_hash() value
);

CREATE TABLE branch (
    branch_id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    branch_name VARCHAR(100) NOT NULL,
    location VARCHAR(150),
    CONSTRAINT fk_branch_business
        FOREIGN KEY (business_id) REFERENCES business(business_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
);

CREATE TABLE employee (
    employee_id VARCHAR(20) PRIMARY KEY,
    branch_id INT NOT NULL,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    role ENUM('CEO', 'Manager', 'Staff') NOT NULL,
    nid_no VARCHAR(30) NULL UNIQUE,               -- Feature 10: NID attribute from EER
    nid_verified TINYINT(1) NOT NULL DEFAULT 0,   -- Feature 10: Verification status
    password VARCHAR(255) NOT NULL,               -- Feature 1: password_hash() value
    last_seen_log_id INT NOT NULL DEFAULT 0,      -- Notifications: newest log entry already read
    CONSTRAINT fk_employee_branch
        FOREIGN KEY (branch_id) REFERENCES branch(branch_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
);

-- =====================================================================
-- FEATURE 4: Inventory & Low-Stock Flags
-- Entity: item (is_low_stock is derived in SQL: stock_on_hand <= reorder_threshold)
-- =====================================================================
CREATE TABLE item (
    item_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    sku VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL,
    item_kind ENUM('Retail Product', 'Room Booking', 'Raw Material') NOT NULL,
    unit_price DECIMAL(10, 2) NOT NULL,
    stock_on_hand INT NOT NULL DEFAULT 0,
    reorder_threshold INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_item_branch
        FOREIGN KEY (branch_id) REFERENCES branch(branch_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_stock_non_negative CHECK (stock_on_hand >= 0),
    CONSTRAINT chk_price_non_negative CHECK (unit_price >= 0),
    CONSTRAINT chk_threshold_non_negative CHECK (reorder_threshold >= 0)
);

-- =====================================================================
-- FEATURE 5: Purchase Orders (Single & Bulk)
-- Entities: supplier, purchase_order
-- =====================================================================
CREATE TABLE supplier (
    supplier_id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    CONSTRAINT uq_supplier_per_business UNIQUE (business_id, name),
    CONSTRAINT fk_supplier_business
        FOREIGN KEY (business_id) REFERENCES business(business_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
);

CREATE TABLE purchase_order (
    po_id INT AUTO_INCREMENT PRIMARY KEY,
    item_id INT NOT NULL,
    supplier_id INT NOT NULL,
    issued_by VARCHAR(20) NOT NULL,
    quantity INT NOT NULL,
    po_type ENUM('single', 'bulk') NOT NULL,
    issued_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_po_item
        FOREIGN KEY (item_id) REFERENCES item(item_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_po_supplier
        FOREIGN KEY (supplier_id) REFERENCES supplier(supplier_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_po_employee
        FOREIGN KEY (issued_by) REFERENCES employee(employee_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_po_qty_positive CHECK (quantity > 0)
);

-- =====================================================================
-- FEATURE 6: Shipment Tracking & Receipt
-- FEATURE 9 (Extension): received_at used to compute on-time delivery rate
-- Entity: shipment
-- =====================================================================
CREATE TABLE shipment (
    tracking_no VARCHAR(30) PRIMARY KEY,
    supplier_id INT NOT NULL,
    branch_id INT NOT NULL,
    item_id INT NULL,
    description VARCHAR(150) NULL,
    quantity INT NOT NULL,
    status ENUM('Pending Dispatch', 'In-Transit', 'Received') NOT NULL DEFAULT 'Pending Dispatch',
    eta DATE NOT NULL,
    received_by VARCHAR(20) NULL,
    received_at DATE NULL,                        -- Feature 9: Actual receipt date
    CONSTRAINT fk_shipment_supplier
        FOREIGN KEY (supplier_id) REFERENCES supplier(supplier_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_shipment_branch
        FOREIGN KEY (branch_id) REFERENCES branch(branch_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_shipment_item
        FOREIGN KEY (item_id) REFERENCES item(item_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_shipment_receiver
        FOREIGN KEY (received_by) REFERENCES employee(employee_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_shipment_qty_positive CHECK (quantity > 0)
);

-- =====================================================================
-- FEATURE 7: Order Dispatch (with Weak Entity OrderLine)
-- Entities: order_dispatch, order_line (total_amount is derived in SQL)
-- =====================================================================
CREATE TABLE order_dispatch (
    dispatch_id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id VARCHAR(20) NOT NULL,
    dispatched_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_dispatch_employee
        FOREIGN KEY (employee_id) REFERENCES employee(employee_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
);

CREATE TABLE order_line (
    dispatch_id INT NOT NULL,
    line_no INT NOT NULL,
    item_id INT NOT NULL,
    quantity INT NOT NULL,
    unit_price_at_sale DECIMAL(10, 2) NOT NULL,
    PRIMARY KEY (dispatch_id, line_no),
    CONSTRAINT fk_orderline_dispatch
        FOREIGN KEY (dispatch_id) REFERENCES order_dispatch(dispatch_id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_orderline_item
        FOREIGN KEY (item_id) REFERENCES item(item_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_orderline_qty_positive CHECK (quantity > 0)
);

-- =====================================================================
-- FEATURE 8: Activity Log
-- Entity: activity_log
-- =====================================================================
CREATE TABLE activity_log (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    employee_id VARCHAR(20) NULL,
    message VARCHAR(255) NOT NULL,
    logged_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_log_branch
        FOREIGN KEY (branch_id) REFERENCES branch(branch_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_log_employee
        FOREIGN KEY (employee_id) REFERENCES employee(employee_id)
        ON DELETE SET NULL ON UPDATE CASCADE
);

-- =====================================================================
-- SAMPLE DATA (Labeled by Feature)
-- =====================================================================

-- Feature 2: Businesses
INSERT INTO business (name, business_type, business_role, bin_no, etin_no, trade_id, location, contact, has_branch, business_password) VALUES
('Apex Retail Network', 'Retail', 'Receiver', 'BIN-100001', 'ETIN-100001', 'TRD-100001', 'Gulshan-2, Dhaka', '+880-1711-000101', 1, '$2y$10$pzSOX.ueldf8WNbXWtxVMe0wfxyU3CLOGO1VXACb4I.9Iqa4ZNgHW'),
('Grand Star Hospitality', 'Hospitality', 'Receiver', 'BIN-100002', 'ETIN-100002', 'TRD-100002', 'Marine Drive, Coxs Bazar', '+880-1711-000102', 1, '$2y$10$pzSOX.ueldf8WNbXWtxVMe0wfxyU3CLOGO1VXACb4I.9Iqa4ZNgHW'),
('Bengal Apparel Distributors', 'Factory', 'Supplier', 'BIN-100003', 'ETIN-100003', 'TRD-100003', 'Tejgaon Industrial Area, Dhaka', '+880-1711-000103', 1, '$2y$10$pzSOX.ueldf8WNbXWtxVMe0wfxyU3CLOGO1VXACb4I.9Iqa4ZNgHW');

-- Feature 2: Branches
INSERT INTO branch (business_id, branch_name, location) VALUES
(1, 'Dhaka Gulshan Flagship', 'Gulshan-2, Dhaka'),
(1, 'Chittagong Agrabad Store', 'Agrabad, Chattogram'),
(2, 'Coxs Bazar Beach Resort', 'Marine Drive, Coxs Bazar'),
(3, 'Tejgaon Factory', 'Tejgaon Industrial Area, Dhaka');

-- Feature 1 & 10: Employees (Password for all is '1234', stored hashed)
INSERT INTO employee (employee_id, branch_id, first_name, last_name, role, nid_no, nid_verified, password) VALUES
('EMP-101', 1, 'Fatin',  'Rahman', 'CEO',     '1998123456789', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2'),
('EMP-102', 1, 'Arnab',  'Arko',   'Manager', '1999123456780', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2'),
('EMP-103', 1, 'Shamin', 'Nafi',   'Staff',   '2000123456781', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2'),
('EMP-201', 2, 'Nusrat', 'Jahan',  'Manager', '1997123456782', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2'),
('EMP-301', 3, 'Tanvir', 'Ahmed',  'CEO',     '1996123456783', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2'),
('EMP-901', 4, 'Rafiq',  'Hasan',  'CEO',     '1995123456784', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2'),
('EMP-902', 4, 'Sadia',  'Karim',  'Staff',   '2001123456785', 0, '$2y$10$Q8jzDkKROd5WpQVV0MJ3CuFes/jZNzgIONckIzJMCcFkW7nZVs7w2');

-- Feature 4: Inventory Items
INSERT INTO item (branch_id, sku, name, item_kind, unit_price, stock_on_hand, reorder_threshold) VALUES
(1, 'SKU-RET-101', 'Cotton Polo Shirt',     'Retail Product', 1200.00,  4, 10), -- Low stock
(1, 'SKU-RET-102', 'Denim Jeans',           'Retail Product', 2400.00, 25,  8), -- OK
(1, 'SKU-RET-103', 'Leather Belt',          'Retail Product',  850.00,  5,  5), -- Low stock
(2, 'SKU-RET-201', 'Running Shoes',         'Retail Product', 3800.00, 18,  6), -- OK
(3, 'SKU-HTL-301', 'Deluxe Sea-View Suite', 'Room Booking',   9500.00,  2,  4), -- Low stock
(4, 'SKU-FAC-401', 'Cotton Fabric Roll',    'Raw Material',   5200.00, 60, 15); -- Supplier stock

-- Feature 5: Suppliers
INSERT INTO supplier (business_id, name) VALUES
(1, 'Bengal Apparel Distributors'),
(1, 'Dhaka Leather & Footwear Co.'),
(2, 'Coastal Resort Supplies Ltd.');

-- Feature 6 & 9: Shipments
INSERT INTO shipment (tracking_no, supplier_id, branch_id, item_id, description, quantity, status, eta, received_by, received_at) VALUES
('TRK-901', 1, 1, 1,    'Cotton Polo Shirt restock',     20, 'In-Transit',       '2026-12-22', NULL,      NULL),
('TRK-902', 2, 1, 3,    'Leather Belt batch',            15, 'Pending Dispatch', '2026-12-25', NULL,      NULL),
('TRK-903', 3, 3, NULL, 'Towel sets for resort rooms',   50, 'In-Transit',       '2026-12-24', NULL,      NULL),
('TRK-900', 1, 1, 2,    'Denim Jeans initial delivery',  30, 'Received',         '2026-12-18', 'EMP-103', '2026-12-17');

-- Feature 8: Initial Activity Log entries
INSERT INTO activity_log (branch_id, employee_id, message) VALUES
(1, NULL,      'LOW-STOCK ALERT: Cotton Polo Shirt (SKU-RET-101) is at 4 (threshold: 10).'),
(1, NULL,      'LOW-STOCK ALERT: Leather Belt (SKU-RET-103) is at 5 (threshold: 5).'),
(1, 'EMP-103', 'Confirmed receipt of shipment TRK-900 (qty: 30).');
