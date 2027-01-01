-- Only for a database created with the previous version (keeps your data). Run once.
-- A fresh import of init_database.sql already includes this.
USE unibiz_supplychain_db;
ALTER TABLE employee ADD COLUMN last_seen_log_id INT NOT NULL DEFAULT 0;
