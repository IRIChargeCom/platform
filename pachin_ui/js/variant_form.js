// Wrap in IIFE to avoid global scope pollution
(function() {
    const initVariantForm = function() {
        // --- CONFIG & INITIAL STATE ---
        // Check if config exists (crucial for SPA transitions)
        if (!window.variantFormConfig) {
            // Retry after a short delay if config is not yet loaded (race condition fix)
            setTimeout(initVariantForm, 50);
            return;
        }

        // Better approach: destructure directly
        const { apiBaseUrl, apiKey, action, initialState } = window.variantFormConfig;
        let state = { ...initialState }; // Create a mutable copy

        const isEditMode = action === 'edit';
        let editScope = isEditMode ? 'parent' : null;
        let selectedEditVariant = null;
        const editReferenceSku = initialState.sku || document.querySelector('input[name="sku"]')?.value || '';
        const parentProductId = initialState.parent_product_id || document.getElementById('parent_product_id')?.value || '';
        const editParentSnapshot = {
            brand_id: initialState.brand_id || '',
            brand_name: initialState.brand_name || '',
            model_id: initialState.model_id || '',
            model_name: initialState.model_name || '',
            category_id: initialState.parent_category_id || initialState.category_id || '',
            description: initialState.description || '',
            tag_ids: Array.isArray(initialState.parent_tag_ids) ? new Set(initialState.parent_tag_ids.map(String)) : new Set(initialState.tag_ids || []),
            gender: initialState.gender || '',
            age_group: initialState.age_group || ''
        };
        const editParentVariants = Array.isArray(initialState.edit_parent_variants) ? initialState.edit_parent_variants : [];

        // Restore Sets from arrays (JSON doesn't support Sets)
        // Ensure we don't double-wrap if re-running
        state.color_ids = new Set(state.color_ids instanceof Set ? state.color_ids : state.color_ids);
        state.tag_ids = new Set(state.tag_ids instanceof Set ? state.tag_ids : state.tag_ids);

        // Track parent data & used colors for smart features
        let parentProductData = null;
        let usedColorsSet = new Set();
        let existingCombinationsMap = {};

        // --- ELEMENT REFERENCES ---
        const form = document.getElementById('variant_form');
        // If form is not present, we are not on the variant page, so exit.
        if (!form) return;

        const modeSimple = document.getElementById('mode_simple');
        const modeVariable = document.getElementById('mode_variable');
        const variableOptions = document.getElementById('variable_options_container');
        
        const simpleControls = document.getElementById('simple_mode_controls');
        const variableControls = document.getElementById('variable_mode_controls');
        const fullNameWrapper = document.getElementById('full_name_wrapper');

        // Smart elements
        const purchasePriceInput = document.getElementById('purchase_price');
        const sellingPriceInput = document.getElementById('base_selling_price');
        const wholesalePriceInput = document.getElementById('wholesale_selling_price');
        const profitMarginInput = document.getElementById('profit_margin_percent');
        const purchasePricePreview = document.getElementById('purchase_price_preview');
        const sellingPricePreview = document.getElementById('selling_price_preview');
        const profitAmountPreview = document.getElementById('profit_amount_preview');
        const lastParentPriceHint = document.getElementById('last_parent_price_hint');
        const parentAutofillAlert = document.getElementById('parent_autofill_alert');
        const formProgressBar = document.getElementById('form_progress_bar');
        const progressPercentageText = document.getElementById('progress_percentage_text');
        const draftIndicator = document.getElementById('draft_indicator');
        const btnRestoreDraft = document.getElementById('btn_restore_draft');
        const btnClearDraft = document.getElementById('btn_clear_draft');
        const draftAlertBanner = document.getElementById('draft_alert_banner');
        const draftAlertDetails = document.getElementById('draft_alert_details');
        const btnBannerRestore = document.getElementById('btn_banner_restore');
        const btnBannerDiscard = document.getElementById('btn_banner_discard');
        const selectedTagsContainer = document.getElementById('selected_tags_container');

        // Helper to check mode
        const isVariableMode = () => {
            if (isEditMode) return false;
            return modeVariable && modeVariable.checked;
        };

        /**
         * Generic function to set up a modal selector.
         * Handles search, selection confirmation, and state updates.
         * @param {object} config - Configuration for the modal.
         */
        function setupModal(config) {
            const modal = document.getElementById(config.modalId);
            if (!modal) return;

            // Remove existing listeners (cloneNode trick) to prevent duplicates on SPA reload
            // However, standard removeEventListener requires reference to function.
            // Since we re-init the whole page logic, we rely on elements being fresh from DOM parser.
            // If elements are reused, we might have issues. In PJAX, body content is replaced, so elements are new.

            // Search functionality within the modal
            const searchInput = modal.querySelector('.modal-search-input');
            if (searchInput) {
                searchInput.oninput = function() {
                    const searchTerm = this.value.toLowerCase();
                    modal.querySelectorAll('.item-swatch-wrapper').forEach(wrapper => {
                        wrapper.classList.toggle('hidden', !wrapper.textContent.toLowerCase().includes(searchTerm));
                    });
                };
            }

            // Handles the 'Confirm' button click
            const confirmBtn = modal.querySelector('.modal-confirm-btn');
            if (confirmBtn) {
                confirmBtn.onclick = () => {
                    const selected = Array.from(modal.querySelectorAll('.btn-check:checked'));
                    
                    // The `isMulti` function determines if the modal is in single or multi-select mode.
                    if (config.isMulti()) {
                        const stateSet = state[config.stateKey];
                        stateSet.clear();
                        selected.forEach(el => stateSet.add(el.value));
                    } else { // Single select mode
                        if (selected.length > 0) {
                            state[config.idKey] = selected[0].value;
                            state[config.nameKey] = selected[0].nextElementSibling.textContent.trim();
                        } else {
                            state[config.idKey] = '';
                            state[config.nameKey] = '';
                        }
                    }
                    updateUI();
                    if (config.onConfirm) config.onConfirm();
                };
            }
        }

        /**
         * Updates all UI elements based on the current 'state' object.
         * This function keeps the UI in sync with the data.
         */
        function updateUI() {
            // Update hidden input values that will be submitted with the form
            const elBrandId = document.getElementById('brand_id');
            if(elBrandId) elBrandId.value = state.brand_id;
            
            const elModelId = document.getElementById('model_id');
            if(elModelId) elModelId.value = state.model_id;
            
            const elCatId = document.getElementById('category_id');
            if(elCatId) elCatId.value = state.category_id;
            
            const elColorId = document.getElementById('color_id');
            if(elColorId) elColorId.value = state.color_id;

            // Update text & status badges on selector buttons
            const txtBrand = document.getElementById('brand_selector_text');
            if(txtBrand) txtBrand.textContent = state.brand_name || 'انتخاب برند...';
            const badgeBrand = document.getElementById('brand_status_badge');
            if(badgeBrand) {
                if(state.brand_id) {
                    badgeBrand.className = 'badge bg-success status-badge';
                    badgeBrand.innerHTML = '<i class="bi bi-check2"></i> انتخاب شد';
                } else {
                    badgeBrand.className = 'badge bg-secondary status-badge';
                    badgeBrand.textContent = 'انتخاب نشده';
                }
            }
            
            const txtModel = document.getElementById('model_selector_text');
            if(txtModel) txtModel.textContent = state.model_name || 'انتخاب مدل...';
            const badgeModel = document.getElementById('model_status_badge');
            if(badgeModel) {
                if(state.model_id) {
                    badgeModel.className = 'badge bg-success status-badge';
                    badgeModel.innerHTML = '<i class="bi bi-check2"></i> انتخاب شد';
                } else {
                    badgeModel.className = 'badge bg-secondary status-badge';
                    badgeModel.textContent = 'انتخاب نشده';
                }
            }
            
            const btnBrand = document.getElementById('brand_selector_button');
            if(btnBrand) btnBrand.disabled = isEditMode;

            const btnModel = document.getElementById('model_selector_button');
            if(btnModel) btnModel.disabled = isEditMode || !state.brand_id;

            // Update color button text & badge (for simple mode)
            if (state.color_id && !state.color_name) { // If we have an ID but not a name (e.g., on page load in edit mode) 
                 const colorOption = document.querySelector(`#item_colorSelectorModal_${state.color_id}`);
                 if(colorOption) state.color_name = colorOption.nextElementSibling.textContent.trim();
            }
            const txtColorSimple = document.getElementById('color_selector_text_simple');
            if(txtColorSimple) txtColorSimple.textContent = state.color_name || 'انتخاب رنگ...';
            const badgeColor = document.getElementById('color_status_badge');
            if(badgeColor) {
                if(state.color_id) {
                    badgeColor.className = 'badge bg-success status-badge';
                    badgeColor.innerHTML = '<i class="bi bi-check2"></i> انتخاب شد';
                } else {
                    badgeColor.className = 'badge bg-secondary status-badge';
                    badgeColor.textContent = 'انتخاب نشده';
                }
            }
            
            // Update color button text & badge (for variable mode)
            const txtColorMulti = document.getElementById('color_selector_button_text_multi');
            if(txtColorMulti) txtColorMulti.textContent = state.color_ids.size > 0 ? `${state.color_ids.size} رنگ انتخاب شده` : 'انتخاب رنگ‌ها...';
            const badgeColorMulti = document.getElementById('color_multi_status_badge');
            if(badgeColorMulti) {
                if(state.color_ids.size > 0) {
                    badgeColorMulti.className = 'badge bg-success status-badge';
                    badgeColorMulti.innerHTML = `<i class="bi bi-check2"></i> ${state.color_ids.size} رنگ`;
                } else {
                    badgeColorMulti.className = 'badge bg-secondary status-badge';
                    badgeColorMulti.textContent = '0 رنگ';
                }
            }

            // Update tags button text & chips
            const txtTags = document.getElementById('tag_selector_button_text');
            if(txtTags) txtTags.textContent = state.tag_ids.size > 0 ? `${state.tag_ids.size} تگ انتخاب شده` : 'انتخاب تگ‌ها...';
            renderSelectedTagsChips();

            // --- Sync Modal Checkboxes with State ---
            // Brand
            document.querySelectorAll('#brandSelectorModal .btn-check').forEach(el => el.checked = (el.value == state.brand_id));
            
            // Model
            document.querySelectorAll('#modelSelectorModal .btn-check').forEach(el => el.checked = (el.value == state.model_id));

            // Color (Single & Multi)
            document.querySelectorAll('#colorSelectorModal .btn-check').forEach(el => {
                if (isVariableMode()) {
                    el.checked = state.color_ids.has(el.value);
                } else {
                    el.checked = (el.value == state.color_id);
                }
            });

            // Tags
            document.querySelectorAll('#tagSelectorModal .btn-check').forEach(el => el.checked = state.tag_ids.has(el.value));

            // Warehouses
            document.querySelectorAll('#accountingWarehouseSelectorModal .btn-check').forEach(el => el.checked = (el.value == state.default_accounting_warehouse_id));
            document.querySelectorAll('#secondaryAccountingWarehouseSelectorModal .btn-check').forEach(el => el.checked = (el.value == state.secondary_accounting_warehouse_id));
            
            // Category (New Radio Sync)
            document.querySelectorAll('input[name="category_id"]').forEach(el => el.checked = (el.value == state.category_id));

            // Recalculate progress bar
            updateFormProgress();
        }

        /**
         * Live Dual Naming Engine (JS mirror of central_api/services/ProductNameService.php)
         */
        const MAX_BERELIAN_LEN = 50;
        const LEGACY_ROOT_IDS = Array.isArray(window.variantFormConfig.legacyRootCategoryIds)
            ? window.variantFormConfig.legacyRootCategoryIds.map(Number)
            : [1, 2, 6];
        let isFullNameManual = false;
        let isAccountingNameManual = false;

        function collapseSpacesJS(str) {
            return String(str || '').replace(/\s+/g, ' ').trim();
        }

        function normalizeAccountingCharsJS(str) {
            return String(str || '')
                .replace(/ی/g, 'ي')
                .replace(/ك/g, 'ک')
                .replace(/٤/g, '۴')
                .replace(/٥/g, '۵')
                .replace(/٦/g, '۶')
                .replace(/ة/g, 'ه')
                .replace(/ـ/g, '');
        }

        function cleanSeoTextJS(str) {
            if (!str) return '';
            return collapseSpacesJS(
                String(str)
                    .replace(/ي/g, 'ی')
                    .replace(/ك/g, 'ک')
                    .replace(/ـ/g, '')
                    .replace(/\u200C+/g, '\u200C')
                    .replace(/\s*\u200C\s*/g, '\u200C')
                    .replace(/^[\s\u200C]+|[\s\u200C]+$/g, '')
            );
        }

        function cleanBerelianTokenJS(str, removeModelWord) {
            if (!str) return '';
            let s = String(str).replace(/\u200C+/g, ' ');
            if (removeModelWord) {
                s = s.replace(/(^|\s)مدل(\s|$)/g, ' ');
            }
            return collapseSpacesJS(normalizeAccountingCharsJS(s));
        }

        function normalizeCompareJS(str) {
            return collapseSpacesJS(
                String(str || '')
                    .replace(/ي/g, 'ی')
                    .replace(/ك/g, 'ک')
                    .replace(/ئ/g, 'ی')
                    .replace(/[آأإ]/g, 'ا')
                    .replace(/ة/g, 'ه')
                    .replace(/ـ/g, '')
                    .replace(/\u200C/g, ' ')
                    .toLowerCase()
            );
        }

        function containsNormalizedJS(haystack, needle) {
            const h = normalizeCompareJS(haystack);
            const n = normalizeCompareJS(needle);
            if (!h || !n) return false;
            const esc = n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            if (new RegExp(`(^|\\s)${esc}(\\s|$)`).test(h)) return true;
            const hNs = h.replace(/ /g, '');
            const nNs = n.replace(/ /g, '');
            return nNs.length >= 3 && hNs.startsWith(nNs);
        }

        function resolveCategoryNameMeta(categoryId) {
            const targetId = Number.parseInt(categoryId, 10);
            const res = { root_id: null, title_prefix: '', short_prefix: '', is_legacy: false };
            if (!Number.isFinite(targetId) || targetId <= 0) return res;
            const tree = Array.isArray(window._categoriesTree) ? window._categoriesTree : [];

            function findChain(nodes, id, trail) {
                for (const node of nodes) {
                    const nextTrail = [...trail, node];
                    if (Number.parseInt(node.id, 10) === id) return nextTrail;
                    if (Array.isArray(node.children) && node.children.length > 0) {
                        const found = findChain(node.children, id, nextTrail);
                        if (found) return found;
                    }
                }
                return null;
            }

            const chain = findChain(tree, targetId, []);
            if (!chain || chain.length === 0) return res;
            res.root_id = Number.parseInt(chain[0].id, 10);
            res.is_legacy = LEGACY_ROOT_IDS.includes(res.root_id);
            for (let i = chain.length - 1; i >= 0; i--) {
                if (!res.title_prefix && chain[i].title_prefix && String(chain[i].title_prefix).trim()) {
                    res.title_prefix = String(chain[i].title_prefix).trim();
                }
                if (!res.short_prefix && chain[i].short_prefix && String(chain[i].short_prefix).trim()) {
                    res.short_prefix = String(chain[i].short_prefix).trim();
                }
            }
            return res;
        }

        function computeSeoNameJS(catMeta, brandMeta, modelName, colorName, sizeVal) {
            const titlePrefix = cleanSeoTextJS(catMeta.title_prefix);
            const brandName = cleanSeoTextJS(brandMeta.name || state.brand_name);
            const showInTitle = brandMeta.show_in_title !== undefined ? Number(brandMeta.show_in_title) : 1;
            const model = cleanSeoTextJS(modelName);
            const color = cleanSeoTextJS(colorName);
            const size = cleanSeoTextJS(sizeVal);

            if (catMeta.is_legacy && !titlePrefix) {
                return collapseSpacesJS([brandName, model, color, size].filter(Boolean).join(' '));
            }
            const parts = [];
            if (titlePrefix && !containsNormalizedJS(model, titlePrefix)) parts.push(titlePrefix);
            if (showInTitle === 1 && brandName && !containsNormalizedJS(model, brandName)) parts.push(brandName);
            if (model) {
                const m = model.replace(/^مدل\s+/, '').trim();
                if (m) parts.push('مدل ' + m);
            }
            if (color) parts.push(color);
            if (size) parts.push(size);
            return collapseSpacesJS(parts.join(' '));
        }

        function trimWordBoundaryJS(text, maxLen) {
            if (maxLen <= 0) return '';
            if (text.length <= maxLen) return text;
            let slice = text.slice(0, maxLen);
            const lastSp = slice.lastIndexOf(' ');
            if (lastSp >= Math.floor(maxLen * 0.65)) {
                slice = slice.slice(0, lastSp);
            }
            return slice.replace(/[\s\-_]+$/, '');
        }

        function computeBerelianNameJS(catMeta, brandMeta, modelName, colorName, sizeVal) {
            const shortPrefix = cleanBerelianTokenJS(catMeta.short_prefix, false);
            const showInTitle = brandMeta.show_in_title !== undefined ? Number(brandMeta.show_in_title) : 1;
            const brandEff = showInTitle === 1
                ? ((brandMeta.short_name && String(brandMeta.short_name).trim()) || brandMeta.name || state.brand_name || '')
                : '';
            const brandShort = cleanBerelianTokenJS(brandEff, false);
            const model = cleanBerelianTokenJS(modelName, true);
            const color = cleanBerelianTokenJS(colorName, false);
            const size = cleanBerelianTokenJS(sizeVal, false);

            const effPrefix = shortPrefix && !containsNormalizedJS(model, shortPrefix) ? shortPrefix : '';
            const effBrand = brandShort && !containsNormalizedJS(model, brandShort) ? brandShort : '';
            const tail = collapseSpacesJS([color, size].filter(Boolean).join(' '));
            const join = arr => arr.map(collapseSpacesJS).filter(Boolean).join(' ');

            let cand = join([effPrefix, effBrand, model, tail]);
            if (cand.length <= MAX_BERELIAN_LEN) return cand;

            cand = join([effBrand, model, tail]);
            if (cand.length <= MAX_BERELIAN_LEN) return cand;

            if (effBrand) {
                const bw = effBrand.split(/\s+/);
                if (bw.length > 1) {
                    cand = join([bw[0], model, tail]);
                    if (cand.length <= MAX_BERELIAN_LEN) return cand;
                }
            }

            cand = join([model, tail]);
            if (cand.length <= MAX_BERELIAN_LEN) return cand;

            if (!tail) return model.slice(0, MAX_BERELIAN_LEN).trimEnd();
            const avail = MAX_BERELIAN_LEN - tail.length - 1;
            if (avail <= 0) return tail.slice(0, MAX_BERELIAN_LEN);
            let final = join([trimWordBoundaryJS(model, avail), tail]);
            if (final.length > MAX_BERELIAN_LEN) {
                final = join([model.slice(0, avail).trimEnd(), tail]);
            }
            return final;
        }

        function updateAccountingNameCounter() {
            const accInput = document.getElementById('accounting_name');
            const counter = document.getElementById('accounting_name_counter');
            if (!accInput || !counter) return;
            const len = Array.from(accInput.value).length;
            counter.textContent = `${len} / ${MAX_BERELIAN_LEN}`;
            if (len >= MAX_BERELIAN_LEN) {
                counter.className = 'badge bg-danger';
            } else if (len >= 43) {
                counter.className = 'badge bg-warning text-dark';
            } else {
                counter.className = 'badge bg-success';
            }
        }

        /**
         * Automatically generates both SEO full_name and Berelian accounting_name (<=50 chars).
         */
        function updateFullName(force = false) {
            if (isVariableMode()) return;
            if (action === 'edit' && !force) return;

            const sizeInput = document.getElementById('size');
            const sizeValue = sizeInput ? sizeInput.value.trim() : '';
            const catEl = document.getElementById('category_id');
            const currentCatId = state.category_id || (catEl ? catEl.value : '');
            const catMeta = resolveCategoryNameMeta(currentCatId);
            const brandMeta = (window._brandsMetaMap && state.brand_id && window._brandsMetaMap[String(state.brand_id)])
                ? window._brandsMetaMap[String(state.brand_id)]
                : { name: state.brand_name || '', short_name: '', show_in_title: 1 };

            const fullNameInput = document.getElementById('full_name');
            const accInput = document.getElementById('accounting_name');
            const accHint = document.getElementById('accounting_name_hint');

            if (fullNameInput && (force || !isFullNameManual)) {
                fullNameInput.value = computeSeoNameJS(catMeta, brandMeta, state.model_name, state.color_name, sizeValue);
            }

            if (accInput && (force || !isAccountingNameManual)) {
                if (catMeta.is_legacy && !catMeta.short_prefix) {
                    accInput.value = '';
                    if (accHint) accHint.textContent = 'دسته قدیمی (دمپایی/کفش/چکمه): در صورت خالی بودن، همان نام کامل بدون تغییر ارسال می‌شود.';
                } else {
                    accInput.value = computeBerelianNameJS(catMeta, brandMeta, state.model_name, state.color_name, sizeValue);
                    if (accHint) accHint.textContent = 'سقف قطعی ۵۰ کاراکتر برلیان — اولویت حفظ رنگ و سایز در انتها.';
                }
            }
            updateAccountingNameCounter();
        }

        const fullNameInputEl = document.getElementById('full_name');
        const accountingNameInputEl = document.getElementById('accounting_name');
        if (fullNameInputEl) {
            fullNameInputEl.addEventListener('input', () => { isFullNameManual = true; });
        }
        if (accountingNameInputEl) {
            accountingNameInputEl.addEventListener('input', () => {
                isAccountingNameManual = true;
                updateAccountingNameCounter();
            });
        }
        const btnRegenFull = document.getElementById('btn_regen_full_name');
        if (btnRegenFull) {
            btnRegenFull.addEventListener('click', () => {
                isFullNameManual = false;
                if (isEditMode && editScope === 'variant' && selectedEditVariant) {
                    const catMeta = resolveCategoryNameMeta(state.category_id || editParentSnapshot.category_id);
                    const brandMeta = (window._brandsMetaMap && state.brand_id && window._brandsMetaMap[String(state.brand_id)])
                        ? window._brandsMetaMap[String(state.brand_id)]
                        : { name: state.brand_name || '', short_name: '', show_in_title: 1 };
                    fullNameInputEl.value = computeSeoNameJS(catMeta, brandMeta, state.model_name, selectedEditVariant.color_name || state.color_name, selectedEditVariant.size || '');
                } else {
                    updateFullName(false);
                }
            });
        }
        const btnRegenAcc = document.getElementById('btn_regen_accounting_name');
        if (btnRegenAcc) {
            btnRegenAcc.addEventListener('click', () => {
                isAccountingNameManual = false;
                if (isEditMode && editScope === 'variant' && selectedEditVariant) {
                    const catMeta = resolveCategoryNameMeta(state.category_id || editParentSnapshot.category_id);
                    const brandMeta = (window._brandsMetaMap && state.brand_id && window._brandsMetaMap[String(state.brand_id)])
                        ? window._brandsMetaMap[String(state.brand_id)]
                        : { name: state.brand_name || '', short_name: '', show_in_title: 1 };
                    accountingNameInputEl.value = computeBerelianNameJS(catMeta, brandMeta, state.model_name, selectedEditVariant.color_name || state.color_name, selectedEditVariant.size || '');
                    updateAccountingNameCounter();
                } else {
                    updateFullName(false);
                }
            });
        }
        updateAccountingNameCounter();

        // Event listeners to trigger full name updates
        document.body.onclick = (e) => {
            if (e.target.closest('#full_name_wrapper')) return;
            setTimeout(() => updateFullName(false), 0);
        };
        document.body.oninput = (e) => {
            if (e.target.closest('#full_name_wrapper')) return;
            if (e.target.closest('#variant_form')) updateFullName(false);
        };

        // --- SMART UTILITIES & HELPERS ---
        function formatNumberWithCommas(num) {
            if (num === null || num === undefined || isNaN(num)) return '0';
            return Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, "٬");
        }

        function updatePricingDisplay() {
            const purchase = parseFloat(purchasePriceInput ? purchasePriceInput.value : 0) || 0;
            const margin = parseFloat(profitMarginInput ? profitMarginInput.value : 80) || 0;
            const selling = parseFloat(sellingPriceInput ? sellingPriceInput.value : 0) || 0;

            if (purchasePricePreview) {
                purchasePricePreview.innerHTML = purchase > 0 ? `معادل: <span class="text-primary">${formatNumberWithCommas(purchase)} تومان</span>` : '';
            }

            if (sellingPricePreview) {
                sellingPricePreview.innerHTML = selling > 0 ? `معادل: <span class="text-success">${formatNumberWithCommas(selling)} تومان</span>` : '';
            }

            if (profitAmountPreview) {
                if (selling > 0 && purchase > 0) {
                    const profitVal = selling - purchase;
                    const realMargin = Math.round((profitVal / purchase) * 100);
                    if (profitVal >= 0) {
                        profitAmountPreview.innerHTML = `<i class="bi bi-graph-up-arrow text-success"></i> سود پیش‌بینی شده: <strong>${formatNumberWithCommas(profitVal)} تومان</strong> (${realMargin}٪)`;
                    } else {
                        profitAmountPreview.innerHTML = `<i class="bi bi-exclamation-octagon text-danger"></i> زیان‌ده: <strong>${formatNumberWithCommas(Math.abs(profitVal))} تومان کمتر از قیمت خرید!</strong>`;
                    }
                } else {
                    profitAmountPreview.innerHTML = '';
                }
            }

            updateFormProgress();
            saveDraft();
        }

        function calculateSellingFromPurchase() {
            const purchase = parseFloat(purchasePriceInput ? purchasePriceInput.value : 0) || 0;
            const margin = parseFloat(profitMarginInput ? profitMarginInput.value : 80) || 0;

            if (purchase > 0 && sellingPriceInput) {
                // Auto calculate selling price based on profit margin
                const calculatedSelling = Math.round(purchase * (1 + (margin / 100)));
                sellingPriceInput.value = calculatedSelling;
            }
            updatePricingDisplay();
        }

        // Attach listeners to price inputs
        if (purchasePriceInput) {
            purchasePriceInput.addEventListener('input', () => {
                calculateSellingFromPurchase();
            });
        }

        if (profitMarginInput) {
            profitMarginInput.addEventListener('input', () => {
                calculateSellingFromPurchase();
            });
        }

        if (sellingPriceInput) {
            sellingPriceInput.addEventListener('input', () => {
                updatePricingDisplay();
            });
        }

        /**
         * تابع کمکی جهت تجزیه رشته سایزها با پشتیبانی از ستاره *، دات .، کاما، فاصله، اسلش و سمیکالن
         */
        function parseSizes(input) {
            if (!input) return [];
            if (Array.isArray(input)) {
                return input.map(s => String(s).trim()).filter(Boolean);
            }

            const persianDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
            const arabicDigits  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
            let str = String(input);
            for (let i = 0; i < 10; i++) {
                str = str.replaceAll(persianDigits[i], String(i)).replaceAll(arabicDigits[i], String(i));
            }

            const tokens = str.split(/[*.,،;\/\s\n\r]+/);
            const result = [];
            tokens.forEach(tok => {
                const trimmed = tok.trim();
                if (trimmed && !result.includes(trimmed)) {
                    result.push(trimmed);
                }
            });
            return result;
        }

        /**
         * به‌روزرسانی پیش‌نمایش زنده برچسب‌های سایز
         */
        function updateSizesLivePreview() {
            const sizesInput = document.getElementById('sizes');
            const previewContainer = document.getElementById('sizes_live_preview');
            const countBadge = document.getElementById('sizes_count_badge');
            if (!sizesInput) return;

            const sizes = parseSizes(sizesInput.value);

            if (countBadge) {
                if (sizes.length > 0) {
                    countBadge.textContent = `${sizes.length} سایز شناسایی شد`;
                    countBadge.classList.remove('d-none');
                } else {
                    countBadge.classList.add('d-none');
                }
            }

            if (!previewContainer) return;
            previewContainer.innerHTML = '';

            if (sizes.length === 0) return;

            sizes.forEach(sz => {
                const badge = document.createElement('span');
                badge.className = 'badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-2 py-1';
                badge.style.fontSize = '0.78rem';
                badge.style.fontWeight = '500';
                badge.innerHTML = `<i class="bi bi-tag me-1 text-primary"></i>${sz}`;
                previewContainer.appendChild(badge);
            });
        }

        const sizesInputEl = document.getElementById('sizes');
        if (sizesInputEl) {
            sizesInputEl.addEventListener('input', () => {
                updateSizesLivePreview();
                updateFormProgress();
            });
        }

        function renderSelectedTagsChips() {
            if (!selectedTagsContainer) return;
            selectedTagsContainer.innerHTML = '';
            if (!state.tag_ids || state.tag_ids.size === 0) return;

            state.tag_ids.forEach(tagId => {
                const tagEl = document.querySelector(`#item_tagSelectorModal_${tagId}`);
                const tagName = tagEl && tagEl.nextElementSibling ? tagEl.nextElementSibling.textContent.trim() : `تگ #${tagId}`;
                const chip = document.createElement('span');
                chip.className = 'tag-chip active';
                chip.innerHTML = `<i class="bi bi-tag-fill me-1 small"></i>${tagName}`;
                selectedTagsContainer.appendChild(chip);
            });
        }

        function updateFormProgress() {
            if (!formProgressBar || !progressPercentageText) return;

            let completed = 0;
            const total = 6;

            // 1. دسته‌بندی
            if (state.category_id) completed++;
            // 2. برند
            if (state.brand_id) completed++;
            // 3. مدل
            if (state.model_id) completed++;
            // 4. رنگ
            if (isVariableMode()) {
                if (state.color_ids && state.color_ids.size > 0) completed++;
            } else {
                if (state.color_id) completed++;
            }
            // 5. قیمت خرید
            const purchase = parseFloat(purchasePriceInput ? purchasePriceInput.value : 0) || 0;
            if (purchase > 0) completed++;
            // 6. انبار پیش‌فرض
            if (state.default_accounting_warehouse_id) completed++;

            const percentage = Math.round((completed / total) * 100);
            formProgressBar.style.width = `${percentage}%`;
            formProgressBar.setAttribute('aria-valuenow', percentage);
            progressPercentageText.textContent = `${percentage}% (${completed} از ${total} مورد اصلی)`;

            if (percentage === 100) {
                formProgressBar.className = 'progress-bar bg-success';
            } else if (percentage >= 50) {
                formProgressBar.className = 'progress-bar bg-info progress-bar-striped progress-bar-animated';
            } else {
                formProgressBar.className = 'progress-bar bg-warning progress-bar-striped progress-bar-animated';
            }
        }

        /**
         * Fetches parent product data (last purchase price, tags, warehouses, used colors)
         * when a model is selected.
         */
        async function fetchParentInfoForModel(modelId) {
            if (!modelId || action === 'edit') return;

            try {
                const response = await fetch(`api_variant_parent_info.php?model_id=${encodeURIComponent(modelId)}`);
                if (!response.ok) return;

                const data = await response.json();
                if (!data.success) return;

                parentProductData = data;
                usedColorsSet = new Set(data.used_color_ids || []);
                existingCombinationsMap = data.existing_combinations || {};

                highlightUsedColors();

                if (data.has_parent) {
                    // Auto-fill fields from parent
                    if (data.purchase_price > 0 && purchasePriceInput) {
                        purchasePriceInput.value = Math.round(data.purchase_price);
                    }

                    // Calculate selling price with default margin
                    calculateSellingFromPurchase();

                    // Hint text
                    if (lastParentPriceHint) {
                        lastParentPriceHint.innerHTML = `<span class="badge bg-light text-primary border"><i class="bi bi-clock-history"></i> آخرین خرید والد: ${formatNumberWithCommas(data.purchase_price)} تومان</span>`;
                    }

                    // Auto-fill tags if empty
                    if (Array.isArray(data.tag_ids) && data.tag_ids.length > 0) {
                        state.tag_ids = new Set(data.tag_ids.map(String));
                    }

                    // Auto-fill sales type & pack size
                    if (data.sales_type) {
                        const st = document.getElementById('sales_type');
                        if (st) st.value = data.sales_type;
                    }
                    if (data.pack_size) {
                        const ps = document.getElementById('pack_size');
                        if (ps) ps.value = data.pack_size;
                    }

                    // Auto-fill gender & age group
                    if (data.gender) {
                        document.querySelectorAll('input[name="gender"]').forEach(radio => {
                            radio.checked = (radio.value === data.gender);
                        });
                    }
                    if (data.age_group) {
                        document.querySelectorAll('input[name="age_group"]').forEach(radio => {
                            radio.checked = (radio.value === data.age_group);
                        });
                    }

                    // Auto-fill warehouse if not set
                    if (data.default_accounting_warehouse_id && !state.default_accounting_warehouse_id) {
                        state.default_accounting_warehouse_id = String(data.default_accounting_warehouse_id);
                    }
                    if (data.secondary_accounting_warehouse_id && !state.secondary_accounting_warehouse_id) {
                        state.secondary_accounting_warehouse_id = String(data.secondary_accounting_warehouse_id);
                    }

                    // Auto-fill sizes from parent
                    const sizeInput = document.getElementById('size');
                    const sizesInput = document.getElementById('sizes');

                    if (data.sizes_string && sizesInput) {
                        sizesInput.value = data.sizes_string;
                        updateSizesLivePreview();
                    }
                    if (data.latest_size && sizeInput && !sizeInput.value.trim()) {
                        sizeInput.value = data.latest_size;
                    }

                    // Render quick-pick badges for sizes
                    renderParentSizeHints(data.existing_sizes || []);

                    // Show auto-fill notification alert
                    if (parentAutofillAlert) {
                        const titleEl = document.getElementById('parent_autofill_title');
                        const descEl = document.getElementById('parent_autofill_desc');
                        const sizesCount = (data.existing_sizes && data.existing_sizes.length) ? data.existing_sizes.length : 0;
                        if (titleEl) titleEl.textContent = `اطلاعات والد (${state.model_name}) با موفقیت کپی شد!`;
                        if (descEl) descEl.textContent = `آخرین قیمت خرید (${formatNumberWithCommas(data.purchase_price)} تومان)، سایزها (${data.sizes_string || 'ثبت‌شده'})، ${state.tag_ids.size} تگ و تنظیمات انبار به صورت خودکار اعمال شدند.`;
                        parentAutofillAlert.classList.remove('d-none');
                    }

                    showToast(`اطلاعات والد برای مدل "${state.model_name}" اعمال شد.`, 'info');
                    updateUI();
                    updateSecondaryWarehouseAvailability();
                    toggleSecondaryStockInput();
                    updateFullName();
                } else {
                    if (lastParentPriceHint) {
                        lastParentPriceHint.innerHTML = `<span class="badge bg-light text-muted border">مدل جدید (بدون محصول قبلی)</span>`;
                    }
                    if (parentAutofillAlert) {
                        parentAutofillAlert.classList.add('d-none');
                    }
                }
            } catch (err) {
                console.error('Error fetching parent info:', err);
            }
        }

        function highlightUsedColors() {
            const colorModal = document.getElementById('colorSelectorModal');
            if (!colorModal) return;

            colorModal.querySelectorAll('.item-swatch-wrapper').forEach(wrapper => {
                const input = wrapper.querySelector('.btn-check');
                const label = wrapper.querySelector('.item-swatch');
                if (!input || !label) return;

                // Remove existing used badge
                const oldBadge = label.querySelector('.color-used-badge');
                if (oldBadge) oldBadge.remove();

                if (usedColorsSet.has(String(input.value))) {
                    const badge = document.createElement('span');
                    badge.className = 'color-used-badge';
                    badge.innerHTML = '★ قبلی';
                    label.prepend(badge);
                }
            });
        }

        function renderParentSizeHints(sizes) {
            const simpleContainer = document.getElementById('parent_sizes_simple_hint');
            const multiContainer = document.getElementById('parent_sizes_multi_hint');

            if (simpleContainer) simpleContainer.innerHTML = '';
            if (multiContainer) multiContainer.innerHTML = '';

            if (!sizes || sizes.length === 0) return;

            // Simple Mode: Clickable quick-select badges
            if (simpleContainer) {
                const label = document.createElement('span');
                label.className = 'small text-muted me-1';
                label.innerHTML = '<i class="bi bi-magic me-1"></i>سایزهای والد:';
                simpleContainer.appendChild(label);

                sizes.forEach(sz => {
                    const badge = document.createElement('button');
                    badge.type = 'button';
                    badge.className = 'btn btn-sm btn-outline-secondary py-0 px-2 rounded-pill';
                    badge.style.fontSize = '0.75rem';
                    badge.textContent = sz;
                    badge.title = `انتخاب سایز ${sz}`;
                    badge.onclick = (e) => {
                        e.preventDefault();
                        const sInput = document.getElementById('size');
                        if (sInput) {
                            sInput.value = sz;
                            updateFullName();
                            updateFormProgress();
                        }
                    };
                    simpleContainer.appendChild(badge);
                });
            }

            // Variable Mode: Chips indicating parent sizes with a "کپی همه" button
            if (multiContainer) {
                const label = document.createElement('span');
                label.className = 'small text-muted me-1';
                label.innerHTML = '<i class="bi bi-collection me-1"></i>سایزهای ثبت‌شده والد:';
                multiContainer.appendChild(label);

                sizes.forEach(sz => {
                    const chip = document.createElement('span');
                    chip.className = 'badge bg-light text-dark border';
                    chip.style.fontSize = '0.75rem';
                    chip.textContent = sz;
                    multiContainer.appendChild(chip);
                });

                const copyBtn = document.createElement('button');
                copyBtn.type = 'button';
                copyBtn.className = 'btn btn-sm btn-outline-primary py-0 px-2 rounded-pill ms-2';
                copyBtn.style.fontSize = '0.72rem';
                copyBtn.innerHTML = '<i class="bi bi-clipboard-plus me-1"></i>کپی در کادر';
                copyBtn.onclick = (e) => {
                    e.preventDefault();
                    const sizesInput = document.getElementById('sizes');
                    if (sizesInput) {
                        sizesInput.value = sizes.join('*');
                        updateSizesLivePreview();
                        updateFormProgress();
                        showToast('سایزها در کادر قرار گرفتند.', 'info');
                    }
                };
                multiContainer.appendChild(copyBtn);
            }
        }

        // Reset auto-filled values button
        const btnResetAutofill = document.getElementById('btn_reset_autofill');
        if (btnResetAutofill) {
            btnResetAutofill.addEventListener('click', () => {
                if (purchasePriceInput) purchasePriceInput.value = 0;
                if (sellingPriceInput) sellingPriceInput.value = 0;
                state.tag_ids.clear();
                updatePricingDisplay();
                updateUI();
                if (parentAutofillAlert) parentAutofillAlert.classList.add('d-none');
                showToast('مقادیر کپی شده پاک‌سازی شدند.', 'secondary');
            });
        }

        // LocalStorage Draft Management
        const DRAFT_STORAGE_KEY = 'pachin_variant_form_draft';
        let isRestoringDraft = false;

        function saveDraft() {
            if (action === 'edit' || isRestoringDraft) return;
            try {
                // Check if form has any meaningful data
                const hasData = Boolean(
                    state.brand_id || 
                    state.model_id || 
                    state.category_id || 
                    (purchasePriceInput && parseFloat(purchasePriceInput.value) > 0) ||
                    (state.tag_ids && state.tag_ids.size > 0)
                );

                if (!hasData) return;

                const draftData = {
                    brand_id: state.brand_id,
                    brand_name: state.brand_name,
                    model_id: state.model_id,
                    model_name: state.model_name,
                    category_id: state.category_id,
                    purchase_price: purchasePriceInput ? purchasePriceInput.value : '0',
                    profit_margin: profitMarginInput ? profitMarginInput.value : '80',
                    selling_price: sellingPriceInput ? sellingPriceInput.value : '0',
                    pack_size: document.getElementById('pack_size') ? document.getElementById('pack_size').value : '1',
                    sales_type: document.getElementById('sales_type') ? document.getElementById('sales_type').value : 'RETAIL',
                    tag_ids: Array.from(state.tag_ids),
                    default_accounting_warehouse_id: state.default_accounting_warehouse_id,
                    sizes: document.getElementById('sizes') ? document.getElementById('sizes').value : '',
                    timestamp: Date.now()
                };
                localStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify(draftData));
                if (draftIndicator) {
                    draftIndicator.className = 'badge bg-success-subtle text-success border border-success px-2 py-2';
                    draftIndicator.innerHTML = '<i class="bi bi-cloud-check"></i> پیش‌نویس ذخیره شد';
                }
                if (btnRestoreDraft) btnRestoreDraft.classList.remove('d-none');
                if (btnClearDraft) btnClearDraft.classList.remove('d-none');
            } catch (e) {
                // Ignore localStorage errors
            }
        }

        function checkForDraftOnLoad() {
            if (action === 'edit') return;
            try {
                const raw = localStorage.getItem(DRAFT_STORAGE_KEY);
                if (!raw) return;
                const draft = JSON.parse(raw);
                // If draft is less than 24 hours old
                if (Date.now() - (draft.timestamp || 0) < 24 * 60 * 60 * 1000) {
                    if (btnRestoreDraft) btnRestoreDraft.classList.remove('d-none');
                    if (btnClearDraft) btnClearDraft.classList.remove('d-none');
                    
                    if (draftAlertBanner) {
                        draftAlertBanner.classList.remove('d-none');
                        if (draftAlertDetails) {
                            const infoParts = [];
                            if (draft.brand_name) infoParts.push(`برند: ${draft.brand_name}`);
                            if (draft.model_name) infoParts.push(`مدل: ${draft.model_name}`);
                            if (draft.purchase_price && draft.purchase_price !== '0') infoParts.push(`قیمت خرید: ${formatNumberWithCommas(draft.purchase_price)}`);
                            draftAlertDetails.textContent = infoParts.length > 0 ? infoParts.join(' | ') : 'اطلاعات ذخیره شده موجود است.';
                        }
                    }
                }
            } catch (e) {
                // Ignore errors
            }
        }

        function restoreDraft() {
            try {
                const raw = localStorage.getItem(DRAFT_STORAGE_KEY);
                if (!raw) {
                    showToast('پیش‌نویسی برای بازیابی یافت نشد.', 'warning');
                    return;
                }
                const draft = JSON.parse(raw);
                isRestoringDraft = true;

                if (draft.category_id) {
                    state.category_id = draft.category_id;
                    filterBrandsByCategory(state.category_id);
                    filterTagsByCategory(state.category_id, false);
                    filterColorsByCategory(state.category_id);
                }
                if (draft.brand_id) {
                    state.brand_id = draft.brand_id;
                    state.brand_name = draft.brand_name;
                    fetchModels(state.brand_id);
                }
                if (draft.model_id) {
                    state.model_id = draft.model_id;
                    state.model_name = draft.model_name;
                }
                if (draft.purchase_price && purchasePriceInput) {
                    purchasePriceInput.value = draft.purchase_price;
                }
                if (draft.profit_margin && profitMarginInput) {
                    profitMarginInput.value = draft.profit_margin;
                }
                if (draft.selling_price && sellingPriceInput) {
                    sellingPriceInput.value = draft.selling_price;
                }
                if (draft.sales_type) {
                    const st = document.getElementById('sales_type');
                    if (st) st.value = draft.sales_type;
                }
                if (draft.pack_size) {
                    const ps = document.getElementById('pack_size');
                    if (ps) ps.value = draft.pack_size;
                }
                if (draft.default_accounting_warehouse_id) {
                    state.default_accounting_warehouse_id = draft.default_accounting_warehouse_id;
                }
                if (Array.isArray(draft.tag_ids) && draft.tag_ids.length > 0) {
                    state.tag_ids = new Set(draft.tag_ids);
                }
                if (draft.sizes) {
                    const sInput = document.getElementById('sizes');
                    if (sInput) {
                        sInput.value = draft.sizes;
                        updateSizesLivePreview();
                    }
                }

                updateUI();
                updatePricingDisplay();
                updateSecondaryWarehouseAvailability();
                toggleSecondaryStockInput();

                if (draftAlertBanner) draftAlertBanner.classList.add('d-none');
                if (draftIndicator) {
                    draftIndicator.className = 'badge bg-primary-subtle text-primary border border-primary px-2 py-2';
                    draftIndicator.innerHTML = '<i class="bi bi-check-all"></i> پیش‌نویس بازیابی شد';
                }

                showToast('پیش‌نویس با موفقیت روی فرم بارگذاری شد.', 'success');
                setTimeout(() => { isRestoringDraft = false; }, 500);
            } catch (e) {
                console.error(e);
                showToast('خطا در بازیابی پیش‌نویس', 'danger');
                isRestoringDraft = false;
            }
        }

        function clearDraft() {
            try {
                localStorage.removeItem(DRAFT_STORAGE_KEY);
                if (btnRestoreDraft) btnRestoreDraft.classList.add('d-none');
                if (btnClearDraft) btnClearDraft.classList.add('d-none');
                if (draftAlertBanner) draftAlertBanner.classList.add('d-none');
                if (draftIndicator) {
                    draftIndicator.className = 'badge bg-light text-muted border px-2 py-2';
                    draftIndicator.innerHTML = '<i class="bi bi-cloud-check"></i> وضعیت: آماده';
                }
                showToast('پیش‌نویس ذخیره‌شده حذف شد.', 'info');
            } catch (e) {}
        }

        // Attach Draft Buttons Event Listeners
        if (btnRestoreDraft) {
            btnRestoreDraft.addEventListener('click', (e) => {
                e.preventDefault();
                restoreDraft();
            });
        }

        if (btnBannerRestore) {
            btnBannerRestore.addEventListener('click', (e) => {
                e.preventDefault();
                restoreDraft();
            });
        }

        if (btnClearDraft) {
            btnClearDraft.addEventListener('click', (e) => {
                e.preventDefault();
                if (confirm('آیا مطمئن هستید که می‌خواهید پیش‌نویس ذخیره‌شده در مرورگر را پاک کنید؟')) {
                    clearDraft();
                }
            });
        }

        if (btnBannerDiscard) {
            btnBannerDiscard.addEventListener('click', (e) => {
                e.preventDefault();
                if (draftAlertBanner) draftAlertBanner.classList.add('d-none');
            });
        }

        /**
         * Fetches models from the API for a given brand and populates the model selector modal.
         * @param {string} brandId - The ID of the selected brand.
         */
        function fetchModels(brandId) {
            const modelModalBody = document.querySelector('#modelSelectorModal_body');
            if(!modelModalBody) return;
            
            modelModalBody.innerHTML = '<div class="text-center">در حال بارگذاری...</div>';
            if (!brandId) {
                modelModalBody.innerHTML = '<div class="text-center text-muted">ابتدا یک برند انتخاب کنید.</div>';
                return;
            }
            fetch(`${apiBaseUrl}/models.php?brand_id=${brandId}`, {
                headers: {
                    'X-Api-Key': apiKey
                }
            })
                .then(res => res.ok ? res.json() : Promise.reject('Failed to load'))
                .then(models => {
                    modelModalBody.innerHTML = '';
                    if (Array.isArray(models) && models.length > 0) {
                        models.forEach(model => {
                            modelModalBody.innerHTML += `<div class="item-swatch-wrapper"><input type="radio" class="btn-check" id="item_modelSelectorModal_${model.id}" value="${model.id}" name="modelSelectorModal_modal" autocomplete="off"><label class="btn btn-outline-secondary item-swatch" for="item_modelSelectorModal_${model.id}">${model.name}</label></div>`;
                        });
                    } else {
                        modelModalBody.innerHTML = '<div class="text-center text-muted">مدلی برای این برند یافت نشد.</div>';
                    }
                })
                .catch(err => modelModalBody.innerHTML = '<div class="text-center text-danger">خطا در دریافت مدل‌ها</div>');
        }

        function getEditSelection() {
            if (!isEditMode) return { color: '__none__', size: '__none__' };
            const color = document.querySelector('input[name="edit_color_selector"]:checked')?.value || '__all__';
            const size = document.querySelector('input[name="edit_size_selector"]:checked')?.value || '__all__';
            return { color, size };
        }

        function normalizeEditSize(value) {
            return String(value ?? '').trim().toLowerCase();
        }

        function findEditVariant(colorId, size) {
            const targetColor = String(colorId);
            const targetSize = normalizeEditSize(size);
            return editParentVariants.find(v =>
                String(v.color_id) === targetColor && normalizeEditSize(v.size) === targetSize
            ) || null;
        }

        function setEditFieldDisabled(selector, disabled) {
            document.querySelectorAll(selector).forEach(el => { el.disabled = disabled; });
        }

        function updateEditPageTitle() {
            if (!isEditMode) return;
            const titleEl = document.getElementById('page_title');
            if (!titleEl) return;

            if (editScope === 'parent') {
                const parentName = [editParentSnapshot.brand_name, editParentSnapshot.model_name]
                    .map(v => String(v || '').trim())
                    .filter(Boolean)
                    .join(' ');
                titleEl.textContent = parentName ? 'ویرایش محصول: ' + parentName : 'ویرایش محصول';
                return;
            }

            if (editScope === 'variant' && selectedEditVariant) {
                const variantName = String(
                    selectedEditVariant.full_name ||
                    [editParentSnapshot.brand_name, editParentSnapshot.model_name, selectedEditVariant.color_name, selectedEditVariant.size]
                        .map(v => String(v || '').trim())
                        .filter(Boolean)
                        .join(' ')
                ).trim();
                titleEl.textContent = variantName ? 'ویرایش محصول: ' + variantName : 'ویرایش محصول: ' + editReferenceSku;
                return;
            }

            titleEl.textContent = 'ویرایش محصول: ' + editReferenceSku;
        }

        function applyEditScopeUI() {
            if (!isEditMode) return;
            const parentMode = editScope === 'parent';
            const variantMode = editScope === 'variant';

            document.querySelectorAll('.edit-category-radio').forEach(el => el.disabled = !parentMode);

            const tagButton = document.getElementById('tag_selector_button');
            if (tagButton) tagButton.disabled = !parentMode;
            const tagModal = document.getElementById('tagSelectorModal');
            if (tagModal) tagModal.querySelectorAll('input, button.modal-confirm-btn').forEach(el => { el.disabled = !parentMode; });

            const description = document.getElementById('description');
            if (description) description.disabled = !parentMode;
            const aiButton = document.getElementById('ai_generate_btn');
            if (aiButton) aiButton.disabled = !parentMode;

            const brandButton = document.getElementById('brand_selector_button');
            if (brandButton) brandButton.disabled = true;
            const modelButton = document.getElementById('model_selector_button');
            if (modelButton) modelButton.disabled = true;

            setEditFieldDisabled('#ItemCode, #pack_size, #sales_type, #purchase_price, #base_selling_price, #wholesale_selling_price, #profit_margin_percent, #full_name, #accounting_name, #btn_regen_full_name, #btn_regen_accounting_name', !variantMode);
            setEditFieldDisabled('input[name="default_accounting_warehouse_id"], input[name="secondary_accounting_warehouse_id"], input[name="gender"], input[name="age_group"]', !variantMode);
            setEditFieldDisabled('input[name="edit_color_selector"], input[name="edit_size_selector"]', false);

            const status = document.getElementById('edit_variant_status');
            if (status) {
                if (parentMode) {
                    status.className = 'small mt-3 p-2 rounded border bg-white';
                    status.innerHTML = '<i class="bi bi-box-seam me-1 text-primary"></i><strong>ویرایش محصول اصلی</strong><span class="text-muted"> — اطلاعات مشترک همه متغیرها در حال ویرایش است.</span>';
                } else if (variantMode && selectedEditVariant) {
                    status.className = 'small mt-3 p-2 rounded border bg-white';
                    status.innerHTML = '<i class="bi bi-pencil-square me-1 text-success"></i><strong>ویرایش متغیر</strong><span class="text-muted"> — ' + String(selectedEditVariant.color_name || '') + ' / ' + String(selectedEditVariant.size || '') + ' — SKU: ' + String(selectedEditVariant.sku || '') + '</span>';
                } else {
                    status.className = 'small mt-3 p-2 rounded border bg-warning-subtle';
                    status.innerHTML = '<i class="bi bi-exclamation-triangle me-1 text-warning"></i><strong>برای ویرایش متغیر، رنگ و سایز را همزمان انتخاب کنید.</strong>';
                }
            }

            const help = document.getElementById('edit_scope_help');            if (help) help.innerHTML = parentMode ? '«همه رنگ‌ها» و «همه سایزها» یعنی ویرایش محصول اصلی. برای ویرایش یک متغیر، <strong>رنگ و سایز را همزمان</strong> انتخاب کنید.' : 'اکنون فقط اطلاعات همان متغیر قابل ویرایش است. برند، مدل، دسته‌بندی، تگ‌ها و توضیحات قفل هستند.';

            const scopeInput = document.getElementById('edit_scope');
            if (scopeInput) scopeInput.value = editScope || '';
            updateEditPageTitle();
        }

        function restoreEditParentFields() {
            editScope = 'parent';
            selectedEditVariant = null;
            state.brand_id = editParentSnapshot.brand_id;
            state.brand_name = editParentSnapshot.brand_name;
            state.model_id = editParentSnapshot.model_id;
            state.model_name = editParentSnapshot.model_name;
            state.category_id = editParentSnapshot.category_id;
            state.tag_ids = new Set(editParentSnapshot.tag_ids);
            state.color_id = '';
            state.color_name = '';
            state.color_ids = new Set();

            const desc = document.getElementById('description');
            if (desc) desc.value = editParentSnapshot.description;
            const fullName = document.getElementById('full_name');
            if (fullName) fullName.value = initialState.full_name || '';
            const accName = document.getElementById('accounting_name');
            if (accName) accName.value = initialState.accounting_name || '';
            updateAccountingNameCounter();
            const categoryRadio = Array.from(document.querySelectorAll('.edit-category-radio')).find(el => String(el.value) === String(editParentSnapshot.category_id));
            if (categoryRadio) categoryRadio.checked = true;
            const hiddenCategory = document.getElementById('category_id');
            if (hiddenCategory) hiddenCategory.value = editParentSnapshot.category_id;
            const hiddenParent = document.getElementById('parent_product_id');
            if (hiddenParent) hiddenParent.value = parentProductId;
            const hiddenSku = document.querySelector('input[name="sku"]');
            if (hiddenSku) hiddenSku.value = editReferenceSku;

            setEditFieldValuesFromVariant(initialState);
            updateUI();
        }

        function setEditFieldValuesFromVariant(variantData) {
            const setValue = (id, value) => {
                const el = document.getElementById(id);
                if (el && value !== undefined && value !== null) el.value = value;
            };
            setValue('purchase_price', variantData.purchase_price ?? 0);
            setValue('base_selling_price', variantData.base_selling_price ?? 0);
            setValue('wholesale_selling_price', variantData.wholesale_selling_price ?? 0);
            setValue('ItemCode', variantData.ItemCode ?? '');
            setValue('pack_size', variantData.pack_size ?? 1);
            setValue('sales_type', variantData.sales_type ?? 'RETAIL');
            state.default_accounting_warehouse_id = String(variantData.default_accounting_warehouse_id ?? '');
            state.secondary_accounting_warehouse_id = String(variantData.secondary_accounting_warehouse_id ?? '');
            document.querySelectorAll('input[name="gender"]').forEach(el => el.checked = String(el.value) === String(variantData.gender ?? ''));
            document.querySelectorAll('input[name="age_group"]').forEach(el => el.checked = String(el.value) === String(variantData.age_group ?? ''));
            document.querySelectorAll('input[name="default_accounting_warehouse_id"]').forEach(el => el.checked = String(el.value) === String(variantData.default_accounting_warehouse_id ?? ''));
            document.querySelectorAll('input[name="secondary_accounting_warehouse_id"]').forEach(el => el.checked = String(el.value) === String(variantData.secondary_accounting_warehouse_id ?? ''));
            updatePricingDisplay();
        }

        async function loadEditVariantBySelection(colorId, size) {
            const match = findEditVariant(colorId, size);
            if (!match) {
                editScope = null;
                selectedEditVariant = null;
                applyEditScopeUI();
                showToast('برای این ترکیب رنگ و سایز، متغیری در همین محصول وجود ندارد.', 'warning');
                return false;
            }
            try {
                const endpoint = apiBaseUrl.replace(/\/+$/, '') + '/variants.php?sku=' + encodeURIComponent(match.sku);
                const response = await fetch(endpoint, { headers: { 'X-Api-Key': apiKey } });
                if (!response.ok) throw new Error('خطا در دریافت اطلاعات متغیر.');
                const data = await response.json();
                const variantData = Array.isArray(data) ? data[0] : (data.data && Array.isArray(data.data) ? data.data[0] : null);
                if (!variantData) throw new Error('اطلاعات متغیر پیدا نشد.');

                selectedEditVariant = variantData;
                editScope = 'variant';
                state.color_id = String(variantData.color_id ?? match.color_id);
                state.color_name = String(variantData.color_name ?? match.color_name ?? '');
                state.category_id = String(editParentSnapshot.category_id);
                state.brand_id = editParentSnapshot.brand_id;
                state.brand_name = editParentSnapshot.brand_name;
                state.model_id = editParentSnapshot.model_id;
                state.model_name = editParentSnapshot.model_name;
                document.getElementById('full_name').value = variantData.full_name || '';
                const accNameEl = document.getElementById('accounting_name');
                if (accNameEl) accNameEl.value = variantData.accounting_name || '';
                isFullNameManual = true;
                isAccountingNameManual = true;
                updateAccountingNameCounter();
                if (document.getElementById('color_id')) document.getElementById('color_id').value = state.color_id;
                setEditFieldValuesFromVariant(variantData);
                updateUI();
                updateEditPageTitle();
                applyEditScopeUI();
                return true;
            } catch (error) {
                editScope = null;
                selectedEditVariant = null;
                applyEditScopeUI();
                showToast(error.message || 'خطا در دریافت اطلاعات متغیر.', 'danger');
                return false;
            }
        }

        async function handleEditSelection(showToastOnPartial) {
            if (!isEditMode) return;
            const selection = getEditSelection();
            if (selection.color === '__all__' && selection.size === '__all__') {
                restoreEditParentFields();
                applyEditScopeUI();
                return;
            }
            if (selection.color === '__all__' || selection.size === '__all__') {
                editScope = null;
                selectedEditVariant = null;
                applyEditScopeUI();
                if (showToastOnPartial) showToast('برای ویرایش یک متغیر، رنگ و سایز را همزمان انتخاب کنید.', 'warning');
                return;
            }
            await loadEditVariantBySelection(selection.color, selection.size);
        }

        /**
         * Toggles the form between simple and variable product creation modes.
         * @param {boolean} isVariable - True if variable mode is active.
         */
        function toggleMode(isVariable) {
            if (isEditMode) {
                if (simpleControls) simpleControls.style.display = 'none';
                if (variableControls) variableControls.style.display = 'none';
                if (fullNameWrapper) fullNameWrapper.style.display = 'block';
                if (variableOptions) variableOptions.style.display = 'none';
                return;
            }
            if(simpleControls) simpleControls.style.display = isVariable ? 'none' : 'block';
            if(variableControls) variableControls.style.display = isVariable ? 'block' : 'none';
            if(fullNameWrapper) fullNameWrapper.style.display = isVariable ? 'none' : 'block';
            if(variableOptions) variableOptions.style.display = isVariable ? 'block' : 'none'; // Toggle advanced options
            
            // Enable/disable controls to ensure only visible fields are submitted
            document.querySelectorAll('#simple_mode_controls input, #simple_mode_controls button').forEach(el => el.disabled = isVariable);
            document.querySelectorAll('#variable_mode_controls input, #variable_mode_controls button').forEach(el => el.disabled = !isVariable);
            
            const elColorId = document.getElementById('color_id');
            if(elColorId) elColorId.disabled = isVariable;
            
            const elSize = document.getElementById('size');
            if(elSize) elSize.required = !isVariable;
            
            const elSizes = document.getElementById('sizes');
            if(elSizes) elSizes.required = isVariable;

            const stockContainer = document.getElementById('initial_stock_container');
            if(stockContainer) {
                // Only hide in create mode (action is global const)
                if (action === 'create') {
                    stockContainer.style.display = isVariable ? 'none' : 'flex';
                }
            }
        }
        
        async function submitEditForm() {
            const selection = getEditSelection();
            let scope = null;

            if (selection.color === '__all__' && selection.size === '__all__') {
                scope = 'parent';
                editScope = 'parent';
                selectedEditVariant = null;
            } else if (selection.color !== '__all__' && selection.size !== '__all__') {
                scope = 'variant';
                editScope = 'variant';
                if (!selectedEditVariant) {
                    const loaded = await loadEditVariantBySelection(selection.color, selection.size);
                    if (!loaded || !selectedEditVariant) {
                        showToast('ابتدا رنگ و سایز متغیر مورد نظر را انتخاب کنید.', 'warning');
                        return;
                    }
                }
            } else {
                showToast('برای ویرایش یک متغیر، رنگ و سایز را همزمان انتخاب کنید.', 'warning');
                return;
            }

            const brandId = String(editParentSnapshot.brand_id || '');
            const modelId = String(editParentSnapshot.model_id || '');
            const categoryId = String(state.category_id || editParentSnapshot.category_id || '');
            const referenceSku = String(editReferenceSku || '');

            if (!parentProductId || !referenceSku || !brandId || !modelId || !categoryId) {
                showToast('اطلاعات پایه محصول برای ذخیره کامل نیست.', 'danger');
                return;
            }

            const descriptionField = document.getElementById('description');
            const parentDescription = descriptionField ? descriptionField.value : editParentSnapshot.description;
            if (scope === 'parent') {
                editParentSnapshot.description = parentDescription;
                editParentSnapshot.category_id = categoryId;
                editParentSnapshot.tag_ids = new Set(state.tag_ids);
            }

            const getField = id => document.getElementById(id)?.value ?? '';
            const getChecked = name => document.querySelector('input[name="' + name + '"]:checked')?.value ?? '';

            const payload = {
                action: 'edit',
                edit_scope: scope,
                parent_product_id: String(parentProductId),
                reference_sku: referenceSku,
                sku: scope === 'variant' ? String(selectedEditVariant.sku) : referenceSku,

                // Always send Parent data, even while the UI is disabled in Variant mode.
                brand_id: brandId,
                model_id: modelId,
                category_id: categoryId,
                description: editParentSnapshot.description,
                tag_ids: Array.from(editParentSnapshot.tag_ids),

                // Variant identity is validated server-side and cannot be changed here.
                color_id: scope === 'variant' ? String(selectedEditVariant.color_id) : String(initialState.color_id || ''),
                size: scope === 'variant' ? String(selectedEditVariant.size) : String(initialState.size || ''),
                full_name: scope === 'variant' ? getField('full_name') : '',
                accounting_name: scope === 'variant' ? getField('accounting_name') : '',

                ItemCode: getField('ItemCode'),
                purchase_price: getField('purchase_price'),
                base_selling_price: getField('base_selling_price'),
                wholesale_selling_price: getField('wholesale_selling_price'),
                sales_type: getField('sales_type') || 'RETAIL',
                gender: getCheckedValuesCsv('gender') || String(selectedEditVariant?.gender ?? initialState.gender ?? ''),
                age_group: getCheckedValuesCsv('age_group') || String(selectedEditVariant?.age_group ?? initialState.age_group ?? ''),
                custom_specs: document.getElementById('custom_specs_json')?.value || '',
                pack_size: getField('pack_size') || String(selectedEditVariant?.pack_size ?? initialState.pack_size ?? 1),
                default_accounting_warehouse_id: getChecked('default_accounting_warehouse_id') || String(selectedEditVariant?.default_accounting_warehouse_id ?? initialState.default_accounting_warehouse_id ?? ''),
                secondary_accounting_warehouse_id: getChecked('secondary_accounting_warehouse_id') || String(selectedEditVariant?.secondary_accounting_warehouse_id ?? initialState.secondary_accounting_warehouse_id ?? ''),
            };

            if (scope === 'parent') {
                // Variant fields are ignored by Parent-mode endpoint, but remain populated for request completeness.
                payload.gender = String(initialState.gender ?? '');
                payload.age_group = String(initialState.age_group ?? '');
            } else {
                const purchase = parseFloat(payload.purchase_price) || 0;
                const selling = parseFloat(payload.base_selling_price) || 0;
                if (purchase > 0 && selling > 0 && selling < purchase) {
                    showToast('قیمت فروش نمی‌تواند کمتر از قیمت خرید باشد.', 'danger');
                    return;
                }
            }

            const submitBtn = form.querySelector('button[type="submit"]');
            const originalBtnText = submitBtn?.textContent || 'ذخیره تغییرات';
            if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'در حال ذخیره...'; }

            try {
                const actionUrl = new URL('variant_action_legacy.php', window.location.href).href;
                const response = await fetch(actionUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Api-Key': apiKey },
                    body: JSON.stringify(payload)
                });
                const responseText = await response.text();
                let result;
                try { result = JSON.parse(responseText); }
                catch (parseError) { throw new Error('پاسخ نامعتبر از سرور: ' + responseText.substring(0, 200)); }

                if (!response.ok || !result.success) {
                    throw new Error(result.error || result.message || 'خطا در ذخیره اطلاعات.');
                }

                clearDraft();
                showToast(result.message || 'اطلاعات با موفقیت ذخیره شد.', 'success');
                setTimeout(() => { window.location.href = result.redirect_url || 'products.php'; }, 800);
            } catch (error) {
                showToast(error.message || 'خطا در ارتباط با سرور.', 'danger');
                if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = originalBtnText; }
            }
        }

        /**
         * Handles form submission via AJAX with JSON payload.
         */
        if(form) {
            form.onsubmit = async function(e) {
                e.preventDefault();

                if (isEditMode) {
                    await submitEditForm();
                    return;
                }

                // Read the final category directly from the cascading selector before syncing fields.
                const categoryInput = document.getElementById('category_id');
                state.category_id = categoryInput ? String(categoryInput.value || '') : '';

                // Sync the remaining hidden fields from the current form state.
                document.getElementById('brand_id').value = state.brand_id;
                document.getElementById('model_id').value = state.model_id;
                if (categoryInput) categoryInput.value = state.category_id;
                document.getElementById('color_id').value = state.color_id;
                document.getElementById('full_name').value = document.getElementById('full_name').value;

                // Client-side validation for default_accounting_warehouse_id
                if (!state.default_accounting_warehouse_id) {
                    showToast('لطفاً انبار پیش‌فرض حسابداری را انتخاب کنید.', 'warning');
                    return;
                }

                // Validation: Category is required
                if (!state.category_id) {
                    showToast('لطفاً ابتدا دسته‌بندی محصول را انتخاب کنید.', 'warning');
                    return;
                }

                // Validation: Brand is required
                if (!state.brand_id) {
                    showToast('لطفاً برند محصول را انتخاب کنید.', 'warning');
                    return;
                }

                // Validation: Model is required
                if (!state.model_id) {
                    showToast('لطفاً مدل محصول را انتخاب کنید.', 'warning');
                    return;
                }

                // Validation: Color is required
                if (isVariableMode()) {
                    if (state.color_ids.size === 0) {
                        showToast('لطفاً حداقل یک رنگ را انتخاب کنید.', 'warning');
                        return;
                    }
                    const sizesInput = document.getElementById('sizes');
                    const parsedSizes = parseSizes(sizesInput ? sizesInput.value : '');
                    if (parsedSizes.length === 0) {
                        if (state.sizeMode === 'none' || state.sizeMode === 'optional') {
                            if (sizesInput) sizesInput.value = 'OS';
                        } else {
                            showToast('لطفاً حداقل یک سایز معتبر وارد کنید.', 'warning');
                            return;
                        }
                    }
                } else {
                    if (!state.color_id) {
                        showToast('لطفاً رنگ محصول را انتخاب کنید.', 'warning');
                        return;
                    }
                    const sizeInput = document.getElementById('size');
                    if (!sizeInput || !sizeInput.value.trim()) {
                        if (state.sizeMode === 'none' || state.sizeMode === 'optional') {
                            if (sizeInput) sizeInput.value = 'OS';
                        } else {
                            showToast('لطفاً سایز محصول را وارد کنید.', 'warning');
                            return;
                        }
                    }
                }

                // Dynamic required validation for gender, age_group, custom_fields
                const actSchema = state.activeSchema || {};
                if (actSchema.gender && actSchema.gender.enabled !== false && actSchema.gender.required && !getCheckedValuesCsv('gender')) {
                    showToast('لطفاً جنسیت محصول را انتخاب کنید.', 'warning');
                    return;
                }
                if (actSchema.age_group && actSchema.age_group.enabled !== false && actSchema.age_group.required && !getCheckedValuesCsv('age_group')) {
                    showToast('لطفاً رده سنی محصول را انتخاب کنید.', 'warning');
                    return;
                }
                if (Array.isArray(actSchema.custom_fields)) {
                    for (const cf of actSchema.custom_fields) {
                        if (cf.required && cf.key) {
                            const v = state.custom_specs[cf.key];
                            const hasVal = Array.isArray(v) ? v.length > 0 : (v !== undefined && v !== null && String(v).trim() !== '');
                            if (!hasVal) {
                                showToast(`لطفاً فیلد الزامی «${cf.label || cf.key}» را تکمیل کنید.`, 'warning');
                                return;
                            }
                        }
                    }
                }

                // Price validation: Selling price must not be less than Purchase price
                const purchasePrice = parseFloat(document.getElementById('purchase_price').value) || 0;
                const sellingPrice = parseFloat(document.getElementById('base_selling_price').value) || 0;

                if (sellingPrice > 0 && purchasePrice > 0 && sellingPrice < purchasePrice) {
                    showToast('قیمت فروش نمی‌تواند کمتر از قیمت خرید باشد.', 'danger');
                    return;
                }

                // Duplicate check (Simple Mode)
                if (!isVariableMode() && action === 'create') {
                    const checkKey = `${state.color_id}_${document.getElementById('size').value.trim().toLowerCase()}`;
                    if (existingCombinationsMap && existingCombinationsMap[checkKey]) {
                        if (!confirm(`توجه: محصولی با همین مدل، رنگ (${state.color_name}) و سایز (${document.getElementById('size').value.trim()}) از قبل ثبت شده است.\nآیا مطمئنید که می‌خواهید دوباره ثبت شود؟`)) {
                            return;
                        }
                    }
                }

                // Prepare the JSON payload
                const formData = new FormData(form);
                const plainFormData = Object.fromEntries(formData.entries());

                // Explicitly add complex state data (arrays/sets)
                plainFormData['tag_ids'] = Array.from(state.tag_ids);
                plainFormData['gender'] = getCheckedValuesCsv('gender');
                plainFormData['age_group'] = getCheckedValuesCsv('age_group');
                syncCustomSpecsHidden();
                plainFormData['custom_specs'] = document.getElementById('custom_specs_json')?.value || '';
                
                if (isVariableMode()) {
                    plainFormData['color_ids'] = Array.from(state.color_ids);
                    plainFormData['sizes'] = parseSizes(document.getElementById('sizes') ? document.getElementById('sizes').value : '');
                }

                // Add is_truly_variable checkbox manually if not caught by FormData (checkboxes only sent if checked)
                const isTrulyVar = document.getElementById('is_truly_variable');
                if (isTrulyVar && isTrulyVar.checked) {
                    plainFormData['is_truly_variable'] = 1;
                }

                try {
                    // Show loading state? (Optional)
                    const submitBtn = form.querySelector('button[type="submit"]');
                    const originalBtnText = submitBtn.textContent;
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'در حال پردازش...';

                    // Construct absolute URL for action to avoid relative path issues
                    const actionUrl = new URL('variant_action_legacy.php', window.location.href).href;

                    const response = await fetch(actionUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-Api-Key': apiKey },
                        body: JSON.stringify(plainFormData)
                    });

                    const responseText = await response.text();
                    let result;
                    try {
                        result = JSON.parse(responseText);
                    } catch (e) {
                        console.error('Server Error (Invalid JSON):', responseText);
                        // Show a snippet of the response to help debugging
                        const errorSnippet = responseText.substring(0, 200).replace(/</g, '&lt;').replace(/>/g, '&gt;');
                        throw new Error('پاسخ نامعتبر از سرور: ' + errorSnippet);
                    }

                    if (response.ok && result.success) {
                        clearDraft();
                        showToast(result.message, 'success');
                        setTimeout(() => { 
                            if(result.redirect_url) {
                                window.location.href = result.redirect_url;
                            } else {
                                // Default fallback if no redirect provided
                                window.location.href = 'products.php';
                            }
                        }, 1000);
                    } else {
                        showToast(result.error || 'خطای نامشخص در سرور.', 'danger');
                        submitBtn.disabled = false;
                        submitBtn.textContent = originalBtnText;
                    }
                } catch (error) {
                    showToast('خطا در ارتباط با سرور: ' + error.message, 'danger');
                    const submitBtn = form.querySelector('button[type="submit"]');
                    if(submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.textContent = originalBtnText;
                    }
                }
            };
        }

        function showToast(message, type = 'info') {
            const toastContainer = document.getElementById('toastContainer');
            if (!toastContainer) return;
            const toastId = 'toast-' + Date.now();
            const toastHtml = `
                <div id="${toastId}" class="toast align-items-center text-white bg-${type} border-0" role="alert" aria-live="assertive" aria-atomic="true">
                    <div class="d-flex">
                        <div class="toast-body">${message}</div>
                        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
                    </div>
                </div>`;
            toastContainer.insertAdjacentHTML('beforeend', toastHtml);
            const toastEl = document.getElementById(toastId);
            // Ensure bootstrap is available globally
            if (typeof bootstrap !== 'undefined') {
                const toast = new bootstrap.Toast(toastEl);
                toast.show();
                toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
            } else {
                // Fallback if bootstrap JS isn't loaded (should be based on header.php)
                toastEl.classList.add('show');
                setTimeout(() => toastEl.remove(), 3000);
            }
        }

        // AI Description Generation
        const aiBtn = document.getElementById('ai_generate_btn');
        if(aiBtn) {
            aiBtn.onclick = async () => {
                const productName = document.getElementById('full_name').value;
                
                // Fallback if full_name is empty (e.g. in variable mode initially)
                const queryName = productName || `${state.brand_name} ${state.model_name}`;

                if (!queryName || queryName.trim() === '') {
                    showToast('ابتدا برند و مدل را انتخاب کنید.', 'warning');
                    return;
                }

                aiBtn.disabled = true;
                aiBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> در حال تفکر...';

                try {
                    // Note: apiBaseUrl usually points to central_api/api/
                    // Ensure no double slash if apiBaseUrl has trailing slash
                    const endpoint = apiBaseUrl.replace(/\/+$/, '') + '/ai_generate_description.php';

                    // Get Gender and Age Group
                    const genderEl = document.querySelector('input[name="gender"]:checked');
                    const ageGroupEl = document.querySelector('input[name="age_group"]:checked');
                    const categoryEl = document.querySelector('input[name="category_id"]:checked') ||
                        document.querySelector('input[name="edit_category_option"]:checked');
                    // Get Category Name (from label)
                    let categoryName = '';
                    if(categoryEl) {
                        const label = document.querySelector(`label[for="${categoryEl.id}"]`);
                        if(label) categoryName = label.textContent;
                    }

                    // Get Selected Tag Names
                    const tagNames = [];
                    state.tag_ids.forEach(tagId => {
                        // Find the label text corresponding to the tag ID in the modal
                        const tagInput = document.getElementById(`item_tagSelectorModal_${tagId}`);
                        if(tagInput && tagInput.nextElementSibling) {
                            tagNames.push(tagInput.nextElementSibling.textContent.trim());
                        }
                    });

                    const response = await fetch(endpoint, {
                        method: 'POST',
                        headers: { 
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey 
                        },
                        body: JSON.stringify({
                            product_name: queryName,
                            brand: state.brand_name,
                            model: state.model_name,
                            category: categoryName,
                            gender: genderEl ? genderEl.value : '',
                            age_group: ageGroupEl ? ageGroupEl.value : '',
                            tags: tagNames.join(', ') // Send as comma separated string
                        })
                    });

                    const textResult = await response.text();
                    console.log('AI Response Raw:', textResult); // Debugging line

                    let result;
                    try {
                        result = JSON.parse(textResult);
                    } catch (e) {
                        throw new Error('پاسخ سرور نامعتبر است (JSON نیست): ' + textResult.substring(0, 100) + '...');
                    }

                    if (result.success) {
                        const descField = document.getElementById('description');
                        if (descField) {
                            descField.value = result.description;
                            // Trigger input event for auto-resizing or validation if attached
                            descField.dispatchEvent(new Event('input'));
                        }
                        showToast('توضیحات با موفقیت تولید شد.', 'success');
                    } else {
                        showToast(result.message || 'خطا در تولید متن', 'danger');
                    }
                } catch (error) {
                    console.error(error);
                    showToast('خطا در ارتباط با هوش مصنوعی: ' + error.message, 'danger');
                } finally {
                    aiBtn.disabled = false;
                    aiBtn.innerHTML = '<i class="bi bi-stars"></i> تولید با هوش مصنوعی';
                }
            };
        }

        if (isEditMode) {
            const descriptionField = document.getElementById('description');
            if (descriptionField) {
                descriptionField.oninput = () => {
                    if (editScope === 'parent') editParentSnapshot.description = descriptionField.value;
                };
            }
        }

        // --- INITIALIZATION ---

        // Setup all the modals with their specific configurations
        setupModal({ 
            modalId: 'brandSelectorModal', 
            idKey: 'brand_id', 
            nameKey: 'brand_name', 
            isMulti: () => false, 
            onConfirm: () => {
                // If brand is changed, reset the model selection
                if(state.brand_id !== document.getElementById('brand_id').value) {
                    state.model_id = ''; state.model_name = '';
                }
                fetchModels(state.brand_id);
            }
        });
        setupModal({ 
            modalId: 'modelSelectorModal', 
            idKey: 'model_id', 
            nameKey: 'model_name', 
            isMulti: () => false,
            onConfirm: () => {
                if (state.model_id) {
                    fetchParentInfoForModel(state.model_id);
                }
            }
        });
        setupModal({ 
            modalId: 'colorSelectorModal', 
            stateKey: 'color_ids', 
            idKey: 'color_id', 
            nameKey: 'color_name', 
            isMulti: () => isVariableMode(), // Dynamically check mode
            onConfirm: () => {
                saveDraft();
            }
        });
        const tagModalConfig = {
            modalId: 'tagSelectorModal',
            stateKey: 'tag_ids',
            isMulti: () => true
        };
        if (isEditMode) {
            tagModalConfig.onConfirm = () => {
                if (editScope === 'parent') editParentSnapshot.tag_ids = new Set(state.tag_ids);
                saveDraft();
            };
        }
        setupModal(tagModalConfig);

        // Category Listeners
        document.querySelectorAll('input[name="category_id"]').forEach(el => {
            el.addEventListener('change', (e) => {
                state.category_id = e.target.value;
                filterBrandsByCategory(state.category_id);
                filterTagsByCategory(state.category_id, true);
                filterColorsByCategory(state.category_id);
                loadAndApplyCategorySchema(state.category_id);
            });
        });

        function findRootInCategoryTree(nodes, targetId, currentRootId = null) {
            for (const node of nodes || []) {
                const nodeId = Number.parseInt(node.id, 10);
                const rootId = currentRootId ?? nodeId;
                if (nodeId === targetId) return String(rootId);
                if (Array.isArray(node.children) && node.children.length > 0) {
                    const found = findRootInCategoryTree(node.children, targetId, rootId);
                    if (found) return found;
                }
            }
            return null;
        }
        function getRootCategoryId(categoryId) {
            const targetId = Number.parseInt(categoryId, 10);
            if (Number.isFinite(targetId)) {
                const fromTree = findRootInCategoryTree(window._categoriesTree || [], targetId);
                if (fromTree) return fromTree;
            }
            const catEl = document.getElementById('category_id');
            if (catEl && catEl.dataset.rootId) return String(catEl.dataset.rootId);
            return categoryId ? String(categoryId) : '';
        }

        function getCategoryAncestorChain(categoryId) {
            const chain = new Set();
            const catEl = document.getElementById('category_id');
            const effectiveId = categoryId || (catEl ? (catEl.value || catEl.dataset.rootId) : '');
            if (effectiveId && !isNaN(Number(effectiveId))) chain.add(Number(effectiveId));
            if (catEl && catEl.dataset && catEl.dataset.rootId && !isNaN(Number(catEl.dataset.rootId))) {
                chain.add(Number(catEl.dataset.rootId));
            }
            const rootId = getRootCategoryId(effectiveId);
            if (rootId && !isNaN(Number(rootId))) chain.add(Number(rootId));

            const tree = Array.isArray(window._categoriesTree) ? window._categoriesTree : [];
            const walk = (nodes, target, path) => {
                for (const n of nodes) {
                    const nextPath = path.concat([Number(n.id)]);
                    if (Number(n.id) === Number(target)) return nextPath;
                    if (Array.isArray(n.children) && n.children.length > 0) {
                        const found = walk(n.children, target, nextPath);
                        if (found) return found;
                    }
                }
                return null;
            };
            if (effectiveId && tree.length > 0) {
                const fullPath = walk(tree, effectiveId, []);
                if (fullPath) fullPath.forEach(id => chain.add(Number(id)));
            }
            return chain;
        }

        function filterColorsByCategory(categoryId) {
            const modalBody = document.getElementById('colorSelectorModal_body');
            if (!modalBody) return;
            const wrappers = modalBody.querySelectorAll('.item-swatch-wrapper');
            const activeChain = getCategoryAncestorChain(categoryId);

            if (activeChain.size === 0) {
                wrappers.forEach(w => w.classList.remove('hidden-by-category'));
                return;
            }

            wrappers.forEach(wrapper => {
                const input = wrapper.querySelector('.btn-check');
                const isChecked = input ? input.checked : false;
                let allowedIds = [];
                try {
                    const raw = wrapper.getAttribute('data-category-ids');
                    const parsed = raw ? JSON.parse(raw) : [];
                    if (Array.isArray(parsed)) allowedIds = parsed.map(Number).filter(n => !isNaN(n) && n > 0);
                } catch (e) {
                    allowedIds = [];
                }
                const isGlobal = allowedIds.length === 0;
                const isMatch = isGlobal || isChecked || allowedIds.some(id => activeChain.has(id));
                wrapper.classList.toggle('hidden-by-category', !isMatch);
            });
        }

        const categoryDetailsCache = new Map();
        state.sizeMode = 'required';
        state.activeSchema = null;
        state.custom_specs = (initialState.custom_specs && typeof initialState.custom_specs === 'object' && !Array.isArray(initialState.custom_specs))
            ? { ...initialState.custom_specs }
            : {};
        let userTouchedProfitMargin = false;
        let userTouchedProductMode = false;
        const profitMarginInputEl = document.getElementById('profit_margin_percent');
        if (profitMarginInputEl) profitMarginInputEl.addEventListener('input', () => { userTouchedProfitMargin = true; });
        document.querySelectorAll('input[name="product_mode"]').forEach(r => r.addEventListener('change', (ev) => {
            if (ev.isTrusted) userTouchedProductMode = true;
        }));

        function splitMultiCsv(val) {
            if (Array.isArray(val)) return val.map(x => String(x).trim()).filter(Boolean);
            return String(val || '').split(/[,،]+/).map(s => s.trim()).filter(Boolean);
        }

        function getCheckedValuesCsv(name) {
            const checked = Array.from(document.querySelectorAll(`input[name="${name}"]:checked, input[name="${name}[]"]:checked`));
            return Array.from(new Set(checked.map(el => String(el.value).trim()).filter(Boolean))).join(', ');
        }

        function syncCustomSpecsHidden() {
            const hidden = document.getElementById('custom_specs_json');
            if (!hidden) return;
            const clean = {};
            Object.entries(state.custom_specs || {}).forEach(([k, v]) => {
                if (Array.isArray(v)) {
                    const arr = v.map(x => String(x).trim()).filter(Boolean);
                    if (arr.length > 0) clean[k] = arr;
                } else if (v !== null && v !== undefined && String(v).trim() !== '') {
                    clean[k] = String(v).trim();
                }
            });
            hidden.value = Object.keys(clean).length > 0 ? JSON.stringify(clean) : '';
        }

        function renderDynamicChoiceGroup(containerId, wrapperId, fieldName, idPrefix, cfg, fallbackOpts, currentRaw) {
            const wrapper = document.getElementById(wrapperId);
            const container = document.getElementById(containerId);
            if (!wrapper || !container) return;

            const enabled = cfg ? cfg.enabled !== false : true;
            wrapper.classList.toggle('d-none', !enabled);
            if (!enabled) return;

            const selection = (cfg && cfg.selection === 'multi') ? 'multi' : 'single';
            const inputType = selection === 'multi' ? 'checkbox' : 'radio';
            const inputName = selection === 'multi' ? `${fieldName}[]` : fieldName;
            const options = (cfg && Array.isArray(cfg.options) && cfg.options.length > 0) ? cfg.options : fallbackOpts;

            const existingSelected = new Set(splitMultiCsv(getCheckedValuesCsv(fieldName) || currentRaw));
            if (existingSelected.size === 0 && !isEditMode && cfg && cfg.default) {
                splitMultiCsv(cfg.default).forEach(v => existingSelected.add(v));
            }

            container.innerHTML = '';
            options.forEach((opt, idx) => {
                const id = `${idPrefix}_${idx}`;
                const input = document.createElement('input');
                input.type = inputType;
                input.className = 'btn-check';
                input.name = inputName;
                input.id = id;
                input.value = opt;
                input.autocomplete = 'off';
                input.checked = existingSelected.has(String(opt));

                const label = document.createElement('label');
                label.className = 'btn btn-outline-secondary btn-sm';
                label.htmlFor = id;
                label.textContent = opt;

                container.appendChild(input);
                container.appendChild(label);
            });
        }

        function renderSizePresets(containerId, presets, isVariable) {
            const container = document.getElementById(containerId);
            if (!container) return;
            container.innerHTML = '';
            if (!Array.isArray(presets) || presets.length === 0) return;
            presets.forEach(p => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm btn-outline-primary py-0 px-2';
                btn.style.fontSize = '0.75rem';
                btn.textContent = p;
                btn.onclick = () => {
                    if (isVariable) {
                        const sizesInput = document.getElementById('sizes');
                        if (!sizesInput) return;
                        const cur = parseSizes(sizesInput.value);
                        if (cur.includes(p)) {
                            const next = cur.filter(x => x !== p);
                            sizesInput.value = next.join('*');
                        } else {
                            cur.push(p);
                            sizesInput.value = cur.join('*');
                        }
                        sizesInput.dispatchEvent(new Event('input', { bubbles: true }));
                    } else {
                        const sizeInput = document.getElementById('size');
                        if (!sizeInput) return;
                        sizeInput.value = p;
                        sizeInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                };
                container.appendChild(btn);
            });
        }

        function renderInlineFacetGroups(facetGroups, tagsGrouped) {
            const section = document.getElementById('dynamic_facets_section');
            const container = document.getElementById('dynamic_facets_container');
            if (!section || !container) return;
            container.innerHTML = '';
            let renderedCount = 0;

            const fgLabels = {
                material: 'جنس',
                usage: 'کاربرد',
                style: 'استایل',
                season: 'فصل',
                gender: 'جنسیت',
                size: 'سایز',
                other: 'سایر'
            };

            if (facetGroups && typeof facetGroups === 'object') {
                Object.entries(facetGroups).forEach(([groupKey, cfg]) => {
                    if (!cfg || !cfg.enabled) return;
                    const groupTags = tagsGrouped && Array.isArray(tagsGrouped[groupKey]) ? tagsGrouped[groupKey] : [];
                    if (groupTags.length === 0) return;

                    renderedCount++;
                    const isMulti = cfg.selection !== 'single';
                    const card = document.createElement('div');
                    card.className = 'mb-2 p-2 border rounded bg-white';
                    const title = document.createElement('div');
                    title.className = 'small fw-bold text-secondary mb-2';
                    title.textContent = fgLabels[groupKey] || groupKey;
                    card.appendChild(title);

                    const wrap = document.createElement('div');
                    wrap.className = 'd-flex flex-wrap gap-1';
                    groupTags.forEach(tag => {
                        const tid = String(tag.tag_id);
                        const btnId = `dyn_facet_${groupKey}_${tid}`;
                        const inp = document.createElement('input');
                        inp.type = isMulti ? 'checkbox' : 'radio';
                        inp.className = 'btn-check';
                        inp.id = btnId;
                        inp.name = isMulti ? `dyn_facet_${groupKey}[]` : `dyn_facet_${groupKey}`;
                        inp.value = tid;
                        inp.checked = state.tag_ids.has(tid);
                        inp.addEventListener('change', () => {
                            if (!isMulti) {
                                groupTags.forEach(gt => {
                                    const gtid = String(gt.tag_id);
                                    if (gtid !== tid) {
                                        state.tag_ids.delete(gtid);
                                        const mChk = document.querySelector(`#item_tagSelectorModal_${gtid}`);
                                        if (mChk) mChk.checked = false;
                                    }
                                });
                            }
                            if (inp.checked) state.tag_ids.add(tid);
                            else state.tag_ids.delete(tid);
                            const modalChk = document.querySelector(`#item_tagSelectorModal_${tid}`);
                            if (modalChk) modalChk.checked = inp.checked;
                            updateUI();
                        });
                        const lbl = document.createElement('label');
                        lbl.className = 'btn btn-outline-primary btn-sm py-0 px-2';
                        lbl.htmlFor = btnId;
                        lbl.textContent = tag.tag_name;
                        wrap.appendChild(inp);
                        wrap.appendChild(lbl);
                    });
                    card.appendChild(wrap);
                    container.appendChild(card);
                });
            }
            section.classList.toggle('d-none', renderedCount === 0);
        }

        function renderDynamicCustomFields(customFields) {
            const section = document.getElementById('dynamic_custom_fields_section');
            const container = document.getElementById('dynamic_custom_fields_container');
            if (!section || !container) return;
            container.innerHTML = '';

            if (!Array.isArray(customFields) || customFields.length === 0) {
                section.classList.add('d-none');
                syncCustomSpecsHidden();
                return;
            }
            section.classList.remove('d-none');

            const isLocked = isEditMode && editScope === 'variant';

            customFields.forEach((field, fIdx) => {
                const key = String(field.key || '').trim();
                const labelText = String(field.label || key).trim();
                if (!key) return;

                const col = document.createElement('div');
                col.className = (field.type === 'select' || field.type === 'multiselect') ? 'col-12' : 'col-md-6';

                const lbl = document.createElement('label');
                lbl.className = 'form-label small fw-bold mb-1';
                lbl.innerHTML = `${labelText}${field.required ? ' <span class="text-danger">*</span>' : ''}`;
                col.appendChild(lbl);

                const savedVal = state.custom_specs[key];

                if (field.type === 'select' || field.type === 'multiselect') {
                    const isMulti = field.type === 'multiselect';
                    const wrap = document.createElement('div');
                    wrap.className = 'd-flex flex-wrap gap-1';
                    const selectedSet = new Set(splitMultiCsv(savedVal));
                    (Array.isArray(field.options) ? field.options : []).forEach((opt, oIdx) => {
                        const cid = `cf_${fIdx}_${oIdx}`;
                        const inp = document.createElement('input');
                        inp.type = isMulti ? 'checkbox' : 'radio';
                        inp.className = 'btn-check';
                        inp.id = cid;
                        inp.name = isMulti ? `cf_${key}[]` : `cf_${key}`;
                        inp.value = opt;
                        inp.disabled = isLocked;
                        inp.checked = selectedSet.has(String(opt));
                        inp.addEventListener('change', () => {
                            if (isMulti) {
                                const vals = Array.from(wrap.querySelectorAll('input:checked')).map(el => el.value);
                                if (vals.length > 0) state.custom_specs[key] = vals;
                                else delete state.custom_specs[key];
                            } else {
                                if (inp.checked) state.custom_specs[key] = opt;
                            }
                            syncCustomSpecsHidden();
                        });
                        const optLbl = document.createElement('label');
                        optLbl.className = 'btn btn-outline-secondary btn-sm';
                        optLbl.htmlFor = cid;
                        optLbl.textContent = opt;
                        wrap.appendChild(inp);
                        wrap.appendChild(optLbl);
                    });
                    col.appendChild(wrap);
                } else {
                    const inp = document.createElement('input');
                    inp.type = field.type === 'number' ? 'number' : 'text';
                    inp.className = 'form-control form-control-sm';
                    inp.value = (savedVal !== undefined && savedVal !== null) ? String(savedVal) : '';
                    inp.disabled = isLocked;
                    inp.addEventListener('input', () => {
                        if (inp.value.trim() !== '') state.custom_specs[key] = inp.value.trim();
                        else delete state.custom_specs[key];
                        syncCustomSpecsHidden();
                    });
                    col.appendChild(inp);
                }

                container.appendChild(col);
            });
            syncCustomSpecsHidden();
        }

        async function loadAndApplyCategorySchema(categoryId) {
            const catEl = document.getElementById('category_id');
            const targetId = categoryId || (catEl ? (catEl.value || catEl.dataset.rootId) : '');
            if (!targetId) {
                state.activeSchema = null;
                state.sizeMode = 'required';
                renderDynamicCustomFields([]);
                renderInlineFacetGroups({}, {});
                return;
            }

            let details = categoryDetailsCache.get(String(targetId));
            if (!details) {
                try {
                    const res = await fetch(`${apiBaseUrl.replace(/\/+$/, '')}/categories.php?id=${encodeURIComponent(targetId)}&details=1`, {
                        headers: { 'X-Api-Key': apiKey }
                    });
                    if (!res.ok) return;
                    details = await res.json();
                    categoryDetailsCache.set(String(targetId), details);
                } catch (err) {
                    console.error('Failed to load category schema:', err);
                    return;
                }
            }

            const schema = (details && details.form_schema_effective && details.form_schema_effective.schema) ? details.form_schema_effective.schema : {};
            const tagsGrouped = (details && details.tags_grouped) ? details.tags_grouped : {};
            state.activeSchema = schema;

            // a) Default Product Mode (create only)
            if (!isEditMode && !userTouchedProductMode && schema.default_product_mode) {
                const modeRadio = document.getElementById(schema.default_product_mode === 'simple' ? 'mode_simple' : 'mode_variable');
                if (modeRadio && !modeRadio.checked) {
                    modeRadio.checked = true;
                    modeRadio.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }

            // b) Size Section
            const sizeCfg = schema.size || {};
            const prevMode = state.sizeMode;
            state.sizeMode = sizeCfg.mode || 'required';
            const sizeSimpleSec = document.getElementById('size_section_simple');
            const sizeVarSec = document.getElementById('size_section_variable');
            const autoOsNotice = document.getElementById('size_auto_os_notice');
            const lblSimple = document.getElementById('lbl_size_simple');
            const lblVar = document.getElementById('lbl_size_variable');
            const sizeInp = document.getElementById('size');
            const sizesInp = document.getElementById('sizes');
            const optHint = document.getElementById('size_optional_hint');

            if (lblSimple) lblSimple.textContent = sizeCfg.label || 'سایز';
            if (lblVar) lblVar.innerHTML = `<i class="bi bi-rulers me-1 text-primary"></i>${sizeCfg.label || 'سایزها'} (جداشده با * ، . ، کاما یا فاصله)`;
            if (sizeInp && sizeCfg.placeholder) sizeInp.placeholder = sizeCfg.placeholder;
            if (sizesInp && sizeCfg.placeholder) sizesInp.placeholder = sizeCfg.placeholder;

            renderSizePresets('size_presets_simple', sizeCfg.presets || [], false);
            renderSizePresets('size_presets_variable', sizeCfg.presets || [], true);

            if (state.sizeMode === 'none') {
                if (sizeSimpleSec) sizeSimpleSec.classList.add('d-none');
                if (sizeVarSec) sizeVarSec.classList.add('d-none');
                if (autoOsNotice) autoOsNotice.classList.remove('d-none');
                if (sizeInp) sizeInp.value = 'OS';
                if (sizesInp) sizesInp.value = 'OS';
            } else {
                if (sizeSimpleSec) sizeSimpleSec.classList.remove('d-none');
                if (sizeVarSec) sizeVarSec.classList.remove('d-none');
                if (autoOsNotice) autoOsNotice.classList.add('d-none');
                if (prevMode === 'none') {
                    if (sizeInp && sizeInp.value === 'OS') sizeInp.value = '';
                    if (sizesInp && sizesInp.value === 'OS') sizesInp.value = '';
                }
                if (optHint) {
                    optHint.innerHTML = state.sizeMode === 'optional'
                        ? '<i class="bi bi-info-circle me-1"></i>اختیاری — در صورت خالی ماندن، تک‌سایز (OS) ثبت می‌شود.'
                        : '<i class="bi bi-info-circle me-1"></i>برای راحتی در تایپ، می‌توانید از کلیدهای <b>ستاره (*)</b> یا <b>نقطه (.)</b> یا <b>کاما</b> و <b>فاصله</b> استفاده کنید.';
                }
            }

            // c) Gender & Age Group
            renderDynamicChoiceGroup('gender_options_container', 'gender_section_wrapper', 'gender', 'gender', schema.gender, ['آقایان', 'بانوان', 'اسپورت'], initialState.gender || '');
            renderDynamicChoiceGroup('age_group_options_container', 'age_group_section_wrapper', 'age_group', 'age', schema.age_group, ['بزرگسال', 'نوجوان', 'بچه گانه', 'نوپا'], initialState.age_group || '');

            // d) Default Profit Margin
            if (!isEditMode && !userTouchedProfitMargin && profitMarginInputEl && schema.pricing && schema.pricing.default_profit_margin !== undefined) {
                profitMarginInputEl.value = schema.pricing.default_profit_margin;
                profitMarginInputEl.dispatchEvent(new Event('input', { bubbles: true }));
            }

            // e) Inline Facet Groups & f) Dynamic Custom Fields
            renderInlineFacetGroups(schema.facet_groups || {}, tagsGrouped);
            renderDynamicCustomFields(schema.custom_fields || []);
        }

        const colorSelectorModalEl = document.getElementById('colorSelectorModal');
        if (colorSelectorModalEl) {
            colorSelectorModalEl.addEventListener('show.bs.modal', () => {
                const catEl = document.getElementById('category_id');
                filterColorsByCategory(state.category_id || (catEl ? (catEl.value || catEl.dataset.rootId) : ''));
            });
        }

        /**
         * Filters the brand list in the modal based on the selected category ID.
         * @param {string|number} categoryId - The ID of the selected category.
         */
        function filterBrandsByCategory(categoryId) {
            if (isEditMode) return;
            const brandModal = document.getElementById('brandSelectorModal');
            if (!brandModal) return;

            const rootCatId = getRootCategoryId(categoryId);
            const wrappers = brandModal.querySelectorAll('.item-swatch-wrapper');

            wrappers.forEach(wrapper => {
                const itemCatId = wrapper.getAttribute('data-category-id');
                const isMatch = !rootCatId || !itemCatId || String(itemCatId) === String(rootCatId);
                wrapper.classList.toggle('hidden-by-category', !isMatch);
            });
            
            // If the currently selected brand is now hidden, clear the selection
            if (state.brand_id) {
                const selectedBrandWrapper = brandModal.querySelector(`#item_brandSelectorModal_${state.brand_id}`)?.closest('.item-swatch-wrapper');
                if (selectedBrandWrapper && selectedBrandWrapper.classList.contains('hidden-by-category')) {
                    // Reset brand and model
                    state.brand_id = '';
                    state.brand_name = '';
                    state.model_id = '';
                    state.model_name = '';
                    updateUI();
                }
            }
        }

        let tagFilterReqSeq = 0;
        async function filterTagsByCategory(categoryId, pruneSelection = true) {
            const targetCatId = categoryId || getRootCategoryId(categoryId);
            const modalBody = document.getElementById('tagSelectorModal_body');
            const wrappers = document.querySelectorAll('#tagSelectorModal .item-swatch-wrapper');
            if (!modalBody) return;

            const prevNotice = document.getElementById('tag_filter_empty_notice');
            if (prevNotice) prevNotice.remove();

            if (!targetCatId) {
                wrappers.forEach(w => w.classList.remove('hidden-by-category'));
                return;
            }

            const reqId = ++tagFilterReqSeq;
            try {
                const res = await fetch(
                    `${apiBaseUrl.replace(/\/+$/, '')}/category_tags.php?category_id=${encodeURIComponent(targetCatId)}`,
                    { headers: { 'X-Api-Key': apiKey } }
                );
                if (reqId !== tagFilterReqSeq) return;
                if (!res.ok) return;

                const rows = await res.json();
                if (reqId !== tagFilterReqSeq) return;

                const allowedIds = new Set((Array.isArray(rows) ? rows : []).map(r => String(r.tag_id)));

                wrappers.forEach(wrapper => {
                    const input = wrapper.querySelector('.btn-check');
                    const tagId = input ? String(input.value) : '';
                    wrapper.classList.toggle('hidden-by-category', !allowedIds.has(tagId));
                });

                if (allowedIds.size === 0) {
                    const notice = document.createElement('div');
                    notice.id = 'tag_filter_empty_notice';
                    notice.className = 'alert alert-warning py-2 px-3 small d-flex justify-content-between align-items-center mb-2';
                    notice.innerHTML = '<span>تگی برای این دستهبندی تعریف نشده است.</span><button type="button" class="btn btn-sm btn-outline-dark" id="btn_show_all_tags_fallback">نمایش همه تگها</button>';
                    modalBody.prepend(notice);
                    const fallbackBtn = document.getElementById('btn_show_all_tags_fallback');
                    if (fallbackBtn) {
                        fallbackBtn.onclick = () => {
                            wrappers.forEach(w => w.classList.remove('hidden-by-category'));
                        };
                    }
                }

                if (pruneSelection && !isEditMode && allowedIds.size > 0) {
                    let changed = false;
                    for (const id of Array.from(state.tag_ids)) {
                        if (!allowedIds.has(String(id))) {
                            state.tag_ids.delete(id);
                            changed = true;
                        }
                    }
                    if (changed) updateUI();
                }
            } catch (e) {
                console.error('Error filtering tags by category:', e);
            }
        }
        
        // Edit Category listeners
        document.querySelectorAll('.edit-category-radio').forEach(el => {
            el.addEventListener('change', () => {
                if (!isEditMode || editScope !== 'parent') return;
                state.category_id = String(el.value);
                editParentSnapshot.category_id = String(el.value);
                const hidden = document.getElementById('category_id');
                if (hidden) hidden.value = String(el.value);
                updateUI();
            });
        });

        // Color + Size selectors identify one exact Variant only when both are specific.
        document.querySelectorAll('input[name="edit_color_selector"], input[name="edit_size_selector"]').forEach(el => {
            el.addEventListener('change', () => { if (isEditMode) handleEditSelection(true); });
        });

        // Warehouse listeners for State Sync
        document.querySelectorAll('input[name="default_accounting_warehouse_id"]').forEach(el => {
            el.addEventListener('change', (e) => {
                state.default_accounting_warehouse_id = e.target.value;
                updateSecondaryWarehouseAvailability(); // Update secondary availability
            });
        });
        document.querySelectorAll('input[name="secondary_accounting_warehouse_id"]').forEach(el => {
            el.addEventListener('change', (e) => {
                state.secondary_accounting_warehouse_id = e.target.value;
                toggleSecondaryStockInput();
            });
        });

        function updateSecondaryWarehouseAvailability() {
            const primaryId = state.default_accounting_warehouse_id;
            document.querySelectorAll('input[name="secondary_accounting_warehouse_id"]').forEach(radio => {
                // Skip the "None" option (value is empty)
                if (radio.value === "") return;

                const label = document.querySelector(`label[for="${radio.id}"]`);
                
                if (radio.value === primaryId) {
                    // Disable this option
                    radio.disabled = true;
                    if (label) label.classList.add('opacity-25'); // Visual cue
                    
                    // If it was selected, switch to "None"
                    if (radio.checked) {
                        radio.checked = false;
                        const noneOption = document.getElementById('sec_wh_none');
                        if (noneOption) noneOption.checked = true;
                        state.secondary_accounting_warehouse_id = "";
                        toggleSecondaryStockInput(); // Hide the stock input
                    }
                } else {
                    // Enable other options
                    radio.disabled = false;
                    if (label) label.classList.remove('opacity-25');
                }
            });
        }

        function toggleSecondaryStockInput() {
            const secStockInput = document.getElementById('initial_stock_2');
            const secStockLabel = document.getElementById('lbl_initial_stock_2');
            if (!secStockInput) return;

            // Check if we are in Edit mode by looking at the action constant
            if (action === 'edit') {
                secStockInput.disabled = true;
                return;
            }

            if (state.secondary_accounting_warehouse_id) {
                secStockInput.disabled = false;
                if (secStockLabel) secStockLabel.classList.remove('text-muted');
            } else {
                secStockInput.disabled = true;
                secStockInput.value = 0;
                if (secStockLabel) secStockLabel.classList.add('text-muted');
            }
        }

        // Mode Change Listener
        function handleModeChange() {
            toggleMode(isVariableMode());
            updateUI(); // To refresh modal checkbox states (single vs multi color)
        }
        if(modeSimple) modeSimple.addEventListener('change', handleModeChange);
        if(modeVariable) modeVariable.addEventListener('change', handleModeChange);

        // Direct Edit links start from the exact Variant identified by the URL SKU.
        // Parent Mode is an explicit user choice: All Colors + All Sizes.
        if (isEditMode) {
            const allColor = document.getElementById('edit_color_all');
            const allSize = document.getElementById('edit_size_all');
            const initialColor = String(initialState.color_id ?? '').trim();
            const initialSize = normalizeEditSize(initialState.size ?? '');

            const exactColor = initialColor
                ? document.querySelector('input[name="edit_color_selector"][value="' + CSS.escape(initialColor) + '"]')
                : null;
            const exactSize = initialSize
                ? Array.from(document.querySelectorAll('input[name="edit_size_selector"]')).find(el => normalizeEditSize(el.value) === initialSize)
                : null;

            if (exactColor && exactSize) {
                if (allColor) allColor.checked = false;
                if (allSize) allSize.checked = false;
                exactColor.checked = true;
                exactSize.checked = true;
                editScope = 'variant';
                selectedEditVariant = { ...initialState };
                setEditFieldValuesFromVariant(selectedEditVariant);
                updateEditPageTitle();
                applyEditScopeUI();
            } else {
                if (allColor) allColor.checked = true;
                if (allSize) allSize.checked = true;
                restoreEditParentFields();
                applyEditScopeUI();
            }
        }

        // Apply initial filtering based on state
        filterBrandsByCategory(state.category_id);
        filterTagsByCategory(isEditMode ? (state.category_id || initialState.edit_category_root_id) : state.category_id, false);
        filterColorsByCategory(isEditMode ? (state.category_id || initialState.edit_category_root_id) : state.category_id);
        loadAndApplyCategorySchema(isEditMode ? (state.category_id || initialState.edit_category_root_id) : state.category_id);

        // --- Create New Model Logic ---
        const btnCreateModel = document.getElementById('btn_create_model');
        if (btnCreateModel) {
            btnCreateModel.onclick = async () => {
                const nameInput = document.getElementById('new_model_name');
                const modelName = nameInput.value.trim();
                const brandId = state.brand_id;

                if (!modelName) {
                    showToast('لطفاً نام مدل را وارد کنید.', 'warning');
                    return;
                }
                if (!brandId) {
                    showToast('لطفاً ابتدا یک برند انتخاب کنید.', 'warning');
                    return;
                }

                const originalHtml = btnCreateModel.innerHTML;
                btnCreateModel.disabled = true;
                btnCreateModel.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

                try {
                    const formData = new FormData();
                    formData.append('action', 'create_ajax');
                    formData.append('name', modelName);
                    formData.append('brand_id', brandId);

                    const response = await fetch('model_action.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();

                    if (result.success) {
                        showToast('مدل جدید با موفقیت ایجاد شد.', 'success');
                        nameInput.value = '';
                        // Refresh model list to show the new model
                        fetchModels(brandId);
                    } else {
                        throw new Error(result.error || 'خطا در ایجاد مدل');
                    }

                } catch (error) {
                    console.error(error);
                    showToast(error.message, 'danger');
                } finally {
                    btnCreateModel.disabled = false;
                    btnCreateModel.innerHTML = originalHtml;
                }
            };
        }
        
        toggleMode(isVariableMode());
        updateUI();
        if (isEditMode) applyEditScopeUI();
        updateSecondaryWarehouseAvailability();
        toggleSecondaryStockInput();
        updatePricingDisplay();
        checkForDraftOnLoad();
        updateFormProgress();
    };

    // Initialize immediately if document is ready, otherwise wait
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initVariantForm);
    } else {
        initVariantForm();
    }
})();