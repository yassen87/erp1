<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/services.php';
require_once __DIR__ . '/navigation.php';

function handle_ajax_requests(string $route): void
{
    // ===== CORS for Desktop POS Sync APIs =====
    if (in_array($route, ['api_sync_ping', 'api_sync_login', 'api_sync_pull', 'api_sync_push'], true)) {
        require_once __DIR__ . '/sync.php';
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Accept, X-Sync-Token');
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    // ===== Offline Sync APIs =====
    if ($route === 'api_sync_ping') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'     => true,
            'server_time' => date('Y-m-d H:i:s'),
            'app_name'    => APP_NAME,
            'status'      => 'online'
        ]);
        exit;
    }

    if ($route === 'api_sync_login') {
        header('Content-Type: application/json; charset=utf-8');
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: $_POST;
        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');

        if (!$username || !$password) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'اسم المستخدم وكلمة المرور مطلوبان']);
            exit;
        }

        $stmt = pdo()->prepare('SELECT u.*, r.code AS role_code, r.name AS role_name, l.name AS location_name 
                                FROM users u 
                                JOIN roles r ON r.id = u.role_id 
                                LEFT JOIN locations l ON l.id = u.location_id 
                                WHERE u.username = ? AND u.is_active = 1 LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'بيانات الدخول غير صحيحة']);
            exit;
        }

        $token = generate_sync_token($user);
        $_SESSION['user_id'] = (int)$user['id'];

        echo json_encode([
            'success' => true,
            'token'   => $token,
            'user'    => [
                'id'            => (int)$user['id'],
                'name'          => $user['name'],
                'username'      => $user['username'],
                'role_code'     => $user['role_code'],
                'location_id'   => $user['location_id'] ? (int)$user['location_id'] : null,
                'location_name' => $user['location_name'] ?? null,
            ],
            'server_time' => date('Y-m-d H:i:s'),
        ]);
        exit;
    }

    if ($route === 'api_sync_pull') {
        header('Content-Type: application/json; charset=utf-8');
        $user = resolve_api_user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'غير مصرح - يرجى تسجيل الدخول أولاً']);
            exit;
        }

        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $locationId = (int)($_GET['location_id'] ?? $_POST['location_id'] ?? ($user['location_id'] ?? 0));
        if ($locationId <= 0) {
            $locations = sale_locations();
            $locationId = (int)($locations[0]['id'] ?? 1);
        }

        try {
            $data = get_sync_pull_data($locationId);
            echo json_encode($data, JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_sync_push') {
        header('Content-Type: application/json; charset=utf-8');
        $user = resolve_api_user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'غير مصرح - يرجى تسجيل الدخول']);
            exit;
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: $_POST;

        $customers = (isset($data['customers']) && is_array($data['customers'])) ? $data['customers'] : [];
        $invoices  = (isset($data['invoices']) && is_array($data['invoices'])) ? $data['invoices'] : [];
        if (empty($customers) && empty($invoices)) {
            echo json_encode(['success' => true, 'synced_count' => 0, 'customers_synced_count' => 0, 'results' => [], 'customer_results' => [], 'message' => 'لا توجد بيانات للمزامنة'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $defaultLocationId = (int)($data['location_id'] ?? ($user['location_id'] ?? 0));
        if ($defaultLocationId <= 0) {
            $locations = sale_locations();
            $defaultLocationId = (int)($locations[0]['id'] ?? 1);
        }

        try {
            $custSync = $customers ? process_pushed_offline_customers($customers, $user, $defaultLocationId) : ['synced_count' => 0, 'results' => []];
            $invSync  = $invoices ? process_pushed_offline_invoices($invoices, $user, $defaultLocationId) : ['success' => true, 'synced_count' => 0, 'errors_count' => 0, 'results' => []];
            $invSync['customer_results'] = $custSync['results'];
            $invSync['customers_synced_count'] = $custSync['synced_count'];
            echo json_encode($invSync, JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // Handle AJAX requests
    if ($route === 'pos_products') {
        require_login();
        if (!has_permission('pos')) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'غير مصرح']);
            exit;
        }
        
        $locationId = (int) ($_GET['location_id'] ?? 0);
        if ($locationId <= 0) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'الفرع مطلوب']);
            exit;
        }
        
        // Check if user can access this location
        $userLocationId = current_user_location_id();
        if ($userLocationId !== null && $userLocationId !== $locationId) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'غير مصرح للوصول لهذا الفرع']);
            exit;
        }
        
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $allProducts = all_products_with_stock($locationId, null, true);
        // Filter: show only products with type != recipe
        $products = array_filter($allProducts, fn($p) => $p['type'] !== 'recipe');
        $recipes = saved_recipes();
        $offers = active_offers_for_pos($locationId);
        
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'products' => array_values($products),
            'recipes' => array_values($recipes),
            'offers' => array_values($offers),
        ]);
        exit;
    }

    if ($route === 'api_customer_invoices') {
        require_login();
        if (!has_permission('pos') && !has_permission('invoices_view')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'غير مصرح']);
            exit;
        }

        $customerId = (int) ($_GET['customer_id'] ?? $_POST['customer_id'] ?? 0);
        $locationId = (int) ($_GET['location_id'] ?? $_POST['location_id'] ?? 0);
        $search = trim((string) ($_GET['search'] ?? $_POST['search'] ?? ''));

        if ($customerId <= 0 && $search === '') {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'العميل أو نص البحث مطلوب']);
            exit;
        }

        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $invoices = customer_recent_invoices_for_pos($customerId > 0 ? $customerId : null, $locationId > 0 ? $locationId : null, 25, $search !== '' ? $search : null);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'invoices' => $invoices,
        ]);
        exit;
    }

    if ($route === 'api_toggle_customer_todo') {
        require_login();
        if (!has_permission('customers_view')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'غير مصرح']);
            exit;
        }

        $user = current_user();
        $customerId = (int) ($_POST['customer_id'] ?? $_GET['customer_id'] ?? 0);
        $status = isset($_POST['status']) && $_POST['status'] !== '' ? trim((string)$_POST['status']) : null;
        $notes = isset($_POST['notes']) ? trim((string)$_POST['notes']) : null;

        if ($customerId <= 0) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'معرف العميل غير صالح']);
            exit;
        }

        try {
            $result = toggle_customer_followup($customerId, $status, $notes, (int)$user['id']);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'data' => $result]);
        } catch (Throwable $e) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_log_customer_call') {
        require_login();
        if (!has_permission('customers_view')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'غير مصرح']);
            exit;
        }

        $user = current_user();
        $customerId = (int) ($_POST['customer_id'] ?? $_GET['customer_id'] ?? 0);
        $outcome = trim((string)($_POST['outcome'] ?? 'answered_agreed'));
        $notes = isset($_POST['notes']) ? trim((string)$_POST['notes']) : null;
        $duration = (int)($_POST['duration'] ?? 0);

        if ($customerId <= 0) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'معرف العميل غير صالح']);
            exit;
        }

        try {
            $result = log_customer_call_outcome($customerId, $outcome, $notes, (int)$user['id'], $duration);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'data' => $result]);
        } catch (Throwable $e) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_get_off_orders') {
        require_login();
        header('Content-Type: application/json; charset=utf-8');
        try {
            $user = current_user();
            $loc = isset($user['location_id']) ? $user['location_id'] : 0;
            $locationId = (int)($_GET['location_id'] ?? $loc);
            
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            $formulas = get_off_order_formulas($locationId);
            $formulaIds = array_map(static fn($row) => (int)$row['id'], $formulas);
            $compMap = invoice_components_by_lines($formulaIds);
            foreach ($formulas as &$f) {
                $f['components'] = $compMap[(int)$f['id']] ?? [];
            }
            unset($f);
            
            echo json_encode(['success' => true, 'formulas' => $formulas]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_products_quick_add' && has_permission('products_add')) {
        require_login();
        header('Content-Type: application/json; charset=utf-8');
        try {
            $json = file_get_contents('php://input');
            $data = json_decode($json, true);
            if (!$data) $data = [];
            if (empty($data['products']) || !is_array($data['products'])) {
                throw new Exception('لا توجد منتجات للإضافة');
            }

            $db = pdo();
            $db->beginTransaction();
            foreach ($data['products'] as $p) {
                $type = (string)($p['type'] ?? '');
                $name = trim((string)($p['name'] ?? ''));
                if (!$name || !$type) continue;
                
                $minStock = (float)($p['min_stock'] ?? 0);
                
                if ($type === 'bottle' || $type === 'fixed') {
                    $size = (float)($p['size'] ?? 0);
                    $salePrice = (float)($p['sale_price'] ?? 0);
                    $costPrice = (float)($p['cost_price'] ?? 0);
                    $barcode = trim((string)($p['barcode'] ?? ''));
                    
                    if (!$barcode) {
                        $barcode = generate_unique_ean13($db);
                    }
                    
                    $fullName = $name;
                    if ($size > 0 && $type === 'bottle') $fullName .= " ($size ml)";
                    if ($size > 0 && $type === 'fixed') $fullName .= " ($size)";

                    $stmt = $db->prepare('INSERT INTO products (name, type, unit, min_stock, sale_price, cost_price, barcode) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([
                        $fullName,
                        $type,
                        'unit',
                        $minStock,
                        $salePrice,
                        $costPrice > 0 ? $costPrice : null,
                        $barcode
                    ]);
                    $productId = (int)$db->lastInsertId();
                    
                    save_product_details($db, $productId, $type, ['size_ml' => $size > 0 ? $size : null]);
                } else if ($type === 'perfume_gram') {
                    $quota = trim((string)($p['quota'] ?? ''));
                    $salePrice = (float)($p['sale_price'] ?? 0); 
                    $costPrice = (float)($p['cost_price'] ?? 0);
                    $pricePerGram = (float)($p['price_per_gram'] ?? 0);
                    $family = trim((string)($p['family'] ?? ''));
                    $quality = trim((string)($p['quality'] ?? ''));
                    
                    $fullName = $name;
                    if ($quota !== '') $fullName .= " - $quota";
                    
                    $barcode = generate_unique_ean13($db);
                    
                    $stmt = $db->prepare('INSERT INTO products (name, type, unit, min_stock, sale_price, cost_price, barcode, sku) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([
                        $fullName,
                        $type,
                        'gram',
                        $minStock,
                        $pricePerGram, 
                        $costPrice > 0 ? $costPrice : null,
                        $barcode,
                        $quota !== '' ? $quota : null
                    ]);
                    $productId = (int)$db->lastInsertId();
                    
                    save_product_details($db, $productId, $type, [
                        'perfume_family' => $family ?: null,
                        'quality_grade' => $quality ?: null,
                        'price_per_gram' => $pricePerGram
                    ]);
                }
            }
            $user = current_user();
            log_audit($user ? (int)$user['id'] : null, 'create', 'product', null, 'إضافة سريعة متعددة (' . count($data['products']) . ')');
            $db->commit();
            
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_pos_return') {
        require_login();
        if (!has_permission('pos') && !has_permission('manage_returns')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'غير مصرح بعمل مرتجع']);
            exit;
        }

        $json = file_get_contents('php://input');
        $data = json_decode($json, true) ?? $_POST;

        $invoiceId = (int) ($data['invoice_id'] ?? 0);
        $refundMethod = (string) ($data['refund_method'] ?? 'cash');
        $refundPaid = isset($data['refund_paid']) ? (float) $data['refund_paid'] : -1.0;
        $reason = trim((string) ($data['reason'] ?? 'مرتجع مباشر من الكاشير'));
        $linesInput = $data['lines'] ?? [];

        if ($invoiceId <= 0 || empty($linesInput)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'بيانات المرتجع غير مكتملة']);
            exit;
        }

        $lineIds = [];
        $returnedQuantities = [];
        foreach ($linesInput as $l) {
            $lId = (int) ($l['line_id'] ?? 0);
            $qty = (float) ($l['quantity'] ?? 0);
            if ($lId > 0 && $qty > 0) {
                $lineIds[] = $lId;
                $returnedQuantities[$lId] = $qty;
            }
        }

        if (empty($lineIds)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'لم يتم تحديد أصناف صالحة للإرجاع']);
            exit;
        }

        try {
            $user = current_user();
            create_return_selected_lines($invoiceId, $lineIds, $returnedQuantities, $refundMethod, $reason, (int) $user['id'], $refundPaid);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => true,
                'message' => 'تم تسجيل المرتجع واستعادة المخزون بنجاح',
            ]);
        } catch (Throwable $e) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
        exit;
    }
    
    if ($route === 'api_whatsapp') {
        require_login();
        
        $json = file_get_contents('php://input');
        $data = json_decode($json, true);
        
        if (!$data || empty($data['phone']) || empty($data['message'])) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'بيانات ناقصة']);
            exit;
        }

        $sent = send_whatsapp_message((string)$data['phone'], (string)$data['message']);
        header('Content-Type: application/json; charset=utf-8');
        if ($sent) {
            echo json_encode(['success' => true, 'message' => 'تم إرسال الرسالة بنجاح']);
        } else {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'تعذر الاتصال بمحرك الواتساب، يرجى التأكد من تشغيل الخدمة']);
        }
        exit;
    }

    if (str_starts_with($route, 'api_wa_bot_')) {
        header('Content-Type: application/json; charset=utf-8');
        $providedToken = (string)($_GET['token'] ?? $_SERVER['HTTP_X_WA_BOT_TOKEN'] ?? '');
        if (!wa_bot_verify_token($providedToken)) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Unauthorized token']);
            exit;
        }
        try {
            if ($route === 'api_wa_bot_config') {
                $cfg = wa_bot_config();
                unset($cfg['api_token']);
                echo json_encode(['success' => true, 'config' => $cfg]);
                exit;
            }
            if ($route === 'api_wa_bot_catalog') {
                echo json_encode(['success' => true, 'items' => wa_bot_list_catalog(true)]);
                exit;
            }
            if ($route === 'api_wa_bot_recommend') {
                $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
                $recs = wa_bot_recommend($body);
                echo json_encode(['success' => true, 'items' => $recs]);
                exit;
            }
            if ($route === 'api_wa_bot_track') {
                $phone = (string)($_GET['phone'] ?? '');
                echo json_encode(['success' => true, 'data' => wa_bot_track_by_phone($phone)]);
                exit;
            }
            if ($route === 'api_wa_bot_create_order') {
                $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
                $order = wa_bot_create_pending_order($body);
                echo json_encode(['success' => true, 'order' => $order]);
                exit;
            }
            if ($route === 'api_wa_bot_handoff') {
                $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
                $id = wa_bot_create_handoff(
                    (string)($body['phone'] ?? ''),
                    (string)($body['name'] ?? ''),
                    (string)($body['last_message'] ?? '')
                );
                echo json_encode(['success' => true, 'id' => $id]);
                exit;
            }
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Unknown bot endpoint']);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_shipping_scan') {
        require_login();
        header('Content-Type: application/json; charset=utf-8');
        $barcode = trim((string)($_GET['barcode'] ?? $_POST['barcode'] ?? ''));
        if ($barcode === '') {
            echo json_encode(['success' => false, 'message' => 'الرجاء إدخال أو مسح الباركود']);
            exit;
        }
        $order = find_shipping_order_by_barcode($barcode);
        if (!$order) {
            echo json_encode(['success' => false, 'message' => 'لم يتم العثور على أوردر أو بوليصة مطابقة لهذا الباركود (' . $barcode . ')']);
            exit;
        }
        echo json_encode(['success' => true, 'order' => $order]);
        exit;
    }

    if ($route === 'api_shipping_update_status') {
        require_login();
        header('Content-Type: application/json; charset=utf-8');
        $user = current_user();
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: $_POST;

        $invoiceId = (int)($data['invoice_id'] ?? 0);
        $status = trim((string)($data['status'] ?? ''));
        $notes = isset($data['notes']) ? trim((string)$data['notes']) : null;

        if ($invoiceId <= 0 || $status === '') {
            echo json_encode(['success' => false, 'message' => 'بيانات ناقصة']);
            exit;
        }

        $ok = update_shipping_order_status($invoiceId, $status, $notes, $user ? (int)$user['id'] : null);
        if ($ok) {
            echo json_encode(['success' => true, 'message' => 'تم تحديث حالة الأوردر والشحن بنجاح']);
        } else {
            echo json_encode(['success' => false, 'message' => 'تعذر تحديث الحالة، تأكد من صحة البيانات']);
        }
        exit;
    }

    if ($route === 'test_admin_alert_whatsapp') {
        $user = require_login();
        if (($user['role_code'] ?? '') !== 'admin') {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'غير مصرح لغير المسؤولين (Admin)']);
            exit;
        }

        $phone = trim((string)($_GET['phone'] ?? post_string('phone', setting_value('admin_login_alert_phone', ''))));
        if (empty($phone)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'الرجاء إدخال رقم الهاتف أولاً']);
            exit;
        }

        $shopName = setting_value('shop_name', 'حمزة للعطور');
        $dateTime = date('Y-m-d h:i A');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $msg = "🔔 *رسالة تجريبية: اختبار تنبيهات دخول الأدمن*\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "✅ تم تفعيل خدمة التنبيهات الأمنية بنجاح على هذا الرقم!\n";
        $msg .= "🏪 *الموقع / النظام:* {$shopName}\n";
        $msg .= "👤 *حساب الأدمن:* {$user['name']} (@{$user['username']})\n";
        $msg .= "⏰ *توقيت الإرسال:* {$dateTime}\n";
        $msg .= "🌐 *عنوان IP:* {$ip}\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "ستصلك رسالة مماثلة فوراً على هذا الرقم في كل مرة يتم فيها تسجيل الدخول بحساب الأدمن لتأمين النظام. 🔒";

        $sent = send_whatsapp_message($phone, $msg, true, 8);
        header('Content-Type: application/json; charset=utf-8');
        if ($sent) {
            echo json_encode(['success' => true, 'message' => '✅ تم إرسال رسالة التنبيه التجريبية بنجاح إلى هاتفك عبر الواتساب!']);
        } else {
            echo json_encode(['success' => false, 'error' => 'تعذر الإرسال. تأكد من أن خدمة الواتساب متصلة والرقم صحيح ومسجل عليه حساب واتساب.']);
        }
        exit;
    }

    if ($route === 'send_invoice_whatsapp') {
        require_login();
        $invoiceId = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
        $result = send_invoice_whatsapp($invoiceId);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    if ($route === 'send_birthday_whatsapp') {
        require_login();
        $force = !empty($_GET['force']) || !empty($_POST['force']);
        $result = process_daily_birthday_whatsapp($force);
        header('Content-Type: application/json');
        echo json_encode(array_merge(['success' => true], $result));
        exit;
    }

    if ($route === 'api_save_debt_whatsapp_settings') {
        $user = require_login();
        header('Content-Type: application/json; charset=utf-8');
        if (!has_permission('customers_view')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'غير مصرح لك بتعديل إعدادات رسائل الديون.']);
            exit;
        }
        $data = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
        $csrf = (string) ($data['csrf'] ?? '');
        if ($csrf === '' || !hash_equals(csrf_token(), $csrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'رمز الحماية (CSRF) غير صالح. أعد تحميل الصفحة.']);
            exit;
        }
        try {
            save_debt_whatsapp_settings(
                (float) ($data['min_amount'] ?? 20),
                (string) ($data['message'] ?? ''),
                !empty($data['auto_send']),
                (int) ($user['id'] ?? 0)
            );
            echo json_encode(['success' => true, 'message' => 'تم حفظ إعدادات ورسالة واتساب الديون بنجاح.']);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($route === 'api_send_debt_whatsapp') {
        require_login();
        header('Content-Type: application/json; charset=utf-8');
        if (!has_permission('customers_view')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'غير مصرح لك بإرسال رسائل الديون.']);
            exit;
        }
        $data = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
        $csrf = (string) ($data['csrf'] ?? '');
        if ($csrf === '' || !hash_equals(csrf_token(), $csrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'رمز الحماية (CSRF) غير صالح. أعد تحميل الصفحة.']);
            exit;
        }
        $customerId = (int) ($data['customer_id'] ?? 0);
        $debtId = (int) ($data['debt_id'] ?? 0);
        $customMsg = trim((string) ($data['message'] ?? ''));
        if ($customerId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'معرف العميل غير صالح.']);
            exit;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $result = send_customer_debt_whatsapp($customerId, $debtId > 0 ? $debtId : null, $customMsg !== '' ? $customMsg : null);
        echo json_encode($result);
        exit;
    }

    if ($route === 'test_admin_alert_whatsapp') {
        $currentUser = require_login();
        if (($currentUser['role_code'] ?? '') !== 'admin') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'هذا الإجراء متاح فقط للأدمن.']);
            exit;
        }
        $targetPhone = trim((string)($_GET['phone'] ?? $_POST['phone'] ?? ''));
        if (empty($targetPhone)) {
            $targetPhone = trim((string)setting_value('admin_login_alert_phone', ''));
        }
        if (empty($targetPhone) && !empty($currentUser['phone'])) {
            $targetPhone = trim((string)$currentUser['phone']);
        }
        if (empty($targetPhone)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'يرجى كتابة رقم هاتفك في الخانة المخصصة للتجربة أو حفظه في الإعدادات.']);
            exit;
        }

        $shopName = setting_value('shop_name', 'حمزة للعطور');
        $dateTime = date('Y-m-d h:i A');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $name = !empty($currentUser['name']) ? $currentUser['name'] : $currentUser['username'];
        $username = $currentUser['username'];

        $msg = "🧪 *رسالة اختبار: تنبيه أمان تسجيل دخول الأدمن*\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🏪 *الموقع / النظام:* {$shopName}\n";
        $msg .= "👤 *حساب الأدمن:* {$name} (@{$username})\n";
        $msg .= "⏰ *توقيت الإرسال التجريبي:* {$dateTime}\n";
        $msg .= "🌐 *عنوان IP:* {$ip}\n";
        $msg .= "📱 *الرقم المستلم:* {$targetPhone}\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "✅ تم إرسال هذه الرسالة بنجاح للتأكد من تفعيل تنبيهات دخول الأدمن على هاتفك!";

        $ok = send_whatsapp_message($targetPhone, $msg, true, 8);
        header('Content-Type: application/json; charset=utf-8');
        if ($ok) {
            echo json_encode(['success' => true, 'phone' => $targetPhone, 'message' => 'تم إرسال رسالة الاختبار بنجاح إلى هاتفك!']);
        } else {
            echo json_encode(['success' => false, 'error' => 'تعذر إرسال الرسالة عبر خدمة الواتساب. تأكد من تشغيل خدمة الواتساب وصحة الرقم بالصيغة الدولية (مثال: 01012345678 أو 201012345678).']);
        }
        exit;
    }

    if ($route === 'transfer_branch_products') {
        require_login();
        if (!has_permission('transfers') && !has_permission('transfers_branch') && !has_permission('transfers_supply')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'غير مصرح لك بإدارة التحويلات.']);
            exit;
        }
        $locationId = (int) ($_GET['location_id'] ?? 0);
        if ($locationId <= 0) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'معرف الفرع مطلوب.']);
            exit;
        }

        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $allProducts = all_products_with_stock($locationId, null, false);
        $products = array_values(array_filter($allProducts, fn($p) => $p['type'] !== 'recipe'));
        $recipes = saved_recipes();
        $recipeIds = array_map(static fn($row) => (int)$row['id'], $recipes);
        $recipeCompMap = recipe_components_map($recipeIds);
        foreach ($recipes as &$r) {
            $r['components'] = $recipeCompMap[(int)$r['id']] ?? [];
        }
        unset($r);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'products' => $products,
            'recipes' => $recipes
        ]);
        exit;
    }

    if ($route === 'api_latest_update') {
        header('Content-Type: application/json; charset=utf-8');
        $latest = get_latest_system_update();
        if ($latest) {
            echo json_encode([
                'success' => true,
                'has_update' => true,
                'update' => [
                    'id' => (int)$latest['id'],
                    'title' => $latest['title'],
                    'version' => $latest['version'] ?? '',
                    'content' => $latest['content'],
                    'urgency' => $latest['urgency'],
                    'created_at' => $latest['created_at'],
                    'formatted_date' => format_datetime($latest['created_at']),
                ]
            ]);
        } else {
            echo json_encode([
                'success' => true,
                'has_update' => false,
                'update' => null
            ]);
        }
        exit;
    }

    if ($route === 'cron_birthdays') {
        $result = process_daily_birthday_whatsapp(false);
        header('Content-Type: application/json');
        echo json_encode(array_merge(['success' => true], $result));
        exit;
    }

    if ($route === 'process_survey_queue') {
        $result = process_survey_queue(50);
        header('Content-Type: application/json');
        echo json_encode(array_merge(['success' => true], $result));
        exit;
    }
    
    if ($route === 'barcode_lookup') {
        require_login();
        if (!has_permission('pos')) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false]);
            exit;
        }
        
        $barcode = trim((string) ($_GET['barcode'] ?? $_POST['barcode'] ?? ''));
        $locationId = (int) ($_GET['location_id'] ?? $_POST['location_id'] ?? ($_SESSION['pos_location_id'] ?? 0) ?: (current_user_location_id() ?? 0));
        
        if (!$barcode) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'بيانات ناقصة']);
            exit;
        }
        
        // Check if user can access this location
        $userLocationId = current_user_location_id();
        if ($userLocationId !== null && $locationId > 0 && $userLocationId !== $locationId && !has_permission('pos') && !has_permission('admin')) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'غير مصرح']);
            exit;
        }
        
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        // Find product by barcode
        $db = pdo();
        $stmt = $db->prepare('SELECT * FROM products WHERE barcode = ? OR sku = ? LIMIT 1');
        $stmt->execute([$barcode, $barcode]);
        $product = $stmt->fetch();
        
        if (!$product) {
            // Check if it is an offer barcode
            $stmtOffer = $db->prepare('SELECT * FROM offers WHERE barcode = ? AND is_active = 1 AND start_date <= CURDATE() AND end_date >= CURDATE() LIMIT 1');
            $stmtOffer->execute([$barcode]);
            $offerRow = $stmtOffer->fetch();
            if ($offerRow) {
                $offer = find_offer_with_items((int)$offerRow['id']);
                header('Content-Type: application/json');
                echo json_encode([
                    'status' => 'success',
                    'kind'   => 'offer',
                    'offer'  => $offer,
                ]);
                exit;
            }

            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'المنتج أو العرض غير موجود']);
            exit;
        }
        
        // Get stock for this location
        $stockStmt = $db->prepare('SELECT COALESCE(ib.quantity, 0) as branch_stock, CASE WHEN ib.id IS NOT NULL THEN 1 ELSE 0 END AS stock_initialized
                                   FROM products p
                                   LEFT JOIN inventory_balances ib ON ib.product_id = p.id AND ib.location_id = ?
                                   WHERE p.id = ?');
        $stockStmt->execute([$locationId, $product['id']]);
        $stockData = $stockStmt->fetch();
        
        // If product is not initialized in this branch, still return it with a warning flag
        // (same behavior as the product dropdown in POS which shows uninitialized products)
        $product['branch_stock'] = $stockData ? $stockData['branch_stock'] : 0;
        $product['stock_initialized'] = $stockData ? $stockData['stock_initialized'] : 0;
        
        header('Content-Type: application/json');
        echo json_encode([
            'status'            => 'success',
            'product'           => [
                'id'                => $product['id'],
                'name'              => $product['name'],
                'type'              => $product['type'],
                'sale_price'        => $product['sale_price'],
                'branch_stock'      => $product['branch_stock'],
                'stock_initialized' => $product['stock_initialized'],
            ]
        ]);
        exit;
    }

    if ($route === 'get_stock') {
        require_login();
        $productId = (int) ($_GET['product_id'] ?? 0);
        $locationId = (int) ($_GET['location_id'] ?? current_user_location_id() ?? 0);
        
        if ($productId <= 0 || $locationId <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'stock' => 0]);
            exit;
        }
        
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $db = pdo();
        $stmt = $db->prepare('SELECT quantity FROM inventory_balances WHERE product_id = ? AND location_id = ?');
        $stmt->execute([$productId, $locationId]);
        $stock = (float) ($stmt->fetchColumn() ?: 0);
        
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'stock' => $stock]);
        exit;
    }

    // AJAX: البحث عن أسماء المنتجات لعرض الـ autocomplete
    if ($route === 'product_name_search') {
        require_login();
        $q = trim((string) ($_GET['q'] ?? ''));
        if (strlen($q) < 2) {
            header('Content-Type: application/json');
            echo json_encode(['results' => []]);
            exit;
        }
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $typeLabels = product_type_labels();
        $stmt = pdo()->prepare(
            "SELECT DISTINCT p.name, p.type FROM products p
             WHERE p.is_active = 1 AND p.name LIKE ?
             ORDER BY p.name ASC LIMIT 15"
        );
        $stmt->execute(['%' . $q . '%']);
        $rows = $stmt->fetchAll();
        $results = array_map(fn($r) => [
            'name'       => $r['name'],
            'type_label' => $typeLabels[$r['type']] ?? $r['type'],
        ], $rows);
        header('Content-Type: application/json');
        echo json_encode(['results' => $results]);
        exit;
    }
}

function handle_download(string $route): void
{
    if ($route === 'invoices' && !empty($_GET['export'])) {
        require_login();
        if (!has_permission('invoices')) {
            http_response_code(403);
            exit('غير مصرح');
        }
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        $today = date('Y-m-d');
        $filters = [
            'q'              => trim((string) ($_GET['q'] ?? '')),
            'location_id'    => trim((string) ($_GET['location_id'] ?? '')),
            'user_id'        => trim((string) ($_GET['user_id'] ?? '')),
            'customer_id'    => trim((string) ($_GET['customer_id'] ?? '')),
            'payment_method' => trim((string) ($_GET['payment_method'] ?? '')),
            'min_total'      => trim((string) ($_GET['min_total'] ?? '')),
            'start_date'     => isset($_GET['start_date']) ? trim((string) $_GET['start_date']) : $today,
            'end_date'       => isset($_GET['end_date']) ? trim((string) $_GET['end_date']) : $today,
            'no_limit'       => true,
        ];
        $rows = search_invoices($filters);
        $exportType = (string) $_GET['export'];
        if ($exportType === 'excel') {
            output_invoices_excel($rows);
        } elseif ($exportType === 'pdf') {
            output_invoices_pdf_view($rows, $filters);
        }
    }

    if ($route === 'reports' && !empty($_GET['export'])) {
        require_login();
        $exportType = (string) $_GET['export'];
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        if (in_array($exportType, ['monthly_excel', 'monthly_pdf'], true)) {
            require_once __DIR__ . '/monthly_report_export.php';
            $canAnyReport = has_permission('reports_sales_by_location')
                || has_permission('reports_sales_by_payment')
                || has_permission('reports_sales_by_user')
                || has_permission('reports_top_products')
                || has_permission('reports_perfume_usage')
                || has_permission('reports_new_customers');
            if (!$canAnyReport) {
                http_response_code(403);
                exit('غير مصرح');
            }
            $month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? (string) $_GET['month'] : date('Y-m');
            $locId = current_user_location_id() !== null
                ? (int) current_user_location_id()
                : (!empty($_GET['location_id']) ? (int) $_GET['location_id'] : null);
            $monthlyData = collect_monthly_report_data($month, $locId);
            if ($exportType === 'monthly_excel') {
                output_monthly_report_xlsx($monthlyData);
            }
            output_monthly_report_pdf_view($monthlyData);
        }
        $key = preg_replace('/[^a-z_]/', '', $exportType);
        if (!has_permission('reports_' . $key)) {
            http_response_code(403);
            exit('غير مصرح');
        }
        if (current_user_location_id() !== null) {
            $_GET['location_id'] = (string) current_user_location_id();
        }
        output_csv('report-' . $key . '.csv', report_rows($key, $_GET));
    }

    if ($route !== 'backup' || empty($_GET['download'])) {
        return;
    }
    require_login();
    if (!has_permission('backup')) {
        http_response_code(403);
        exit('غير مصرح');
    }
    $file = backup_file_path((string) $_GET['download']);
    if (!$file) {
        http_response_code(404);
        exit('الملف غير موجود');
    }
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

function handle_post(string $route, array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    if ($route === 'products' && has_permission('products_view')) {
        if (post_string('action') === 'bulk_delete') {
            if (!has_permission('products_delete')) {
                throw new RuntimeException('غير مصرح لك بحذف المنتجات.');
            }
            $ids = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
            $summary = delete_products_bulk($ids);
            $parts = [];
            if ($summary['permanently_deleted'] > 0) {
                $parts[] = "تم حذف {$summary['permanently_deleted']} منتج نهائياً";
            }
            if ($summary['deactivated'] > 0) {
                $parts[] = "وتعطيل وإخفاء {$summary['deactivated']} منتج مرتبط بفواتير أو حركات مخزن";
            }
            if (!empty($parts)) {
                flash(implode(' ', $parts) . '.');
            } else {
                flash('لم يتم حذف أي منتج.', 'danger');
            }
            $returnQuery = trim((string) post_string('return_query'));
            redirect($returnQuery !== '' ? 'products&' . $returnQuery : 'products');
        }
        if (post_string('action') === 'delete') {
            if (!has_permission('products_delete')) {
                throw new RuntimeException('غير مصرح لك بحذف المنتجات.');
            }
            $result = delete_product((int) post_string('id'));
            if ($result === 'permanently_deleted') {
                flash('تم حذف المنتج نهائياً بنجاح.');
            } else {
                flash('تم إخفاء المنتج وتعطيله لوجود فواتير أو حركات مخزن مرتبطة به.');
            }
            redirect('products');
        }
        throw new RuntimeException('طلب غير صالح.');
    }

    if ($route === 'product_create' && has_permission('products_add')) {
        add_products_batch($_POST);
        flash('تم إضافة المنتج/المنتجات بنجاح.');
        redirect('products');
    }

    if ($route === 'product_edit' && has_permission('products_edit')) {
        update_product($_POST);
        flash('تم تعديل المنتج.');
        redirect('products');
    }

    if ($route === 'recipes' && has_permission('recipes_view')) {
        if (post_string('action') === 'delete') {
            if (!has_permission('recipes_edit')) {
                throw new RuntimeException('غير مصرح لك بحذف التركيبات.');
            }
            delete_recipe((int) post_string('id'));
            flash('تم حذف التركيبة بنجاح.');
        } else {
            if (!has_permission('recipes_add')) {
                throw new RuntimeException('غير مصرح لك بإضافة أو تعديل التركيبات.');
            }
            $recipe_id = (int) post_string('id');
            if ($recipe_id > 0) {
                update_recipe($recipe_id, $_POST);
                flash('تم تعديل التركيبة بنجاح.');
            } else {
                add_recipe($_POST);
                flash('تم حفظ التركيبة الجاهزة.');
            }
        }
        redirect('recipes');
    }

    if ($route === 'offers' && has_permission('products_view')) {
        $action = post_string('action');
        if ($action === 'delete') {
            if (!has_permission('products_edit') && !has_permission('products_add')) {
                throw new RuntimeException('غير مصرح لك بحذف العروض.');
            }
            delete_offer((int) post_string('id'), (int)$user['id']);
            flash('تم حذف العرض بنجاح.');
            redirect('offers');
        }
        if ($action === 'toggle_status') {
            if (!has_permission('products_edit')) {
                throw new RuntimeException('غير مصرح لك بتعديل حالة العروض.');
            }
            $newStatus = toggle_offer_status((int) post_string('id'), (int)$user['id']);
            flash($newStatus ? 'تم تفعيل العرض بنجاح.' : 'تم إيقاف/تعطيل العرض بنجاح.');
            redirect('offers');
        }
    }

    if ($route === 'offer_create' && has_permission('products_add')) {
        $offerId = create_offer($_POST, (int)$user['id']);
        flash('تم إنشاء العرض بنجاح 🎁');
        redirect('offers');
    }

    if ($route === 'offer_edit' && has_permission('products_edit')) {
        $offerId = (int) post_string('id');
        update_offer($offerId, $_POST, (int)$user['id']);
        flash('تم حفظ تعديلات العرض بنجاح.');
        redirect('offers');
    }

    if ($route === 'formula_defaults' && has_permission('recipes_view')) {
        $action = post_string('action');
        if ($action === 'delete') {
            if (!has_permission('recipes_edit')) {
                throw new RuntimeException('غير مصرح لك بحذف الجرامات الافتراضية.');
            }
            delete_formula_default((int) post_string('id'));
            flash('تم حذف إعداد الجرامات الافتراضية.');
        } elseif ($action === 'delete_group') {
            if (!has_permission('recipes_edit')) {
                throw new RuntimeException('غير مصرح لك بحذف الجرامات الافتراضية.');
            }
            $qualityGrade = post_string('quality_grade');
            delete_formula_defaults_by_bottle((int) post_string('bottle_id'), $qualityGrade !== '' ? $qualityGrade : null);
            flash('تم حذف مجموعة الجرامات الافتراضية للزجاجة.');
        } else {
            if (!has_permission('recipes_add')) {
                throw new RuntimeException('غير مصرح لك بإضافة أو تعديل الجرامات الافتراضية.');
            }
            if ($action === 'replace_bottle_group') {
                replace_formula_defaults_for_bottle($_POST);
                flash('تم حفظ روابط الزجاجة بنجاح.');
            } else {
                upsert_formula_default($_POST);
                flash('تم حفظ إعداد الجرامات الافتراضية بنجاح.');
            }
        }
        redirect('formula_defaults');
    }

    if ($route === 'inventory' && has_permission('inventory_view')) {
        if (!has_permission('inventory_adjust')) {
            throw new RuntimeException('غير مصرح لك بتسوية المخزون.');
        }
        $action = post_string('action');
        $locationId = (int) post_string('location_id');
        require_location_access($locationId);
        require_location_type($locationId, ['warehouse', 'branch'], 'الأونلاين ليس مخزناً ولا يمكن تعديل رصيده.');

        if ($action === 'delete') {
            $movementIdStr = post_string('movement_id');
            $movementIds = explode(',', $movementIdStr);
            foreach ($movementIds as $id) {
                if (is_numeric($id)) {
                    delete_inventory_addition((int) $id, (int) $user['id']);
                }
            }
            flash('تم حذف إضافة المخزون بنجاح.');
        } elseif ($action === 'set_zero') {
            // تصفير رصيد منتج في الفرع
            $productId = (int) post_string('product_id');
            $db = pdo();
            $stmt = $db->prepare('UPDATE inventory_balances SET quantity = 0 WHERE product_id = ? AND location_id = ?');
            $stmt->execute([$productId, $locationId]);
            log_audit((int)$user['id'], 'update', 'inventory_balance', $productId, 'تصفير رصيد المنتج في الفرع رقم ' . $locationId);
            flash('تم تصفير الرصيد بنجاح.');
            redirect('branch_inventory&location_id=' . $locationId);
        } elseif ($action === 'edit_balance') {
            // تعديل رصيد منتج مباشرة
            $productId   = (int) post_string('product_id');
            $newQuantity = (float) post_string('new_quantity');
            $db = pdo();
            $stmt = $db->prepare('UPDATE inventory_balances SET quantity = ? WHERE product_id = ? AND location_id = ?');
            $stmt->execute([$newQuantity, $productId, $locationId]);
            log_audit((int)$user['id'], 'update', 'inventory_balance', $productId, 'تعديل رصيد مباشر للمنتج في الفرع: ' . $newQuantity);
            flash('تم تعديل الكمية بنجاح.');
            redirect('branch_inventory&location_id=' . $locationId);
        } elseif ($action === 'update') {
            update_inventory_addition($_POST, (int) $user['id']);
            flash('تم تعديل إضافة المخزون بنجاح.');
        } else {
            create_inventory_addition($_POST, (int) $user['id']);
            flash('تم تسجيل إضافة مخزون جديدة بنجاح.');
        }
        redirect('inventory');
    }

    if ($route === 'inventory_add' && has_permission('inventory_view')) {
        if (!has_permission('inventory_adjust')) {
            throw new RuntimeException('غير مصرح لك بتسوية المخزون.');
        }
        $locationId = (int) post_string('location_id');
        require_location_access($locationId);
        require_location_type($locationId, ['warehouse', 'branch'], 'الأونلاين ليس مخزناً ولا يمكن تعديل رصيده.');
        create_inventory_additions($_POST, (int) $user['id']);
        flash('تم تسجيل إضافات المخزون بنجاح.');
        redirect('inventory');
    }

    if ($route === 'transfers_supply' && (has_permission('transfers_supply') || has_permission('transfers'))) {
        if (post_string('action') === 'receive') {
            receive_transfer((int) post_string('transfer_id'), (int) $user['id'], ['warehouse'], ['branch']);
            flash('تم استلام التوريد وإضافة الكمية للفرع المستلم.');
        } elseif (post_string('action') === 'cancel') {
            cancel_transfer((int) post_string('transfer_id'), (int) $user['id'], ['warehouse'], ['branch']);
            flash('تم إلغاء أمر التوريد وإعادة الكمية للمخزن.');
        } elseif (post_string('action') === 'update') {
            update_supply_transfer($_POST, (int) $user['id']);
            flash('تم تعديل أمر التوريد بنجاح.');
        } else {
            create_supply_transfer($_POST, (int) $user['id']);
            flash('تم إنشاء أمر التوريد وخصم الكمية من المخزن.');
        }
        redirect('transfers_supply');
    }

    if ($route === 'transfers_branch' && (has_permission('transfers_branch') || has_permission('transfers'))) {
        if (post_string('action') === 'receive') {
            receive_transfer((int) post_string('transfer_id'), (int) $user['id'], ['branch'], ['branch']);
            flash('تم استلام التحويل وإضافة الكمية للفرع المستلم.');
        } elseif (post_string('action') === 'cancel') {
            cancel_transfer((int) post_string('transfer_id'), (int) $user['id'], ['branch'], ['branch']);
            flash('تم إلغاء التحويل وإعادة الكمية للفرع المرسل.');
        } elseif (post_string('action') === 'update') {
            update_branch_transfer($_POST, (int) $user['id']);
            flash('تم تعديل أمر التحويل بنجاح.');
        } else {
            create_branch_transfer($_POST, (int) $user['id']);
            flash('تم التحويل بين الفروع وخصم الكمية من الفرع المرسل وإضافتها للفرع المستلم فوراً.');
        }
        redirect('transfers_branch');
    }

    if ($route === 'returns' && has_permission('invoices')) {
        $action = post_string('action', 'create');

        if ($action === 'update_paid') {
            $returnId = (int) post_string('return_id');
            $newPaid  = post_float('refund_paid');
            if (!$returnId) throw new RuntimeException('معرف المرتجع مطلوب.');
            update_return_paid($returnId, $newPaid, (int) $user['id']);
            flash('تم تحديث مبلغ الرد بنجاح.');
            redirect('returns');
        }

        $returnType = post_string('return_type');
        $refundPaid = post_float('refund_paid', -1);
        if ($returnType === 'lines') {
            // New flow: selected line checkboxes from one invoice
            $invoiceId = (int) post_string('invoice_id');
            $lineIds   = array_map('intval', (array) ($_POST['line_ids'] ?? []));
            $method    = post_string('refund_method', 'cash');
            $reason    = post_string('reason');
            if (!$invoiceId || !$reason) {
                throw new RuntimeException('الفاتورة والسبب مطلوبان.');
            }
            $returnedQuantities = $_POST['returned_quantities'] ?? [];
            create_return_selected_lines($invoiceId, $lineIds, $returnedQuantities, $method, $reason, (int) $user['id'], $refundPaid);
            flash('تم تسجيل المرتجع بنجاح.');
        } elseif ($returnType === 'invoice') {
            $invoiceId = (int) post_string('invoice_id');
            $method    = post_string('refund_method', 'cash');
            $reason    = post_string('reason');
            if (!$invoiceId || !$reason) {
                throw new RuntimeException('الفاتورة والسبب مطلوبان.');
            }
            create_return_invoice($invoiceId, $method, $reason, (int) $user['id'], $refundPaid);
            flash('تم تسجيل مرتجع الفاتورة بنجاح.');
        } elseif ($returnType === 'line') {
            $lineId = (int) post_string('line_id');
            $method = post_string('refund_method', 'cash');
            $reason = post_string('reason');
            if (!$lineId || !$reason) {
                throw new RuntimeException('بند الفاتورة والسبب مطلوبان.');
            }
            create_return_line_invoice($lineId, $method, $reason, (int) $user['id']);
            flash('تم تسجيل مرتجع البند بنجاح.');
        } else {
            throw new RuntimeException('نوع المرتجع غير معروف.');
        }
        redirect('returns');
    }

    if ($route === 'waste' && (has_permission('waste') || has_permission('inventory_adjust'))) {
        $locationId = (int) post_string('location_id');
        require_location_access($locationId);
        require_location_type($locationId, ['warehouse', 'branch'], 'الأونلاين ليس مخزناً ولا يمكن تسجيل هالك عليه.');
        add_wasted_product([
            'location_id' => $locationId,
            'product_id' => (int) post_string('product_id'),
            'quantity' => post_float('quantity'),
            'reason' => post_string('reason'),
        ], (int) $user['id']);
        flash('تم تسجيل الهالك وخصمه من مخزون الموقع بنجاح.');
        redirect('waste');
    }

    if ($route === 'customers_debts' && has_permission('customers_view')) {
        $action = post_string('action');
        if ($action === 'pay_debt') {
            if (!has_permission('customers_pay_debt')) {
                throw new RuntimeException('غير مصرح لك بتسجيل سداد الديون.');
            }
            $payLocationId = (int) post_string('location_id') ?: null;
            add_customer_payment((int) post_string('debt_id'), post_float('amount'), post_string('method', 'cash'), (int) $user['id'], $payLocationId);
            flash('تم تسجيل دفعة الدين بنجاح.');
        } elseif ($action === 'add_direct_debt') {
            $customerId = (int) post_string('customer_id');
            $amount = post_float('amount');
            $notes = post_string('notes');
            $locationId = (int) post_string('location_id') ?: current_user_location_id();
            $debtId = add_direct_customer_debt($customerId, $amount, $notes, $locationId, (int) $user['id']);
            register_shutdown_function(static function () use ($customerId, $debtId): void {
                if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
                maybe_auto_send_debt_whatsapp($customerId, $debtId);
            });
            flash('تم تسجيل الدين المباشر على العميل بنجاح.');
        } elseif ($action === 'save_debt_whatsapp_settings') {
            save_debt_whatsapp_settings(
                post_float('whatsapp_debt_min_amount', 20),
                post_string('whatsapp_debt_message'),
                post_string('whatsapp_debt_auto_send') === '1',
                (int) $user['id']
            );
            flash('تم حفظ إعدادات ورسالة واتساب الديون المفتوحة بنجاح.');
        } else {
            throw new RuntimeException('طلب غير صالح لصفحة الديون المفتوحة.');
        }
        $query = $_GET;
        unset($query['r']);
        redirect('customers_debts' . ($query ? '&' . http_build_query($query) : ''));
    }

    if ($route === 'customers' && has_permission('customers_view')) {
        if (post_string('action') === 'pay_debt') {
            if (!has_permission('customers_pay_debt')) {
                throw new RuntimeException('غير مصرح لك بتسجيل سداد الديون.');
            }
            $payLocationId = (int) post_string('location_id') ?: null;
            add_customer_payment((int) post_string('debt_id'), post_float('amount'), post_string('method', 'cash'), (int) $user['id'], $payLocationId);
            flash('تم تسجيل دفعة الدين.');
        } elseif (post_string('action') === 'add_direct_debt') {
            $customerId = (int) post_string('customer_id');
            $amount = post_float('amount');
            $notes = post_string('notes');
            $locationId = (int) post_string('location_id') ?: current_user_location_id();
            $debtId = add_direct_customer_debt($customerId, $amount, $notes, $locationId, (int) $user['id']);
            register_shutdown_function(static function () use ($customerId, $debtId): void {
                if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
                maybe_auto_send_debt_whatsapp($customerId, $debtId);
            });
            flash('تم تسجيل الدين المباشر على العميل بنجاح.');
            $redirectTo = post_string('redirect_to');
            if ($redirectTo === 'customer_view') {
                redirect('customer_view&id=' . $customerId);
            }
            redirect('customers');
        } elseif (post_string('action') === 'update') {
            if (!has_permission('customers_edit')) {
                throw new RuntimeException('غير مصرح لك بتعديل بيانات العملاء.');
            }
            update_customer($_POST);
            flash('تم تعديل بيانات العميل.');
        } elseif (post_string('action') === 'delete') {
            if (!has_permission('customers_edit')) {
                throw new RuntimeException('غير مصرح لك بحذف العملاء.');
            }
            $result = delete_customer((int) post_string('id'));
            if ($result === 'permanently_deleted') {
                flash('تم حذف العميل نهائياً بنجاح.');
            } else {
                flash('تم إخفاء العميل وتعطيله لوجود فواتير أو حركات مرتبطة به.');
            }
        } else {
            if (!has_permission('customers_add')) {
                throw new RuntimeException('غير مصرح لك بإضافة عملاء.');
            }
            add_customer([
                'name' => post_string('name'),
                'phone' => post_string('phone'),
                'birthdate' => post_string('birthdate'),
                'source' => post_string('source', 'offline'),
                'notes' => post_string('notes'),
                'location_id' => current_user_location_id(),
                'created_by' => (int) $user['id'],
            ]);
            flash('تم إضافة العميل.');
        }
        redirect('customers');
    }

    if ($route === 'whatsapp_bot' && has_permission('customers_view')) {
        $action = post_string('action');
        if ($action === 'save_config') {
            wa_bot_save_config([
                'enabled' => post_string('enabled') === '1',
                'test_mode' => post_string('test_mode') === '1',
                'typing_enabled' => post_string('typing_enabled') === '1',
                'delay_seconds' => post_string('delay_seconds', '30'),
                'whitelist_phones' => post_string('whitelist_phones'),
                'welcome_message' => post_string('welcome_message'),
                'payment_numbers' => post_string('payment_numbers'),
            ]);
            flash('تم حفظ إعدادات بوت الواتساب بنجاح.');
            redirect('whatsapp_bot&tab=settings');
        } elseif ($action === 'regen_token') {
            wa_bot_regenerate_token();
            flash('تم تجديد مفتاح الربط (Token) — تأكد من تحديثه في whatsapp-service.');
            redirect('whatsapp_bot&tab=settings');
        } elseif ($action === 'save_catalog') {
            wa_bot_save_catalog_item([
                'id' => (int)post_string('id'),
                'source_type' => post_string('source_type', 'custom'),
                'source_id' => post_string('source_id'),
                'name' => post_string('name'),
                'size_label' => post_string('size_label'),
                'price' => post_string('price'),
                'family' => post_string('family', 'french'),
                'gender' => post_string('gender', 'unisex'),
                'mood_season' => post_string('mood_season'),
                'notes_keywords' => post_string('notes_keywords'),
                'description' => post_string('description'),
                'is_active' => post_string('is_active', '1') === '1',
                'sort_order' => (int)post_string('sort_order', '0'),
            ]);
            flash('تم حفظ العنصر في كتالوج البوت بنجاح.');
            redirect('whatsapp_bot&tab=catalog');
        } elseif ($action === 'toggle_catalog') {
            wa_bot_toggle_catalog_item((int)post_string('id'));
            flash('تم تحديث حالة ظهور العنصر في البوت.');
            redirect('whatsapp_bot&tab=catalog');
        } elseif ($action === 'delete_catalog') {
            wa_bot_delete_catalog_item((int)post_string('id'));
            flash('تم حذف العنصر من كتالوج البوت.');
            redirect('whatsapp_bot&tab=catalog');
        } elseif ($action === 'update_order_status') {
            wa_bot_update_order_status((int)post_string('id'), post_string('status', 'pending'));
            flash('تم تحديث حالة الطلب المعلق بنجاح.');
            redirect('whatsapp_bot&tab=orders');
        } elseif ($action === 'delete_order') {
            wa_bot_delete_order((int)post_string('id'));
            flash('تم حذف الطلب المعلق.');
            redirect('whatsapp_bot&tab=orders');
        } elseif ($action === 'resolve_handoff') {
            wa_bot_resolve_handoff((int)post_string('id'), (int)$user['id']);
            flash('تم إغلاق طلب التواصل مع خدمة العملاء.');
            redirect('whatsapp_bot&tab=handoffs');
        }
    }

    if ($route === 'customer_todo' && has_permission('customers_view')) {
        $action = post_string('action');
        if ($action === 'toggle') {
            $customerId = (int) post_string('customer_id');
            $status = post_string('status') ?: null;
            $notes = post_string('notes') ?: null;
            toggle_customer_followup($customerId, $status, $notes, (int)$user['id']);
            flash('تم تحديث حالة المتابعة للعميل بنجاح.');
        } elseif ($action === 'reset') {
            if ($user['role_code'] !== 'admin' && $user['role_code'] !== 'branch_manager') {
                throw new RuntimeException('غير مصرح لك بإعادة ضبط قائمة المتابعة.');
            }
            $locId = current_user_location_id();
            $cnt = reset_customer_followups($locId, (int)$user['id']);
            flash('تمت إعادة ضبط قائمة المتابعة بنجاح (تم تحويل ' . $cnt . ' عميل إلى متبقي).');
        }
        $params = $_GET;
        unset($params['action'], $params['customer_id'], $params['status'], $params['notes']);
        $queryStr = http_build_query(array_diff_key($params, ['r' => '']));
        redirect('customer_todo' . ($queryStr ? '&' . $queryStr : ''));
    }

    if ($route === 'customer_birthdays' && has_permission('customers_view')) {
        $action = post_string('action');
        if ($action === 'save_settings') {
            save_setting('whatsapp_birthday_enabled', post_string('whatsapp_birthday_enabled') === '1' ? '1' : '0');
            save_setting('whatsapp_birthday_send_time', post_string('whatsapp_birthday_send_time', '12:00'));
            save_setting('whatsapp_birthday_message', post_string('whatsapp_birthday_message'));
            flash('تم حفظ إعدادات أعياد الميلاد وموعد الإرسال اليومي بنجاح.');
            redirect('customer_birthdays&tab=settings');
        } elseif ($action === 'send_single') {
            $customerId = (int) post_string('customer_id');
            $customMsg = post_string('custom_message');
            $res = send_single_customer_birthday_whatsapp($customerId, $customMsg ?: null);
            if ($res['success']) {
                flash($res['message']);
            } else {
                flash($res['error'], 'error');
            }
            redirect('customer_birthdays' . (!empty($_GET['tab']) ? '&tab=' . urlencode($_GET['tab']) : ''));
        } elseif ($action === 'send_all_today') {
            $force = post_string('force_resend') === '1';
            $res = process_daily_birthday_whatsapp($force);
            $msg = sprintf(
                'تم الإرسال لـ %d عميل | تم تخطي %d | فشل %d (إجمالي اليوم: %d)',
                $res['sent_count'],
                $res['skipped_count'],
                $res['failed_count'],
                $res['total_today']
            );
            if ($res['sent_count'] > 0) {
                flash('تم إرسال تهاني أعياد الميلاد بنجاح! ' . $msg);
            } elseif ($res['skipped_count'] > 0 && $res['total_today'] > 0) {
                flash('تم إرسال التهنئة لجميع عملاء اليوم مسبقاً! ' . $msg, 'warning');
            } else {
                flash($msg, $res['failed_count'] > 0 ? 'error' : 'warning');
            }
            redirect('customer_birthdays');
        }
        redirect('customer_birthdays');
    }

    if ($route === 'customer_surveys' && has_permission('customers_view')) {
        $action = post_string('action');
        if ($action === 'save_settings') {
            save_setting('whatsapp_survey_enabled', post_string('whatsapp_survey_enabled') === '1' ? '1' : '0');
            save_setting('whatsapp_survey_delay_minutes', (string) max(1, (int)post_string('whatsapp_survey_delay_minutes', '10')));
            save_setting('whatsapp_survey_message', post_string('whatsapp_survey_message'));
            flash('تم حفظ إعدادات استبيان رضا العملاء ووقت التأخير بنجاح.');
            redirect('customer_surveys&tab=settings');
        } elseif ($action === 'send_now') {
            $queueId = (int) post_string('queue_id');
            $res = send_single_queued_survey($queueId);
            if ($res['success']) {
                flash($res['message']);
            } else {
                flash($res['error'], 'error');
            }
            redirect('customer_surveys' . (!empty($_GET['tab']) ? '&tab=' . urlencode($_GET['tab']) : ''));
        } elseif ($action === 'process_queue_now') {
            $res = process_survey_queue(50);
            flash("تمت معالجة الطابور بنجاح: تم إرسال {$res['sent']} رسالة استبيان (فشل {$res['failed']}).");
            redirect('customer_surveys');
        } elseif ($action === 'cancel') {
            $queueId = (int) post_string('queue_id');
            $db = pdo();
            $stmt = $db->prepare("UPDATE customer_survey_queue SET status = 'cancelled' WHERE id = ? AND status = 'pending'");
            $stmt->execute([$queueId]);
            flash('تم إلغاء إرسال رسالة الاستبيان المحددة.');
            redirect('customer_surveys&tab=queue');
        }
        redirect('customer_surveys');
    }

    if ($route === 'pos' && has_permission('pos')) {
        $invoiceId = create_invoice($_POST, $user);
        // إرسال الفاتورة في الخلفية بعد إغلاق الاتصال مع المتصفح فوراً حتى لا تتأخر الطباعة
        register_shutdown_function(static function () use ($invoiceId): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } else {
                @ignore_user_abort(true);
                while (ob_get_level() > 0) { @ob_end_flush(); }
                @flush();
            }
            try { send_invoice_whatsapp($invoiceId); } catch (Throwable $waErr) {}
            try { maybe_auto_send_invoice_debt_whatsapp($invoiceId); } catch (Throwable $waDebtErr) {}
        });
        // جدولة رسالة استبيان رضا العميل بعد وقت محدد
        try {
            schedule_invoice_satisfaction_survey($invoiceId);
        } catch (Throwable $surveyErr) {}
        flash('تم إنشاء الفاتورة رقم #' . $invoiceId . ' وخصم المخزون.');
        if (!function_exists('fastcgi_finish_request') && !headers_sent()) {
            header('Connection: close');
            header('Content-Length: 0');
        }
        redirect('pos&print_invoice=' . $invoiceId . '&clear_cart=1');
    }

    if ($route === 'online_pos' && (has_permission('pos') || has_permission('customers_view'))) {
        $invoiceId = create_invoice($_POST, $user);
        $customerId = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
        save_invoice_shipping($invoiceId, $_POST, $customerId);

        register_shutdown_function(static function () use ($invoiceId): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } else {
                @ignore_user_abort(true);
                while (ob_get_level() > 0) { @ob_end_flush(); }
                @flush();
            }
            try { send_invoice_whatsapp($invoiceId); } catch (Throwable $waErr) {}
            try { maybe_auto_send_invoice_debt_whatsapp($invoiceId); } catch (Throwable $waDebtErr) {}
        });
        try {
            schedule_invoice_satisfaction_survey($invoiceId);
        } catch (Throwable $surveyErr) {}

        flash('تم تسجيل أوردر الشحن وفاتورة رقم #' . $invoiceId . ' بنجاح وبوليصة الشحن جاهزة للطباعة.');
        if (!function_exists('fastcgi_finish_request') && !headers_sent()) {
            header('Connection: close');
            header('Content-Length: 0');
        }
        redirect('online_pos&print_waybill=' . $invoiceId . '&clear_cart=1');
    }

    if ($route === 'shifts' && has_permission('shifts')) {
        $action = post_string('action');
        if ($action === 'delete') {
            delete_shift_closure((int) post_string('id'));
            flash('تم حذف الشيفت بنجاح.');
        } elseif ($action === 'update') {
            update_shift_closure((int) post_string('id'), post_float('actual_cash'), post_string('notes'));
            flash('تم تعديل الشيفت بنجاح.');
        } else {
            $locationId = (int) post_string('location_id');
            $actualCash = post_float('actual_cash');
            $notes = post_string('notes');
            $cashAction = post_string('cash_transfer_action', 'none');
            $cashAmount = post_float('cash_transferred_amount', 0);
            
            close_shift_with_details($locationId, $actualCash, $notes, $user, $cashAction, $cashAmount);
            flash('✅ تم إغلاق الشيفت وتسجيل الكاش بنجاح.');
        }
        redirect('shifts');
    }

    if ($route === 'invoice_view' && (has_permission('pos') || has_permission('invoices'))) {
        if (post_string('action') === 'update_payment_method') {
            $invoiceId = (int) post_string('invoice_id');
            $newMethod = trim((string) post_string('new_payment_method'));
            $cashAmount = (float) post_string('paid_cash', '0');
            $secondaryAmount = (float) post_string('paid_secondary', '0');
            update_invoice_payment_method($invoiceId, $newMethod, $cashAmount, $secondaryAmount, $user);
            flash('تم تعديل طريقة دفع الفاتورة بنجاح.');
            redirect('invoice_view&id=' . $invoiceId);
        }
    }

    if ($route === 'invoices' && (has_permission('invoices_notes') || has_permission('manager'))) {
        $rawReturn = trim((string) post_string('return_query'));
        $allowedParams = [];
        if ($rawReturn !== '') {
            parse_str($rawReturn, $parsedReturn);
            foreach (['q', 'location_id', 'user_id', 'customer_id', 'payment_method', 'start_date', 'end_date'] as $key) {
                if (array_key_exists($key, $parsedReturn) && !is_array($parsedReturn[$key])) {
                    $val = trim((string) $parsedReturn[$key]);
                    if ($val !== '' || $key === 'start_date' || $key === 'end_date') {
                        $allowedParams[$key] = $val;
                    }
                }
            }
        }
        $cleanQuery = http_build_query($allowedParams);
        $redirectRoute = $cleanQuery !== '' ? 'invoices&' . $cleanQuery : 'invoices';

        if (post_string('action') === 'update_notes') {
            if (!has_permission('invoices_notes')) {
                throw new RuntimeException('غير مصرح لك بتعديل ملاحظات الفواتير.');
            }
            $invoiceId = (int) post_string('invoice_id');
            $notes = post_string('notes');
            $db = pdo();
            $stmt = $db->prepare('UPDATE invoices SET notes = ? WHERE id = ?');
            $stmt->execute([$notes, $invoiceId]);
            flash('تم تحديث ملاحظات الفاتورة.');
            redirect($redirectRoute);
        }
        if (post_string('action') === 'delete_invoice') {
            if (!has_permission('manager')) {
                throw new RuntimeException('حذف الفواتير متاح للمديرين فقط.');
            }
            $invoiceId = (int) post_string('invoice_id');
            delete_invoice_with_restore($invoiceId, (int) $user['id']);
            flash('تم حذف الفاتورة وإرجاع المخزون بنجاح.');
            redirect($redirectRoute);
        }
        if (post_string('action') === 'bulk_delete_invoices') {
            if (!has_permission('manager')) {
                throw new RuntimeException('حذف الفواتير متاح للمديرين فقط.');
            }
            $ids = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
            $summary = delete_invoices_bulk($ids, (int) $user['id']);
            if ($summary['deleted'] > 0 && $summary['failed'] === 0) {
                flash("تم حذف {$summary['deleted']} فاتورة وإرجاع المخزون بنجاح.");
            } elseif ($summary['deleted'] > 0 && $summary['failed'] > 0) {
                flash("تم حذف {$summary['deleted']} فاتورة وإرجاع المخزون، وتعذر حذف {$summary['failed']} فاتورة.");
            } else {
                flash('تعذر حذف الفواتير المحددة' . (!empty($summary['errors']) ? ': ' . $summary['errors'][0] : '.'), 'danger');
            }
            redirect($redirectRoute);
        }
    }

    if ($route === 'returns' && has_permission('returns')) {
        if (post_string('return_type') === 'line') {
            create_return_line_invoice((int) post_string('line_id'), post_string('refund_method', 'cash'), post_string('reason'), (int) $user['id']);
            flash('تم تنفيذ مرتجع البند وإرجاع المخزون.');
        } else {
            create_return_invoice((int) post_string('invoice_id'), post_string('refund_method', 'cash'), post_string('reason'), (int) $user['id']);
            flash('تم تنفيذ المرتجع وإرجاع المخزون.');
        }
        redirect('returns');
    }

    if ($route === 'attendance') {
        if (post_string('action') === 'generate_qr') {
            if (!has_permission('attendance')) {
                throw new RuntimeException('غير مصرح لك بتوليد رمز QR.');
            }
            $locationId = (int) post_string('location_id');
            require_location_type($locationId, ['warehouse', 'branch'], 'الأونلاين لا يتم توليد QR حضور له.');
            $token = 'LOC-' . $locationId . '-' . bin2hex(random_bytes(8));
            $db = pdo();
            $stmt = $db->prepare('UPDATE locations SET qr_code = ? WHERE id = ?');
            $stmt->execute([$token, $locationId]);
            flash('تم توليد رمز QR بنجاح.');
            redirect('attendance&tab=qrcodes');
        } elseif (post_string('action') === 'update_location_geo') {
            if (!has_permission('users_permissions')) {
                throw new RuntimeException('غير مصرح لك بتعديل موقع الفرع.');
            }
            $locationId = (int) post_string('location_id');
            require_location_type($locationId, ['warehouse', 'branch'], 'الأونلاين لا يتم تسجيل حضور أو انصراف له.');
            $lat = post_float('latitude');
            $lng = post_float('longitude');
            $db = pdo();
            $stmt = $db->prepare('UPDATE locations SET latitude = ?, longitude = ? WHERE id = ?');
            $stmt->execute([$lat, $lng, $locationId]);
            flash('تم تحديث الإحداثيات الجغرافية للموقع بنجاح.');
            redirect('attendance&tab=qrcodes');
        } elseif (post_string('action') === 'qr_scan') {
            $token = post_string('qr_token');
            $scanAction = post_string('scan_action');
            $lat = post_string('latitude') !== '' ? post_float('latitude') : null;
            $lng = post_string('longitude') !== '' ? post_float('longitude') : null;
            
            $db = pdo();
            $stmt = $db->prepare('SELECT * FROM locations WHERE qr_code = ? AND is_active = 1');
            $stmt->execute([$token]);
            $loc = $stmt->fetch();
            if (!$loc) {
                flash('رمز QR غير صالح أو الموقع غير نشط.', 'danger');
                redirect('attendance');
            }
            if ($loc['type'] === 'online') {
                throw new RuntimeException('الأونلاين لا يتم تسجيل حضور أو انصراف له.');
            }
            require_location_access((int) $loc['id']);

            // GPS Lock verification (uses branch geo_radius_m, default 100 meters)
            if ($loc['latitude'] === null || $loc['longitude'] === null) {
                throw new RuntimeException('إحداثيات هذا الفرع غير مسجلة بالنظام. يرجى مراجعة الإدارة.');
            }
            if ($lat === null || $lng === null) {
                throw new RuntimeException('يرجى تفعيل الـ GPS والسماح للمتصفح بالوصول لموقعك الجغرافي لتسجيل الحضور.');
            }
            $allowedRadius = (float) (($loc['geo_radius_m'] ?? 0) > 0 ? $loc['geo_radius_m'] : 100);
            $distance = calculate_distance((float)$lat, (float)$lng, (float)$loc['latitude'], (float)$loc['longitude']);
            if ($distance > $allowedRadius) {
                throw new RuntimeException('أنت بعيد جداً عن الفرع. المسافة الحالية: ' . round($distance, 1) . ' متر. يجب أن تكون على بعد ' . round($allowedRadius) . ' متر على الأكثر لتسجيل حضور/انصراف.');
            }

            // Double scan / status check verification
            $expectedAction = get_next_attendance_action((int) $user['id']);
            if ($scanAction !== $expectedAction) {
                if ($scanAction === 'check_in') {
                    throw new RuntimeException('لقد قمت بتسجيل الحضور بالفعل.');
                } else {
                    throw new RuntimeException('يجب تسجيل الحضور أولاً قبل تسجيل الانصراف.');
                }
            }

            // Enforce minimum 1 hour (3600 seconds) between check-in and check-out
            if ($scanAction === 'check_out') {
                $lastInStmt = $db->prepare("SELECT created_at FROM attendance_records WHERE user_id = ? AND action = 'check_in' ORDER BY created_at DESC, id DESC LIMIT 1");
                $lastInStmt->execute([(int) $user['id']]);
                $lastInAt = $lastInStmt->fetchColumn();
                if ($lastInAt) {
                    $elapsedSeconds = (new DateTimeImmutable('now'))->getTimestamp() - (new DateTimeImmutable((string) $lastInAt))->getTimestamp();
                    if ($elapsedSeconds < 3600) {
                        $remainingMinutes = max(1, (int) ceil((3600 - $elapsedSeconds) / 60));
                        throw new RuntimeException('لا يمكن تسجيل الانصراف قبل مرور ساعة على الأقل من تسجيل الحضور. المتبقي: ' . $remainingMinutes . ' دقيقة.');
                    }
                }
            }
            
            $stmt = $db->prepare('INSERT INTO attendance_records (user_id, location_id, action, source, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$user['id'], $loc['id'], $scanAction, 'qr', $lat, $lng]);
            
            flash(($scanAction === 'check_in' ? 'تم تسجيل حضورك بنجاح في ' : 'تم تسجيل انصرافك بنجاح من ') . $loc['name']);
            redirect('attendance');
        } else {
            if (!has_permission('attendance')) {
                throw new RuntimeException('غير مصرح لك بالتحكم في الحضور والانصراف.');
            }
            $action = post_string('action');
            if ($action === 'delete_attendance') {
                delete_attendance((int) post_string('attendance_id'), (int) $user['id']);
                flash('تم حذف سجل الحضور بنجاح.');
            } elseif ($action === 'update_attendance') {
                update_attendance((int) post_string('attendance_id'), $_POST, (int) $user['id']);
                flash('تم تعديل سجل الحضور بنجاح.');
            } else {
                add_attendance($_POST, (int) $user['id']);
                flash('تم إضافة سجل الحضور اليدوي بنجاح.');
            }
            redirect('attendance_log');
        }
    }

    if ($route === 'targets' && has_permission('targets')) {
        $action = post_string('action', 'save_tiers');
        if ($action === 'save_tiers') {
            save_target_commission_tiers($_POST, (int) $user['id']);
            flash('تم حفظ شرائح عمولات التارجت.');
            redirect('targets');
        }
        if ($action === 'delete') {
            delete_target((int) post_string('id'));
            flash('تم حذف التارجت اليومي.');
        } elseif ($action === 'update') {
            $locationId = (int) post_string('location_id');
            update_target((int) post_string('id'), $locationId, post_string('target_date'), post_float('target_amount'), (int) $user['id']);
            flash('تم تعديل التارجت اليومي.');
        } else {
            $locationId = (int) post_string('location_id');
            require_location_access($locationId);
            upsert_target($locationId, post_string('target_date'), post_float('target_amount'), (int) $user['id']);
            flash('تم حفظ التارجت اليومي.');
        }
        redirect('targets');
    }

    if ($route === 'expenses' && has_permission('expenses_view')) {
        if (!has_permission('expenses_add')) {
            throw new RuntimeException('غير مصرح لك بتسجيل مصاريف.');
        }
        $action = post_string('action', 'add');
        if ($action === 'edit') {
            edit_expense((int) $_POST['id'], $_POST, (int) $user['id']);
            flash('تم تعديل المصروف.');
        } elseif ($action === 'delete') {
            delete_expense((int) $_POST['id'], (int) $user['id']);
            flash('تم حذف المصروف.');
        } else {
            add_expense($_POST, (int) $user['id']);
            flash('تم تسجيل المصروف.');
        }
        redirect('expenses');
    }

    if ($route === 'branch_cash_transfers' && has_permission('branch_cash_transfers')) {
        $action = post_string('action', 'create');
        if ($action === 'receive') {
            if (!has_permission('manager_treasury') && current_user()['role_code'] !== 'admin') {
                throw new RuntimeException('غير مصرح لك بتأكيد استلام التحويل، متاح لمدير النظام فقط.');
            }
            receive_branch_cash_transfer((int) post_string('id'), (int) $user['id']);
            flash('تم استلام تحويل الخزينة.');
        } elseif ($action === 'cancel') {
            cancel_branch_cash_transfer((int) post_string('id'), (int) $user['id']);
            flash('تم إلغاء تحويل الخزينة وإرجاع الرصيد.');
        } else {
            if (!has_permission('expenses_add') && !has_permission('branch_cash_transfers')) {
                throw new RuntimeException('غير مصرح لك بإنشاء تحويل خزينة.');
            }
            create_branch_cash_transfer($_POST, (int) $user['id']);
            flash('تم إنشاء تحويل الخزينة.');
        }
        redirect('branch_cash_transfers');
    }

    if ($route === 'manager_treasury' && has_permission('manager_treasury')) {
        $action = post_string('action', 'receive');
        if ($action === 'receive') {
            receive_manager_collection((int) post_string('id'), (int) $user['id']);
            flash('تم تأكيد استلام تحصيل خزينة المدير.');
        } elseif ($action === 'cancel') {
            cancel_manager_collection((int) post_string('id'), (int) $user['id']);
            flash('تم إلغاء تحصيل خزينة المدير.');
        }
        redirect('manager_treasury');
    }

    if ($route === 'suppliers' && has_permission('suppliers_view')) {
        if (!has_permission('suppliers_add')) {
            throw new RuntimeException('غير مصرح لك بتسجيل موردين.');
        }
        $action = post_string('action', 'add_supplier');
        $filterSupplierId = (int) post_string('filter_supplier_id');
        $redirectRoute = $filterSupplierId > 0 ? 'suppliers&supplier_id=' . $filterSupplierId : 'suppliers';
        if ($action === 'add_invoice') {
            add_supplier_invoice((int) post_string('supplier_id'), $_POST, (int) $user['id'], $_FILES['invoice_image'] ?? null);
            flash('تم إضافة فاتورة المورد بنجاح.');
            redirect($redirectRoute);
        } elseif ($action === 'upload_invoice_image') {
            update_supplier_invoice_image((int) post_string('invoice_id'), $_FILES['invoice_image'] ?? null);
            flash('تم حفظ صورة الفاتورة بنجاح.');
            redirect($redirectRoute);
        } elseif ($action === 'delete_invoice') {
            delete_supplier_invoice((int) post_string('invoice_id'));
            flash('تم حذف فاتورة المورد بنجاح.');
            redirect($redirectRoute);
        }
        add_supplier($_POST, (int) $user['id'], $_FILES['invoice_image'] ?? null);
        flash('تم تسجيل المورد.');
        redirect('suppliers');
    }

    if ($route === 'users' && has_permission('users_view')) {
        if (post_string('action') === 'save_permissions') {
            if (!has_permission('users_permissions')) {
                throw new RuntimeException('غير مصرح لك بتعديل الصلاحيات.');
            }
            $db = pdo();
            $db->beginTransaction();
            try {
                $db->exec('DELETE FROM role_permissions');
                $posted_perms = $_POST['perms'] ?? [];
                $stmt = $db->prepare('INSERT INTO role_permissions (role_id, permission_code) VALUES (?, ?)');
                foreach ($posted_perms as $role_id => $perms) {
                    foreach (array_keys($perms) as $perm_code) {
                        $stmt->execute([(int) $role_id, $perm_code]);
                    }
                }
                $db->commit();
                unset($_SESSION['permissions']);
                flash('تم حفظ الصلاحيات بنجاح.');
                redirect('users&tab=permissions');
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        } elseif (post_string('action') === 'add_role') {
            if (!has_permission('users_permissions')) {
                throw new RuntimeException('غير مصرح لك بإضافة أدوار جديدة.');
            }
            $name = post_string('name');
            $code = preg_replace('/[^a-z0-9_]/', '', strtolower(post_string('code')));
            if ($name && $code) {
                $db = pdo();
                $db->beginTransaction();
                try {
                    $stmt = $db->prepare('INSERT IGNORE INTO roles (code, name) VALUES (?, ?)');
                    $stmt->execute([$code, $name]);
                    $role_id = (int) $db->lastInsertId();
                    
                    if ($role_id > 0) {
                        $selected_perms = $_POST['new_role_perms'] ?? [];
                        $stmt_perm = $db->prepare('INSERT INTO role_permissions (role_id, permission_code) VALUES (?, ?)');
                        foreach (array_keys($selected_perms) as $perm_code) {
                            $stmt_perm->execute([$role_id, $perm_code]);
                        }
                        $db->commit();
                        unset($_SESSION['permissions']);
                        flash('تم إضافة الدور الجديد بنجاح مع الصلاحيات المحددة.');
                    } else {
                        $db->rollBack();
                        flash('كود الدور مسجل مسبقاً، يرجى اختيار كود آخر.', 'danger');
                    }
                } catch (Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }
            } else {
                flash('اسم الدور أو الكود غير صالح.', 'danger');
            }
            redirect('users&tab=permissions');
        } elseif (post_string('action') === 'delete_role') {
            if (!has_permission('users_permissions')) {
                throw new RuntimeException('غير مصرح لك بحذف الأدوار.');
            }
            $role_id = (int) post_string('role_id');
            $db = pdo();
            
            $stmt = $db->prepare('SELECT COUNT(*) FROM users WHERE role_id = ?');
            $stmt->execute([$role_id]);
            $count = (int) $stmt->fetchColumn();
            
            if ($count > 0) {
                flash('لا يمكن حذف هذا الدور لوجود موظفين مسجلين به حالياً.', 'danger');
            } else {
                $db->beginTransaction();
                try {
                    $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$role_id]);
                    $db->prepare('DELETE FROM roles WHERE id = ?')->execute([$role_id]);
                    $db->commit();
                    unset($_SESSION['permissions']);
                    flash('تم حذف الدور بنجاح.');
                } catch (Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }
            }
            redirect('users&tab=permissions');
        } elseif (post_string('action') === 'deactivate') {
            if (!has_permission('users_add')) {
                throw new RuntimeException('غير مصرح لك بتعطيل الموظفين.');
            }
            $id = (int) post_string('id');
            if ($id === (int) $user['id']) {
                throw new RuntimeException('لا يمكن تعطيل حسابك الحالي.');
            }
            deactivate_user($id);
            flash('تم تعطيل الموظف.');
        } elseif (post_string('action') === 'delete') {
            if (!has_permission('users_add')) {
                throw new RuntimeException('غير مصرح لك بحذف الموظفين.');
            }
            $id = (int) post_string('id');
            if ($id === (int) $user['id']) {
                throw new RuntimeException('لا يمكن حذف حسابك الحالي نهائياً.');
            }
            delete_user_permanently($id);
            flash('تم حذف الموظف نهائياً.');
        } elseif (post_string('action') === 'update') {
            if (!has_permission('users_add')) {
                throw new RuntimeException('غير مصرح لك بتعديل الموظفين.');
            }
            update_user($_POST);
            flash('تم تعديل بيانات الموظف.');
        } else {
            if (!has_permission('users_add')) {
                throw new RuntimeException('غير مصرح لك بإضافة موظفين.');
            }
            add_user($_POST);
            flash('تم إنشاء حساب الموظف.');
        }
    }

    if ($route === 'payroll' && has_permission('users_view')) {
        $action = post_string('action');
        $month = post_string('month', date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }
        if (in_array($action, ['update_rates', 'add_adjustment', 'delete_adjustment', 'save_override', 'pay_salary'], true) && !has_permission('users_permissions')) {
            throw new RuntimeException('غير مصرح لك بتعديل الرواتب.');
        }

        if ($action === 'add_adjustment') {
            add_payroll_adjustment($_POST, (int) $user['id']);
            flash('تم تسجيل الحافز أو الخصم.');
            redirect('payroll&month=' . $month);
        }

        if ($action === 'delete_adjustment') {
            delete_payroll_adjustment((int) post_string('id'), (int) $user['id']);
            flash('تم حذف الحافز أو الخصم.');
            redirect('payroll&month=' . $month);
        }

        if ($action === 'save_override') {
            save_payroll_override($_POST, (int) $user['id']);
            flash('تم حفظ إجماليات الراتب النهائية.');
            redirect('payroll&month=' . $month);
        }

        if ($action === 'update_rates') {
            $userId = (int) post_string('user_id');
            $salary = post_float('basic_salary');
            $comm = post_float('commission_percent');
            $db = pdo();
            $stmt = $db->prepare('UPDATE users SET basic_salary = ?, commission_percent = ? WHERE id = ?');
            $stmt->execute([$salary, $comm, $userId]);
            flash('تم تحديث الراتب الأساسي.');
            redirect('payroll&month=' . $month);
        }

        if ($action === 'pay_salary') {
            pay_salary($_POST, (int) $user['id']);
            flash('✅ تم تسجيل صرف الراتب بنجاح.');
            redirect('payroll&month=' . $month);
        }
    }

    if ($route === 'online_orders' && has_permission('online_orders')) {
        if (post_string('action') === 'status') {
            update_online_order_status((int) post_string('order_id'), post_string('status'), (int) $user['id']);
            flash('تم تحديث حالة الطلب.');
        } elseif (post_string('action') === 'delete') {
            delete_online_order((int) post_string('order_id'), (int) $user['id']);
            flash('تم حذف الطلب الأونلاين.');
        } elseif (post_string('action') === 'update') {
            update_online_order((int) post_string('order_id'), $_POST, (int) $user['id']);
            flash('تم تحديث طلب الأونلاين.');
        } else {
            create_online_order($_POST, (int) $user['id']);
            flash('تم إنشاء طلب أونلاين.');
        }
        redirect('online_orders');
    }

    if ($route === 'locations' && has_permission('settings')) {
        $action = post_string('action');
        if ($action === 'update') {
            update_location_data($_POST, (int) $user['id']);
            flash('تم تعديل بيانات الفرع/الموقع.');
        } elseif ($action === 'deactivate') {
            set_location_active((int) post_string('id'), false, (int) $user['id']);
            flash('تم تعطيل الفرع/الموقع.');
        } elseif ($action === 'activate') {
            set_location_active((int) post_string('id'), true, (int) $user['id']);
            flash('تم تفعيل الفرع/الموقع.');
        } else {
            add_location($_POST, (int) $user['id']);
            flash('تم إضافة الفرع/الموقع.');
        }
        redirect('locations');
    }

    if ($route === 'backup' && has_permission('backup')) {
        $action = post_string('action');
        if ($action === 'reset') {
            reset_database();
            flash('تم تفريغ البيانات وإعادة تهيئة النظام من البداية. بيانات الدخول الافتراضية: admin / admin123');
        } elseif ($action === 'restore') {
            if (isset($_FILES['sql_file']) && $_FILES['sql_file']['error'] === UPLOAD_ERR_OK) {
                $sql = file_get_contents($_FILES['sql_file']['tmp_name']);
                if ($sql) {
                    // إزالة الكلمات غير المدعومة في MySQL 8+ باستخدام regex لضمان التقاط كل المسافات
                    $sql = preg_replace('/DEFAULT\s+(CURRENT_DATE|curdate\(\))/i', '', $sql);
                    
                    $db = pdo(true);
                    // تعطيل القواعد الصارمة مؤقتاً لتمرير التواريخ القديمة مثل 0000-00-00
                    $db->exec("SET sql_mode = '';");
                    $db->exec('SET FOREIGN_KEY_CHECKS=0;');
                    try {
                        $db->exec($sql);
                        log_audit((int) $user['id'], 'restore', 'database', null, 'Restored from uploaded file');
                        flash('تم استرجاع قاعدة البيانات بنجاح.');
                    } catch (Throwable $e) {
                        flash('حدث خطأ أثناء الاسترجاع: ' . $e->getMessage(), 'danger');
                    }
                    $db->exec('SET FOREIGN_KEY_CHECKS=1');
                }
            } else {
                flash('لم يتم رفع ملف صالح.', 'danger');
            }
        } else {
            $file = backup_database((int) $user['id']);
            flash('تم إنشاء نسخة احتياطية: ' . basename($file));
        }
        redirect('backup');
    }

    if ($route === 'settings' && has_permission('settings')) {
        $logoUpdated = false;
        if (!empty($_FILES['whatsapp_logo']['tmp_name']) && $_FILES['whatsapp_logo']['error'] === UPLOAD_ERR_OK) {
            $tmp = $_FILES['whatsapp_logo']['tmp_name'];
            $fileInfo = @getimagesize($tmp);
            if ($fileInfo !== false) {
                $baseDir = dirname(__DIR__);
                $target1 = $baseDir . '/assets/whatsapp_logo.png';
                $target2 = $baseDir . '/assets/logo.png';
                $target3 = $baseDir . '/whatsapp-service/logo.png';

                $saved = false;
                if (function_exists('imagecreatefromstring')) {
                    $imgData = @file_get_contents($tmp);
                    if ($imgData !== false) {
                        $im = @imagecreatefromstring($imgData);
                        if ($im !== false) {
                            imagepng($im, $target1);
                            imagedestroy($im);
                            $saved = true;
                        }
                    }
                }
                if (!$saved) {
                    move_uploaded_file($tmp, $target1);
                }

                @copy($target1, $target2);
                if (is_dir(dirname($target3))) {
                    @copy($target1, $target3);
                }
                $logoUpdated = true;
            }
        }
        update_settings($_POST, (int) $user['id']);
        flash($logoUpdated ? 'تم حفظ إعدادات النظام وتحديث لوجو الواتساب بنجاح.' : 'تم حفظ إعدادات النظام.');
        redirect('settings');
    }

    if ($route === 'system_updates' && has_permission('settings')) {
        $action = post_string('action');
        if ($action === 'publish_update') {
            $title = post_string('title');
            $version = post_string('version');
            $urgency = post_string('urgency', 'important');
            $content = post_string('content');
            create_system_update($title, $content, $version, $urgency, (int) $user['id']);
            flash('🚀 تم نشر التحديث بنجاح وبث التنبيه لجميع الشاشات المفتوحة فوراً.');
            redirect('system_updates');
        } elseif ($action === 'delete_update') {
            $id = (int) post_string('id');
            delete_system_update($id, (int) $user['id']);
            flash('تم حذف التحديث من السجل.');
            redirect('system_updates');
        }
    }
}

function render_page(string $route, array $user): void
{
    $allowed = all_routes();
    $allowed[] = 'products_bulk_add';

    if (!in_array($route, $allowed, true) && $route !== 'call_center') {
        $route = 'dashboard';
    }

    if (!has_permission($route)) {
        echo '<div class="alert danger">غير مصرح لك بدخول هذه الصفحة.</div>';
        return;
    }

    $file = page_path_for_route($route);
    if (!is_file($file)) {
        $file = __DIR__ . '/pages/main/dashboard.php';
    }

    require $file;
}

