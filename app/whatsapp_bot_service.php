<?php

declare(strict_types=1);

function wa_bot_normalize_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '0020')) {
        $digits = '0' . substr($digits, 4);
    } elseif (str_starts_with($digits, '20') && strlen($digits) === 12) {
        $digits = '0' . substr($digits, 2);
    } elseif (strlen($digits) === 10 && str_starts_with($digits, '1')) {
        $digits = '0' . $digits;
    }
    return $digits;
}

function wa_bot_parse_whitelist(string $raw): array
{
    $parts = preg_split('/[\r\n,;]+/', $raw) ?: [];
    $out = [];
    foreach ($parts as $p) {
        $norm = wa_bot_normalize_phone(trim($p));
        if ($norm !== '') {
            $out[$norm] = $norm;
        }
    }
    return array_values($out);
}

function wa_bot_ensure_tables(): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;
    $db = pdo();
    $stmts = [
        "CREATE TABLE IF NOT EXISTS whatsapp_bot_catalog (id INT AUTO_INCREMENT PRIMARY KEY, source_type ENUM('product','recipe','custom') NOT NULL DEFAULT 'custom', source_id INT NULL, name VARCHAR(180) NOT NULL, size_label VARCHAR(60) NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0.00, family VARCHAR(40) NOT NULL DEFAULT 'french', gender ENUM('unisex','men','women') NOT NULL DEFAULT 'unisex', mood_season VARCHAR(80) NULL, notes_keywords TEXT NULL, description TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_wa_cat_active (is_active, sort_order)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS whatsapp_bot_pending_orders (id INT AUTO_INCREMENT PRIMARY KEY, order_code VARCHAR(40) UNIQUE NOT NULL, customer_phone VARCHAR(40) NOT NULL, customer_name VARCHAR(160) NOT NULL, extra_phones VARCHAR(160) NULL, address_details TEXT NOT NULL, catalog_item_id INT NULL, item_name VARCHAR(200) NOT NULL, item_size VARCHAR(60) NULL, quantity INT NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00, total_price DECIMAL(12,2) NOT NULL DEFAULT 0.00, notes TEXT NULL, status ENUM('pending','confirmed','preparing','shipped','delivered','cancelled') NOT NULL DEFAULT 'pending', source_channel VARCHAR(40) NOT NULL DEFAULT 'whatsapp_bot', payment_info_sent TEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_wa_order_phone (customer_phone), INDEX idx_wa_order_status (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS whatsapp_bot_handoffs (id INT AUTO_INCREMENT PRIMARY KEY, customer_phone VARCHAR(40) NOT NULL, customer_name VARCHAR(160) NULL, last_message TEXT NULL, status ENUM('open','resolved') NOT NULL DEFAULT 'open', resolved_by INT NULL, resolved_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_wa_handoff_status (status, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($stmts as $sql) {
        try {
            $db->exec($sql);
        } catch (Throwable $e) {
            error_log('[WA-BOT] Table ensure failed: ' . $e->getMessage());
        }
    }
}

function wa_bot_get_setting(string $key, string $default = ''): string
{
    try {
        $stmt = pdo()->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return $val === false ? $default : (string)$val;
    } catch (Throwable $e) {
        return $default;
    }
}

function wa_bot_save_setting(string $key, string $value): void
{
    $stmt = pdo()->prepare(
        'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute([$key, $value]);
}

function wa_bot_ensure_token(): string
{
    $token = trim(wa_bot_get_setting('whatsapp_bot_api_token', ''));
    if ($token === '') {
        $token = bin2hex(random_bytes(20));
        wa_bot_save_setting('whatsapp_bot_api_token', $token);
    }
    return $token;
}

function wa_bot_regenerate_token(): string
{
    $token = bin2hex(random_bytes(20));
    wa_bot_save_setting('whatsapp_bot_api_token', $token);
    return $token;
}

function wa_bot_verify_token(string $provided): bool
{
    $expected = wa_bot_ensure_token();
    return $provided !== '' && hash_equals($expected, trim($provided));
}

function wa_bot_config(): array
{
    $welcomeDefault = "مرحباً 👋 أهلاً بيك في حمزة للعطور!\nمحتاج إيه النهارده؟ اختار من الاختيارات اللي تحت 👇";
    $paymentsDefault = "فودافون كاش: 01000000000\nإنستا باي: 01000000000";
    $whitelistRaw = wa_bot_get_setting('whatsapp_bot_whitelist_phones', '');
    $delay = (int)wa_bot_get_setting('whatsapp_bot_delay_seconds', '30');
    if ($delay < 5) $delay = 5;
    if ($delay > 300) $delay = 300;

    return [
        'enabled' => wa_bot_get_setting('whatsapp_bot_enabled', '0') === '1',
        'test_mode' => wa_bot_get_setting('whatsapp_bot_test_mode', '1') === '1',
        'whitelist_raw' => $whitelistRaw,
        'whitelist_phones' => wa_bot_parse_whitelist($whitelistRaw),
        'delay_seconds' => $delay,
        'typing_enabled' => wa_bot_get_setting('whatsapp_bot_typing_enabled', '1') === '1',
        'welcome_message' => trim(wa_bot_get_setting('whatsapp_bot_welcome_message', $welcomeDefault)) ?: $welcomeDefault,
        'payment_numbers' => trim(wa_bot_get_setting('whatsapp_bot_payment_numbers', $paymentsDefault)) ?: $paymentsDefault,
        'api_token' => wa_bot_ensure_token(),
    ];
}

function wa_bot_save_config(array $data): void
{
    wa_bot_save_setting('whatsapp_bot_enabled', !empty($data['enabled']) ? '1' : '0');
    wa_bot_save_setting('whatsapp_bot_test_mode', !empty($data['test_mode']) ? '1' : '0');
    wa_bot_save_setting('whatsapp_bot_typing_enabled', !empty($data['typing_enabled']) ? '1' : '0');
    $delay = max(5, min(300, (int)($data['delay_seconds'] ?? 30)));
    wa_bot_save_setting('whatsapp_bot_delay_seconds', (string)$delay);
    wa_bot_save_setting('whatsapp_bot_whitelist_phones', trim((string)($data['whitelist_phones'] ?? '')));
    wa_bot_save_setting('whatsapp_bot_welcome_message', trim((string)($data['welcome_message'] ?? '')));
    wa_bot_save_setting('whatsapp_bot_payment_numbers', trim((string)($data['payment_numbers'] ?? '')));
}

function wa_bot_family_labels(): array
{
    return [
        'french' => 'فرنسي ومنعش',
        'oriental' => 'شرقي وعود',
        'niche' => 'نيش وفخم',
        'niche_liter' => 'الترا نيش',
        'unilateral' => 'أحادي / خام',
    ];
}

function wa_bot_gender_labels(): array
{
    return [
        'unisex' => 'يونيسكس (للاتنين)',
        'men' => 'رجالي',
        'women' => 'حريمي',
    ];
}

function wa_bot_status_labels(): array
{
    return [
        'pending' => 'معلق (بانتظار التأكيد)',
        'confirmed' => 'تم التأكيد',
        'preparing' => 'قيد التجهيز',
        'shipped' => 'تم الشحن',
        'delivered' => 'تم التسليم',
        'cancelled' => 'ملغي',
    ];
}

function wa_bot_list_catalog(bool $onlyActive = false): array
{
    wa_bot_ensure_tables();
    $sql = 'SELECT * FROM whatsapp_bot_catalog';
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    $sql .= ' ORDER BY sort_order ASC, id DESC';
    try {
        return pdo()->query($sql)->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('[WA-BOT] list_catalog failed: ' . $e->getMessage());
        return [];
    }
}

function wa_bot_save_catalog_item(array $data): int
{
    wa_bot_ensure_tables();
    $id = (int)($data['id'] ?? 0);
    $sourceType = in_array(($data['source_type'] ?? ''), ['product', 'recipe', 'custom'], true)
        ? (string)$data['source_type']
        : 'custom';
    $sourceId = !empty($data['source_id']) ? (int)$data['source_id'] : null;
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new RuntimeException('اسم المنتج أو التركيبة مطلوب.');
    }
    $sizeLabel = trim((string)($data['size_label'] ?? ''));
    $price = max(0, (float)($data['price'] ?? 0));
    $family = trim((string)($data['family'] ?? 'french')) ?: 'french';
    $gender = in_array(($data['gender'] ?? ''), ['unisex', 'men', 'women'], true)
        ? (string)$data['gender']
        : 'unisex';
    $moodSeason = trim((string)($data['mood_season'] ?? ''));
    $notesKeywords = trim((string)($data['notes_keywords'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $isActive = !isset($data['is_active']) || !empty($data['is_active']) ? 1 : 0;
    $sortOrder = (int)($data['sort_order'] ?? 0);

    if ($id > 0) {
        $stmt = pdo()->prepare(
            'UPDATE whatsapp_bot_catalog
             SET source_type = ?, source_id = ?, name = ?, size_label = ?, price = ?,
                 family = ?, gender = ?, mood_season = ?, notes_keywords = ?, description = ?,
                 is_active = ?, sort_order = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $sourceType, $sourceId, $name, $sizeLabel, $price,
            $family, $gender, $moodSeason, $notesKeywords, $description,
            $isActive, $sortOrder, $id
        ]);
        return $id;
    }

    $stmt = pdo()->prepare(
        'INSERT INTO whatsapp_bot_catalog
         (source_type, source_id, name, size_label, price, family, gender, mood_season, notes_keywords, description, is_active, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $sourceType, $sourceId, $name, $sizeLabel, $price,
        $family, $gender, $moodSeason, $notesKeywords, $description,
        $isActive, $sortOrder
    ]);
    return (int)pdo()->lastInsertId();
}

function wa_bot_toggle_catalog_item(int $id): void
{
    $stmt = pdo()->prepare('UPDATE whatsapp_bot_catalog SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?');
    $stmt->execute([$id]);
}

function wa_bot_delete_catalog_item(int $id): void
{
    $stmt = pdo()->prepare('DELETE FROM whatsapp_bot_catalog WHERE id = ?');
    $stmt->execute([$id]);
}

function wa_bot_recommend(array $prefs): array
{
    $items = wa_bot_list_catalog(true);
    if (!$items) {
        return [];
    }

    $gender = strtolower(trim((string)($prefs['gender'] ?? '')));
    $family = strtolower(trim((string)($prefs['family'] ?? '')));
    $budget = strtolower(trim((string)($prefs['budget'] ?? '')));
    $query = mb_strtolower(trim((string)($prefs['query'] ?? '')));

    $scored = [];
    foreach ($items as $item) {
        $score = 10;
        $iGender = (string)($item['gender'] ?? 'unisex');
        $iFamily = (string)($item['family'] ?? '');
        $iPrice = (float)($item['price'] ?? 0);

        if ($gender !== '' && $gender !== 'any') {
            if ($iGender === $gender) {
                $score += 35;
            } elseif ($iGender === 'unisex') {
                $score += 20;
            } else {
                $score -= 10;
            }
        }

        if ($family !== '' && $family !== 'any') {
            if ($iFamily === $family) {
                $score += 35;
            } elseif ($family === 'niche' && $iFamily === 'niche_liter') {
                $score += 28;
            }
        }

        if ($budget === 'low' && $iPrice > 0 && $iPrice <= 300) {
            $score += 25;
        } elseif ($budget === 'mid' && $iPrice > 300 && $iPrice <= 600) {
            $score += 25;
        } elseif ($budget === 'high' && $iPrice > 600) {
            $score += 25;
        }

        if ($query !== '') {
            $haystack = mb_strtolower(
                ($item['name'] ?? '') . ' ' .
                ($item['notes_keywords'] ?? '') . ' ' .
                ($item['mood_season'] ?? '') . ' ' .
                ($item['description'] ?? '') . ' ' .
                ($item['family'] ?? '') . ' ' .
                ($item['gender'] ?? '')
            );
            $tokens = preg_split('/\s+/u', $query) ?: [];
            foreach ($tokens as $tok) {
                if (mb_strlen($tok) < 2) continue;
                if (mb_strpos($haystack, $tok) !== false) {
                    $score += 18;
                }
            }
            // Arabic scent hints
            $hintMap = [
                'رجالي' => 'men',
                'حريمي' => 'women',
                'ستاتي' => 'women',
                'فرنسي' => 'french',
                'منعش' => 'french',
                'شرقي' => 'oriental',
                'عود' => 'oriental',
                'مسك' => 'oriental',
                'نيش' => 'niche',
                'فخم' => 'niche',
            ];
            foreach ($hintMap as $word => $tag) {
                if (mb_strpos($query, $word) !== false) {
                    if ($iGender === $tag || $iFamily === $tag) {
                        $score += 20;
                    }
                }
            }
        }

        $item['_score'] = $score;
        $scored[] = $item;
    }

    usort($scored, static fn($a, $b) => ($b['_score'] <=> $a['_score']) ?: ((int)$a['sort_order'] <=> (int)$b['sort_order']));
    return array_slice($scored, 0, 5);
}

function wa_bot_create_pending_order(array $data): array
{
    wa_bot_ensure_tables();
    $phone = wa_bot_normalize_phone((string)($data['customer_phone'] ?? ''));
    $name = trim((string)($data['customer_name'] ?? ''));
    $extraPhones = trim((string)($data['extra_phones'] ?? ''));
    $address = trim((string)($data['address_details'] ?? ''));
    $catalogId = !empty($data['catalog_item_id']) ? (int)$data['catalog_item_id'] : null;
    $itemName = trim((string)($data['item_name'] ?? ''));
    $itemSize = trim((string)($data['item_size'] ?? ''));
    $qty = max(1, (int)($data['quantity'] ?? 1));
    $unitPrice = max(0, (float)($data['unit_price'] ?? 0));
    $notes = trim((string)($data['notes'] ?? ''));

    if ($phone === '' || $name === '' || $address === '' || $itemName === '') {
        throw new RuntimeException('بيانات الطلب غير مكتملة (الاسم، الهاتف، العنوان، والمنتج مطلوبة).');
    }

    if ($catalogId) {
        $stmt = pdo()->prepare('SELECT * FROM whatsapp_bot_catalog WHERE id = ? LIMIT 1');
        $stmt->execute([$catalogId]);
        $cat = $stmt->fetch();
        if ($cat) {
            $itemName = (string)$cat['name'];
            if ($itemSize === '') $itemSize = (string)($cat['size_label'] ?? '');
            if ($unitPrice <= 0) $unitPrice = (float)$cat['price'];
        }
    }

    $totalPrice = $unitPrice * $qty;
    $cfg = wa_bot_config();
    $orderCode = 'WA-' . date('ymd') . '-' . random_int(100, 999);

    $stmt = pdo()->prepare(
        'INSERT INTO whatsapp_bot_pending_orders
         (order_code, customer_phone, customer_name, extra_phones, address_details, catalog_item_id, item_name, item_size, quantity, unit_price, total_price, notes, status, payment_info_sent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $orderCode, $phone, $name, $extraPhones, $address,
        $catalogId, $itemName, $itemSize, $qty, $unitPrice, $totalPrice,
        $notes, 'pending', $cfg['payment_numbers']
    ]);

    return [
        'id' => (int)pdo()->lastInsertId(),
        'order_code' => $orderCode,
        'customer_name' => $name,
        'customer_phone' => $phone,
        'extra_phones' => $extraPhones,
        'address_details' => $address,
        'item_name' => $itemName,
        'item_size' => $itemSize,
        'quantity' => $qty,
        'unit_price' => $unitPrice,
        'total_price' => $totalPrice,
        'status' => 'pending',
        'payment_numbers' => $cfg['payment_numbers'],
    ];
}

function wa_bot_list_pending_orders(string $statusFilter = ''): array
{
    wa_bot_ensure_tables();
    $sql = 'SELECT * FROM whatsapp_bot_pending_orders';
    $params = [];
    if ($statusFilter !== '' && array_key_exists($statusFilter, wa_bot_status_labels())) {
        $sql .= ' WHERE status = ?';
        $params[] = $statusFilter;
    }
    $sql .= ' ORDER BY id DESC LIMIT 200';
    try {
        $stmt = pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('[WA-BOT] list_pending_orders failed: ' . $e->getMessage());
        return [];
    }
}

function wa_bot_update_order_status(int $id, string $status): void
{
    if (!array_key_exists($status, wa_bot_status_labels())) {
        throw new RuntimeException('حالة الطلب غير صالحة.');
    }
    $stmt = pdo()->prepare('UPDATE whatsapp_bot_pending_orders SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
}

function wa_bot_delete_order(int $id): void
{
    $stmt = pdo()->prepare('DELETE FROM whatsapp_bot_pending_orders WHERE id = ?');
    $stmt->execute([$id]);
}

function wa_bot_create_handoff(string $phone, string $name = '', string $lastMessage = ''): int
{
    wa_bot_ensure_tables();
    $norm = wa_bot_normalize_phone($phone);
    $stmt = pdo()->prepare(
        'INSERT INTO whatsapp_bot_handoffs (customer_phone, customer_name, last_message, status)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$norm, trim($name), trim($lastMessage), 'open']);
    return (int)pdo()->lastInsertId();
}

function wa_bot_list_handoffs(): array
{
    wa_bot_ensure_tables();
    try {
        return pdo()->query('SELECT * FROM whatsapp_bot_handoffs ORDER BY status ASC, id DESC LIMIT 100')->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('[WA-BOT] list_handoffs failed: ' . $e->getMessage());
        return [];
    }
}

function wa_bot_resolve_handoff(int $id, int $userId): void
{
    $stmt = pdo()->prepare('UPDATE whatsapp_bot_handoffs SET status = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ?');
    $stmt->execute(['resolved', $userId, $id]);
}

function wa_bot_track_by_phone(string $phone): array
{
    wa_bot_ensure_tables();
    $norm = wa_bot_normalize_phone($phone);
    if ($norm === '') {
        return ['pending_orders' => [], 'shipping_orders' => []];
    }
    $tail = strlen($norm) >= 10 ? substr($norm, -10) : $norm;
    $like = '%' . $tail . '%';

    $statusLabels = wa_bot_status_labels();
    $pendingStmt = pdo()->prepare(
        'SELECT id, order_code, customer_name, item_name, item_size, quantity, total_price, status, created_at
         FROM whatsapp_bot_pending_orders
         WHERE customer_phone LIKE ? OR extra_phones LIKE ?
         ORDER BY id DESC LIMIT 5'
    );
    $pendingStmt->execute([$like, $like]);
    $pendingOrders = [];
    foreach ($pendingStmt->fetchAll() ?: [] as $row) {
        $row['status_label'] = $statusLabels[$row['status']] ?? $row['status'];
        $pendingOrders[] = $row;
    }

    $shippingLabels = [
        'preparing' => 'قيد التجهيز',
        'shipped' => 'تم الشحن',
        'delivered' => 'تم التسليم',
        'returned' => 'مرتجع',
        'cancelled' => 'ملغي',
    ];
    $shippingOrders = [];
    try {
        $shipStmt = pdo()->prepare(
            'SELECT s.invoice_id, i.invoice_number, i.total_amount, s.recipient_name, s.shipping_status, s.tracking_number, s.created_at
             FROM invoice_shipping s
             LEFT JOIN invoices i ON i.id = s.invoice_id
             WHERE s.phone LIKE ? OR s.phone2 LIKE ?
             ORDER BY s.id DESC LIMIT 5'
        );
        $shipStmt->execute([$like, $like]);
        foreach ($shipStmt->fetchAll() ?: [] as $row) {
            $row['status_label'] = $shippingLabels[$row['shipping_status']] ?? $row['shipping_status'];
            $shippingOrders[] = $row;
        }
    } catch (Throwable $e) {
    }

    return [
        'phone' => $norm,
        'pending_orders' => $pendingOrders,
        'shipping_orders' => $shippingOrders,
    ];
}
