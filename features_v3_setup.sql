-- =====================================================================
-- UNIBIZ v3 FEATURES SETUP (Run once on existing DB, or already included in init_database.sql)
-- =====================================================================
USE unibiz_supplychain_db;

CREATE TABLE IF NOT EXISTS staff_task (
    task_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    assigned_to VARCHAR(20) NOT NULL,
    assigned_by VARCHAR(20) NOT NULL,
    title VARCHAR(120) NOT NULL,
    instructions TEXT NOT NULL,
    can_alter_inventory TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('Pending', 'In Progress', 'Completed') NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (assigned_to) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (assigned_by) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ceo_manager_message (
    msg_id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    branch_id INT NOT NULL,
    sender_id VARCHAR(20) NOT NULL,
    sender_role ENUM('CEO', 'Manager') NOT NULL,
    category ENUM('Goal', 'Feedback', 'Criticism', 'Query') NOT NULL,
    parent_id INT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (business_id) REFERENCES business(business_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (sender_id) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS branch_budget (
    budget_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    budget_month CHAR(7) NOT NULL,
    total_budget DECIMAL(14,2) NOT NULL DEFAULT 0,
    assigned_by VARCHAR(20) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_branch_month (branch_id, budget_month),
    FOREIGN KEY (branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (assigned_by) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS budget_allocation (
    alloc_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    budget_month CHAR(7) NOT NULL,
    category VARCHAR(80) NOT NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    notes VARCHAR(255) NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS budget_request (
    req_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    requested_by VARCHAR(20) NOT NULL,
    budget_month CHAR(7) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    ceo_reply TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (requested_by) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_request (
    sreq_id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    employee_id VARCHAR(20) NOT NULL,
    request_type ENUM('Pay Rise', 'Emergency Leave', 'Sick Leave', 'Bonus', 'Other') NOT NULL,
    message TEXT NOT NULL,
    status ENUM('Open', 'Approved', 'Rejected') NOT NULL DEFAULT 'Open',
    manager_reply TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS manager_chat (
    chat_id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    sender_branch_id INT NOT NULL,
    sender_id VARCHAR(20) NOT NULL,
    recipient_branch_id INT NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (business_id) REFERENCES business(business_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (sender_branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (sender_id) REFERENCES employee(employee_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (recipient_branch_id) REFERENCES branch(branch_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;
