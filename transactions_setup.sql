-- Run ONCE, after init_database.sql. It only adds tables; nothing existing is changed.
-- (If you re-run init_database.sql, it drops the database, so run this again.)
USE unibiz_supplychain_db;

-- One bill per dispatch order: which business owes the seller, and how much.
CREATE TABLE IF NOT EXISTS dispatch_bill (
    dispatch_id        INT PRIMARY KEY,           -- PK: a dispatch can be billed only once
    buyer_business_id  INT NOT NULL,
    billed_by          VARCHAR(20) NOT NULL,
    total_price        DECIMAL(14,2) NOT NULL,    -- sum of order lines
    discount           DECIMAL(14,2) NOT NULL DEFAULT 0,
    tax_amount         DECIMAL(14,2) NOT NULL DEFAULT 0,
    total_payable      DECIMAL(14,2) NOT NULL,
    paid_total         DECIMAL(14,2) NOT NULL DEFAULT 0,
    billed_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (dispatch_id) REFERENCES order_dispatch(dispatch_id) ON DELETE RESTRICT,
    FOREIGN KEY (buyer_business_id) REFERENCES business(business_id) ON DELETE RESTRICT,
    FOREIGN KEY (billed_by) REFERENCES employee(employee_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CHECK (total_payable > 0),
    CHECK (paid_total >= 0 AND paid_total <= total_payable)
) ENGINE=InnoDB;

-- EER "Transaction": Dispatch_order (1) --Settles-- (N) Transaction
CREATE TABLE IF NOT EXISTS payment_transaction (
    transaction_id    INT AUTO_INCREMENT PRIMARY KEY,
    dispatch_id       INT NOT NULL,
    paid_by           VARCHAR(20) NOT NULL,
    transaction_date  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    payment_method    ENUM('Cash','Bank Transfer','Mobile Banking','Card') NOT NULL,
    amount_paid       DECIMAL(14,2) NOT NULL,
    payment_status    ENUM('Partial','Paid') NOT NULL,  -- bill state after this payment
    request_token     CHAR(32) NOT NULL UNIQUE,         -- blocks double submission
    FOREIGN KEY (dispatch_id) REFERENCES dispatch_bill(dispatch_id) ON DELETE RESTRICT,
    FOREIGN KEY (paid_by) REFERENCES employee(employee_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CHECK (amount_paid > 0)
) ENGINE=InnoDB;
