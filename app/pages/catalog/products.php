<?php
$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'type' => $_GET['type'] ?? '',
    'unit' => $_GET['unit'] ?? '',
    'perfume_family' => $_GET['perfume_family'] ?? '',
    'quality_grade' => $_GET['quality_grade'] ?? '',
    'size_ml' => $_GET['size_ml'] ?? '',
    'barcode_status' => $_GET['barcode_status'] ?? '',
];
$perPage = 50;
$totalProducts = product_rows_count($filters);
$totalPages = max(1, (int) ceil($totalProducts / $perPage));
$page = max(1, min($totalPages, (int) ($_GET['page'] ?? 1)));
$products = product_rows($filters + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage]);
$typeLabels = product_type_labels();
$familyLabels = perfume_family_labels();
$qualityLabels = quality_grade_labels();
$canEdit = has_permission('products_edit');
$canDelete = has_permission('products_delete');
$baseFilterParams = array_filter($filters, static fn ($v) => $v !== '');
$returnQuery = http_build_query($baseFilterParams + ($page > 1 ? ['page' => $page] : []));
?>
<section class="page-head">
    <div>
        <h2>المنتجات</h2>
        <p>عرض وفلترة المنتجات. كل حجم أو كوتة يعتبر منتج منفصل وله باركود خاص.</p>
    </div>
    <?php if (has_permission('products_add')): ?>
        <a class="btn primary" href="index.php?r=product_create">+ إضافة منتج جديد</a>
    <?php endif; ?>
</section>

<form class="panel product-filter-grid" method="get">
    <input type="hidden" name="r" value="products">
    <label>بحث<input name="q" value="<?= e($filters['q']) ?>" placeholder="اسم / باركود"></label>
    <label>النوع<select name="type"><option value="">الكل</option><?php foreach ($typeLabels as $v => $l): ?><option value="<?= e($v) ?>" <?= $filters['type'] === $v ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>الوحدة<select name="unit"><option value="">الكل</option><option value="unit" <?= $filters['unit'] === 'unit' ? 'selected' : '' ?>>قطعة</option><option value="gram" <?= $filters['unit'] === 'gram' ? 'selected' : '' ?>>جرام</option></select></label>
    <label>عائلة العطر<select name="perfume_family"><option value="">الكل</option><?php foreach ($familyLabels as $v => $l): ?><option value="<?= e($v) ?>" <?= $filters['perfume_family'] === $v ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>الكوتة<select name="quality_grade"><option value="">الكل</option><?php foreach ($qualityLabels as $v => $l): ?><option value="<?= e($v) ?>" <?= $filters['quality_grade'] === $v ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>الحجم ml<input name="size_ml" type="number" step="1" min="0" value="<?= e($filters['size_ml']) ?>" placeholder="مثال 100"></label>
    <label>الباركود<select name="barcode_status"><option value="">الكل</option><option value="with_barcode" <?= $filters['barcode_status'] === 'with_barcode' ? 'selected' : '' ?>>له باركود</option><option value="without_barcode" <?= $filters['barcode_status'] === 'without_barcode' ? 'selected' : '' ?>>بدون باركود</option></select></label>
    <div style="display:flex; gap:8px; align-items:end;"><button class="btn primary">تصفية</button><a class="btn" href="index.php?r=products">إعادة ضبط</a></div>
</form>

<style>
.product-row-selected {
    background: rgba(239, 68, 68, 0.08) !important;
}
.products-bulk-bar {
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

<div class="panel product-list-panel">
    <?php if ($canDelete && $products): ?>
        <form id="single-delete-product-form" method="post" action="index.php?r=products" style="display: none;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="single-delete-product-id" value="">
        </form>
        <form id="bulk-delete-products-form" method="post" action="index.php?r=products" style="display: none;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="bulk_delete">
            <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
            <div id="bulk-delete-ids-container"></div>
        </form>
        <div class="products-bulk-bar" id="products-bulk-bar">
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <span class="badge" id="selected-products-count">المحدد: 0 من <?= count($products) ?></span>
                <button type="button" class="btn small" id="toggle-all-products-btn" onclick="toggleSelectAllProductsBtn()">تحديد الكل</button>
                <span class="muted" style="font-size: 12px;">يمكنك استخدام Shift لتحديد مجموعة متتالية</span>
            </div>
            <button type="button" class="btn small danger" id="bulk-delete-submit-btn" onclick="submitBulkDeleteProducts()" disabled>
                🗑️ حذف المحدد (0)
            </button>
        </div>
    <?php endif; ?>

    <table data-no-pagination>
        <thead>
            <tr>
                <?php if ($canDelete): ?>
                    <th style="width: 38px; text-align: center;">
                        <input type="checkbox" id="select-all-products" title="تحديد / إلغاء تحديد الكل" style="width: 17px; height: 17px; cursor: pointer;">
                    </th>
                <?php endif; ?>
                <th>المنتج</th>
                <th>النوع</th>
                <th>الوحدة</th>
                <th>العائلة</th>
                <th>الكوتة</th>
                <th>الحجم</th>
                <th>السعر</th>
                <th>حد المخزون</th>
                <th>الباركود</th>
                <th>إجراءات</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$products): ?>
            <tr><td colspan="<?= $canDelete ? 11 : 10 ?>" class="muted" style="text-align:center; padding:20px;">لا توجد منتجات مطابقة للفلاتر.</td></tr>
        <?php else: ?>
            <?php foreach ($products as $p): ?>
                <tr>
                    <?php if ($canDelete): ?>
                        <td style="text-align: center;">
                            <input type="checkbox" class="product-select-cb" value="<?= (int)$p['id'] ?>" style="width: 17px; height: 17px; cursor: pointer;">
                        </td>
                    <?php endif; ?>
                    <td><strong><?= e($p['name']) ?></strong></td>
                    <td><span class="badge"><?= e(product_type_label($p['type'])) ?></span></td>
                    <td><?= e(product_unit_label($p['unit'])) ?></td>
                    <td><?= $p['perfume_family'] ? e(perfume_family_label($p['perfume_family'])) : '-' ?></td>
                    <td><?= e($p['quality_grade'] ?: '-') ?></td>
                    <td><?= $p['size_ml'] ? e((int)$p['size_ml'] . 'ml') : '-' ?></td>
                    <td><?= money($p['sale_price']) ?></td>
                    <td><?= e(qty($p['min_stock'] ?? 0)) ?></td>
                    <td><code><?= e($p['barcode'] ?: '-') ?></code></td>
                    <td class="actions">
                        <?php if ($canEdit): ?><a class="btn small" href="index.php?r=product_edit&id=<?= e($p['id']) ?>">تعديل</a><?php endif; ?>
                        <?php if ($canDelete): ?><button type="button" class="btn small danger" onclick="deleteSingleProduct(<?= (int)$p['id'] ?>)">حذف</button><?php endif; ?>
                        <a class="btn small primary" href="index.php?r=print_barcode&id=<?= e($p['id']) ?>">طباعة</a>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <?php if ($totalPages > 1): ?>
        <?php
        $buildPageUrl = static function (int $target) use ($baseFilterParams): string {
            $params = ['r' => 'products'] + $baseFilterParams + ['page' => $target];
            return 'index.php?' . http_build_query($params);
        };
        ?>
        <div class="toolbar" style="justify-content: space-between; margin-top: 12px; padding: 10px 14px;">
            <span class="badge">صفحة <?= e($page) ?> من <?= e($totalPages) ?> — الإجمالي <?= e($totalProducts) ?> صنف</span>
            <div class="actions" style="display: flex; gap: 6px; align-items: center;">
                <?php if ($page > 1): ?>
                    <a class="btn small" href="<?= e($buildPageUrl(1)) ?>">&laquo;</a>
                    <a class="btn small" href="<?= e($buildPageUrl($page - 1)) ?>">السابق</a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                    <a class="btn small" href="<?= e($buildPageUrl($page + 1)) ?>">التالي</a>
                    <a class="btn small" href="<?= e($buildPageUrl($totalPages)) ?>">&raquo;</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($canDelete && $products): ?>
<script>
function deleteSingleProduct(productId) {
    if (!confirm('هل أنت متأكد من حذف هذا المنتج؟')) return;
    const idInp = document.getElementById('single-delete-product-id');
    const form = document.getElementById('single-delete-product-form');
    if (idInp && form) {
        idInp.value = String(productId);
        form.submit();
    }
}
(function () {
    const selectAllCb = document.getElementById('select-all-products');
    const toggleBtn = document.getElementById('toggle-all-products-btn');
    const countBadge = document.getElementById('selected-products-count');
    const deleteBtn = document.getElementById('bulk-delete-submit-btn');
    const totalCount = <?= count($products) ?>;
    let lastCheckedIndex = null;

    function getCheckboxes() {
        return Array.from(document.querySelectorAll('.product-select-cb'));
    }

    function updateBulkSelectionUI() {
        const cbs = getCheckboxes();
        const checked = cbs.filter(cb => cb.checked);
        const count = checked.length;

        cbs.forEach(cb => {
            const tr = cb.closest('tr');
            if (tr) tr.classList.toggle('product-row-selected', cb.checked);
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

    window.toggleSelectAllProductsBtn = function () {
        const cbs = getCheckboxes();
        const allChecked = cbs.length > 0 && cbs.every(cb => cb.checked);
        cbs.forEach(cb => { cb.checked = !allChecked; });
        updateBulkSelectionUI();
    };

    window.submitBulkDeleteProducts = function () {
        const checked = getCheckboxes().filter(cb => cb.checked);
        if (checked.length === 0) {
            alert('يرجى تحديد منتج واحد على الأقل للحذف.');
            return;
        }
        if (!confirm('هل أنت متأكد من حذف ' + checked.length + ' منتج محدد؟\nملاحظة: المنتجات المرتبطة بفواتير أو حركات مخزن سيتم تعطيلها وإخفاؤها تلقائياً.')) {
            return;
        }
        const container = document.getElementById('bulk-delete-ids-container');
        const form = document.getElementById('bulk-delete-products-form');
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
