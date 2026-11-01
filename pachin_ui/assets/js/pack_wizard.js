/**
 * Pack Wizard — 3-Step Mobile-First Wizard
 * Step 1: Product Selection + LPN
 * Step 2: Financial Details (Warehouse, Price, Currency)
 * Step 3: Content Matrix (Colors, Sizes, Quantities)
 */

const PackWizard = (() => {
    // ── State ──
    let currentStep = 1;
    let selectedProduct = null;
    let allProducts = [];
    let allColors = [];
    let selectedColors = [];
    let parsedSizes = [];
    let generatedLPN = '';
    let activeRates = {};

    // ── DOM Refs ──
    const getEl = id => document.getElementById(id);

    // ── Public: Open / Close ──
    function open() {
        reset();
        getEl('packWizardOverlay').classList.add('active');
        document.body.style.overflow = 'hidden';
        loadProductsForSearch();
        loadColorsForWizard();
        loadCurrencies();
        loadPricingProfiles();
    }

    function close() {
        getEl('packWizardOverlay').classList.remove('active');
        document.body.style.overflow = '';
    }

    function reset() {
        currentStep = 1;
        selectedProduct = null;
        selectedColors = [];
        parsedSizes = [];
        generatedLPN = '';
        showStep(1);
        // Clear fields
        const searchInput = getEl('wzProductSearch');
        if (searchInput) searchInput.value = '';
        const lpn = getEl('wzLpnValue');
        if (lpn) lpn.textContent = '---';
        const selectedBox = getEl('wzProductSelected');
        if (selectedBox) selectedBox.style.display = 'none';
        const list = getEl('wzProductList');
        if (list) list.classList.remove('show');
    }

    // ── Step Navigation ──
    function showStep(step) {
        currentStep = step;
        // Update step bar
        document.querySelectorAll('.wz-step').forEach(el => {
            const s = parseInt(el.dataset.step);
            el.classList.remove('active', 'done');
            if (s === step) el.classList.add('active');
            else if (s < step) el.classList.add('done');
        });
        // Show/hide content
        document.querySelectorAll('.wz-step-content').forEach(el => {
            el.classList.remove('active');
        });
        const target = getEl('wzStep' + step);
        if (target) target.classList.add('active');
        // Update footer buttons
        updateFooter();
    }

    function nextStep() {
        if (currentStep === 1 && !validateStep1()) return;
        if (currentStep === 2 && !validateStep2()) return;
        if (currentStep < 3) showStep(currentStep + 1);
    }

    function prevStep() {
        if (currentStep > 1) showStep(currentStep - 1);
    }

    function validateStep1() {
        if (!selectedProduct) {
            alert('لطفاً یک محصول انتخاب کنید.');
            return false;
        }
        const lpn = getEl('wzLpnValue').textContent.trim();
        if (!lpn || lpn === '---') {
            alert('لطفاً LPN را تولید کنید.');
            return false;
        }
        return true;
    }

    function validateStep2() {
        const wh = getEl('wzWarehouse');
        if (!wh || !wh.value) {
            alert('لطفاً انبار را انتخاب کنید.');
            return false;
        }
        return true;
    }

    function updateFooter() {
        const backBtn = getEl('wzBtnBack');
        const nextBtn = getEl('wzBtnNext');
        const submitBtn = getEl('wzBtnSubmit');

        backBtn.style.display = currentStep === 1 ? 'none' : '';
        nextBtn.style.display = currentStep === 3 ? 'none' : '';
        submitBtn.style.display = currentStep === 3 ? '' : 'none';
    }

    // ── Currency & Pricing Logic ──
    async function loadPricingProfiles() {
        try {
            const data = await apiFetch('pricing_profiles.php?action=list&active=1');
            if (data && data.success) {
                const select = getEl('wzPricingProfile');
                select.innerHTML = '<option value="">بدون پروفایل (قیمت دستی)</option>';
                data.data.forEach(p => {
                    select.insertAdjacentHTML('beforeend', `<option value="${p.id}" data-currency="${p.currency_code}">${p.name} (${p.currency_code})</option>`);
                });
            }
        } catch (e) {
            console.error('Error loading profiles:', e);
        }
    }

    async function loadCurrencies() {
        try {
            const data = await apiFetch('currencies.php');
            if (data && data.success && Array.isArray(data.data)) {
                data.data.forEach(c => {
                    activeRates[c.code] = parseFloat(c.rate_to_toman) || 0;
                });
            } else if (data && Array.isArray(data)) {
                data.forEach(c => {
                    activeRates[c.code] = parseFloat(c.rate_to_toman) || 0;
                });
            }
        } catch (e) {
            console.error('Error loading currencies:', e);
        }
    }

    function handleCurrencyChange() {
        const profileSelect = getEl('wzPricingProfile');
        const currencySelect = getEl('wzCurrency');
        const foreignContainer = getEl('wzForeignPriceContainer');
        const tomanInput = getEl('wzPriceToman');
        const rateLabel = getEl('wzExchangeRateLabel');
        const autoLabel = getEl('wzCurrencyAutoLabel');

        const hasProfile = profileSelect.value !== '';

        let currency = '';
        if (hasProfile) {
            const selectedOption = profileSelect.options[profileSelect.selectedIndex];
            currency = selectedOption.dataset.currency;
            currencySelect.style.display = 'none';
            autoLabel.classList.remove('d-none');
            autoLabel.textContent = `خودکار: ${currency}`;
        } else {
            currency = currencySelect.value;
            currencySelect.style.display = 'block';
            autoLabel.classList.add('d-none');
        }

        if (!currency) {
            // None/Toman
            foreignContainer.style.display = 'none';
            tomanInput.readOnly = false;
        } else {
            // USD / AED
            foreignContainer.style.display = 'flex';
            const rate = activeRates[currency] || 0;
            rateLabel.textContent = `نرخ فعلی: ${rate.toLocaleString()} تومان`;
            tomanInput.style.backgroundColor = '#f8f9fa';
        }
    }

    async function calcTomanPrice() {
        const profileId = getEl('wzPricingProfile').value;
        const foreignVal = parseFloat(getEl('wzForeignPrice').value) || 0;

        if (profileId) {
            try {
                const res = await apiFetch('pricing_profiles.php', {
                    method: 'POST',
                    body: JSON.stringify({ action: 'calculate', profile_id: profileId, foreign_price: foreignVal })
                });
                if (res.success) {
                    getEl('wzPriceToman').value = Math.round(res.data.final_toman_price);
                    getEl('wzExchangeRateLabel').textContent = `نرخ مبنا: ${parseInt(res.data.exchange_rate).toLocaleString()} تومان`;
                }
            } catch (e) { console.error(e); }
        } else {
            // Fallback manual calculation
            const currency = getEl('wzCurrency').value;
            if (!currency) return;
            const rate = activeRates[currency] || 0;
            const tomanVal = foreignVal * rate;
            getEl('wzPriceToman').value = Math.round(tomanVal);
        }
    }

    async function syncToForeignPrice() {
        const profileId = getEl('wzPricingProfile').value;
        const tomanVal = parseInt(getEl('wzPriceToman').value) || 0;

        if (profileId) {
            const icon = getEl('wzForeignPriceContainer').querySelector('.bi-arrow-repeat');
            if (icon) icon.classList.add('fa-spin'); // if we want animation

            try {
                const res = await apiFetch('pricing_profiles.php', {
                    method: 'POST',
                    body: JSON.stringify({ action: 'calculate_reverse', profile_id: profileId, toman_price: tomanVal })
                });
                if (res.success) {
                    getEl('wzForeignPrice').value = parseFloat(res.data.foreign_price).toFixed(2);
                    getEl('wzExchangeRateLabel').textContent = `نرخ مبنا: ${parseInt(res.data.exchange_rate).toLocaleString()} تومان`;
                } else {
                    alert('خطا در محاسبه معکوس: ' + (res.message || ''));
                }
            } catch (e) { console.error(e); }

            if (icon) icon.classList.remove('fa-spin');
        } else {
            // Fallback to manual reverse calculation
            const currency = getEl('wzCurrency').value;
            if (!currency) return;
            const rate = activeRates[currency] || 0;
            if (rate <= 0) {
                alert('نرخ ارز نامعتبر است.');
                return;
            }
            const foreignVal = tomanVal / rate;
            getEl('wzForeignPrice').value = foreignVal.toFixed(2);
        }
    }

    // ── Step 1: Product Search ──
    async function loadProductsForSearch() {
        try {
            const [retailData, bulkData] = await Promise.all([
                apiFetch('products.php?limit=200'),
                apiFetch('bulk_products.php?limit=200')
            ]);
            const retail = retailData.data || retailData.records || retailData || [];
            const bulk = bulkData.data || bulkData || [];

            bulk.forEach(b => { b.is_bulk = true; });
            const standaloneBulk = bulk.filter(b => !b.product_id);

            allProducts = [...retail, ...standaloneBulk];
        } catch (e) {
            console.error('Error loading products:', e);
        }
    }

    function searchProducts(query) {
        const list = getEl('wzProductList');
        if (!query || query.length < 1) {
            list.classList.remove('show');
            return;
        }
        const q = query.toLowerCase();
        const matches = allProducts.filter(p => {
            const name = `${p.brand_name || ''} ${p.model_name || ''} ${p.name || ''} ${p.id}`.toLowerCase();
            return name.includes(q);
        }).slice(0, 8);

        if (matches.length === 0) {
            list.innerHTML = '<div class="wz-product-item text-muted">نتیجه‌ای یافت نشد</div>';
        } else {
            list.innerHTML = matches.map(p =>
                `<div class="wz-product-item" onclick="PackWizard.selectProduct(${p.id})">
                    <strong>${p.brand_name || ''} ${p.model_name || ''} ${p.name || ''}</strong>
                    <span class="text-muted ms-2" style="font-size:0.8rem">ID: ${p.id} ${p.is_bulk ? '(مستقل)' : ''}</span>
                </div>`
            ).join('');
        }
        list.classList.add('show');
    }

    function selectProduct(id) {
        const p = allProducts.find(x => x.id == id);
        if (!p) return;
        selectedProduct = p;

        // Show selected badge
        const box = getEl('wzProductSelected');
        box.querySelector('.product-name').textContent = `${p.brand_name || ''} ${p.model_name || ''} ${p.name || ''}`.trim();
        box.querySelector('.product-meta').textContent = `دسته‌بندی: ${p.category_name || '-'} | ID: ${p.id} ${p.is_bulk ? '(عمده مستقل)' : ''}`;
        box.style.display = 'flex';

        // Hide search list
        getEl('wzProductList').classList.remove('show');
        getEl('wzProductSearch').value = '';

        // Auto-generate LPN
        generateSmartLPN(p.id, p.is_bulk);
    }

    function clearProduct() {
        selectedProduct = null;
        getEl('wzProductSelected').style.display = 'none';
        getEl('wzLpnValue').textContent = '---';
    }

    async function generateSmartLPN(productId, isBulk = false) {
        try {
            const param = isBulk ? `bulk_product_id=${productId}` : `product_id=${productId || 0}`;
            const data = await apiFetch(`bulk_packs.php?generate_uid=1&${param}`);
            if (data.success) {
                generatedLPN = data.pack_uid;
                getEl('wzLpnValue').textContent = generatedLPN;
            }
        } catch (e) {
            console.error('LPN generation error:', e);
        }
    }

    function refreshLPN() {
        if (!selectedProduct) return;
        generateSmartLPN(selectedProduct.id, selectedProduct.is_bulk);
    }

    // ── Step 3: Colors + Sizes + Matrix ──
    async function loadColorsForWizard() {
        try {
            const data = await apiFetch('colors.php?limit=100');
            allColors = data.data || data || [];
            renderColorGrid();
        } catch (e) {
            console.error('Error loading colors:', e);
        }
    }

    function renderColorGrid() {
        const grid = getEl('wzColorGrid');
        if (!grid) return;
        grid.innerHTML = allColors.map(c => {
            const hex = c.hex_code || '#ccc';
            return `<div class="wz-color-btn" data-id="${c.id}" data-name="${c.name}" data-hex="${hex}" onclick="PackWizard.toggleColor(this)">
                <span class="dot" style="background-color:${hex}"></span>
                <span>${c.name}</span>
                <span class="check"><i class="bi bi-check-lg"></i></span>
            </div>`;
        }).join('');
    }

    function toggleColor(el) {
        el.classList.toggle('selected');
        updateSelectedColors();
    }

    function updateSelectedColors() {
        selectedColors = [];
        document.querySelectorAll('#wzColorGrid .wz-color-btn.selected').forEach(el => {
            selectedColors.push({
                id: el.dataset.id,
                name: el.dataset.name,
                hex: el.dataset.hex
            });
        });
    }

    function parseSizesFromInput() {
        const raw = getEl('wzSizesInput').value.trim();
        if (!raw) return [];
        return raw.split(/[-,،\s]+|و/)
            .map(s => s.trim())
            .filter(s => s.length > 0);
    }

    function buildMatrix() {
        updateSelectedColors();
        parsedSizes = parseSizesFromInput();

        if (selectedColors.length === 0) {
            alert('لطفاً حداقل یک رنگ انتخاب کنید.');
            return;
        }
        if (parsedSizes.length === 0) {
            alert('لطفاً سایزها را وارد کنید.');
            return;
        }

        const container = getEl('wzMatrixWrap');
        const table = getEl('wzMatrixTable');

        // Header
        let html = '<thead><tr><th>رنگ \\ سایز</th>';
        parsedSizes.forEach(s => { html += `<th>${s}</th>`; });
        html += '<th>جمع</th></tr></thead>';

        // Body
        html += '<tbody>';
        selectedColors.forEach(c => {
            html += `<tr><th>
                <span class="dot d-inline-block me-1" style="width:14px;height:14px;border-radius:50%;background:${c.hex};border:1px solid rgba(0,0,0,0.15);vertical-align:middle;"></span>
                ${c.name}
            </th>`;
            parsedSizes.forEach(s => {
                html += `<td><input type="number" min="0" value="0"
                    data-color="${c.name}" data-size="${s}" data-color-id="${c.id}"
                    onfocus="this.select()" oninput="PackWizard.recalcMatrix()"></td>`;
            });
            html += `<td class="row-sum" id="wzRowSum_${c.id}">0</td></tr>`;
        });

        // Column totals
        html += '<tr style="background:#f1f5f9"><th><strong>جمع</strong></th>';
        parsedSizes.forEach((s, i) => {
            html += `<td class="col-sum" id="wzColSum_${i}">0</td>`;
        });
        html += '<td class="grand-total" id="wzGrandTotal">0</td></tr>';
        html += '</tbody>';

        table.innerHTML = html;
        container.style.display = 'block';

        // Focus first input
        const first = table.querySelector('input[type="number"]');
        if (first) first.focus();
    }

    function recalcMatrix() {
        let grandTotal = 0;
        // Row sums
        selectedColors.forEach(c => {
            let rowSum = 0;
            document.querySelectorAll(`#wzMatrixTable input[data-color-id="${c.id}"]`).forEach(inp => {
                rowSum += parseInt(inp.value) || 0;
            });
            const el = getEl('wzRowSum_' + c.id);
            if (el) el.textContent = rowSum;
            grandTotal += rowSum;
        });
        // Col sums
        parsedSizes.forEach((s, i) => {
            let colSum = 0;
            document.querySelectorAll(`#wzMatrixTable input[data-size="${s}"]`).forEach(inp => {
                colSum += parseInt(inp.value) || 0;
            });
            const el = getEl('wzColSum_' + i);
            if (el) el.textContent = colSum;
        });
        const gt = getEl('wzGrandTotal');
        if (gt) gt.textContent = grandTotal;

        // Update total bar
        const totalVal = getEl('wzTotalValue');
        if (totalVal) totalVal.textContent = grandTotal;
    }

    // ── Submit ──
    async function submit() {
        // Collect matrix items
        const items = [];
        document.querySelectorAll('#wzMatrixTable input[data-color][data-size]').forEach(inp => {
            const qty = parseInt(inp.value) || 0;
            if (qty > 0) {
                items.push({ color: inp.dataset.color, size: inp.dataset.size, quantity: qty });
            }
        });

        const totalQty = items.reduce((sum, it) => sum + it.quantity, 0);
        if (totalQty <= 0) {
            alert('لطفاً در ماتریس تعداد وارد کنید.');
            return;
        }

        // Extract correct currency
        let finalCurrency = getEl('wzCurrency').value;
        const profileId = getEl('wzPricingProfile').value;
        if (profileId) {
            const profileSelect = getEl('wzPricingProfile');
            const selectedOption = profileSelect.options[profileSelect.selectedIndex];
            finalCurrency = selectedOption.dataset.currency;
        }

        const body = {
            pack_uid: generatedLPN,
            product_id: selectedProduct.is_bulk ? null : selectedProduct.id,
            bulk_product_id: selectedProduct.is_bulk ? selectedProduct.id : null,
            warehouse_id: parseInt(getEl('wzWarehouse').value),
            initial_quantity: totalQty,
            calculated_toman_price: parseInt(getEl('wzPriceToman').value) || 0,
            currency_code: finalCurrency,
            foreign_base_price: parseFloat(getEl('wzForeignPrice').value) || 0,
            pricing_profile_id: profileId ? parseInt(profileId) : null,
            is_retail_allowed: getEl('wzRetailAllowed').checked ? 1 : 0,
        };

        // Colors & Sizes metadata
        if (selectedColors.length > 0) body.available_colors = JSON.stringify(selectedColors.map(c => c.name));
        if (parsedSizes.length > 0) body.available_sizes = JSON.stringify(parsedSizes);
        if (items.length > 0) body.items = items;

        const submitBtn = getEl('wzBtnSubmit');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i> در حال ثبت...';

        try {
            const data = await apiFetch('bulk_packs.php', {
                method: 'POST',
                body: JSON.stringify(body)
            });

            if (data.success) {
                alert('✅ بسته با موفقیت ثبت شد! (مجموع: ' + totalQty + ' عدد)');
                close();
                if (typeof loadPacks === 'function') loadPacks();
                const wid = getEl('filterWarehouse')?.value || body.warehouse_id;
                if (typeof loadStats === 'function') loadStats(wid);
            } else {
                alert('❌ خطا: ' + data.message);
            }
        } catch (e) {
            alert('خطا: ' + e.message);
        } finally {
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i> ثبت بسته';
        }
    }

    // ── Public API ──
    return {
        open,
        close,
        nextStep,
        prevStep,
        searchProducts,
        selectProduct,
        clearProduct,
        refreshLPN,
        toggleColor,
        buildMatrix,
        recalcMatrix,
        submit,
        handleCurrencyChange,
        calcTomanPrice,
        syncToForeignPrice
    };
})();
