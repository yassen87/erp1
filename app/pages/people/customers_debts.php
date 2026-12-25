<?php
$userLocationId = current_user_location_id();
$locations = all_locations();
$search = trim((string) ($_GET['q'] ?? ''));
$customerFilter = trim((string) ($_GET['customer_id'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$locationFilter = trim((string) ($_GET['location_id'] ?? ''));
if ($userLocationId !== null) {
    $locationFilter = (string) $userLocationId;
}
$customers = all_customers([], $userLocationId);

$debts = debts_rows($userLocationId, [
    'q' => $search,
    'customer_id' => $customerFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'location_id' => $locationFilter,
]);

$paginateRows = static function (array $rows, string $pageParam = 'page', int $perPage = 15): array {
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, (int) ($_GET[$pageParam] ?? 1));
    $page = min($page, $pages);

    return [array_slice($rows, ($page - 1) * $perPage, $perPage), $page, $pages, $total];
};

$renderPagination = static function (int $page, int $pages, int $total): void {
    $buildUrl = static function (int $target): string {
        $params = $_GET;
        $params['r'] = 'customers_debts';
        if ($target <= 1) {
            unset($params['page']);
        } else {
            $params['page'] = $target;
        }
        return 'index.php?' . http_build_query($params);
    };
    ?>
    <div class="toolbar" style="justify-content: space-between; margin-top: 12px;">
        <span class="badge">صفحة <?= e($page) ?> من <?= e($pages) ?> - الإجمالي <?= e($total) ?></span>
        <div class="actions">
            <?php if ($page > 1): ?>
                <a class="btn small" href="<?= e($buildUrl($page - 1)) ?>">السابق</a>
            <?php endif; ?>
            <?php if ($page < $pages): ?>
                <a class="btn small" href="<?= e($buildUrl($page + 1)) ?>">التالي</a>
            <?php endif; ?>
        </div>
    </div>
    <?php
};

[$pagedDebts, $debtPage, $debtPages, $debtTotal] = $paginateRows($debts);

$waDebtCfg = debt_whatsapp_settings();
$shopName = (string) setting_value('shop_name', 'حمزة للعطور');
$debtCustomersMap = [];
foreach ($debts as $row) {
    $cid = (int) ($row['customer_id'] ?? 0);
    if ($cid <= 0) {
        continue;
    }
    if (!isset($debtCustomersMap[$cid])) {
        $debtCustomersMap[$cid] = [
            'customer_id' => $cid,
            'name' => (string) ($row['customer_name'] ?? 'عميل'),
            'phone' => trim((string) ($row['phone'] ?? '')),
            'total_remaining' => 0.0,
            'debts_count' => 0,
            'single_invoice' => '',
        ];
    }
    $debtCustomersMap[$cid]['total_remaining'] += (float) ($row['remaining_amount'] ?? 0);
    $debtCustomersMap[$cid]['debts_count']++;
    if ($debtCustomersMap[$cid]['debts_count'] === 1) {
        $debtCustomersMap[$cid]['single_invoice'] = !empty($row['invoice_id']) ? (string) ($row['invoice_number'] ?? '') : 'دين مباشر';
    }
}
$debtCustomersForWa = [];
foreach ($debtCustomersMap as $entry) {
    $invLbl = $entry['debts_count'] > 1
        ? ($entry['debts_count'] . ' فواتير/ديون مفتوحة')
        : ($entry['single_invoice'] !== '' ? $entry['single_invoice'] : 'دين مباشر');
    $debtCustomersForWa[] = [
        'customer_id' => $entry['customer_id'],
        'name' => $entry['name'],
        'phone' => $entry['phone'],
        'total_remaining' => round($entry['total_remaining'], 2),
        'debts_count' => $entry['debts_count'],
        'invoice_number' => $invLbl,
    ];
}
$saveQueryParams = $_GET;
unset($saveQueryParams['r']);
$saveFormAction = 'index.php?r=customers_debts' . ($saveQueryParams ? '&' . http_build_query($saveQueryParams) : '');
?>

<section class="page-head">
    <h2>الديون المفتوحة</h2>
    <p>متابعة الفواتير غير المسددة مع فلترة حسب التاريخ والفرع والعميل أو رقم الفاتورة.</p>
</section>

<div class="panel toolbar" style="justify-content: space-between;">
    <div class="actions">
        <a class="btn" href="index.php?r=customers">العملاء</a>
        <a class="btn primary" href="index.php?r=customers_debts">الديون المفتوحة</a>
        <button type="button" class="btn" style="background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%); color: #fff; font-weight: 700;" onclick="openDirectDebtModal()">➕ تسجيل دين مباشر لعميل</button>
        <button type="button" class="btn" style="background: #25D366; color: #fff; font-weight: 700; border: none;" onclick="toggleDebtWhatsappPanel()">💬 تذكير واتساب للديون</button>
    </div>
    <span class="badge">الإجمالي <?= e($debtTotal) ?></span>
</div>

<form class="panel" method="get" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; align-items: end;">
    <input type="hidden" name="r" value="customers_debts">
    <label>بحث<input name="q" value="<?= e($search) ?>" placeholder="عميل / هاتف / فاتورة / سبب"></label>
    <label>العميل
        <select name="customer_id">
            <option value="">كل العملاء</option>
            <?php foreach ($customers as $c): ?>
                <option value="<?= e($c['id']) ?>" <?= $customerFilter === (string) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['phone'] ? ' - ' . e($c['phone']) : '' ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>من تاريخ<input type="date" name="date_from" value="<?= e($dateFrom) ?>"></label>
    <label>إلى تاريخ<input type="date" name="date_to" value="<?= e($dateTo) ?>"></label>
    <?php if ($userLocationId === null): ?>
        <label>الفرع
            <select name="location_id">
                <option value="">كل الفروع</option>
                <?php foreach ($locations as $l): ?>
                    <option value="<?= e($l['id']) ?>" <?= $locationFilter === (string) $l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php else: ?>
        <input type="hidden" name="location_id" value="<?= e($userLocationId) ?>">
    <?php endif; ?>
    <button class="btn primary">تطبيق الفلاتر</button>
    <a class="btn" href="index.php?r=customers_debts">إعادة ضبط</a>
</form>

<section class="panel" id="debt-whatsapp-panel" style="border: 1.5px solid rgba(37, 211, 102, 0.45); background: linear-gradient(135deg, rgba(37, 211, 102, 0.06) 0%, transparent 100%), var(--surface);">
    <div class="toolbar" style="justify-content: space-between; margin-bottom: 12px; gap: 10px; flex-wrap: wrap;">
        <div>
            <h3 style="margin: 0; color: var(--success);">💬 ربط الديون المفتوحة بالواتساب</h3>
            <p class="muted" style="margin: 4px 0 0; font-size: 12.5px;">حدد الحد الأدنى للمبلغ واكتب الرسالة الخاصة بك لإرسالها للعملاء الذين يتجاوز إجمالي دينهم المفتوح هذا المبلغ (أكثر من المبلغ المحدد).</p>
        </div>
        <span class="badge" id="debt-wa-eligible-badge" style="background: rgba(37, 211, 102, 0.15); color: var(--success); font-weight: 800;">0 عميل مطابق</span>
    </div>

    <form method="post" action="<?= e($saveFormAction) ?>" id="debt-wa-form" style="display: grid; gap: 12px;">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_debt_whatsapp_settings">

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; align-items: end;">
            <label style="margin: 0;">
                <span style="font-weight: 700; display: block; margin-bottom: 5px;">إرسال للعملاء الذين عليهم أكثر من (ج.م) *</span>
                <input type="number" step="0.5" min="0" name="whatsapp_debt_min_amount" id="debt-wa-min-amount" value="<?= e(rtrim(rtrim(number_format((float) $waDebtCfg['min_amount'], 2, '.', ''), '0'), '.') ?: '0') ?>" required oninput="updateDebtWaLiveStats()">
            </label>

            <label style="margin: 0; display: flex; align-items: center; gap: 8px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: var(--surface-soft, rgba(255,255,255,0.03)); cursor: pointer;">
                <input type="checkbox" name="whatsapp_debt_auto_send" id="debt-wa-auto-send" value="1" <?= !empty($waDebtCfg['auto_send']) ? 'checked' : '' ?> style="width: 17px; height: 17px; cursor: pointer;">
                <span style="font-size: 13px; font-weight: 600;">تفعيل الإرسال التلقائي عبر الواتساب فور تسجيل دين جديد يتجاوز هذا المبلغ</span>
            </label>
        </div>

        <label style="margin: 0;">
            <span style="font-weight: 700; display: block; margin-bottom: 5px;">نص الرسالة المخصصة للعميل *</span>
            <textarea name="whatsapp_debt_message" id="debt-wa-message" rows="4" required style="width: 100%; resize: vertical; line-height: 1.6;" oninput="updateDebtWaLiveStats()"><?= e($waDebtCfg['message']) ?></textarea>
        </label>

        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
            <span class="muted" style="font-size: 12px;">متغيرات جاهزة (اضغط للإضافة):</span>
            <button type="button" class="btn small" onclick="insertDebtWaPlaceholder('{name}')">{name} اسم العميل</button>
            <button type="button" class="btn small" onclick="insertDebtWaPlaceholder('{amount}')">{amount} المبلغ المتبقي</button>
            <button type="button" class="btn small" onclick="insertDebtWaPlaceholder('{shop_name}')">{shop_name} اسم المحل</button>
            <button type="button" class="btn small" onclick="insertDebtWaPlaceholder('{invoice_number}')">{invoice_number} الفاتورة</button>
            <button type="button" class="btn small" onclick="insertDebtWaPlaceholder('{phone}')">{phone} الهاتف</button>
        </div>

        <div style="padding: 10px 12px; border-radius: 10px; border: 1px dashed var(--line); background: var(--surface-soft, rgba(0,0,0,0.03));">
            <div style="font-size: 11.5px; font-weight: 700; color: var(--muted); margin-bottom: 4px;">👁️ معاينة الرسالة:</div>
            <div id="debt-wa-preview" style="white-space: pre-wrap; font-size: 13px; line-height: 1.6;"></div>
        </div>

        <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
            <button type="submit" class="btn primary" style="font-weight: 700;">💾 حفظ الإعدادات والرسالة</button>
            <button type="button" class="btn" id="debt-wa-bulk-btn" style="background: #25D366; color: #fff; font-weight: 800; border: none;" onclick="startBulkDebtWhatsapp()">📨 إرسال واتساب الآن للمطابقين</button>
            <button type="button" class="btn danger" id="debt-wa-stop-btn" style="display: none; font-weight: 700;" onclick="stopBulkDebtWhatsapp()">⏹ إيقاف الإرسال</button>
        </div>
    </form>

    <div id="debt-wa-progress-box" style="display: none; margin-top: 14px; padding: 12px; border-radius: 10px; border: 1px solid var(--line); background: var(--surface-soft, rgba(0,0,0,0.04));">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; gap: 8px; flex-wrap: wrap;">
            <strong id="debt-wa-progress-text" style="font-size: 13px;">جاري التحضير...</strong>
            <span id="debt-wa-progress-counts" class="badge">0 / 0</span>
        </div>
        <div style="width: 100%; height: 8px; background: var(--line); border-radius: 999px; overflow: hidden; margin-bottom: 10px;">
            <div id="debt-wa-progress-bar" style="width: 0%; height: 100%; background: #25D366; transition: width 0.25s ease;"></div>
        </div>
        <div id="debt-wa-log" style="max-height: 170px; overflow-y: auto; font-size: 12.5px; display: flex; flex-direction: column; gap: 4px;"></div>
    </div>
</section>

<section class="panel">
    <div class="toolbar" style="justify-content: space-between; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;">ديون مفتوحة</h3>
            <p class="muted" style="margin: 4px 0 0;">المستخدم المرتبط بفرع يرى ويسدد ديون فرعه فقط، مع إمكانية سداد وتسجيل الديون المباشرة.</p>
        </div>
        <span class="badge">المعروض <?= e(count($pagedDebts)) ?> من <?= e($debtTotal) ?></span>
    </div>
    <table>
        <thead><tr><th>العميل</th><th>الهاتف</th><th>الفرع</th><th>الفاتورة / البيان</th><th>تاريخ الدين</th><th>الأصلي</th><th>المتبقي</th><th>دفعة</th><th>واتساب</th></tr></thead>
        <tbody>
            <?php if (!$pagedDebts): ?>
                <tr><td colspan="9" class="muted" style="text-align: center;">لا توجد ديون مفتوحة مطابقة.</td></tr>
            <?php endif; ?>
            <?php foreach ($pagedDebts as $d): ?>
                <tr>
                    <td><?= e($d['customer_name']) ?></td>
                    <td><?= e($d['phone']) ?></td>
                    <td><?= e($d['location_name']) ?></td>
                    <td>
                        <?php if (empty($d['invoice_id'])): ?>
                            <span class="badge warning" style="font-size: 11.5px; font-weight: 700;">📌 دين مباشر</span>
                            <?php if (!empty($d['notes'])): ?>
                                <div style="font-size: 11.5px; color: var(--muted); margin-top: 3px; max-width: 180px;"><?= e($d['notes']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <a href="index.php?r=invoice_view&id=<?= e($d['invoice_id']) ?>"><?= e($d['invoice_number']) ?></a>
                        <?php endif; ?>
                    </td>
                    <td><?= e(format_datetime($d['invoice_created_at'])) ?></td>
                    <td><?= money($d['original_amount']) ?></td>
                    <td style="<?= (float) $d['remaining_amount'] > (float) $waDebtCfg['min_amount'] ? 'color: var(--danger, #dc2626); font-weight: 800;' : '' ?>"><?= money($d['remaining_amount']) ?></td>
                    <td>
                        <?php if (has_permission('customers_pay_debt')): ?>
                            <form method="post" class="inline pay">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="pay_debt">
                                <input type="hidden" name="debt_id" value="<?= e($d['id']) ?>">
                                <input name="amount" type="number" step="1" min="1" max="<?= e($d['remaining_amount']) ?>" placeholder="مبلغ">
                                <select name="method"><option value="cash">كاش</option><option value="instapay">انستا</option><option value="vodafone_cash">فودافون</option></select>
                                <?php if ($userLocationId === null): ?>
                                    <select name="location_id" title="فرع الشيفت المستلم" style="max-width: 120px;">
                                        <?php foreach ($locations as $l): ?>
                                            <?php if (($l['type'] ?? '') === 'online') continue; ?>
                                            <option value="<?= e($l['id']) ?>" <?= (int)($d['location_id'] ?? 0) === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input type="hidden" name="location_id" value="<?= e($userLocationId) ?>">
                                <?php endif; ?>
                                <button class="btn small">تسديد</button>
                            </form>
                        <?php else: ?>
                            <span class="muted">غير مصرح</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty(trim((string) $d['phone']))): ?>
                            <button type="button" class="btn small" style="background: #25D366; color: #fff; font-weight: 700; border: none;" onclick="sendSingleDebtWhatsapp(this, <?= (int) $d['customer_id'] ?>, <?= (int) $d['id'] ?>, <?= e(json_encode((string) $d['customer_name'])) ?>)">💬 إرسال</button>
                        <?php else: ?>
                            <span class="muted">لا يوجد رقم</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php $renderPagination($debtPage, $debtPages, $debtTotal); ?>
</section>

<!-- Modal نافذة تسجيل دين مباشر على العميل -->
<div id="direct-debt-modal" style="display:none; position:fixed; inset:0; z-index:99999; background:rgba(0,0,0,0.75); backdrop-filter:blur(4px); align-items:center; justify-content:center; padding:16px;">
    <div class="panel" style="max-width:480px; width:100%; border-radius:18px; padding:24px; box-shadow:0 25px 50px rgba(0,0,0,0.6); position:relative; text-align:right;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid var(--line); padding-bottom:10px;">
            <h3 style="margin:0; font-size:17px; font-weight:800; color:var(--primary);">➕ تسجيل دين مباشر على عميل</h3>
            <button type="button" onclick="closeDirectDebtModal()" style="background:none; border:none; font-size:24px; cursor:pointer; color:var(--muted); line-height:1;">&times;</button>
        </div>
        <p class="muted" style="font-size:13px; margin-bottom:18px;">
            تسجيل دين مباشر على حساب العميل دون الحاجة لإنشاء فاتورة أو اختيار منتجات (سلفة، باقي حساب سابق، إلخ).
        </p>
        <form method="post" action="index.php?r=customers_debts">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_direct_debt">

            <label style="display:block; margin-bottom:14px;">
                <span style="font-weight:700; display:block; margin-bottom:6px;">اختر العميل *</span>
                <select name="customer_id" required style="width:100%;">
                    <option value="">-- اختر العميل من القائمة --</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= e($c['id']) ?>"><?= e($c['name']) ?><?= $c['phone'] ? ' - ' . e($c['phone']) : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:14px;">
                <label>
                    <span style="font-weight:700; display:block; margin-bottom:6px;">مبلغ الدين (ج.م) *</span>
                    <input name="amount" type="number" step="0.5" min="1" required placeholder="المبلغ" style="width:100%;">
                </label>
                <label>
                    <span style="font-weight:700; display:block; margin-bottom:6px;">الفرع</span>
                    <select name="location_id" style="width:100%;">
                        <?php foreach ($locations as $l): ?>
                            <option value="<?= e($l['id']) ?>" <?= (int)$l['id'] === (int)$userLocationId ? 'selected' : '' ?>><?= e($l['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <label style="display:block; margin-bottom:20px;">
                <span style="font-weight:700; display:block; margin-bottom:6px;">سبب / بيان الدين (اختياري)</span>
                <input name="notes" placeholder="مثال: باقي حساب سابق / أخذ سلفة / حساب قديم" style="width:100%;">
            </label>

            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn" onclick="closeDirectDebtModal()">إلغاء</button>
                <button type="submit" class="btn primary" style="font-weight:800;">تسجيل وحفظ الدين</button>
            </div>
        </form>
    </div>
</div>

<script>
const DEBT_WA_CSRF = <?= json_encode(csrf_token()) ?>;
const DEBT_WA_SHOP_NAME = <?= json_encode($shopName) ?>;
const DEBT_WA_CUSTOMERS = <?= json_encode(array_values($debtCustomersForWa), JSON_UNESCAPED_UNICODE) ?>;
let debtWaSending = false;
let debtWaStopRequested = false;

function toggleDebtWhatsappPanel() {
    const panel = document.getElementById('debt-whatsapp-panel');
    if (!panel) return;
    if (panel.style.display === 'none') {
        panel.style.display = 'block';
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else {
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

function formatDebtAmountDisplay(val) {
    const n = Number(val) || 0;
    return Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100);
}

function getEligibleDebtWaCustomers() {
    const minEl = document.getElementById('debt-wa-min-amount');
    const minAmount = minEl ? (parseFloat(minEl.value) || 0) : 20;
    return DEBT_WA_CUSTOMERS.filter(c => {
        const phone = String(c.phone || '').trim();
        const rem = Number(c.total_remaining) || 0;
        return phone !== '' && Math.round(rem * 100) > Math.round(minAmount * 100);
    });
}

function formatDebtWaPreview(template, sample) {
    const c = sample || {
        name: 'أحمد محمد',
        total_remaining: 150,
        phone: '01012345678',
        invoice_number: 'INV-001'
    };
    const amt = formatDebtAmountDisplay(c.total_remaining);
    return String(template || '')
        .replace(/\{name\}/g, c.name || 'عميل')
        .replace(/\{amount\}/g, amt)
        .replace(/\{remaining\}/g, amt)
        .replace(/\{phone\}/g, c.phone || '')
        .replace(/\{invoice_number\}/g, c.invoice_number || 'دين مباشر')
        .replace(/\{shop_name\}/g, DEBT_WA_SHOP_NAME || 'حمزة للعطور');
}

function updateDebtWaLiveStats() {
    const minEl = document.getElementById('debt-wa-min-amount');
    const msgEl = document.getElementById('debt-wa-message');
    const badgeEl = document.getElementById('debt-wa-eligible-badge');
    const bulkBtn = document.getElementById('debt-wa-bulk-btn');
    const previewEl = document.getElementById('debt-wa-preview');

    const minAmount = minEl ? (parseFloat(minEl.value) || 0) : 20;
    const eligible = getEligibleDebtWaCustomers();

    if (badgeEl) {
        badgeEl.textContent = eligible.length + ' عميل عليهم أكثر من ' + formatDebtAmountDisplay(minAmount) + ' ج.م';
    }
    if (bulkBtn && !debtWaSending) {
        bulkBtn.textContent = '📨 إرسال واتساب الآن (' + eligible.length + ' عميل)';
    }
    if (previewEl && msgEl) {
        previewEl.textContent = formatDebtWaPreview(msgEl.value, eligible[0] || DEBT_WA_CUSTOMERS[0]);
    }
}

function insertDebtWaPlaceholder(token) {
    const msgEl = document.getElementById('debt-wa-message');
    if (!msgEl) return;
    const start = msgEl.selectionStart || 0;
    const end = msgEl.selectionEnd || 0;
    const val = msgEl.value;
    msgEl.value = val.slice(0, start) + token + val.slice(end);
    msgEl.focus();
    const pos = start + token.length;
    msgEl.setSelectionRange(pos, pos);
    updateDebtWaLiveStats();
}

function appendDebtWaLog(text, color) {
    const logEl = document.getElementById('debt-wa-log');
    if (!logEl) return;
    const line = document.createElement('div');
    line.textContent = text;
    if (color) line.style.color = color;
    logEl.appendChild(line);
    logEl.scrollTop = logEl.scrollHeight;
}

function stopBulkDebtWhatsapp() {
    debtWaStopRequested = true;
}

async function startBulkDebtWhatsapp() {
    if (debtWaSending) return;
    const minEl = document.getElementById('debt-wa-min-amount');
    const msgEl = document.getElementById('debt-wa-message');
    const autoEl = document.getElementById('debt-wa-auto-send');
    const minAmount = minEl ? (parseFloat(minEl.value) || 0) : 20;
    const message = msgEl ? msgEl.value.trim() : '';

    if (!message) {
        alert('الرجاء كتابة نص الرسالة أولاً.');
        if (msgEl) msgEl.focus();
        return;
    }

    const targets = getEligibleDebtWaCustomers();
    if (targets.length === 0) {
        alert('لا يوجد عملاء ضمن الفلتر الحالي لديهم رقم هاتف ودين مفتوح أكبر من ' + formatDebtAmountDisplay(minAmount) + ' ج.م.');
        return;
    }

    if (!confirm('سيتم حفظ الرسالة والإعدادات وإرسال تذكير واتساب إلى ' + targets.length + ' عميل يتجاوز دينهم ' + formatDebtAmountDisplay(minAmount) + ' ج.م. هل تريد المتابعة؟')) {
        return;
    }

    debtWaSending = true;
    debtWaStopRequested = false;

    const bulkBtn = document.getElementById('debt-wa-bulk-btn');
    const stopBtn = document.getElementById('debt-wa-stop-btn');
    const progressBox = document.getElementById('debt-wa-progress-box');
    const progressText = document.getElementById('debt-wa-progress-text');
    const progressCounts = document.getElementById('debt-wa-progress-counts');
    const progressBar = document.getElementById('debt-wa-progress-bar');
    const logEl = document.getElementById('debt-wa-log');

    if (bulkBtn) bulkBtn.disabled = true;
    if (stopBtn) stopBtn.style.display = 'inline-flex';
    if (progressBox) progressBox.style.display = 'block';
    if (logEl) logEl.innerHTML = '';

    try {
        await fetch('index.php?r=api_save_debt_whatsapp_settings', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf: DEBT_WA_CSRF,
                min_amount: minAmount,
                message: message,
                auto_send: !!(autoEl && autoEl.checked)
            })
        });
    } catch (e) {}

    let sentCount = 0;
    let failedCount = 0;

    for (let i = 0; i < targets.length; i++) {
        if (debtWaStopRequested) {
            appendDebtWaLog('⏹ تم إيقاف الإرسال يدوياً.', '#d97706');
            break;
        }
        const target = targets[i];
        if (progressText) {
            progressText.textContent = 'جاري الإرسال إلى: ' + target.name + ' (' + target.phone + ')...';
        }

        try {
            const res = await fetch('index.php?r=api_send_debt_whatsapp', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    csrf: DEBT_WA_CSRF,
                    customer_id: target.customer_id,
                    message: message
                })
            });
            const data = await res.json();
            if (data && data.success) {
                sentCount++;
                appendDebtWaLog('✅ ' + target.name + ' (' + target.phone + ') — متبقي ' + formatDebtAmountDisplay(target.total_remaining) + ' ج.م', '#16a34a');
            } else {
                failedCount++;
                appendDebtWaLog('❌ ' + target.name + ': ' + ((data && data.error) ? data.error : 'تعذر الإرسال'), '#dc2626');
            }
        } catch (err) {
            failedCount++;
            appendDebtWaLog('❌ ' + target.name + ': خطأ في الاتصال (' + err.message + ')', '#dc2626');
        }

        const done = i + 1;
        if (progressCounts) {
            progressCounts.textContent = done + ' / ' + targets.length + ' (نجح: ' + sentCount + ' | فشل: ' + failedCount + ')';
        }
        if (progressBar) {
            progressBar.style.width = Math.round((done / targets.length) * 100) + '%';
        }

        if (i + 1 < targets.length && !debtWaStopRequested) {
            await new Promise(r => setTimeout(r, 400));
        }
    }

    if (progressText) {
        progressText.textContent = debtWaStopRequested
            ? ('توقف الإرسال — نجح: ' + sentCount + ' ، فشل: ' + failedCount)
            : ('اكتمل الإرسال — تم بنجاح: ' + sentCount + ' ، فشل: ' + failedCount);
    }

    debtWaSending = false;
    if (bulkBtn) bulkBtn.disabled = false;
    if (stopBtn) stopBtn.style.display = 'none';
    updateDebtWaLiveStats();
}

async function sendSingleDebtWhatsapp(btn, customerId, debtId, customerName) {
    const msgEl = document.getElementById('debt-wa-message');
    const customMsg = msgEl ? msgEl.value.trim() : '';
    if (!customMsg) {
        alert('الرجاء كتابة نص الرسالة أولاً.');
        if (msgEl) msgEl.focus();
        return;
    }
    if (!confirm('هل تريد إرسال رسالة تذكير واتساب للعميل "' + customerName + '" الآن؟')) {
        return;
    }

    const oldText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '⏳ جاري الإرسال...';

    try {
        const res = await fetch('index.php?r=api_send_debt_whatsapp', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf: DEBT_WA_CSRF,
                customer_id: customerId,
                debt_id: debtId,
                message: customMsg
            })
        });
        const data = await res.json();
        if (data && data.success) {
            btn.innerHTML = '✅ تم الإرسال';
            btn.disabled = false;
        } else {
            btn.innerHTML = oldText;
            btn.disabled = false;
            alert('❌ ' + ((data && data.error) ? data.error : 'تعذر إرسال الرسالة عبر الواتساب.'));
        }
    } catch (err) {
        btn.innerHTML = oldText;
        btn.disabled = false;
        alert('❌ فشل الاتصال بخدمة الواتساب: ' + err.message);
    }
}

document.addEventListener('DOMContentLoaded', updateDebtWaLiveStats);

function openDirectDebtModal() {
    const modal = document.getElementById('direct-debt-modal');
    if (modal) {
        if (modal.parentNode !== document.body) {
            document.body.appendChild(modal);
        }
        modal.style.display = 'flex';
    }
}
function closeDirectDebtModal() {
    const modal = document.getElementById('direct-debt-modal');
    if (modal) modal.style.display = 'none';
}
</script>

