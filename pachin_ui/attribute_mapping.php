<?php
$page_title = "اتصال ویژگی‌ها (Attributes)";
require_once 'includes/header.php';
require_once 'config.php';
// api_client.php is already included in header.php

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="container mt-4"><div class="alert alert-danger">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div></div>';
    require_once 'includes/footer.php';
    exit();
}
?>

<div class="container mt-4">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title"><?php echo $page_title; ?></h2>
            <p class="card-subtitle text-muted">در این بخش، نام ویژگی‌های استفاده شده در سیستم خود را به نام معادل آن‌ها در ووکامرس متصل کنید. (مثال: 'رده سنی' به 'Age Group')</p>
        </div>
        <div class="card-body">
            
            <!-- Form for adding a new mapping -->
            <form id="add-mapping-form" class="row g-3 align-items-end mb-4 p-3 border rounded bg-light">
                <div class="col-md-5">
                    <label for="central-name-input" class="form-label">نام ویژگی در سیستم مرکزی</label>
                    <input type="text" class="form-control" id="central-name-input" required placeholder="مثال: رده سنی">
                </div>
                <div class="col-md-5">
                    <label for="woo-name-input" class="form-label">نام ویژگی در ووکامرس</label>
                    <input type="text" class="form-control" id="woo-name-input" required placeholder="مثال: Age Group">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">افزودن اتصال</button>
                </div>
            </form>

            <!-- List of current mappings -->
            <h3 class="mt-5">اتصال‌های فعلی</h3>
            <div id="mappings-list">
                <div class="loading-spinner" style="text-align: center; padding: 20px;">
                    <span class="spinner-border spinner-border-sm"></span>
                    در حال بارگذاری...
                </div>
            </div>

        </div>
    </div>
</div>

<style>
    .mapping-item {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 1rem;
        border-bottom: 1px solid #eee;
    }
    .mapping-names {
        display: flex;
        align-items: center;
        gap: 1rem;
        flex-grow: 1;
    }
    .mapping-arrow {
        color: #6c757d;
    }
</style>

<script>
(function() {
    const initAttributeMapping = function() {
        const form = document.getElementById('add-mapping-form');
        const mappingsList = document.getElementById('mappings-list');
        const centralNameInput = document.getElementById('central-name-input');
        const wooNameInput = document.getElementById('woo-name-input');

        // Guard Clause
        if (!mappingsList) return;

        // Load existing mappings
        function loadMappings() {
            mappingsList.innerHTML = '<div class="text-center p-3"><div class="spinner-border spinner-border-sm"></div></div>';
            api_get_js('/attribute_mappings_list.php')
                .then(response => {
                    if (response.success) {
                        renderMappings(response.data);
                    } else {
                        mappingsList.innerHTML = '<div class="alert alert-danger">خطا در بارگذاری لیست.</div>';
                    }
                })
                .catch((err) => {
                    mappingsList.innerHTML = `<div class="alert alert-danger">خطا در ارتباط با سرور: ${err.message}</div>`;
                    console.error(err);
                });
        }

        // Render the list of mappings
        function renderMappings(mappings) {
            if (!mappings || mappings.length === 0) {
                mappingsList.innerHTML = '<div class="alert alert-light text-center">هیچ اتصالی تعریف نشده است.</div>';
                return;
            }

            let html = '';
            mappings.forEach(mapping => {
                html += `
                    <div class="mapping-item" data-id="${mapping.id}">
                        <div class="mapping-names">
                            <span class="fw-bold">${mapping.central_attribute_name}</span>
                            <span class="mapping-arrow">&rarr;</span>
                            <span class="text-muted">${mapping.woocommerce_attribute_name}</span>
                        </div>
                        <button class="btn btn-sm btn-outline-danger delete-btn" data-id="${mapping.id}">حذف</button>
                    </div>
                `;
            });
            mappingsList.innerHTML = html;
            addDeleteListeners();
        }

        // Add event listeners to delete buttons
        function addDeleteListeners() {
            mappingsList.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const mappingId = this.dataset.id;
                    if (confirm('آیا از حذف این اتصال مطمئن هستید؟')) {
                        deleteMapping(mappingId);
                    }
                });
            });
        }

        // Handle form submission to add a new mapping
        if (form) {
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                const payload = {
                    central_attribute_name: centralNameInput.value.trim(),
                    woocommerce_attribute_name: wooNameInput.value.trim()
                };

                if (!payload.central_attribute_name || !payload.woocommerce_attribute_name) {
                    alert('هر دو نام ویژگی باید وارد شوند.');
                    return;
                }

                api_post_js('/attribute_mappings_create.php', payload)
                    .then(response => {
                        if (response.success) {
                            alert('اتصال با موفقیت ایجاد شد.');
                            form.reset();
                            loadMappings();
                        } else {
                            alert('خطا: ' + (response.message || 'خطای ناشناخته.'));
                        }
                    })
                    .catch(() => alert('خطای سرور.'));
            });
        }

        // Handle delete action
        function deleteMapping(mappingId) {
            api_post_js('/attribute_mappings_delete.php', { mapping_id: mappingId })
                .then(response => {
                    if (response.success) {
                        alert('اتصال حذف شد.');
                        loadMappings();
                    } else {
                        alert('خطا: ' + (response.message || 'خطای ناشناخته.'));
                    }
                })
                .catch(() => alert('خطای سرور.'));
        }

        // Initial load
        loadMappings();
    };

    // Init immediately or on load
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAttributeMapping);
    } else {
        initAttributeMapping();
    }
})();
</script>

<?php
require_once 'includes/footer.php';
?>
