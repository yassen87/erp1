<?php
$locations  = all_locations();
$users      = all_users();
$customers  = all_customers();
$userLocationId = current_user_location_id();
if ($userLocationId !== null) {
    $locations = array_values(array_filter($locations, fn ($l) => (int) $l['id'] === $userLocationId));
    $users = array_values(array_filter($users, fn ($u) => (int) ($u['location_id'] ?? 0) === $userLocationId || (int) $u['id'] === (int) current_user()['id']));
}

$today = date('Y-m-d');

$search         = trim((string) ($_GET['q']              ?? ''));
$location_id    = trim((string) ($_GET['location_id']    ?? ''));
$user_id        = trim((string) ($_GET['user_id']        ?? ''));
$customer_id    = trim((string) ($_GET['customer_id']    ?? ''));
$payment_method = trim((string) ($_GET['payment_method'] ?? ''));
$min_total      = trim((string) ($_GET['min_total']      ?? ''));
// Default to today if no date is provided (first load) — empty string = no filter on explicit reset
$start_date = isset($_GET['start_date']) ? trim((string) $_GET['start_date']) : $today;
$end_date   = isset($_GET['end_date'])   ? trim((string) $_GET['end_date'])   : $today;

if ($userLocationId !== null) {
    $location_id = (string)$userLocationId;
}

$invoices = search_invoices([
    'q'              => $search,
    'location_id'    => $location_id,
    'user_id'        => $user_id,
    'customer_id'    => $customer_id,
    'payment_method' => $payment_method,
    'min_total'      => $min_total,
    'start_date'     => $start_date,
    'end_date'       => $end_date,
]);
$gramsWarningMap = invoices_with_grams_warnings(array_map(static fn ($inv) => (int) $inv['id'], $invoices));

$paymentMethods = [
    'cash'          => __('كاش / نقداً'),
    'instapay'      => 'InstaPay',
    'vodafone_cash' => 'Vodafone Cash',
];

$canDelete = has_permission('manager');
$returnParams = [
    'start_date' => $start_date,
    'end_date'   => $end_date,
];
foreach ([
    'q'              => $search,
    'location_id'    => $location_id,
    'user_id'        => $user_id,
    'customer_id'    => $customer_id,
    'payment_method' => $payment_method,
    'min_total'      => $min_total,
] as $k => $v) {
    if ($v !== '') {
        $returnParams[$k] = $v;
    }
}
$returnQuery = http_build_query($returnParams);
?>
<section class="page-head">
    <div>
        <h2><?= e(__('الفواتير وسجل المبيعات')) ?></h2>
        <p><?= e(__('بحث واستعراض الفواتير مع التصفية بالموظف والعميل وطريقة الدفع والتاريخ.')) ?></p>
    </div>
</section>

<form class="panel" method="get" id="invoices-filter-form"
      style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; align-items: end; overflow: visible; position: relative; z-index: 10;">
    <input type="hidden" name="r" value="invoices">

    <!-- Search box -->
    <label><?= e(__('بحث في الفواتير')) ?>
        <input name="q" id="inv-q" value="<?= e($search) ?>"
               placeholder="<?= e(__('رقم الفاتورة / اسم العميل')) ?>">
    </label>

    <!-- Location -->
    <?php if ($userLocationId === null): ?>
    <label><?= e(__('الفرع / الموقع')) ?>
        <select name="location_id" id="inv-location">
            <option value=""><?= e(__('كل الفروع')) ?></option>
            <?php foreach ($locations as $l): ?>
                <option value="<?= e($l['id']) ?>" <?= $location_id === (string)$l['id'] ? 'selected' : '' ?>>
                    <?= e($l['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php else: ?>
        <input type="hidden" name="location_id" value="<?= $userLocationId ?>">
    <?php endif; ?>

    <!-- Employee / User -->
    <label><?= e(__('الموظف')) ?>
        <select name="user_id" id="inv-user">
            <option value=""><?= e(__('كل الموظفين')) ?></option>
            <?php foreach ($users as $u): ?>
                <option value="<?= e($u['id']) ?>" <?= $user_id === (string)$u['id'] ? 'selected' : '' ?>>
                    <?= e($u['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <!-- Customer -->
    <label><?= e(__('العميل')) ?>
        <select name="customer_id" id="inv-customer">
            <option value=""><?= e(__('كل العملاء')) ?></option>
            <?php foreach ($customers as $c): ?>
                <option value="<?= e($c['id']) ?>" <?= $customer_id === (string)$c['id'] ? 'selected' : '' ?>>
                    <?= e($c['name']) ?><?= $c['phone'] ? ' - ' . e($c['phone']) : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <!-- Payment Method -->
    <label><?= e(__('طريقة الدفع')) ?>
        <select name="payment_method" id="inv-payment">
            <option value=""><?= e(__('كل طرق الدفع')) ?></option>
            <?php foreach ($paymentMethods as $val => $label): ?>
                <option value="<?= e($val) ?>" <?= $payment_method === $val ? 'selected' : '' ?>>
                    <?= e($label) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <!-- Start Date -->
    <label><?= e(__('من تاريخ')) ?>
        <input type="date" name="start_date" id="inv-start" value="<?= e($start_date) ?>">
    </label>

    <!-- End Date -->
    <label><?= e(__('إلى تاريخ')) ?>
        <input type="date" name="end_date" id="inv-end" value="<?= e($end_date) ?>">
    </label>

    <!-- Min Amount -->
    <label>المبلغ أكبر من (ج.م)
        <input type="number" step="any" min="0" name="min_total" id="inv-min-total" value="<?= e($min_total) ?>" placeholder="مثال: 500">
    </label>

    <!-- Actions -->
    <div style="display: flex; gap: 6px; align-items: end;">
        <button class="btn primary" style="flex: 1;"><?= e(__('تصفية')) ?></button>
        <a class="btn" href="index.php?r=invoices&start_date=&end_date=" style="text-align: center; flex: 1;"><?= e(__('إعادة ضبط')) ?></a>
    </div>
</form>

<style>
.invoice-row-selected {
    background: rgba(239, 68, 68, 0.08) !important;
}
.invoices-bulk-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 10px 14px;
    margin-bottom: 12px;
    border-radius: 10px;
    background: var(--surface-soft, rgba(255,255,255,0.03));
    border: 1px solid var(--line);
}
</style>

<div class="panel" style="margin-top: 0;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
        <strong style="font-size: 13px; color: var(--muted);">
            <?= e(__('إجمالي النتائج')) ?>: <span style="color: var(--ink);"><?= count($invoices) ?></span>
        </strong>
        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            <a class="btn small" href="index.php?r=invoices&<?= e($returnQuery) ?>&export=excel" style="background:#16a34a; color:#fff; border:none;">📥 تصدير Excel</a>
            <a class="btn small" href="index.php?r=invoices&<?= e($returnQuery) ?>&export=pdf" target="_blank" style="background:#dc2626; color:#fff; border:none;">📄 تصدير PDF</a>
            <?php if ($invoices): ?>
                <button type="button" class="btn small primary" id="btn-draw-random-invoice" onclick="drawRandomInvoice()">🎲 سحب عشوائي على فاتورة (<span id="draw-remaining-count"><?= count($invoices) ?></span>)</button>
                <button type="button" class="btn small" id="btn-reset-draw" onclick="resetInvoiceDraw()" style="display:none;">🔄 إعادة السحب</button>
            <?php endif; ?>
        </div>
    </div>

    <div id="invoice-draw-result" style="display:none; margin-bottom:14px; padding:16px; border-radius:12px; border:2px solid var(--primary, #b98418); background:linear-gradient(135deg, rgba(185,132,24,0.10), transparent);">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
            <strong style="font-size:16px; color:var(--primary-dark, #7c5810);">🏆 الفاتورة الفائزة في السحب العشوائي</strong>
            <span class="badge" id="draw-round-badge"></span>
        </div>
        <div id="draw-winner-card" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; font-size:13.5px;"></div>
        <div id="draw-history-wrap" style="margin-top:10px; padding-top:8px; border-top:1px dashed var(--line); font-size:12px; color:var(--muted);"></div>
    </div>

    <?php if ($canDelete && $invoices): ?>
        <form id="bulk-delete-invoices-real-form" method="post" action="index.php?r=invoices" style="display: none;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="bulk_delete_invoices">
            <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
            <div id="bulk-delete-invoices-ids-container"></div>
        </form>
        <div class="invoices-bulk-bar" id="invoices-bulk-bar">
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <span class="badge" id="selected-invoices-count">المحدد: 0 من <?= count($invoices) ?></span>
                <button type="button" class="btn small" id="toggle-all-invoices-btn" onclick="toggleSelectAllInvoicesBtn()">تحديد الكل</button>
                <span class="muted" style="font-size: 12px;">يمكنك استخدام Shift لتحديد مجموعة متتالية</span>
            </div>
            <button type="button" class="btn small danger" id="bulk-delete-invoices-btn" onclick="submitBulkDeleteInvoices()" disabled>
                🗑️ حذف المحدد (0)
            </button>
        </div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <?php if ($canDelete): ?>
                    <th style="width: 38px; text-align: center;">
                        <input type="checkbox" id="select-all-invoices" title="تحديد / إلغاء تحديد الكل" style="width: 17px; height: 17px; cursor: pointer;">
                    </th>
                <?php endif; ?>
                <th><?= e(__('رقم الفاتورة')) ?></th>
                <th><?= e(__('الحالة')) ?></th>
                <th><?= e(__('الموقع')) ?></th>
                <th><?= e(__('الموظف')) ?></th>
                <th><?= e(__('العميل')) ?></th>
                <th><?= e(__('الإجمالي')) ?></th>
                <th><?= e(__('المتبقي')) ?></th>
                <th><?= e(__('تحذيرات')) ?></th>
                <th><?= e(__('ملاحظات')) ?></th>
                <th><?= e(__('التاريخ')) ?></th>
                <th><?= e(__('إجراء')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if ($invoices): ?>
                <?php foreach ($invoices as $i): ?>
                    <tr>
                        <?php if ($canDelete): ?>
                            <td style="text-align: center;">
                                <input type="checkbox" class="invoice-select-cb" value="<?= (int) $i['id'] ?>" style="width: 17px; height: 17px; cursor: pointer;">
                            </td>
                        <?php endif; ?>
                        <td><strong><?= e($i['invoice_number']) ?></strong></td>
                        <td><span class="badge"><?= e(__($i['status'])) ?></span></td>
                        <td><?= e($i['location_name']) ?></td>
                        <td><?= e($i['user_name']) ?></td>
                        <td><?= e($i['customer_name'] ?: __('زبون عابر')) ?></td>
                        <td><?= money($i['total']) ?></td>
                        <td><?= money($i['due_total']) ?></td>
                        <td><?php if (!empty($gramsWarningMap[(int) $i['id']])): ?><span class="badge" style="background-color: var(--warning); color: white;" title="تحذير: تم التعديل على الكميات الافتراضية للجرامات">⚠ تحذير جرامات</span><?php else: ?><span style="color: var(--muted);">-</span><?php endif; ?></td>
                        <td>
                            <div class="notes-wrapper" id="notes-w-<?= $i['id'] ?>">
                                <span class="notes-text"><?= e($i['notes'] ?: '-') ?></span>
                                <?php if (date('Y-m-d', strtotime($i['created_at'])) === $today && has_permission('invoices_notes')): ?>
                                    <button type="button" class="btn-edit-note" onclick="toggleEditNote(<?= $i['id'] ?>)" title="<?= e(__('تعديل الملاحظة')) ?>">✏️</button>
                                    <form class="notes-edit-form hidden" id="notes-f-<?= $i['id'] ?>" method="post">
                                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="update_notes">
                                        <input type="hidden" name="invoice_id" value="<?= $i['id'] ?>">
                                        <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                                        <input name="notes" value="<?= e($i['notes']) ?>" class="input-inline-notes" style="width: 140px; padding: 2px 4px; font-size:11.5px;">
                                        <button class="btn primary small" style="padding: 2px 6px; font-size: 11px;"><?= e(__('حفظ')) ?></button>
                                        <button type="button" class="btn small" onclick="toggleEditNote(<?= $i['id'] ?>)" style="padding: 2px 6px; font-size: 11px;"><?= e(__('إلغاء')) ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td><?= e(format_datetime($i['created_at'])) ?></td>
                        <td style="display:flex;gap:5px;align-items:center;flex-wrap:wrap;">
                            <a class="btn small" href="index.php?r=invoice_view&id=<?= e($i['id']) ?>"><?= e(__('عرض / تعديل الدفع')) ?></a>
                            <?php if ($canDelete): ?>
                            <form method="post" style="display:inline;" onsubmit="return confirm('⚠️ تحذير: سيتم حذف الفاتورة #<?= e($i['invoice_number']) ?> وإرجاع المخزون. هل أنت متأكد؟');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete_invoice">
                                <input type="hidden" name="invoice_id" value="<?= e($i['id']) ?>">
                                <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                                <button class="btn small danger" type="submit" title="حذف الفاتورة وإرجاع المخزون">🗑 حذف</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="<?= $canDelete ? 12 : 11 ?>" style="text-align: center; padding: 30px; color: var(--muted);">
                        <?= e(__('لا توجد فواتير مطابقة للفلاتر المحددة.')) ?>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const userSelect     = document.getElementById('inv-user');
    const customerSelect = document.getElementById('inv-customer');
    if (userSelect)     makeSelectSearchable(userSelect);
    if (customerSelect) makeSelectSearchable(customerSelect);
});
</script>

<?php if ($canDelete && $invoices): ?>
<script>
(function () {
    const selectAllCb = document.getElementById('select-all-invoices');
    const toggleBtn = document.getElementById('toggle-all-invoices-btn');
    const countBadge = document.getElementById('selected-invoices-count');
    const deleteBtn = document.getElementById('bulk-delete-invoices-btn');
    const totalCount = <?= count($invoices) ?>;
    let lastCheckedIndex = null;

    function getCheckboxes() {
        return Array.from(document.querySelectorAll('.invoice-select-cb'));
    }

    function updateBulkSelectionUI() {
        const cbs = getCheckboxes();
        const checked = cbs.filter(cb => cb.checked);
        const count = checked.length;

        cbs.forEach(cb => {
            const tr = cb.closest('tr');
            if (tr) tr.classList.toggle('invoice-row-selected', cb.checked);
        });

        if (selectAllCb) {
            selectAllCb.checked = count > 0 && count === cbs.length;
            selectAllCb.indeterminate = count > 0 && count < cbs.length;
        }
        if (toggleBtn) {
            toggleBtn.textContent = (count > 0 && count === cbs.length) ? 'إلغاء تحديد الكل' : 'تحديد الكل';
        }
        if (countBadge) {
            countBadge.textContent = 'المحدد: ' + count + ' من ' + totalCount;
        }
        if (deleteBtn) {
            deleteBtn.disabled = count === 0;
            deleteBtn.textContent = '🗑️ حذف المحدد (' + count + ')';
        }
    }

    if (selectAllCb) {
        selectAllCb.addEventListener('change', function () {
            const checked = selectAllCb.checked;
            getCheckboxes().forEach(cb => { cb.checked = checked; });
            updateBulkSelectionUI();
        });
    }

    getCheckboxes().forEach((cb, index) => {
        cb.addEventListener('click', function (e) {
            if (e.shiftKey && lastCheckedIndex !== null) {
                const cbs = getCheckboxes();
                const start = Math.min(lastCheckedIndex, index);
                const end = Math.max(lastCheckedIndex, index);
                for (let i = start; i <= end; i++) {
                    cbs[i].checked = cb.checked;
                }
            }
            lastCheckedIndex = index;
            updateBulkSelectionUI();
        });
    });

    window.toggleSelectAllInvoicesBtn = function () {
        const cbs = getCheckboxes();
        const allChecked = cbs.length > 0 && cbs.every(cb => cb.checked);
        cbs.forEach(cb => { cb.checked = !allChecked; });
        updateBulkSelectionUI();
    };

    window.submitBulkDeleteInvoices = function () {
        const checked = getCheckboxes().filter(cb => cb.checked);
        if (checked.length === 0) {
            alert('يرجى تحديد فاتورة واحدة على الأقل للحذف.');
            return;
        }
        if (!confirm('⚠️ تحذير: سيتم حذف ' + checked.length + ' فاتورة محددة وإرجاع المخزون بالكامل. هل أنت متأكد؟')) {
            return;
        }
        const container = document.getElementById('bulk-delete-invoices-ids-container');
        const form = document.getElementById('bulk-delete-invoices-real-form');
        if (!container || !form) return;
        container.innerHTML = '';
        checked.forEach(cb => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'ids[]';
            input.value = cb.value;
            container.appendChild(input);
        });
        form.submit();
    };

    updateBulkSelectionUI();
})();
</script>
<?php endif; ?>

<script>
const DRAW_INVOICES = <?= json_encode(array_values(array_map(static fn ($inv) => [
    'id'             => (int) $inv['id'],
    'invoice_number' => (string) $inv['invoice_number'],
    'customer_name'  => (string) ($inv['customer_name'] ?: 'زبون عابر'),
    'customer_phone' => (string) ($inv['customer_phone'] ?: ''),
    'total'          => number_format((float) $inv['total'], 2),
    'location_name'  => (string) $inv['location_name'],
    'user_name'      => (string) $inv['user_name'],
    'created_at'     => format_datetime($inv['created_at']),
], $invoices)), JSON_UNESCAPED_UNICODE) ?>;

const DRAW_STORAGE_KEY = 'erp_inv_draw_' + <?= json_encode(md5($returnQuery)) ?>;
let drawnIds = new Set();
let drawHistory = [];

try {
    const saved = sessionStorage.getItem(DRAW_STORAGE_KEY);
    if (saved) {
        const parsed = JSON.parse(saved);
        if (Array.isArray(parsed.ids)) drawnIds = new Set(parsed.ids);
        if (Array.isArray(parsed.history)) drawHistory = parsed.history;
    }
} catch (e) {}

function escDraw(s) {
    return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function saveDrawState() {
    try {
        sessionStorage.setItem(DRAW_STORAGE_KEY, JSON.stringify({
            ids: Array.from(drawnIds),
            history: drawHistory
        }));
    } catch (e) {}
}

function updateDrawUI() {
    const remEl = document.getElementById('draw-remaining-count');
    const resetBtn = document.getElementById('btn-reset-draw');
    const drawBtn = document.getElementById('btn-draw-random-invoice');
    const remaining = DRAW_INVOICES.filter(i => !drawnIds.has(i.id)).length;
    if (remEl) remEl.textContent = String(remaining);
    if (resetBtn) resetBtn.style.display = drawnIds.size > 0 ? 'inline-flex' : 'none';
    if (drawBtn) drawBtn.disabled = remaining === 0;
}

function renderDrawWinner(winner) {
    const box = document.getElementById('invoice-draw-result');
    const card = document.getElementById('draw-winner-card');
    const badge = document.getElementById('draw-round-badge');
    const hist = document.getElementById('draw-history-wrap');
    if (!box || !card) return;

    box.style.display = 'block';
    if (badge) badge.textContent = `السحب رقم ${drawHistory.length} من ${DRAW_INVOICES.length}`;

    const phoneHtml = winner.customer_phone
        ? `<a href="tel:${escDraw(winner.customer_phone)}" style="color:var(--primary); font-weight:700;">${escDraw(winner.customer_phone)}</a>`
        : '<span class="muted">غير مسجل</span>';

    card.innerHTML = `
        <div><span class="muted">رقم الفاتورة:</span><br><a href="index.php?r=invoice_view&id=${winner.id}" target="_blank" style="font-weight:800; font-size:15px; color:var(--primary);">#${escDraw(winner.invoice_number)}</a></div>
        <div><span class="muted">اسم العميل:</span><br><strong>${escDraw(winner.customer_name)}</strong></div>
        <div><span class="muted">هاتف العميل:</span><br>${phoneHtml}</div>
        <div><span class="muted">قيمة الفاتورة:</span><br><strong style="color:var(--success);">${escDraw(winner.total)} ج.م</strong></div>
        <div><span class="muted">الفرع / الموظف:</span><br>${escDraw(winner.location_name)} (${escDraw(winner.user_name)})</div>
        <div><span class="muted">التاريخ:</span><br>${escDraw(winner.created_at)}</div>
    `;

    if (hist && drawHistory.length > 0) {
        hist.innerHTML = '<strong>الفواتير المسحوبة (بدون تكرار):</strong> ' + drawHistory.map((h, idx) =>
            `<span class="badge" style="margin:2px;">#${idx + 1}: ${escDraw(h.invoice_number)} (${escDraw(h.customer_name)})</span>`
        ).join(' ');
    }
}

window.drawRandomInvoice = function () {
    const pool = DRAW_INVOICES.filter(i => !drawnIds.has(i.id));
    if (pool.length === 0) {
        alert('تم السحب على جميع الفواتير المطابقة! اضغط "إعادة السحب" للبدء من جديد.');
        return;
    }
    const buf = new Uint32Array(1);
    window.crypto.getRandomValues(buf);
    const winner = pool[buf[0] % pool.length];
    drawnIds.add(winner.id);
    drawHistory.push(winner);
    saveDrawState();
    updateDrawUI();
    renderDrawWinner(winner);
};

window.resetInvoiceDraw = function () {
    drawnIds.clear();
    drawHistory = [];
    saveDrawState();
    updateDrawUI();
    const box = document.getElementById('invoice-draw-result');
    if (box) box.style.display = 'none';
};

document.addEventListener('DOMContentLoaded', () => {
    updateDrawUI();
    if (drawHistory.length > 0) {
        renderDrawWinner(drawHistory[drawHistory.length - 1]);
    }
});
</script>
