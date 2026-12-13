ALTER TABLE branch_products 
ADD COLUMN IF NOT EXISTS stock_qty INT UNSIGNED NOT NULL DEFAULT 0 AFTER stock_status,
ADD COLUMN IF NOT EXISTS total_pos_sold INT UNSIGNED NOT NULL DEFAULT 0 AFTER stock_qty;

UPDATE branch_products SET stock_qty = 25 WHERE stock_status = 'available' AND stock_qty = 0;

CREATE TABLE IF NOT EXISTS pos_sales_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    product_name VARCHAR(150) NOT NULL,
    qty_sold INT UNSIGNED NOT NULL,
    remaining_qty INT UNSIGNED NOT NULL,
    sold_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (branch_id),
    INDEX (sold_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS retailer_notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (branch_id, is_read),
    INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;