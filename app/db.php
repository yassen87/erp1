<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';

const SCHEMA_MIGRATION_VERSION = '2026_12_01_v2';

function schema_stamp_path(): string
{
    return dirname(__DIR__) . '/storage/schema_updates.cache';
}

function is_schema_current(): bool
{
    static $current = null;
    if ($current !== null) {
        return $current;
    }
    $path = schema_stamp_path();
    $current = is_file($path) && trim((string) @file_get_contents($path)) === SCHEMA_MIGRATION_VERSION;
    return $current;
}

function pdo(bool $withDatabase = true): PDO
{
    static $db = null;
    static $server = null;
    if ($withDatabase && $db instanceof PDO) {
        return $db;
    }
    if (!$withDatabase && $server instanceof PDO) {
        return $server;
    }
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ($withDatabase ? ';dbname=' . DB_NAME : '') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($withDatabase) {
        // ضبط الترميز والمنطقة الزمنية في طلب واحد لتقليل roundtrips
        $cairoTz = new DateTimeZone('Africa/Cairo');
        $cairoOffset = (new DateTime('now', $cairoTz))->format('P');
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '{$cairoOffset}'");
        $db = $pdo;
    } else {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $server = $pdo;
    }
    return $pdo;
}

function database_exists(): bool
{
    try {
        pdo(true)->query('SELECT 1 FROM users LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function ensure_schema_updates(bool $force = false): void
{
    static $done = false;
    if ($done && !$force) {
        return;
    }
    if (!$force && is_schema_current()) {
        $done = true;
        return;
    }
    $done = true;
    $db = pdo(true);
    $updates = [
        "ALTER TABLE locations ADD COLUMN qr_code VARCHAR(120) NULL",
        "ALTER TABLE locations ADD COLUMN latitude DECIMAL(10,7) NULL",
        "ALTER TABLE locations ADD COLUMN longitude DECIMAL(10,7) NULL",
        "ALTER TABLE locations ADD COLUMN geo_radius_m INT NOT NULL DEFAULT 100",
        "ALTER TABLE products ADD COLUMN min_stock DECIMAL(14,3) NOT NULL DEFAULT 0",
        "ALTER TABLE online_orders ADD COLUMN discount_type ENUM('amount','percent') NULL",
        "ALTER TABLE online_orders ADD COLUMN discount_value DECIMAL(12,2) NOT NULL DEFAULT 0",
        "ALTER TABLE online_orders ADD COLUMN discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0",
        "ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL",
        "CREATE TABLE IF NOT EXISTS role_permissions (role_id INT NOT NULL, permission_code VARCHAR(80) NOT NULL, PRIMARY KEY (role_id, permission_code), CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE users ADD COLUMN basic_salary DECIMAL(12,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE users ADD COLUMN commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE customers ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1",
        "ALTER TABLE customers ADD COLUMN birthdate DATE NULL",
        "ALTER TABLE customers ADD COLUMN location_id INT NULL",
        "ALTER TABLE customers ADD COLUMN created_by INT NULL",
        "ALTER TABLE formula_defaults ADD COLUMN default_grams DECIMAL(12,3) NOT NULL DEFAULT 0",
        "ALTER TABLE formula_defaults ADD COLUMN bottle_product_id INT NULL",
        "ALTER TABLE inventory_transfers ADD COLUMN sender_name VARCHAR(120) NULL",
        "ALTER TABLE inventory_transfers ADD COLUMN receiver_name VARCHAR(120) NULL",
        "ALTER TABLE inventory_transfers ADD COLUMN transfer_date DATE NOT NULL",
        "ALTER TABLE inventory_movements MODIFY COLUMN movement_type VARCHAR(50) NOT NULL DEFAULT 'manual_adjustment'",
        "ALTER TABLE expenses ADD COLUMN payment_method ENUM('cash','instapay','vodafone_cash','bank_transfer') NOT NULL DEFAULT 'cash'",
        "ALTER TABLE payments ADD COLUMN location_id INT NULL AFTER invoice_id",
        "CREATE TABLE IF NOT EXISTS wasted_products (id INT AUTO_INCREMENT PRIMARY KEY, location_id INT NOT NULL, product_id INT NOT NULL, quantity DECIMAL(14,3) NOT NULL, reason VARCHAR(255) NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_waste_location FOREIGN KEY (location_id) REFERENCES locations(id), CONSTRAINT fk_waste_product FOREIGN KEY (product_id) REFERENCES products(id), CONSTRAINT fk_waste_user FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS branch_cash_transfers (id INT AUTO_INCREMENT PRIMARY KEY, transfer_number VARCHAR(60) NOT NULL UNIQUE, location_id INT NOT NULL, method ENUM('cash','instapay','vodafone_cash') NOT NULL DEFAULT 'cash', amount DECIMAL(12,2) NOT NULL, transfer_date DATE NOT NULL, status ENUM('pending','received','cancelled') NOT NULL DEFAULT 'pending', notes TEXT NULL, created_by INT NOT NULL, received_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, received_at DATETIME NULL, CONSTRAINT fk_cash_transfer_location FOREIGN KEY (location_id) REFERENCES locations(id), CONSTRAINT fk_cash_transfer_creator FOREIGN KEY (created_by) REFERENCES users(id), CONSTRAINT fk_cash_transfer_receiver FOREIGN KEY (received_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS manager_collections (id INT AUTO_INCREMENT PRIMARY KEY, collection_number VARCHAR(60) NOT NULL UNIQUE, location_id INT NOT NULL, method ENUM('cash','instapay','vodafone_cash') NOT NULL, source_type ENUM('auto_payment','branch_transfer') NOT NULL DEFAULT 'auto_payment', source_id BIGINT NULL, amount DECIMAL(12,2) NOT NULL, collection_date DATE NOT NULL, status ENUM('pending','received','cancelled') NOT NULL DEFAULT 'pending', notes TEXT NULL, created_by INT NULL, received_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, received_at DATETIME NULL, UNIQUE KEY uq_manager_collection_source (source_type, source_id, method), INDEX idx_manager_collections_location (location_id), INDEX idx_manager_collections_date (collection_date), INDEX idx_manager_collections_status (status), CONSTRAINT fk_manager_collection_location FOREIGN KEY (location_id) REFERENCES locations(id), CONSTRAINT fk_manager_collection_creator FOREIGN KEY (created_by) REFERENCES users(id), CONSTRAINT fk_manager_collection_receiver FOREIGN KEY (received_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS financial_ledger (id INT AUTO_INCREMENT PRIMARY KEY, location_id INT NULL, direction ENUM('in','out') NOT NULL, method ENUM('cash','instapay','vodafone_cash') NOT NULL DEFAULT 'cash', amount DECIMAL(12,2) NOT NULL, source_type VARCHAR(40) NOT NULL, source_id INT NULL, description VARCHAR(255) NULL, created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_financial_ledger_date (created_at), INDEX idx_financial_ledger_location (location_id), CONSTRAINT fk_financial_ledger_location FOREIGN KEY (location_id) REFERENCES locations(id), CONSTRAINT fk_financial_ledger_user FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS target_commission_tiers (id INT AUTO_INCREMENT PRIMARY KEY, min_sales DECIMAL(12,2) NOT NULL, max_sales DECIMAL(12,2) NULL, commission_amount DECIMAL(12,2) NOT NULL, sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_target_tier_min (min_sales)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payroll_adjustments (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, adjustment_month CHAR(7) NOT NULL, type ENUM('bonus','deduction') NOT NULL, amount DECIMAL(12,2) NOT NULL, reason VARCHAR(255) NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_payroll_adjust_user_month (user_id, adjustment_month), CONSTRAINT fk_payroll_adjust_user FOREIGN KEY (user_id) REFERENCES users(id), CONSTRAINT fk_payroll_adjust_creator FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payroll_overrides (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, payroll_month CHAR(7) NOT NULL, commission_total DECIMAL(12,2) NULL, additions_total DECIMAL(12,2) NULL, deductions_total DECIMAL(12,2) NULL, notes TEXT NULL, updated_by INT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_payroll_override (user_id, payroll_month), CONSTRAINT fk_payroll_override_user FOREIGN KEY (user_id) REFERENCES users(id), CONSTRAINT fk_payroll_override_updater FOREIGN KEY (updated_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS customer_birthday_logs (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, sent_year INT NOT NULL, phone VARCHAR(40) NOT NULL, message TEXT NULL, sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_customer_year (customer_id, sent_year)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS customer_survey_queue (id INT AUTO_INCREMENT PRIMARY KEY, invoice_id INT NOT NULL, customer_id INT NULL, phone VARCHAR(40) NOT NULL, token VARCHAR(64) NOT NULL UNIQUE, scheduled_at DATETIME NOT NULL, sent_at DATETIME NULL, status ENUM('pending', 'sent', 'failed', 'cancelled') NOT NULL DEFAULT 'pending', rating ENUM('satisfied', 'unsatisfied') NULL, feedback_notes TEXT NULL, rated_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_survey_status_sched (status, scheduled_at), INDEX idx_survey_invoice (invoice_id), INDEX idx_survey_rating (rating)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE customer_debts MODIFY COLUMN invoice_id INT NULL",
        "ALTER TABLE customer_debts ADD COLUMN location_id INT NULL",
        "ALTER TABLE customer_debts ADD COLUMN notes VARCHAR(255) NULL",
        "ALTER TABLE customer_debts ADD COLUMN created_by INT NULL",
        "CREATE TABLE IF NOT EXISTS system_updates (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL, version VARCHAR(50) NULL, content TEXT NOT NULL, urgency ENUM('normal', 'important', 'critical') NOT NULL DEFAULT 'important', is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_system_updates_active (is_active, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS offers (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(180) NOT NULL, barcode VARCHAR(40) NULL UNIQUE, price_before DECIMAL(12,2) NOT NULL DEFAULT 0.00, price_after DECIMAL(12,2) NOT NULL DEFAULT 0.00, start_date DATE NOT NULL, end_date DATE NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, notes TEXT NULL, created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_offers_active_dates (is_active, start_date, end_date), CONSTRAINT fk_offers_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS offer_items (id INT AUTO_INCREMENT PRIMARY KEY, offer_id INT NOT NULL, item_type ENUM('product', 'recipe') NOT NULL DEFAULT 'product', product_id INT NULL, quantity DECIMAL(12,3) NOT NULL DEFAULT 1.000, bottle_product_id INT NULL, recipe_name VARCHAR(180) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_offer_items_offer (offer_id), CONSTRAINT fk_offer_items_offer FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE CASCADE, CONSTRAINT fk_offer_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL, CONSTRAINT fk_offer_items_bottle FOREIGN KEY (bottle_product_id) REFERENCES products(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS offer_item_components (id INT AUTO_INCREMENT PRIMARY KEY, offer_item_id INT NOT NULL, perfume_product_id INT NOT NULL, grams DECIMAL(12,3) NOT NULL DEFAULT 0.000, INDEX idx_offer_item_components_item (offer_item_id), CONSTRAINT fk_offer_comp_item FOREIGN KEY (offer_item_id) REFERENCES offer_items(id) ON DELETE CASCADE, CONSTRAINT fk_offer_comp_perfume FOREIGN KEY (perfume_product_id) REFERENCES products(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE invoice_lines MODIFY COLUMN line_type ENUM('product','custom_recipe','saved_recipe','offer') NOT NULL",
        "ALTER TABLE invoice_lines ADD COLUMN offer_id INT NULL",
        "ALTER TABLE invoice_lines ADD COLUMN is_gift TINYINT(1) NOT NULL DEFAULT 0",
        "CREATE TABLE IF NOT EXISTS customer_followups (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, status ENUM('pending', 'contacted') NOT NULL DEFAULT 'pending', notes TEXT NULL, contacted_by INT NULL, contacted_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_customer_followup (customer_id), INDEX idx_cust_followup_status (status), CONSTRAINT fk_cust_followup_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE, CONSTRAINT fk_cust_followup_user FOREIGN KEY (contacted_by) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS customer_followup_logs (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, action ENUM('contacted', 'pending', 'reset') NOT NULL, notes TEXT NULL, user_id INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_cust_followup_log (customer_id, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE offer_items ADD COLUMN oil_category VARCHAR(40) NULL DEFAULT 'any'",
        "ALTER TABLE offer_items ADD COLUMN allowed_families VARCHAR(255) NULL",
        "ALTER TABLE users ADD COLUMN phone VARCHAR(30) NULL",
        "UPDATE locations SET type = 'branch', is_active = 1 WHERE id = 2 OR name LIKE '%خنان%'",
        "ALTER TABLE inventory_transfer_items ADD COLUMN notes VARCHAR(255) NULL",
        "ALTER TABLE inventory_balances MODIFY COLUMN quantity DECIMAL(18,6) NOT NULL DEFAULT 0",
        "ALTER TABLE inventory_movements MODIFY COLUMN quantity_delta DECIMAL(18,6) NOT NULL",
        "ALTER TABLE inventory_transfer_items MODIFY COLUMN quantity DECIMAL(18,6) NOT NULL",
        "ALTER TABLE wasted_products MODIFY COLUMN quantity DECIMAL(18,6) NOT NULL",
        "ALTER TABLE customers ADD COLUMN phone2 VARCHAR(40) NULL",
        "ALTER TABLE customers ADD COLUMN governorate VARCHAR(100) NULL",
        "ALTER TABLE customers ADD COLUMN city VARCHAR(100) NULL",
        "ALTER TABLE customers ADD COLUMN address TEXT NULL",
        "CREATE TABLE IF NOT EXISTS invoice_shipping (id INT AUTO_INCREMENT PRIMARY KEY, invoice_id INT NOT NULL UNIQUE, recipient_name VARCHAR(160) NOT NULL, phone VARCHAR(40) NOT NULL, phone2 VARCHAR(40) NULL, governorate VARCHAR(100) NOT NULL, city VARCHAR(100) NOT NULL, street_address TEXT NOT NULL, shipping_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00, cod_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, shipping_status ENUM('preparing', 'shipped', 'delivered', 'returned', 'cancelled') NOT NULL DEFAULT 'preparing', shipping_notes TEXT NULL, tracking_number VARCHAR(100) NULL, shipping_company VARCHAR(100) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_shipping_status (shipping_status), INDEX idx_shipping_phone (phone), CONSTRAINT fk_shipping_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE supplier_invoices ADD COLUMN invoice_image VARCHAR(255) NULL",
        "CREATE TABLE IF NOT EXISTS offline_sync_invoices (id INT AUTO_INCREMENT PRIMARY KEY, offline_uuid VARCHAR(64) UNIQUE NOT NULL, invoice_id INT NOT NULL, location_id INT NOT NULL, synced_at DATETIME DEFAULT CURRENT_TIMESTAMP, offline_created_at DATETIME NULL, raw_payload LONGTEXT NULL, INDEX idx_invoice_id (invoice_id), INDEX idx_location_id (location_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS whatsapp_bot_catalog (id INT AUTO_INCREMENT PRIMARY KEY, source_type ENUM('product','recipe','custom') NOT NULL DEFAULT 'custom', source_id INT NULL, name VARCHAR(180) NOT NULL, size_label VARCHAR(60) NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0.00, family VARCHAR(40) NOT NULL DEFAULT 'french', gender ENUM('unisex','men','women') NOT NULL DEFAULT 'unisex', mood_season VARCHAR(80) NULL, notes_keywords TEXT NULL, description TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_wa_cat_active (is_active, sort_order)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS whatsapp_bot_pending_orders (id INT AUTO_INCREMENT PRIMARY KEY, order_code VARCHAR(40) UNIQUE NOT NULL, customer_phone VARCHAR(40) NOT NULL, customer_name VARCHAR(160) NOT NULL, extra_phones VARCHAR(160) NULL, address_details TEXT NOT NULL, catalog_item_id INT NULL, item_name VARCHAR(200) NOT NULL, item_size VARCHAR(60) NULL, quantity INT NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00, total_price DECIMAL(12,2) NOT NULL DEFAULT 0.00, notes TEXT NULL, status ENUM('pending','confirmed','preparing','shipped','delivered','cancelled') NOT NULL DEFAULT 'pending', source_channel VARCHAR(40) NOT NULL DEFAULT 'whatsapp_bot', payment_info_sent TEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_wa_order_phone (customer_phone), INDEX idx_wa_order_status (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS whatsapp_bot_handoffs (id INT AUTO_INCREMENT PRIMARY KEY, customer_phone VARCHAR(40) NOT NULL, customer_name VARCHAR(160) NULL, last_message TEXT NULL, status ENUM('open','resolved') NOT NULL DEFAULT 'open', resolved_by INT NULL, resolved_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_wa_handoff_status (status, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    // Migration: branch_targets from target_month to target_date
    try {
        $stmt = $db->query("SHOW COLUMNS FROM branch_targets LIKE 'target_month'");
        if ($stmt->fetch()) {
            $db->exec("ALTER TABLE branch_targets CHANGE COLUMN target_month target_date DATE NOT NULL");
            try { $db->exec("DROP INDEX uq_target_month ON branch_targets"); } catch (Throwable $ex) {}
            try { $db->exec("DROP INDEX IF EXISTS uq_target_month ON branch_targets"); } catch (Throwable $ex) {}
            try { $db->exec("ALTER TABLE branch_targets ADD UNIQUE INDEX uq_target_date (location_id, target_date)"); } catch (Throwable $ex) {}
            $db->exec("UPDATE branch_targets SET target_date = STR_TO_DATE(CONCAT(target_date, '-01'), '%Y-%m-%d')");
        }
    } catch (Throwable $e) {
    }
    // Migration: add bottle_product_id to formula_defaults
    try {
        $stmt = $db->query("SHOW COLUMNS FROM formula_defaults LIKE 'bottle_product_id'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE formula_defaults ADD COLUMN bottle_product_id INT NULL AFTER id");
        }
    } catch (Throwable $e) {
    }
    // Migration: add refund_paid to return_invoices
    try {
        $stmt = $db->query("SHOW COLUMNS FROM return_invoices LIKE 'refund_paid'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE return_invoices ADD COLUMN refund_paid DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER amount");
            $db->exec("UPDATE return_invoices SET refund_paid = amount WHERE refund_paid = 0");
        }
    } catch (Throwable $e) {
    }
    // Migration: create salary_payments table
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS salary_payments (
          id INT AUTO_INCREMENT PRIMARY KEY,
          user_id INT NOT NULL,
          payroll_month CHAR(7) NOT NULL,
          basic_salary DECIMAL(12,2) NOT NULL,
          commission DECIMAL(12,2) NOT NULL,
          additions DECIMAL(12,2) NOT NULL,
          deductions DECIMAL(12,2) NOT NULL,
          net_payout DECIMAL(12,2) NOT NULL,
          payment_method ENUM('cash','instapay','vodafone_cash','bank_transfer') NOT NULL DEFAULT 'cash',
          location_id INT NULL,
          paid_by INT NOT NULL,
          paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_user_month (user_id, payroll_month),
          CONSTRAINT fk_sal_pay_user FOREIGN KEY (user_id) REFERENCES users(id),
          CONSTRAINT fk_sal_pay_location FOREIGN KEY (location_id) REFERENCES locations(id),
          CONSTRAINT fk_sal_pay_admin FOREIGN KEY (paid_by) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    } catch (Throwable $e) {
    }
    // Migration: support exchange refund_method and credit in payments
    try {
        $db->exec("ALTER TABLE return_invoices MODIFY COLUMN refund_method ENUM('cash','instapay','bank_transfer','vodafone_cash','customer_credit','exchange') NOT NULL DEFAULT 'cash'");
    } catch (Throwable $e) {
    }
    try {
        $db->exec("ALTER TABLE payments MODIFY COLUMN method ENUM('cash','instapay','bank_transfer','vodafone_cash','salary_deduction','exchange_credit','customer_credit') NOT NULL DEFAULT 'cash'");
    } catch (Throwable $e) {
    }
    // Migration: ضبط توقيت الفواتير وحركات يوم 30 أكتوبر 2026 بعد تطبيق التوقيت الشتوي في مصر (تأخير ساعة)
    try {
        $stmtDst = $db->query("SELECT setting_value FROM app_settings WHERE setting_key = 'dst_winter_time_2026_10_30_adjusted' LIMIT 1");
        $dstAdjusted = $stmtDst ? $stmtDst->fetchColumn() : null;
        if (!$dstAdjusted) {
            $db->exec("UPDATE invoices SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE created_at >= '2026-10-30 00:00:00'");
            $db->exec("UPDATE payments SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE created_at >= '2026-10-30 00:00:00'");
            try { $db->exec("UPDATE offline_sync_invoices SET synced_at = DATE_SUB(synced_at, INTERVAL 1 HOUR) WHERE synced_at >= '2026-10-30 00:00:00'"); } catch (Throwable $ex) {}
            try { $db->exec("UPDATE financial_ledger SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE created_at >= '2026-10-30 00:00:00'"); } catch (Throwable $ex) {}
            try { $db->exec("UPDATE inventory_movements SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE created_at >= '2026-10-30 00:00:00'"); } catch (Throwable $ex) {}
            try { $db->exec("UPDATE manager_collections SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE created_at >= '2026-10-30 00:00:00'"); } catch (Throwable $ex) {}
            try { $db->exec("UPDATE branch_cash_transfers SET created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE created_at >= '2026-10-30 00:00:00'"); } catch (Throwable $ex) {}

            $db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('dst_winter_time_2026_10_30_adjusted', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
        }
    } catch (Throwable $e) {
    }
    foreach ($updates as $sql) {
        try {
            $db->exec($sql);
        } catch (Throwable $e) {
            // Non-fatal schema migration statements should never halt the system
        }
    }
    try {
        $db->exec("UPDATE customers c
            JOIN (
                SELECT customer_id, MIN(location_id) AS location_id
                FROM invoices
                WHERE customer_id IS NOT NULL AND location_id IS NOT NULL
                GROUP BY customer_id
            ) x ON x.customer_id = c.id
            SET c.location_id = x.location_id
            WHERE c.location_id IS NULL");
    } catch (Throwable $e) {
    }
    foreach ([
        "ALTER TABLE customers ADD CONSTRAINT fk_customers_location FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE SET NULL",
        "ALTER TABLE customers ADD CONSTRAINT fk_customers_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL",
    ] as $sql) {
        try {
            $db->exec($sql);
        } catch (Throwable $e) {
        }
    }
    try {
        $count = (int) $db->query('SELECT COUNT(*) FROM target_commission_tiers')->fetchColumn();
        if ($count === 0) {
            $stmt = $db->prepare('INSERT INTO target_commission_tiers (min_sales, max_sales, commission_amount, sort_order, is_active) VALUES (?, ?, ?, ?, 1)');
            $defaults = [
                [5000, 6000, 50],
                [6000, 8000, 100],
                [8000, 9000, 150],
                [9000, null, 200],
            ];
            foreach ($defaults as $idx => $tier) {
                $stmt->execute([$tier[0], $tier[1], $tier[2], $idx + 1]);
            }
        }
    } catch (Throwable $e) {
    }
    try {
        $db->exec("DELETE f1 FROM formula_defaults f1 INNER JOIN formula_defaults f2 ON f1.perfume_family = f2.perfume_family AND COALESCE(f1.quality_grade, '') = COALESCE(f2.quality_grade, '') AND f1.bottle_size_ml = f2.bottle_size_ml WHERE f1.id > f2.id");
        $db->exec("UPDATE formula_defaults SET quality_grade = '' WHERE quality_grade IS NULL");
    } catch (Throwable $e) {
    }
    try {
        $column = $db->query("SHOW COLUMNS FROM formula_defaults LIKE 'default_grams'")->fetch();
        if ($column) {
            $db->exec("DELETE FROM formula_defaults WHERE (perfume_family = 'oriental' AND quality_grade = 'A' AND bottle_size_ml = 50 AND default_grams = 12.000) OR (perfume_family = 'oriental' AND quality_grade = 'A+' AND bottle_size_ml = 50 AND default_grams = 13.000) OR (perfume_family = 'french' AND quality_grade = '' AND bottle_size_ml = 50 AND default_grams = 15.000) OR (perfume_family = 'oriental' AND quality_grade = 'A' AND bottle_size_ml = 100 AND default_grams = 24.000) OR (perfume_family = 'french' AND quality_grade = '' AND bottle_size_ml = 100 AND default_grams = 30.000)");
        }
    } catch (Throwable $e) {
    }
    // Migration: Update formula_defaults table for specific perfume product and price
    try {
        $stmt = $db->query("SHOW COLUMNS FROM formula_defaults LIKE 'perfume_product_id'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE formula_defaults ADD COLUMN perfume_product_id INT NULL AFTER bottle_product_id");
            $db->exec("ALTER TABLE formula_defaults ADD CONSTRAINT fk_formula_perfume FOREIGN KEY (perfume_product_id) REFERENCES products(id) ON DELETE CASCADE");
        }
        $stmt = $db->query("SHOW COLUMNS FROM formula_defaults LIKE 'price'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE formula_defaults ADD COLUMN price DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER default_grams");
        }
        $db->exec("ALTER TABLE formula_defaults MODIFY COLUMN perfume_family VARCHAR(40) NULL");
        $db->exec("ALTER TABLE formula_defaults MODIFY COLUMN quality_grade VARCHAR(10) NULL DEFAULT ''");
        try { $db->exec("ALTER TABLE formula_defaults DROP KEY uq_formula"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE formula_defaults ADD UNIQUE KEY uq_bottle_perfume (bottle_product_id, perfume_product_id)"); } catch (Throwable $e) {}
    } catch (Throwable $e) {
    }
    // Migration: shift_closures — drop unique key to allow multiple shifts per day
    try {
        $stmt = $db->query("SHOW INDEX FROM shift_closures WHERE Key_name = 'uq_shift_user_day'");
        if ($stmt->fetch()) {
            $db->exec("ALTER TABLE shift_closures DROP INDEX uq_shift_user_day");
        }
    } catch (Throwable $e) {}
    // Migration: shift_closures — add shift_start_time column
    try {
        $stmt = $db->query("SHOW COLUMNS FROM shift_closures LIKE 'shift_start_time'");
        if (!$stmt->fetch()) {
            $db->exec("ALTER TABLE shift_closures ADD COLUMN shift_start_time DATETIME NULL AFTER shift_date");
        }
    } catch (Throwable $e) {}
    // Migration: shift_closures — add detailed financial columns
    $shiftClosureColumns = [
        'total_cash_sales'         => "ALTER TABLE shift_closures ADD COLUMN total_cash_sales DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER difference",
        'total_instapay'           => "ALTER TABLE shift_closures ADD COLUMN total_instapay DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_cash_sales",
        'total_vodafone_cash'      => "ALTER TABLE shift_closures ADD COLUMN total_vodafone_cash DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_instapay",
        'total_returns_cash'       => "ALTER TABLE shift_closures ADD COLUMN total_returns_cash DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_vodafone_cash",
        'total_expenses_cash'      => "ALTER TABLE shift_closures ADD COLUMN total_expenses_cash DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_returns_cash",
        'net_cash'                 => "ALTER TABLE shift_closures ADD COLUMN net_cash DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_expenses_cash",
        'total_invoices'           => "ALTER TABLE shift_closures ADD COLUMN total_invoices INT NOT NULL DEFAULT 0 AFTER net_cash",
        'cash_transferred'         => "ALTER TABLE shift_closures ADD COLUMN cash_transferred DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_invoices",
        'cash_transfer_action'     => "ALTER TABLE shift_closures ADD COLUMN cash_transfer_action ENUM('all','partial','none') NOT NULL DEFAULT 'none' AFTER cash_transferred",
        'cash_remaining_in_drawer' => "ALTER TABLE shift_closures ADD COLUMN cash_remaining_in_drawer DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER cash_transfer_action",
        'shift_start_user_id'      => "ALTER TABLE shift_closures ADD COLUMN shift_start_user_id INT NULL AFTER shift_start_time",
    ];
    foreach ($shiftClosureColumns as $colName => $sql) {
        try {
            $stmt = $db->query("SHOW COLUMNS FROM shift_closures LIKE '$colName'");
            if (!$stmt->fetch()) {
                $db->exec($sql);
            }
        } catch (Throwable $e) {}
    }
    try {
        $count = (int) $db->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn();
        if ($count === 0) {
            $roles_by_code = [];
            foreach ($db->query('SELECT id, code FROM roles')->fetchAll() as $r) {
                $roles_by_code[$r['code']] = (int) $r['id'];
            }
            $default_perms = [
                'admin' => [
                    'pos', 'invoices', 'invoices_notes', 'returns',
                    'products_view', 'products_add', 'products_edit', 'products_delete',
                    'recipes_view', 'recipes_add', 'recipes_edit',
                    'inventory_view', 'inventory_adjust', 'inventory_add', 'transfers_supply', 'transfers_branch',
                    'customers_view', 'customers_add', 'customers_edit', 'customers_pay_debt',
                    'users_view', 'users_add', 'users_permissions',
                    'attendance', 'shifts_close', 'shifts_record', 'targets',
                    'expenses_view', 'expenses_add', 'branch_cash_transfers', 'manager_treasury', 'financial_ledger',
                    'suppliers_view', 'suppliers_add',
                    'reports_sales_by_location', 'reports_sales_by_payment', 'reports_sales_by_user',
                    'reports_top_products', 'reports_perfume_usage', 'reports_new_customers',
                    'online_orders', 'backup', 'settings', 'audit'
                ],
                'branch_manager' => [
                    'pos', 'invoices', 'invoices_notes', 'returns',
                    'inventory_view', 'inventory_adjust', 'transfers_supply', 'transfers_branch',
                    'customers_view', 'customers_add', 'customers_edit', 'customers_pay_debt',
                    'attendance', 'shifts_close', 'shifts_record', 'targets', 'online_orders',
                    'reports_sales_by_location', 'reports_sales_by_payment', 'reports_new_customers', 'branch_cash_transfers', 'financial_ledger'
                ],
                'cashier' => [
                    'pos', 'attendance', 'shifts_close', 'invoices'
                ],
                'warehouse_keeper' => [
                    'products_view', 'products_add', 'products_edit', 'products_delete',
                    'inventory_view', 'inventory_adjust', 'inventory_add', 'transfers_supply', 'transfers_branch',
                    'suppliers_view', 'suppliers_add', 'attendance'
                ]
            ];
            $stmt = $db->prepare('INSERT INTO role_permissions (role_id, permission_code) VALUES (?, ?)');
            foreach ($default_perms as $role_code => $perms) {
                if (isset($roles_by_code[$role_code])) {
                    $role_id = $roles_by_code[$role_code];
                    foreach ($perms as $perm) {
                        $stmt->execute([$role_id, $perm]);
                    }
                }
            }
        } else {
            $migrations = [
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'products_view' FROM role_permissions WHERE permission_code = 'products'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'products_add' FROM role_permissions WHERE permission_code = 'products'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'products_edit' FROM role_permissions WHERE permission_code = 'products'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'products_delete' FROM role_permissions WHERE permission_code = 'products'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'recipes_view' FROM role_permissions WHERE permission_code = 'recipes'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'recipes_add' FROM role_permissions WHERE permission_code = 'recipes'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'recipes_edit' FROM role_permissions WHERE permission_code = 'recipes'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'inventory_view' FROM role_permissions WHERE permission_code = 'inventory'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'inventory_adjust' FROM role_permissions WHERE permission_code = 'inventory'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'customers_view' FROM role_permissions WHERE permission_code = 'customers'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'customers_add' FROM role_permissions WHERE permission_code = 'customers'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'customers_edit' FROM role_permissions WHERE permission_code = 'customers'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'customers_pay_debt' FROM role_permissions WHERE permission_code = 'customers'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'users_view' FROM role_permissions WHERE permission_code = 'users'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'users_add' FROM role_permissions WHERE permission_code = 'users'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'users_permissions' FROM role_permissions WHERE permission_code = 'users'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'expenses_view' FROM role_permissions WHERE permission_code = 'expenses'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'expenses_add' FROM role_permissions WHERE permission_code = 'expenses'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'suppliers_view' FROM role_permissions WHERE permission_code = 'suppliers'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'suppliers_add' FROM role_permissions WHERE permission_code = 'suppliers'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'branch_cash_transfers' FROM role_permissions WHERE permission_code IN ('expenses_view', 'reports_sales_by_location')",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT id, 'manager_treasury' FROM roles WHERE code = 'admin'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'financial_ledger' FROM role_permissions WHERE permission_code IN ('expenses_view', 'reports_sales_by_location')",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'audit' FROM role_permissions WHERE permission_code = 'backup'",
                "DELETE FROM role_permissions WHERE permission_code IN ('products', 'recipes', 'inventory', 'customers', 'users', 'expenses', 'suppliers')",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'shifts_close' FROM role_permissions WHERE permission_code = 'shifts'",
                "INSERT IGNORE INTO role_permissions (role_id, permission_code) SELECT role_id, 'shifts_record' FROM role_permissions WHERE permission_code = 'shifts'",
                "DELETE FROM role_permissions WHERE permission_code = 'shifts'"
            ];
            foreach ($migrations as $sql) {
                $db->exec($sql);
            }
        }
    } catch (Throwable $e) {
    }

    // Idempotent Composite & Date Indexes Migration
    $compositeIndexes = [
        ['shift_closures', 'idx_shift_closures_loc_created', '(location_id, created_at)'],
        ['shift_closures', 'idx_shift_closures_created_at', '(created_at)'],
        ['attendance_records', 'idx_att_user_created', '(user_id, created_at, id)'],
        ['attendance_records', 'idx_att_user_action_created', '(user_id, action, created_at)'],
        ['attendance_records', 'idx_att_loc_action_created', '(location_id, action, created_at)'],
        ['attendance_records', 'idx_att_loc_created', '(location_id, created_at)'],
        ['attendance_records', 'idx_att_created_at', '(created_at)'],
        ['invoices', 'idx_invoices_loc_created', '(location_id, created_at)'],
        ['invoices', 'idx_invoices_loc_status_created', '(location_id, status, created_at)'],
        ['invoices', 'idx_invoices_cust_created', '(customer_id, created_at)'],
        ['invoices', 'idx_invoices_cust_loc', '(customer_id, location_id)'],
        ['invoices', 'idx_invoices_user_created', '(user_id, created_at)'],
        ['payments', 'idx_payments_created_at', '(created_at)'],
        ['payments', 'idx_payments_method_created', '(method, created_at)'],
        ['payments', 'idx_payments_inv_type_method', '(invoice_id, payment_type, method)'],
        ['inventory_movements', 'idx_movements_prod_created', '(product_id, created_at, id)'],
        ['inventory_movements', 'idx_movements_loc_created', '(location_id, created_at, id)'],
        ['inventory_movements', 'idx_movements_type_created', '(movement_type, created_at)'],
        ['inventory_movements', 'idx_movements_ref', '(reference_type, reference_id)'],
        ['inventory_balances', 'idx_inv_bal_prod_loc', '(product_id, location_id)'],
        ['invoice_lines', 'idx_inv_lines_inv_type', '(invoice_id, line_type)'],
        ['invoice_lines', 'idx_inv_lines_offer', '(offer_id)'],
        ['invoice_line_components', 'idx_ilc_line_prod', '(invoice_line_id, component_product_id)'],
        ['invoice_line_components', 'idx_ilc_prod_line', '(component_product_id, invoice_line_id)'],
        ['return_invoices', 'idx_returns_method_created', '(refund_method, created_at)'],
        ['return_invoices', 'idx_returns_orig_num', '(original_invoice_id, return_number)'],
        ['expenses', 'idx_expenses_loc_created', '(location_id, created_at)'],
        ['expenses', 'idx_expenses_loc_date', '(location_id, expense_date)'],
        ['customer_debts', 'idx_debts_cust_status', '(customer_id, status)'],
        ['customer_debts', 'idx_debts_status_created', '(status, created_at)'],
        ['customer_debts', 'idx_debts_location', '(location_id)'],
        ['audit_logs', 'idx_audit_created_at', '(created_at, id)'],
        ['audit_logs', 'idx_audit_user_created', '(user_id, created_at)'],
        ['audit_logs', 'idx_audit_action_created', '(action, created_at)'],
        ['customers', 'idx_customers_active_created', '(is_active, created_at)'],
        ['customers', 'idx_customers_active_name', '(is_active, name)'],
        ['customers', 'idx_customers_loc_active_created', '(location_id, is_active, created_at)'],
        ['inventory_transfers', 'idx_transfers_status_created', '(status, created_at)'],
        ['inventory_transfers', 'idx_transfers_date', '(transfer_date)'],
        ['inventory_transfers', 'idx_transfers_from_created', '(from_location_id, created_at)'],
        ['inventory_transfers', 'idx_transfers_to_created', '(to_location_id, created_at)'],
        ['branch_cash_transfers', 'idx_bct_loc_status_method', '(location_id, status, method)'],
        ['branch_cash_transfers', 'idx_bct_created_at', '(created_at)'],
        ['branch_cash_transfers', 'idx_bct_transfer_date', '(transfer_date)'],
        ['financial_ledger', 'idx_fin_ledger_source', '(source_type, source_id)'],
        ['salary_payments', 'idx_sal_pay_month', '(payroll_month)'],
        ['salary_payments', 'idx_sal_pay_loc_paid', '(location_id, paid_at)'],
        ['payroll_adjustments', 'idx_payroll_adj_month', '(adjustment_month)'],
        ['payroll_overrides', 'idx_payroll_ovr_month', '(payroll_month)'],
        ['supplier_invoices', 'idx_sup_inv_date', '(invoice_date)'],
        ['supplier_invoices', 'idx_sup_inv_sup_date', '(supplier_id, invoice_date)'],
        ['wasted_products', 'idx_waste_loc_created', '(location_id, created_at)'],
        ['wasted_products', 'idx_waste_created_at', '(created_at)'],
        ['invoice_shipping', 'idx_shipping_tracking', '(tracking_number)'],
        ['invoice_shipping', 'idx_shipping_phone2', '(phone2)'],
        ['invoices', 'idx_invoices_created_id', '(created_at, id)'],
        ['payments', 'idx_payments_location', '(location_id)'],
    ];
    try {
        $existingIdxStmt = $db->query("SELECT TABLE_NAME, INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()");
        $existingIdx = [];
        foreach ($existingIdxStmt->fetchAll() as $idxRow) {
            $existingIdx[strtolower((string) $idxRow['TABLE_NAME']) . ':' . strtolower((string) $idxRow['INDEX_NAME'])] = true;
        }
        foreach ($compositeIndexes as [$tbl, $idxName, $colsSql]) {
            $key = strtolower($tbl) . ':' . strtolower($idxName);
            if (!isset($existingIdx[$key])) {
                try {
                    $db->exec("ALTER TABLE `{$tbl}` ADD INDEX `{$idxName}` {$colsSql}");
                } catch (Throwable $e) {
                }
            }
        }
    } catch (Throwable $e) {
    }

    // Write migration stamp so subsequent requests skip DDL completely
    $stampDir = dirname(schema_stamp_path());
    if (!is_dir($stampDir)) {
        @mkdir($stampDir, 0755, true);
    }
    @file_put_contents(schema_stamp_path(), SCHEMA_MIGRATION_VERSION);
}

function install_database(): void
{
    $server = pdo(false);
    $server->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = pdo(true);
    $schema = file_get_contents(__DIR__ . '/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('لم يتم العثور على ملف schema.sql');
    }
    foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
        $db->exec($statement);
    }
    ensure_schema_updates(true);
    $roleId = (int) $db->query("SELECT id FROM roles WHERE code = 'admin'")->fetchColumn();
    $exists = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
    $exists->execute(['admin']);
    if ((int) $exists->fetchColumn() === 0) {
        $stmt = $db->prepare('INSERT INTO users (name, username, password_hash, role_id, location_id) VALUES (?, ?, ?, ?, NULL)');
        $stmt->execute(['مدير النظام', 'admin', password_hash('admin123', PASSWORD_DEFAULT), $roleId]);
    }
}

function reset_database(): void
{
    $db = pdo(true);
    $db->beginTransaction();
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $db->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    @unlink(schema_stamp_path());
    install_database();
}
