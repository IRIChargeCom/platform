<?php
// pachin_ui/roles.php
$page_title = "مدیریت نقش‌ها، دسترسی‌ها و امنیت شبکه";
require_once 'includes/header.php';
require_once 'api_client.php';

$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
$is_true_admin = (($_SESSION['actual_user_role'] ?? $user_role_slug) === 'admin');
if (!pachin_has_effective_permission('roles_manage', ['users_manage', 'users_roles'], $user_perms, $user_role_slug)) {
    echo '<div class="container my-5"><div class="alert alert-danger"><i class="bi bi-shield-x me-2"></i> دسترسی غیرمجاز. شما مجوز مدیریت نقش‌ها را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$roles = [];
$trustedDevices = [];
$heartbeats = [];
try {
    $roles = api_get('/roles.php') ?: [];
    if ($is_true_admin) {
        $tdRes = api_get('/rbac_policies.php?action=trusted_devices');
        $trustedDevices = $tdRes['devices'] ?? [];
        $hbRes = api_get('/rbac_policies.php?action=heartbeats');
        $heartbeats = $hbRes['heartbeats'] ?? [];
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h1 class="h3 mb-1 text-primary fw-bold" data-rbac-section="module_users_roles">
            <i class="bi bi-shield-lock-fill me-2"></i><?= htmlspecialchars($page_title); ?>
        </h1>
        <p class="text-muted small mb-0">تنظیم دسترسی‌های بخش‌ها، ماسک قیمت و منبع فروش، محدوده انبار، سیاست شبکه فروشگاه، ساعات کاری و دستگاه‌های تاییدشده</p>
    </div>
    <div class="d-flex gap-2">
        <a href="users.php" class="btn btn-outline-secondary rounded-pill px-3">
            <i class="bi bi-people me-1"></i> مدیریت کاربران
        </a>
        <a href="role_form.php?action=create" class="btn btn-primary rounded-pill px-4 shadow-sm">
            <i class="bi bi-shield-plus me-1"></i> تعریف نقش جدید
        </a>
    </div>
</div>

<?php if (isset($error)): ?>
    <div class="alert alert-danger shadow-sm"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="card shadow-sm border-0 rounded-3 mb-4">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="py-3 ps-3">نام نقش</th>
                        <th class="py-3">شناسه (Slug)</th>
                        <th class="py-3">محدوده انبار / ماسک</th>
                        <th class="py-3">سیاست دسترسی و ساعات کاری</th>
                        <th class="py-3 text-center">دسترسی‌ها</th>
                        <th class="py-3 text-end pe-3">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($roles)): ?>
                        <?php foreach ($roles as $role):
                            $permCount = is_array($role['permissions'] ?? null) ? count($role['permissions']) : 0;
                            $isAdmin = (($role['slug'] ?? '') === 'admin');
                            $locs = $role['allowed_location_codes'] ?? null;
                            $fp = $role['field_permissions'] ?? [];
                            $policy = $role['access_policy'] ?? 'ONLINE';
                            $whEnabled = !empty($role['work_hours_enabled']);
                        ?>
                            <tr>
                                <td class="ps-3 fw-bold">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center bg-light text-primary" style="width: 38px; height: 38px;">
                                            <i class="bi <?= $isAdmin ? 'bi-shield-shaded text-danger' : 'bi-person-badge'; ?> fs-5"></i>
                                        </div>
                                        <div>
                                            <span><?= htmlspecialchars($role['name']); ?></span>
                                            <?php if ($isAdmin): ?>
                                                <span class="badge bg-danger ms-1 small">مدیر ارشد</span>
                                            <?php endif; ?>
                                            <div class="text-muted small fw-normal"><?= htmlspecialchars($role['description'] ?? ''); ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <code class="text-dark bg-light px-2 py-1 rounded small"><?= htmlspecialchars($role['slug']); ?></code>
                                </td>
                                <td>
                                    <?php if ($isAdmin): ?>
                                        <span class="badge bg-success-subtle text-success border">همه انبارها و داده‌ها</span>
                                    <?php else: ?>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php if (is_array($locs) && count($locs) > 0): ?>
                                                <span class="badge bg-info text-dark">انبار: <?= htmlspecialchars(implode(', ', $locs)); ?></span>
                                            <?php else: ?>
                                                <span class="badge bg-light text-dark border">همه انبارها</span>
                                            <?php endif; ?>
                                            <?php if (isset($fp['show_prices']) && $fp['show_prices'] === false): ?>
                                                <span class="badge bg-secondary">بدون قیمت</span>
                                            <?php endif; ?>
                                            <?php if (isset($fp['show_sales_source']) && $fp['show_sales_source'] === false): ?>
                                                <span class="badge bg-secondary">منبع مخفی</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isAdmin): ?>
                                        <span class="badge bg-success">آنلاین (بدون محدودیت)</span>
                                    <?php else: ?>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php if ($policy === 'SHOP_NETWORK_ONLY'): ?>
                                                <span class="badge bg-warning text-dark"><i class="bi bi-wifi me-1"></i>فقط شبکه فروشگاه <?= $role['allowed_store_code'] ? '(' . htmlspecialchars($role['allowed_store_code']) . ')' : '' ?></span>
                                            <?php elseif ($policy === 'TRUSTED_DEVICE'): ?>
                                                <span class="badge bg-danger"><i class="bi bi-laptop me-1"></i>دستگاه تاییدشده</span>
                                            <?php else: ?>
                                                <span class="badge bg-success-subtle text-success border">آنلاین</span>
                                            <?php endif; ?>
                                            <?php if (!empty($role['require_trusted_device']) && $policy !== 'TRUSTED_DEVICE'): ?>
                                                <span class="badge bg-dark">+ قفل دستگاه</span>
                                            <?php endif; ?>
                                            <?php if ($whEnabled && !empty($role['work_hours_start']) && !empty($role['work_hours_end'])): ?>
                                                <span class="badge bg-primary-subtle text-primary border">
                                                    <?= htmlspecialchars(substr((string)$role['work_hours_start'], 0, 5) . ' - ' . substr((string)$role['work_hours_end'], 0, 5)); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($isAdmin): ?>
                                        <span class="badge bg-success text-white px-3 py-2 rounded-pill"><i class="bi bi-check-all me-1"></i> کامل</span>
                                    <?php else: ?>
                                        <span class="badge bg-primary-subtle text-primary border border-primary px-3 py-2 rounded-pill fw-semibold">
                                            <?= $permCount; ?> دسترسی
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                        <?php if ($is_true_admin && !$isAdmin): ?>
                                        <a href="preview_role.php?role_id=<?= (int)$role['id']; ?>&redirect=online_ops_hub.php" class="btn btn-sm btn-outline-info rounded-pill px-2" title="مشاهده پنل با چشم این گروه">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2" onclick="openApproveDeviceModal(<?= (int)$role['id']; ?>, <?= htmlspecialchars(json_encode($role['name']), ENT_QUOTES); ?>)" title="تایید این مرورگر به عنوان دستگاه مجاز برای این گروه">
                                            <i class="bi bi-laptop"></i> تایید این دستگاه
                                        </button>
                                        <?php endif; ?>
                                        <a href="role_form.php?action=edit&id=<?= (int)$role['id']; ?>" class="btn btn-sm btn-outline-warning rounded-pill px-3" title="ویرایش دسترسی‌ها">
                                            <i class="bi bi-pencil-square me-1"></i> ویرایش
                                        </a>
                                        <?php if (!$isAdmin): ?>
                                        <button type="button" onclick="confirmDeleteRole(<?= (int)$role['id']; ?>, <?= htmlspecialchars(json_encode($role['name']), ENT_QUOTES); ?>)" class="btn btn-sm btn-outline-danger rounded-pill px-2" title="حذف نقش">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="6" class="text-center text-muted py-5">هیچ نقشی تعریف نشده است.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($is_true_admin): ?>
<div class="row g-3">
    <!-- Trusted Devices Card -->
    <div class="col-lg-8">
        <div class="card shadow-sm border-0 rounded-3">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="bi bi-laptop-fill text-warning me-2"></i>دستگاه‌های تاییدشده (Trusted Devices — اختیاری)</span>
                <button type="button" class="btn btn-sm btn-warning text-dark fw-bold" onclick="openApproveDeviceModal(0, '')">
                    <i class="bi bi-plus-circle me-1"></i> تایید این دستگاه برای گروه…
                </button>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">برچسب دستگاه</th>
                                <th>گروه / کاربر</th>
                                <th>تاییدکننده</th>
                                <th>آخرین استفاده</th>
                                <th>وضعیت</th>
                                <th class="text-end pe-3">عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($trustedDevices)): ?>
                                <?php foreach ($trustedDevices as $td): $isRevoked = !empty($td['revoked_at']); ?>
                                <tr class="<?= $isRevoked ? 'table-secondary text-muted' : ''; ?>">
                                    <td class="ps-3 fw-bold"><?= htmlspecialchars($td['device_label']); ?></td>
                                    <td>
                                        <?php if (!empty($td['role_name'])): ?>
                                            <span class="badge bg-info text-dark">گروه: <?= htmlspecialchars($td['role_name']); ?></span>
                                        <?php elseif (!empty($td['target_username'])): ?>
                                            <span class="badge bg-primary">کاربر: <?= htmlspecialchars($td['target_username']); ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">سراسری</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small"><?= htmlspecialchars($td['approved_by_username'] ?? '-'); ?></td>
                                    <td class="small font-monospace"><?= htmlspecialchars($td['last_used_at'] ?? $td['created_at']); ?></td>
                                    <td>
                                        <?php if ($isRevoked): ?>
                                            <span class="badge bg-danger">لغو شده</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">فعال</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3">
                                        <?php if (!$isRevoked): ?>
                                        <button type="button" class="btn btn-xs btn-outline-danger" onclick="confirmRevokeDevice(<?= (int)$td['id']; ?>, <?= htmlspecialchars(json_encode($td['device_label']), ENT_QUOTES); ?>)">
                                            <i class="bi bi-x-octagon me-1"></i> لغو مجوز (Revoke)
                                        </button>
                                        <?php else: ?>
                                            <span class="small text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">هنوز هیچ دستگاه تاییدشده‌ای ثبت نشده است (قفل دستگاه به‌صورت پیش‌فرض خاموش است).</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Store IP Heartbeats Card -->
    <div class="col-lg-4">
        <div class="card shadow-sm border-0 rounded-3">
            <div class="card-header bg-primary text-white fw-bold">
                <i class="bi bi-router-fill me-2"></i>ضربان آی‌پی شعب (pachin_agent)
            </div>
            <div class="card-body">
                <?php if (!empty($heartbeats)): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($heartbeats as $hb): ?>
                        <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="fw-bold"><?= htmlspecialchars($hb['store_code']); ?></div>
                                <small class="text-muted"><?= htmlspecialchars($hb['agent_label'] ?? 'pachin_agent'); ?></small>
                            </div>
                            <div class="text-end">
                                <code class="d-block"><?= htmlspecialchars($hb['public_ip']); ?></code>
                                <small class="text-muted font-monospace"><?= htmlspecialchars($hb['updated_at']); ?></small>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div class="small text-muted">هنوز ضربانی از ایجنت فروشگاه‌ها ثبت نشده است. شبکه‌های محلی (LAN) بدون نیاز به ضربان و به‌صورت خودکار مجاز هستند.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Approve This Device Modal -->
<div class="modal fade" id="approveDeviceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" dir="rtl">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-laptop text-warning me-2"></i>تایید این دستگاه برای گروه</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="approveDeviceForm">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">گروه کاربری هدف *</label>
                        <select id="admDeviceRoleId" class="form-select" required>
                            <option value="">انتخاب گروه…</option>
                            <?php foreach ($roles as $r): if (($r['slug'] ?? '') === 'admin') continue; ?>
                            <option value="<?= (int)$r['id']; ?>"><?= htmlspecialchars($r['name']); ?> (<?= htmlspecialchars($r['slug']); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">نام / برچسب دستگاه *</label>
                        <input type="text" id="admDeviceLabel" class="form-control" required placeholder="مثلاً: سیستم صندوق فروشگاه پژواک">
                    </div>
                    <div class="small text-muted">با تایید، یک کوکی امن <code>HttpOnly</code> روی همین مرورگر ذخیره می‌شود و تنها با لغو مجوز (Revoke) باطل می‌گردد.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary fw-bold">تایید و ثبت این دستگاه</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Confirm Modal (Delete Role / Revoke Device) -->
<div class="modal fade" id="rolesConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" dir="rtl">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold" id="rolesConfirmTitle">تایید عملیات</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="rolesConfirmBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-danger fw-bold" id="rolesConfirmBtn">تایید و اجرا</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
function confirmDeleteRole(id, name) {
    document.getElementById('rolesConfirmTitle').textContent = 'حذف نقش کاربری';
    document.getElementById('rolesConfirmBody').textContent = `آیا از حذف نقش «${name}» اطمینان دارید؟ کاربرانی که این نقش را دارند بدون نقش خواهند شد.`;
    const btn = document.getElementById('rolesConfirmBtn');
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('rolesConfirmModal'));
    btn.onclick = async () => {
        btn.disabled = true;
        try {
            const res = await fetch(`<?php echo API_BASE_URL; ?>/roles.php?id=${id}`, {
                method: 'DELETE',
                headers: { 'X-Api-Key': '<?php echo UI_API_KEY; ?>' }
            });
            const data = await res.json();
            if (!res.ok) throw new Error(data.message || 'خطا در حذف نقش');
            modal.hide();
            showToast(data.message || 'نقش حذف شد.');
            setTimeout(() => location.reload(), 600);
        } catch (err) {
            showToast(err.message || 'خطا در حذف', 'error');
        } finally {
            btn.disabled = false;
        }
    };
    modal.show();
}

function openApproveDeviceModal(roleId, roleName) {
    const sel = document.getElementById('admDeviceRoleId');
    const lbl = document.getElementById('admDeviceLabel');
    if (roleId > 0) {
        sel.value = String(roleId);
        lbl.value = `دستگاه ${roleName}`;
    } else {
        sel.value = '';
        lbl.value = '';
    }
    bootstrap.Modal.getOrCreateInstance(document.getElementById('approveDeviceModal')).show();
}

document.getElementById('approveDeviceForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const roleId = parseInt(document.getElementById('admDeviceRoleId').value, 10);
    const label = document.getElementById('admDeviceLabel').value.trim();
    try {
        const res = await fetch('trusted_device_cookie.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ role_id: roleId, device_label: label })
        });
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.message || 'خطا در تایید دستگاه');
        bootstrap.Modal.getInstance(document.getElementById('approveDeviceModal'))?.hide();
        showToast(data.message || 'دستگاه تایید شد.');
        setTimeout(() => location.reload(), 600);
    } catch (err) {
        showToast(err.message || 'خطا در ثبت دستگاه', 'error');
    }
});

function confirmRevokeDevice(deviceId, label) {
    document.getElementById('rolesConfirmTitle').textContent = 'لغو مجوز دستگاه (Revoke)';
    document.getElementById('rolesConfirmBody').textContent = `آیا مجوز دستگاه «${label}» لغو شود؟ تمامی نشست‌های فعال روی این دستگاه بلافاصله قطع خواهند شد.`;
    const btn = document.getElementById('rolesConfirmBtn');
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('rolesConfirmModal'));
    btn.onclick = async () => {
        btn.disabled = true;
        try {
            const res = await fetch(`<?php echo API_BASE_URL; ?>/rbac_policies.php?action=revoke_device`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Api-Key': '<?php echo UI_API_KEY; ?>'
                },
                body: JSON.stringify({ device_id: deviceId })
            });
            const data = await res.json();
            if (!res.ok || !data.success) throw new Error(data.message || 'خطا در لغو مجوز');
            modal.hide();
            showToast(data.message || 'مجوز دستگاه لغو شد.');
            setTimeout(() => location.reload(), 600);
        } catch (err) {
            showToast(err.message || 'خطا در لغو مجوز', 'error');
        } finally {
            btn.disabled = false;
        }
    };
    modal.show();
}
</script>

<?php require_once 'includes/footer.php'; ?>
