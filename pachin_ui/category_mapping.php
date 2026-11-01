<?php
$page_title = "اتصال دسته‌بندی‌ها";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="basalam-container" style="margin-top: 40px;"><div class="alert alert-danger">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

// We will add logic here later
?>

<div class="basalam-container">
    <div class="basalam-header">
        <div class="basalam-header-data">
            <img src="assets/images/logo.svg" alt="Pachin">
            <div style="text-align: right; flex: 1;">
                <h2 class="basalam-h" style="margin-bottom: 8px !important;">اتصال دسته‌بندی‌ها</h2>
                <p class="basalam-p" style="text-align: right;">
                    در این بخش می‌توانید دسته‌بندی‌های سیستم مرکزی را به دسته‌بندی‌های معادل در ووکامرس متصل کنید. هنگام ارسال محصول، سیستم از این نقشه برای جایگذاری صحیح محصول استفاده خواهد کرد.
                </p>
            </div>
        </div>
    </div>

    <!-- Mapping Actions Section -->
    <div class="basalam-setup-wizard" style="margin-bottom: 20px;">
        <div class="basalam-step" style="opacity: 1;">
            <h3 class="basalam-h" style="margin-bottom: 16px !important; text-align: right;">انجام اتصال</h3>
            <p class="basalam-p" style="text-align: right; margin-bottom: 20px !important;">دسته‌بندی سیستم مرکزی را انتخاب کنید و سپس دسته‌بندی مربوطه در ووکامرس را انتخاب کنید.</p>

            <div class="selected-categories" style="margin: 20px 0;">
                <div style="display: grid; grid-template-columns: 1fr auto 1fr; gap: 15px; align-items: center;">
                    <div id="selected-central-category" style="padding: 15px; background: #f0f0f1; border-radius: 8px; text-align: center; font-family: PelakFA;">
                        دسته‌بندی مرکزی انتخاب نشده
                    </div>
                    <span class="dashicons dashicons-arrow-left-alt2" style="font-size: 24px; color: #787c82;"></span>
                    <div id="selected-woo-category" style="padding: 15px; background: #f0f0f1; border-radius: 8px; text-align: center; font-family: PelakFA;">
                        دسته‌بندی ووکامرس انتخاب نشده
                    </div>
                </div>
            </div>

            <div style="text-align: center; margin-top: 20px;">
                <button id="create-mapping-btn" class="btn btn-primary" disabled style="margin-left: 10px;">
                    ایجاد اتصال
                </button>
                <button id="clear-selection-btn" class="btn btn-secondary" style="margin-right: 10px;">
                    پاک کردن انتخاب
                </button>
            </div>
        </div>
    </div>

    <!-- Categories Grid -->
    <div class="category-mapping-grid" style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; width: 100%; max-width: 1080px;">
        <!-- Central Categories Section -->
        <div class="basalam-setup-wizard">
            <div class="basalam-step" style="opacity: 1; padding: 20px;">
                <h3 class="basalam-h" style="margin-bottom: 16px !important; text-align: right;">
                    <span class="dashicons dashicons-admin-generic" style="margin-left: 8px;"></span>
                    دسته‌بندی‌های سیستم مرکزی
                </h3>
                <div class="search-container" style="margin-bottom: 15px;">
                    <input type="text" id="central-category-search" placeholder="جستجوی دسته‌بندی..." class="form-control">
                </div>
                <div id="central-categories-list" style="max-height: 400px; overflow-y: auto; border: 1px solid #ddd; border-radius: 6px;">
                    <div class="loading-spinner" style="text-align: center; padding: 20px; font-family: PelakFA;">
                        <span class="spinner-border spinner-border-sm"></span>
                        در حال بارگذاری دسته‌بندی‌ها...
                    </div>
                </div>
            </div>
        </div>

        <!-- WooCommerce Categories Section -->
        <div class="basalam-setup-wizard">
            <div class="basalam-step" style="opacity: 1; padding: 20px;">
                <h3 class="basalam-h" style="margin-bottom: 16px !important; text-align: right;">
                    <span class="dashicons dashicons-wordpress" style="margin-left: 8px;"></span>
                    دسته‌بندی‌های ووکامرس
                </h3>
                <div class="search-container" style="margin-bottom: 15px;">
                    <input type="text" id="woo-category-search" placeholder="جستجوی دسته‌بندی..." class="form-control">
                </div>
                <div id="woo-categories-list" style="max-height: 400px; overflow-y: auto; border: 1px solid #ddd; border-radius: 6px;">
                    <div class="loading-spinner" style="text-align: center; padding: 20px; font-family: PelakFA;">
                        <span class="spinner-border spinner-border-sm"></span>
                        در حال بارگذاری دسته‌بندی‌ها...
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Current Mappings -->
    <div class="basalam-setup-wizard" style="margin-top: 20px;">
        <div class="basalam-step" style="opacity: 1;">
            <h3 class="basalam-h" style="margin-bottom: 16px !important; text-align: right;">
                <span class="dashicons dashicons-networking" style="margin-left: 8px;"></span>
                اتصال‌های فعلی
            </h3>
            <div id="mappings-list">
                <div class="loading-spinner" style="text-align: center; padding: 20px; font-family: PelakFA;">
                    <span class="spinner-border spinner-border-sm"></span>
                    در حال بارگذاری اتصال‌ها...
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    .category-item { padding: 12px 15px; border-bottom: 1px solid #eee; cursor: pointer; transition: all 0.2s ease; display: flex; justify-content: space-between; align-items: center; }
    .category-item:hover { background-color: #f9f9f9; }
    .category-item.selected { background-color: #e0eafc; border-right: 3px solid #0073aa; font-weight: 600; }
    .category-hierarchy { font-size: 12px; color: #777; margin-top: 4px; }
    .mapping-item { display: grid; grid-template-columns: 1fr auto 1fr auto; gap: 15px; align-items: center; padding: 15px; border-bottom: 1px solid #eee; }
    .mapping-arrow { color: #555; font-size: 18px; }
    .delete-mapping-btn { background: #dc3545; color: white; border: none; padding: 6px 12px; border-radius: 4px; cursor: pointer; }
    .delete-mapping-btn:hover { background: #c82333; }
    .no-categories { text-align: center; padding: 40px 20px; color: #777; }

    /* Styles copied/adapted for Basalam-like layout */
    .basalam-container { max-width: 1200px; margin: 0 auto; direction: rtl; font-family: inherit; }
    .basalam-header { background: #fff; border: 1px solid #e5e5e5; border-radius: 8px; padding: 20px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
    .basalam-header-data { display: flex; align-items: center; gap: 20px; }
    .basalam-header-data img { width: 64px; height: 64px; border-radius: 12px; }
    .basalam-h { font-weight: 700; color: #1d2327; font-size: 1.3em; margin: 0; }
    .basalam-p { color: #646970; font-size: 14px; line-height: 1.6; margin: 0; }
    .basalam-setup-wizard { background: #fff; border: 1px solid #e5e5e5; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow: hidden; }
    .basalam-step { padding: 20px; }
    .category-mapping-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; width: 100%; }
    @media (max-width: 768px) { .category-mapping-grid { grid-template-columns: 1fr; } }
</style>

<script>
(function() {
    const initCategoryMapping = function() {
        // --- State Management ---
        const state = {
            selectedCentral: null,
            selectedWoo: null,
            centralCategories: [],
            wooCategories: [],
            mappings: []
        };

        // --- DOM Elements ---
        const els = {
            centralList: document.getElementById('central-categories-list'),
            wooList: document.getElementById('woo-categories-list'),
            mappingsList: document.getElementById('mappings-list'),
            centralSearch: document.getElementById('central-category-search'),
            wooSearch: document.getElementById('woo-category-search'),
            selectedCentralBox: document.getElementById('selected-central-category'),
            selectedWooBox: document.getElementById('selected-woo-category'),
            createBtn: document.getElementById('create-mapping-btn'),
            clearBtn: document.getElementById('clear-selection-btn')
        };

        // Guard clause: If elements aren't found (e.g., navigated away), stop.
        if (!els.centralList) return;

        // --- Initialization ---
        function init() {
            loadCentralCategories();
            loadWooCategories();
            loadMappings();
            setupEventListeners();
        }

        function setupEventListeners() {
            els.centralSearch.addEventListener('input', (e) => filterList(e.target.value, state.centralCategories, els.centralList, 'central'));
            els.wooSearch.addEventListener('input', (e) => filterList(e.target.value, state.wooCategories, els.wooList, 'woo'));
            
            els.createBtn.addEventListener('click', createMapping);
            els.clearBtn.addEventListener('click', clearSelection);
        }

        // --- API Calls ---

        function loadCentralCategories() {
            renderLoading(els.centralList, 'دسته‌بندی‌های مرکزی');
            api_get_js('/categories_central.php')
                .then(response => {
                    state.centralCategories = response.data || [];
                    renderCategoriesList(state.centralCategories, els.centralList, 'central');
                })
                .catch(err => renderError(els.centralList, err.message));
        }

        function loadWooCategories() {
            renderLoading(els.wooList, 'دسته‌بندی‌های ووکامرس');
            api_get_js('/categories_woocommerce.php')
                .then(response => {
                    state.wooCategories = response.data || [];
                    renderCategoriesList(state.wooCategories, els.wooList, 'woo');
                })
                .catch(err => renderError(els.wooList, err.message));
        }

        function loadMappings() {
            renderLoading(els.mappingsList, 'اتصال‌ها');
            api_get_js('/category_mappings_list.php')
                .then(response => {
                    state.mappings = response.data || [];
                    renderMappingsList();
                })
                .catch(err => renderError(els.mappingsList, err.message));
        }

        function createMapping() {
            if (!state.selectedCentral || !state.selectedWoo) return;

            const payload = {
                central_category_id: state.selectedCentral.id,
                central_category_name: state.selectedCentral.name,
                woocommerce_category_id: state.selectedWoo.id,
                woocommerce_category_name: state.selectedWoo.name
            };

            els.createBtn.disabled = true;
            els.createBtn.textContent = 'در حال ایجاد...';

            api_post_js('/category_mappings_create.php', payload)
                .then(response => {
                    showToast('اتصال با موفقیت ایجاد شد.', 'success');
                    loadMappings(); // Refresh list
                    clearSelection();
                })
                .catch(err => {
                    showToast(err.message, 'error');
                })
                .finally(() => {
                    if(els.createBtn) els.createBtn.disabled = false;
                    updateUI();
                });
        }

        function deleteMapping(id) {
            if (!confirm('آیا از حذف این اتصال اطمینان دارید؟')) return;

            api_post_js('/category_mappings_delete.php', { mapping_id: id })
                .then(response => {
                    showToast('اتصال با موفقیت حذف شد.', 'success');
                    loadMappings();
                })
                .catch(err => {
                    showToast(err.message, 'error');
                });
        }

        // --- Rendering ---

        function renderLoading(container, itemName) {
            if(container) container.innerHTML = `
                <div class="loading-spinner" style="text-align: center; padding: 20px; font-family: 'Vazirmatn';">
                    <span class="spinner-border spinner-border-sm"></span>
                    در حال بارگذاری ${itemName}...
                </div>`;
        }

        function renderError(container, message) {
            if(container) container.innerHTML = `<div class="alert alert-danger m-3">خطا در بارگذاری: ${message}</div>`;
        }

        function renderCategoriesList(categories, container, type) {
            if (!container) return;
            
            if (categories.length === 0) {
                container.innerHTML = '<div class="no-categories">هیچ دسته‌بندی یافت نشد.</div>';
                return;
            }

            container.innerHTML = '';
            categories.forEach(cat => {
                const el = document.createElement('div');
                el.className = 'category-item';
                el.dataset.id = cat.id;
                el.dataset.name = cat.name;
                
                // Check if selected
                const currentSelected = (type === 'central') ? state.selectedCentral : state.selectedWoo;
                if (currentSelected && currentSelected.id == cat.id) {
                    el.classList.add('selected');
                }

                let htmlContent = `<div><div class="fw-bold">${cat.name}</div>`;
                if (cat.parent_name) {
                    htmlContent += `<div class="category-hierarchy"><span class="dashicons dashicons-category"></span> والد: ${cat.parent_name}</div>`;
                }
                if (cat.count !== undefined) {
                     htmlContent += `<div class="category-hierarchy">تعداد محصول: ${cat.count}</div>`;
                }
                htmlContent += `</div>`;
                htmlContent += `<span class="badge bg-light text-dark border">ID: ${cat.id}</span>`;

                el.innerHTML = htmlContent;
                el.addEventListener('click', () => selectCategory(type, cat));
                container.appendChild(el);
            });
        }

        function renderMappingsList() {
            const container = els.mappingsList;
            if (!container) return;

            if (state.mappings.length === 0) {
                container.innerHTML = '<div class="no-categories">هنوز هیچ اتصالی ایجاد نشده است.</div>';
                return;
            }

            container.innerHTML = '';
            state.mappings.forEach(mapping => {
                const el = document.createElement('div');
                el.className = 'mapping-item';
                el.innerHTML = `
                    <div class="text-end">
                        <strong>${mapping.central_category_name}</strong>
                        <br><small class="text-muted">ID: ${mapping.central_category_id}</small>
                    </div>
                    <div class="mapping-arrow text-center">
                        <span class="bi bi-arrow-left fs-4"></span>
                    </div>
                    <div class="text-start">
                        <strong>${mapping.woocommerce_category_name}</strong>
                        <br><small class="text-muted">ID: ${mapping.woocommerce_category_id}</small>
                    </div>
                    <div>
                        <button class="delete-mapping-btn" data-id="${mapping.id}">
                            <span class="bi bi-trash"></span> حذف
                        </button>
                    </div>
                `;
                
                el.querySelector('.delete-mapping-btn').addEventListener('click', () => deleteMapping(mapping.id));
                container.appendChild(el);
            });
        }

        // --- Logic & Helper Functions ---

        function selectCategory(type, category) {
            const selection = { id: category.id, name: category.name };
            if (type === 'central') {
                state.selectedCentral = selection;
            } else {
                state.selectedWoo = selection;
            }
            updateUI();
        }

        function clearSelection() {
            state.selectedCentral = null;
            state.selectedWoo = null;
            updateUI();
        }

        function updateUI() {
            if (!els.selectedCentralBox || !els.selectedWooBox) return;

            if (state.selectedCentral) {
                els.selectedCentralBox.innerHTML = `<strong>${state.selectedCentral.name}</strong><br><small>ID: ${state.selectedCentral.id}</small>`;
                els.selectedCentralBox.style.background = '#e0eafc';
                els.selectedCentralBox.style.border = '1px solid #0073aa';
            } else {
                els.selectedCentralBox.innerHTML = 'دسته‌بندی مرکزی انتخاب نشده';
                els.selectedCentralBox.style.background = '#f0f0f1';
                els.selectedCentralBox.style.border = 'none';
            }

            if (state.selectedWoo) {
                els.selectedWooBox.innerHTML = `<strong>${state.selectedWoo.name}</strong><br><small>ID: ${state.selectedWoo.id}</small>`;
                els.selectedWooBox.style.background = '#e0eafc';
                els.selectedWooBox.style.border = '1px solid #0073aa';
            } else {
                els.selectedWooBox.innerHTML = 'دسته‌بندی ووکامرس انتخاب نشده';
                els.selectedWooBox.style.background = '#f0f0f1';
                els.selectedWooBox.style.border = 'none';
            }

            if (state.selectedCentral && state.selectedWoo) {
                els.createBtn.disabled = false;
                els.createBtn.textContent = 'ایجاد اتصال';
            } else {
                els.createBtn.disabled = true;
            }

            const currentCentralFilter = els.centralSearch.value;
            filterList(currentCentralFilter, state.centralCategories, els.centralList, 'central');
            
            const currentWooFilter = els.wooSearch.value;
            filterList(currentWooFilter, state.wooCategories, els.wooList, 'woo');
        }

        function filterList(query, allItems, container, type) {
            if (!query) {
                renderCategoriesList(allItems, container, type);
                return;
            }
            const lowerQuery = query.toLowerCase();
            const filtered = allItems.filter(item => item.name.toLowerCase().includes(lowerQuery));
            renderCategoriesList(filtered, container, type);
        }

        // Start
        init();
    };

    // Initialize immediately if document is ready, otherwise wait
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initCategoryMapping);
    } else {
        initCategoryMapping();
    }
})();
</script>


<?php
require_once 'includes/footer.php';
?>
