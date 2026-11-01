document.addEventListener('DOMContentLoaded', () => {
    // --- State & Elements ---
    let selectedModel = null;
    let shoppingCart = []; // Array of { sku, quantity, name }

    const els = {
        catSelect: document.getElementById('filter_category'),
        brandSelect: document.getElementById('filter_brand'),
        searchMulti: document.getElementById('search_model'), 
        btnSearch: document.getElementById('btn_search'),
        modelsGrid: document.getElementById('models_grid'),
        modelsLoading: document.getElementById('models_loading'),
        
        matrixSection: document.getElementById('matrix_section'),
        selectedModelName: document.getElementById('selected_model_name'),
        btnChangeModel: document.getElementById('btn_change_model'),
        matrixContainer: document.getElementById('variants_matrix'),
        matrixLoading: document.getElementById('matrix_loading'),
        
        // Cart Elements
        cartFab: document.getElementById('cart_fab'),
        cartBadge: document.getElementById('cart_badge_count'),
        cartModal: new bootstrap.Modal(document.getElementById('cartModal')),
        cartBody: document.getElementById('cart_items_body'),
        cartTotalQty: document.getElementById('cart_total_qty'),
        targetWarehouse: document.getElementById('target_warehouse'),
        btnFinalSubmit: document.getElementById('btn_final_submit')
    };

    // --- 1. Filter Logic ---
    els.catSelect.addEventListener('change', async () => {
        const catId = els.catSelect.value;
        els.brandSelect.innerHTML = '<option value="">در حال بارگذاری...</option>';
        els.brandSelect.disabled = true;

        if (!catId) {
            els.brandSelect.innerHTML = '<option value="">ابتدا دسته‌بندی را انتخاب کنید</option>';
            return;
        }

        try {
            const brands = await apiCall(`/brands.php?category_id=${catId}`);
            let html = '<option value="">همه برندها</option>';
            brands.forEach(b => {
                html += `<option value="${b.id}">${b.name}</option>`;
            });
            els.brandSelect.innerHTML = html;
            els.brandSelect.disabled = false;
        } catch (err) {
            console.error(err);
            showToast('خطا در بارگذاری برندها', 'danger');
        }
    });

    els.btnSearch.addEventListener('click', searchModels);
    els.searchMulti.addEventListener('keyup', (e) => {
        if (e.key === 'Enter') searchModels();
    });

    async function searchModels() {
        const catId = els.catSelect.value;
        const brandId = els.brandSelect.value;
        const query = els.searchMulti.value.trim();

        if (!catId && !query) {
            showToast('لطفاً دسته‌بندی را انتخاب کنید یا نام مدل را جستجو کنید.', 'warning');
            return;
        }

        els.modelsGrid.innerHTML = '';
        els.modelsLoading.classList.remove('d-none');

        try {
            let url = '/models.php?';
            const params = [];
            if (catId) params.push(`category_id=${catId}`);
            if (brandId) params.push(`brand_id=${brandId}`);
            if (query) params.push(`search=${encodeURIComponent(query)}`);
            
            url += params.join('&');

            const models = await apiCall(url);
            renderModels(models);
        } catch (err) {
            console.error(err);
            showToast('خطا در جستجوی مدل‌ها', 'danger');
        } finally {
            els.modelsLoading.classList.add('d-none');
        }
    }

    function renderModels(models) {
        if (!Array.isArray(models)) {
            console.error("Invalid models data:", models);
            els.modelsGrid.innerHTML = '<div class="col-12 text-center text-danger">خطا در دریافت اطلاعات مدل‌ها.</div>';
            return;
        }

        if (models.length === 0) {
            els.modelsGrid.innerHTML = '<div class="col-12 text-center text-muted">مدلی یافت نشد.</div>';
            return;
        }

        let html = '';
        models.forEach(m => {
            html += `
                <div class="col-6 col-md-4 col-lg-3">
                    <div class="card model-card p-3 text-center" onclick="selectModel(${m.id}, '${m.name}')">
                        <h5 class="mb-1">${m.name}</h5>
                        <small class="text-muted">کد: ${m.code}</small>
                    </div>
                </div>
            `;
        });
        els.modelsGrid.innerHTML = html;
    }

    // --- 2. Model Selection & Matrix ---

    window.selectModel = async (id, name) => {
        selectedModel = { id, name };
        els.selectedModelName.textContent = name;
        
        // Switch View
        els.modelsGrid.parentElement.parentElement.classList.add('d-none');
        els.matrixSection.classList.remove('d-none');
        
        // Reset Matrix
        els.matrixContainer.innerHTML = '';
        els.matrixLoading.classList.remove('d-none');

        try {
            const variants = await apiCall(`/variants.php?model_id=${id}&limit=500`);
            renderMatrix(variants);
        } catch (err) {
            console.error(err);
            showToast('خطا در دریافت تنوع‌های محصول', 'danger');
        } finally {
            els.matrixLoading.classList.add('d-none');
        }
    };

    els.btnChangeModel.addEventListener('click', () => {
        // Check inputs before leaving
        const inputs = document.querySelectorAll('.variant-input');
        let hasUnsavedData = false;
        inputs.forEach(inp => { if (parseInt(inp.value) > 0) hasUnsavedData = true; });
        
        if (hasUnsavedData) {
            if (!confirm('شما اعدادی را وارد کرده‌اید اما به سبد اضافه نکرده‌اید. آیا مطمئنید می‌خواهید برگردید؟')) {
                return;
            }
        }
        goBackToSearch();
    });

    function goBackToSearch() {
        els.matrixSection.classList.add('d-none');
        els.modelsGrid.parentElement.parentElement.classList.remove('d-none');
        selectedModel = null;
    }

    function renderMatrix(variants) {
        if (!variants || variants.length === 0) {
            els.matrixContainer.innerHTML = '<div class="alert alert-warning">هیچ تنوعی برای این مدل یافت نشد.</div>';
            return;
        }

        const groups = {};
        variants.forEach(v => {
            const colorId = v.color_id || 'no_color';
            const colorName = v.color_name || 'بدون رنگ';
            if (!groups[colorId]) {
                groups[colorId] = { name: colorName, items: [] };
            }
            groups[colorId].items.push(v);
        });

        let html = '';
        for (const [colorId, group] of Object.entries(groups)) {
            group.items.sort((a, b) => (parseFloat(a.size) || 0) - (parseFloat(b.size) || 0));

            html += `
                <div class="color-group">
                    <div class="color-header">
                        <h5 class="m-0 text-secondary">${group.name}</h5>
                    </div>
                    <div class="size-grid">
            `;

            group.items.forEach(item => {
                html += `
                    <div class="size-item">
                        <div class="fw-bold mb-2 fs-5">${item.size}</div>
                        <div class="input-group input-group-sm flex-nowrap justify-content-center" style="direction: ltr;">
                            <button class="btn btn-outline-danger btn-minus" type="button" onclick="changeQty('${item.sku}', -1)"><i class="bi bi-dash"></i></button>
                            <input type="number" 
                                   class="form-control variant-input text-center px-1" 
                                   id="input_${item.sku}"
                                   data-sku="${item.sku}" 
                                   data-name="${item.full_name}"
                                   min="0" 
                                   placeholder="0"
                                   onfocus="this.select()">
                            <button class="btn btn-outline-success btn-plus" type="button" onclick="changeQty('${item.sku}', 1)"><i class="bi bi-plus"></i></button>
                        </div>
                        <div class="small text-muted mt-1">موجودی: ${getPrimaryStock(item)}</div>
                    </div>
                `;
            });

            html += `</div></div>`;
        }

        // "Add to Cart" button
        html += `
            <div class="row mt-4">
                <div class="col-12">
                    <button class="btn btn-primary w-100 py-3 fw-bold shadow" onclick="addModelToCart()">
                        <i class="bi bi-cart-plus me-2"></i> افزودن این اقلام به سبد و انتخاب مدل بعدی
                    </button>
                </div>
            </div>
        `;

        els.matrixContainer.innerHTML = html;
    }

    // --- 3. Cart Logic ---

    window.changeQty = (sku, delta) => {
        const input = document.getElementById(`input_${sku}`);
        if (!input) return;
        let val = parseInt(input.value) || 0;
        val += delta;
        if (val < 0) val = 0;
        input.value = val === 0 ? '' : val;
    };

    function getPrimaryStock(item) {
        try {
            const inv = JSON.parse(item.inventory);
            if (Array.isArray(inv) && inv.length > 0 && inv[0] !== null) {
                return inv.reduce((sum, i) => sum + (parseInt(i.quantity) || 0), 0);
            }
        } catch (e) {}
        return 0;
    }

    // Add items from Matrix to Global Cart
    window.addModelToCart = () => {
        const inputs = document.querySelectorAll('.variant-input');
        let addedCount = 0;

        inputs.forEach(inp => {
            const qty = parseInt(inp.value);
            if (qty > 0) {
                const sku = inp.dataset.sku;
                const name = inp.dataset.name;
                
                // Check if item already in cart
                const existing = shoppingCart.find(i => i.sku === sku);
                if (existing) {
                    existing.quantity += qty;
                } else {
                    shoppingCart.push({ sku: sku, quantity: qty, name: name });
                }
                addedCount += qty;
            }
        });

        if (addedCount === 0) {
            showToast('هیچ عددی وارد نشده است.', 'warning');
            return;
        }

        showToast(`${addedCount} قلم کالا به سبد اضافه شد.`, 'success');
        updateCartUI();
        goBackToSearch();
    };

    // Render Cart Modal Content
    function updateCartUI() {
        const totalItems = shoppingCart.reduce((sum, item) => sum + item.quantity, 0);
        
        // Badge
        els.cartBadge.textContent = totalItems;
        els.cartBadge.style.display = totalItems > 0 ? 'flex' : 'none';
        
        // FAB Visibility
        if (totalItems > 0) {
            els.cartFab.classList.remove('d-none');
            els.cartFab.classList.add('animate__animated', 'animate__bounceIn');
        } else {
            els.cartFab.classList.add('d-none');
        }

        // Table Body
        let html = '';
        if (shoppingCart.length === 0) {
            html = '<tr><td colspan="3" class="text-center text-muted py-4">سبد خرید خالی است.</td></tr>';
        } else {
            shoppingCart.forEach((item, index) => {
                html += `
                    <tr>
                        <td>${item.name} <small class="text-muted d-block">${item.sku}</small></td>
                        <td class="text-center fw-bold fs-5">${item.quantity}</td>
                        <td class="text-center">
                            <button class="btn btn-sm btn-outline-danger" onclick="removeFromCart(${index})">
                                <i class="bi bi-trash"></i>
                            </button>
                        </td>
                    </tr>
                `;
            });
        }
        els.cartBody.innerHTML = html;
        els.cartTotalQty.textContent = totalItems;
    }

    window.removeFromCart = (index) => {
        if (confirm('آیا این آیتم حذف شود؟')) {
            shoppingCart.splice(index, 1);
            updateCartUI();
        }
    };

    // *** Final Submit ***
    els.btnFinalSubmit.addEventListener('click', async () => {
        // Validate Warehouse
        const warehouseId = els.targetWarehouse.value;
        if (!warehouseId) {
            showToast('لطفاً انبار مقصد را انتخاب کنید.', 'warning');
            els.targetWarehouse.focus();
            return;
        }

        if (shoppingCart.length === 0) {
            showToast('لیست سفارش خالی است.', 'warning');
            return;
        }

        const totalQty = els.cartTotalQty.textContent;
        if (!confirm(`آیا از ثبت نهایی سفارش خرید برای ${shoppingCart.length} ردیف کالا (مجموع ${totalQty} عدد) اطمینان دارید؟`)) {
            return;
        }

        // Payload
        const payload = {
            action: 'bulk_stock_entry',
            warehouse_id: warehouseId,
            items: shoppingCart,
            adjustment_type: 'purchase_order'
        };

        // Loading UI
        const originalBtnHtml = els.btnFinalSubmit.innerHTML;
        els.btnFinalSubmit.disabled = true;
        els.btnFinalSubmit.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ثبت...';

        try {
            const response = await apiCallPost('bulk_entry_action.php', payload);
            if (response.success) {
                showToast('سفارش خرید با موفقیت ثبت شد.', 'success');
                // Reset
                shoppingCart = [];
                updateCartUI();
                els.cartModal.hide();
                els.targetWarehouse.value = '';
            } else {
                showToast(response.error || 'خطا در ثبت سفارش.', 'danger');
            }
        } catch (err) {
            console.error(err);
            showToast('خطای شبکه یا سرور.', 'danger');
        } finally {
            els.btnFinalSubmit.disabled = false;
            els.btnFinalSubmit.innerHTML = originalBtnHtml;
        }
    });

    // --- Helpers ---
    async function apiCall(endpoint) {
        const config = window.BulkEntryConfig;
        const res = await fetch(config.apiBaseUrl + endpoint, {
            headers: { 'X-Api-Key': config.apiKey }
        });
        
        if (!res.ok) {
            const text = await res.text();
            throw new Error(`API Error ${res.status}: ${text}`);
        }

        const data = await res.json();
        return data;
    }

    async function apiCallPost(endpoint, payload) {
        const config = window.BulkEntryConfig;
        const res = await fetch(endpoint, {
            method: 'POST',
            headers: { 
                'Content-Type': 'application/json',
                'X-Api-Key': config.apiKey // Added for consistency
            },
            body: JSON.stringify(payload)
        });
        const text = await res.text();
        try {
            return JSON.parse(text);
        } catch (e) {
            console.error("Invalid JSON:", text);
            throw new Error("Invalid response from server");
        }
    }

    function showToast(msg, type = 'info') {
        const toastEl = document.getElementById('liveToast');
        const body = toastEl.querySelector('.toast-body');
        body.textContent = msg;
        
        toastEl.classList.remove('text-bg-success', 'text-bg-danger', 'text-bg-warning', 'text-bg-info');
        toastEl.classList.add('text-bg-' + type);
        
        const toast = new bootstrap.Toast(toastEl);
        toast.show();
    }
});