<?php
$activeTab = (string)($_GET['tab'] ?? 'orders');
$statusFilter = (string)($_GET['status'] ?? '');
$cfg = wa_bot_config();
$catalogItems = wa_bot_list_catalog(false);
$pendingOrders = wa_bot_list_pending_orders($statusFilter);
$handoffs = wa_bot_list_handoffs();
$statusLabels = wa_bot_status_labels();
$familyLabels = wa_bot_family_labels();
$genderLabels = wa_bot_gender_labels();

$openHandoffsCount = count(array_filter($handoffs, static fn($h) => ($h['status'] ?? '') === 'open'));
$pendingCount = count(array_filter(wa_bot_list_pending_orders(''), static fn($o) => ($o['status'] ?? '') === 'pending'));

$erpProducts = [];
$erpRecipes = [];
try {
    $erpProducts = pdo()->query("SELECT id, name, type, sale_price, size_ml FROM products WHERE is_active = 1 ORDER BY name LIMIT 300")->fetchAll() ?: [];
} catch (Throwable $e) {}
try {
    $erpRecipes = pdo()->query("SELECT id, name, sale_price FROM recipes ORDER BY name LIMIT 300")->fetchAll() ?: [];
} catch (Throwable $e) {}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseErpUrl = $scheme . '://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
?>

<div class="page-head" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
    <div>
        <h2 style="margin:0;">🤖 بوت واتساب الكول سنتر</h2>
        <p class="muted" style="margin:4px 0 0;">رد تلقائي بعد <?= (int)$cfg['delay_seconds'] ?> ثانية + محاكاة الكتابة + أزرار Poll + مساعد اختيار العطور + طلبات معلقة بدون خصم مخزن.</p>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
        <span class="badge" style="background: <?= $cfg['enabled'] ? '#16a34a' : '#dc2626' ?>; color:#fff; padding:6px 12px;">
            <?= $cfg['enabled'] ? '● البوت مُفعّل' : '○ البوت متوقف' ?>
        </span>
        <?php if ($cfg['test_mode']): ?>
            <span class="badge" style="background:#f59e0b; color:#111; padding:6px 12px;">
                🧪 وضع تجريبي (<?= count($cfg['whitelist_phones']) ?> رقم)
            </span>
        <?php endif; ?>
    </div>
</div>

<div class="tabs" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
    <a href="?r=whatsapp_bot&amp;tab=orders" class="btn <?= $activeTab === 'orders' ? 'primary' : 'secondary' ?>">
        🛍️ الطلبات المعلقة (<?= $pendingCount ?>)
    </a>
    <a href="?r=whatsapp_bot&amp;tab=catalog" class="btn <?= $activeTab === 'catalog' ? 'primary' : 'secondary' ?>">
        🧪 كتالوج البوت والتركيبات (<?= count($catalogItems) ?>)
    </a>
    <a href="?r=whatsapp_bot&amp;tab=handoffs" class="btn <?= $activeTab === 'handoffs' ? 'primary' : 'secondary' ?>">
        💬 طلبات خدمة العملاء (<?= $openHandoffsCount ?>)
    </a>
    <a href="?r=whatsapp_bot&amp;tab=settings" class="btn <?= $activeTab === 'settings' ? 'primary' : 'secondary' ?>">
        ⚙️ الإعدادات والتشغيل التجريبي
    </a>
</div>

<?php if ($activeTab === 'orders'): ?>
    <div class="panel">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
            <h3 style="margin:0;">الطلبات الواردة من البوت (الطلبات المعلقة)</h3>
            <form method="get" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <input type="hidden" name="r" value="whatsapp_bot">
                <input type="hidden" name="tab" value="orders">
                <select name="status" onchange="this.form.submit()" style="padding:7px 10px; border-radius:8px;">
                    <option value="">كل الحالات</option>
                    <?php foreach ($statusLabels as $sk => $sl): ?>
                        <option value="<?= e($sk) ?>" <?= $statusFilter === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <div class="responsive-table">
            <table class="table">
                <thead>
                    <tr>
                        <th>كود الطلب</th>
                        <th>العميل والهاتف</th>
                        <th>العنوان بالتفاصيل</th>
                        <th>العطر / التركيبة</th>
                        <th>الإجمالي</th>
                        <th>الحالة</th>
                        <th>إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$pendingOrders): ?>
                    <tr><td colspan="7" style="text-align:center; padding:24px;" class="muted">لا توجد طلبات معلقة من بوت الواتساب حتى الآن.</td></tr>
                <?php else: ?>
                    <?php foreach ($pendingOrders as $o): ?>
                        <?php $waPhone = '2' . ltrim(wa_bot_normalize_phone((string)$o['customer_phone']), '2'); ?>
                        <tr>
                            <td><strong><?= e($o['order_code']) ?></strong><br><small class="muted"><?= e($o['created_at']) ?></small></td>
                            <td>
                                <strong><?= e($o['customer_name']) ?></strong><br>
                                <span dir="ltr"><?= e($o['customer_phone']) ?></span>
                                <?php if (!empty($o['extra_phones'])): ?>
                                    <br><small class="muted">إضافي: <?= e($o['extra_phones']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td style="max-width:240px;"><?= nl2br(e($o['address_details'])) ?></td>
                            <td>
                                <strong><?= e($o['item_name']) ?></strong>
                                <?php if (!empty($o['item_size'])): ?><small class="muted"> (<?= e($o['item_size']) ?>)</small><?php endif; ?>
                                <br><small class="muted">الكمية: <?= (int)$o['quantity'] ?></small>
                            </td>
                            <td><strong style="color:#16a34a;"><?= number_format((float)$o['total_price'], 2) ?> ج.م</strong></td>
                            <td>
                                <form method="post" style="display:flex; gap:6px; align-items:center;">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="update_order_status">
                                    <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                                    <select name="status" onchange="this.form.submit()" style="padding:5px 8px; border-radius:6px; font-size:12px;">
                                        <?php foreach ($statusLabels as $sk => $sl): ?>
                                            <option value="<?= e($sk) ?>" <?= $o['status'] === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </form>
                            </td>
                            <td style="white-space:nowrap;">
                                <a class="btn small secondary" target="_blank" href="https://wa.me/<?= e($waPhone) ?>">💬 واتس</a>
                                <form method="post" style="display:inline;" onsubmit="return confirm('حذف الطلب المعلق؟');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_order">
                                    <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                                    <button type="submit" class="btn small danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($activeTab === 'catalog'): ?>
    <div class="panel" style="margin-bottom:16px;">
        <h3 style="margin-top:0;">➕ إضافة منتج أو تركيبة لكتالوج البوت</h3>
        <form method="post" id="wa-catalog-form" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap:12px;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_catalog">
            <input type="hidden" name="id" id="wa_cat_id" value="0">

            <label>المصدر
                <select name="source_type" id="wa_cat_source_type" onchange="waCatSourceChanged()">
                    <option value="custom">إدخال يدوي</option>
                    <option value="product">منتج من السيستم</option>
                    <option value="recipe">تركيبة جاهزة</option>
                </select>
            </label>

            <label id="wa_cat_product_wrap" style="display:none;">اختر المنتج
                <select id="wa_cat_product_select" onchange="waCatPickProduct(this)">
                    <option value="">-- اختر منتج --</option>
                    <?php foreach ($erpProducts as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" data-name="<?= e($p['name']) ?>" data-price="<?= e((string)$p['sale_price']) ?>" data-size="<?= e(!empty($p['size_ml']) ? $p['size_ml'] . ' ml' : '') ?>">
                            <?= e($p['name']) ?> (<?= number_format((float)$p['sale_price'], 0) ?> ج.م)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label id="wa_cat_recipe_wrap" style="display:none;">اختر التركيبة
                <select name="source_id_recipe" id="wa_cat_recipe_select" onchange="waCatPickRecipe(this)">
                    <option value="">-- اختر تركيبة --</option>
                    <?php foreach ($erpRecipes as $r): ?>
                        <option value="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-price="<?= e((string)$r['sale_price']) ?>">
                            <?= e($r['name']) ?> (<?= number_format((float)$r['sale_price'], 0) ?> ج.م)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <input type="hidden" name="source_id" id="wa_cat_source_id_hidden" value="">

            <label>اسم العرض في البوت *
                <input type="text" name="name" id="wa_cat_name" required placeholder="مثال: سوفاج إلكسير تركيز عالي">
            </label>
            <label>الحجم
                <input type="text" name="size_label" id="wa_cat_size" placeholder="50 مل / 100 مل">
            </label>
            <label>السعر (ج.م) *
                <input type="number" step="0.01" min="0" name="price" id="wa_cat_price" required placeholder="250">
            </label>
            <label>العائلة العطرية
                <select name="family" id="wa_cat_family">
                    <?php foreach ($familyLabels as $fk => $fl): ?>
                        <option value="<?= e($fk) ?>"><?= e($fl) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>مناسب لـ
                <select name="gender" id="wa_cat_gender">
                    <?php foreach ($genderLabels as $gk => $gl): ?>
                        <option value="<?= e($gk) ?>"><?= e($gl) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>الموسم / الطابع
                <input type="text" name="mood_season" id="wa_cat_mood" placeholder="صيفي / شتوي / سهرات / يومي">
            </label>
            <label>كلمات مساعدة للـ Agent الذكي
                <input type="text" name="notes_keywords" id="wa_cat_keywords" placeholder="عود، فانيليا، مسك، فواح، ثابت">
            </label>
            <label style="grid-column: 1 / -1;">وصف مختصر يظهر للعميل
                <input type="text" name="description" id="wa_cat_desc" placeholder="ثبات عالي وفوحان ممتاز، مناسب للمناسبات والسهرات...">
            </label>
            <div style="grid-column: 1 / -1; display:flex; gap:8px; justify-content:flex-end;">
                <button type="button" class="btn secondary" onclick="waCatReset()">إفراغ</button>
                <button type="submit" class="btn primary">💾 حفظ في كتالوج البوت</button>
            </div>
        </form>
    </div>

    <div class="panel">
        <h3 style="margin-top:0;">العناصر المضافة حالياً في البوت (<?= count($catalogItems) ?>)</h3>
        <div class="responsive-table">
            <table class="table">
                <thead>
                    <tr>
                        <th>العطر / التركيبة</th>
                        <th>السعر والحجم</th>
                        <th>التصنيف</th>
                        <th>كلمات الـ Agent</th>
                        <th>الحالة</th>
                        <th>إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$catalogItems): ?>
                    <tr><td colspan="6" style="text-align:center; padding:24px;" class="muted">أضف منتجات وتركيبات من النموذج بالأعلى ليبدأ الـ Agent في ترشيحها للعملاء.</td></tr>
                <?php else: ?>
                    <?php foreach ($catalogItems as $item): ?>
                        <tr>
                            <td>
                                <strong><?= e($item['name']) ?></strong>
                                <?php if (!empty($item['description'])): ?><br><small class="muted"><?= e($item['description']) ?></small><?php endif; ?>
                            </td>
                            <td>
                                <strong><?= number_format((float)$item['price'], 2) ?> ج.م</strong>
                                <?php if (!empty($item['size_label'])): ?><br><small class="muted"><?= e($item['size_label']) ?></small><?php endif; ?>
                            </td>
                            <td>
                                <?= e($familyLabels[$item['family']] ?? $item['family']) ?><br>
                                <small class="muted"><?= e($genderLabels[$item['gender']] ?? $item['gender']) ?></small>
                            </td>
                            <td><small><?= e($item['notes_keywords'] ?: '—') ?></small></td>
                            <td>
                                <span class="badge" style="background: <?= !empty($item['is_active']) ? '#16a34a' : '#64748b' ?>; color:#fff;">
                                    <?= !empty($item['is_active']) ? 'ظاهر' : 'مخفي' ?>
                                </span>
                            </td>
                            <td style="white-space:nowrap;">
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="toggle_catalog">
                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                    <button type="submit" class="btn small secondary"><?= !empty($item['is_active']) ? 'إخفاء' : 'إظهار' ?></button>
                                </form>
                                <form method="post" style="display:inline;" onsubmit="return confirm('حذف هذا العنصر من كتالوج البوت؟');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_catalog">
                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                    <button type="submit" class="btn small danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    function waCatSourceChanged() {
        const type = document.getElementById('wa_cat_source_type').value;
        document.getElementById('wa_cat_product_wrap').style.display = type === 'product' ? '' : 'none';
        document.getElementById('wa_cat_recipe_wrap').style.display = type === 'recipe' ? '' : 'none';
    }
    function waCatPickProduct(sel) {
        const opt = sel.options[sel.selectedIndex];
        if (!opt || !opt.value) return;
        document.getElementById('wa_cat_source_id_hidden').value = opt.value;
        document.getElementById('wa_cat_name').value = opt.dataset.name || '';
        document.getElementById('wa_cat_price').value = opt.dataset.price || '';
        document.getElementById('wa_cat_size').value = opt.dataset.size || '';
    }
    function waCatPickRecipe(sel) {
        const opt = sel.options[sel.selectedIndex];
        if (!opt || !opt.value) return;
        document.getElementById('wa_cat_source_id_hidden').value = opt.value;
        document.getElementById('wa_cat_name').value = opt.dataset.name || '';
        document.getElementById('wa_cat_price').value = opt.dataset.price || '';
    }
    function waCatReset() {
        document.getElementById('wa-catalog-form').reset();
        document.getElementById('wa_cat_id').value = '0';
        waCatSourceChanged();
    }
    </script>

<?php elseif ($activeTab === 'handoffs'): ?>
    <div class="panel">
        <h3 style="margin-top:0;">طلبات التواصل المباشر مع خدمة العملاء</h3>
        <div class="responsive-table">
            <table class="table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>العميل / الرقم</th>
                        <th>آخر رسالة</th>
                        <th>الحالة</th>
                        <th>إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$handoffs): ?>
                    <tr><td colspan="5" style="text-align:center; padding:24px;" class="muted">لا توجد طلبات تواصل مع خدمة العملاء حالياً.</td></tr>
                <?php else: ?>
                    <?php foreach ($handoffs as $h): ?>
                        <?php $waPhone = '2' . ltrim(wa_bot_normalize_phone((string)$h['customer_phone']), '2'); ?>
                        <tr>
                            <td><?= e($h['created_at']) ?></td>
                            <td>
                                <strong><?= e($h['customer_name'] ?: 'عميل واتساب') ?></strong><br>
                                <span dir="ltr"><?= e($h['customer_phone']) ?></span>
                            </td>
                            <td><?= e($h['last_message'] ?: 'طلب التواصل مع خدمة العملاء') ?></td>
                            <td>
                                <span class="badge" style="background: <?= $h['status'] === 'open' ? '#f59e0b' : '#16a34a' ?>; color: <?= $h['status'] === 'open' ? '#111' : '#fff' ?>;">
                                    <?= $h['status'] === 'open' ? 'مفتوح' : 'تم التواصل' ?>
                                </span>
                            </td>
                            <td style="white-space:nowrap;">
                                <a class="btn small secondary" target="_blank" href="https://wa.me/<?= e($waPhone) ?>">💬 فتح الشات</a>
                                <?php if ($h['status'] === 'open'): ?>
                                    <form method="post" style="display:inline;">
                                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="resolve_handoff">
                                        <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                                        <button type="submit" class="btn small primary">✓ تم الرد</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php else: ?>
    <div class="panel" style="margin-bottom:16px;">
        <h3 style="margin-top:0;">⚙️ إعدادات البوت والتشغيل التجريبي</h3>
        <form method="post" style="display:grid; gap:14px;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_config">

            <div style="display:flex; gap:20px; flex-wrap:wrap;">
                <label style="display:flex; align-items:center; gap:8px; font-weight:700;">
                    <input type="checkbox" name="enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>>
                    تفعيل بوت الواتساب التلقائي
                </label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:700;">
                    <input type="checkbox" name="test_mode" value="1" <?= $cfg['test_mode'] ? 'checked' : '' ?>>
                    🧪 التشغيل المؤقت لأرقام معينة فقط (وضع تجريبي)
                </label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:700;">
                    <input type="checkbox" name="typing_enabled" value="1" <?= $cfg['typing_enabled'] ? 'checked' : '' ?>>
                    ⌨️ محاكاة الكتابة (يكتب الآن...) قبل الرد
                </label>
            </div>

            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:12px;">
                <label>مدة الانتظار قبل رد البوت (ثانية)
                    <input type="number" name="delay_seconds" min="5" max="300" value="<?= (int)$cfg['delay_seconds'] ?>">
                    <small class="muted">الافتراضي: 30 ثانية — لو موظف رد قبلها البوت يسكت.</small>
                </label>
            </div>

            <label>الأرقام المسموح لها بالتجربة (رقم في كل سطر أو مفصول بفاصلة)
                <textarea name="whitelist_phones" rows="3" dir="ltr" placeholder="01012345678&#10;01123456789"><?= e($cfg['whitelist_raw']) ?></textarea>
                <small class="muted">طالما الوضع التجريبي مفعّل، البوت هيرد على الأرقام دي فقط ويتجاهل أي رقم تاني.</small>
            </label>

            <label>رسالة الترحيب التلقائية
                <textarea name="welcome_message" rows="3"><?= e($cfg['welcome_message']) ?></textarea>
            </label>

            <label>أرقام التحويل اللي بتتبعت للعميل بعد اختيار الأوردر
                <textarea name="payment_numbers" rows="3"><?= e($cfg['payment_numbers']) ?></textarea>
            </label>

            <div style="display:flex; justify-content:flex-end;">
                <button type="submit" class="btn primary">💾 حفظ الإعدادات</button>
            </div>
        </form>
    </div>

    <div class="panel">
        <h3 style="margin-top:0;">🔗 بيانات الربط مع خدمة `whatsapp-service`</h3>
        <p class="muted" style="margin-top:0;">ضع المتغيرات التالية في بيئة تشغيل `whatsapp-service` (أو PM2) ليتم ربط البوت بالسيستم مباشرة:</p>
        <pre dir="ltr" style="background:var(--surface-soft); padding:12px; border-radius:8px; overflow-x:auto; border:1px solid var(--line);">ERP_API_URL=<?= e($baseErpUrl) ?>/index.php
WA_BOT_TOKEN=<?= e($cfg['api_token']) ?></pre>
        <form method="post" onsubmit="return confirm('تجديد التوكن؟ هتحتاج تحدثه في whatsapp-service بعدها.');">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="regen_token">
            <button type="submit" class="btn small secondary">🔄 تجديد التوكن</button>
        </form>
    </div>
<?php endif; ?>
