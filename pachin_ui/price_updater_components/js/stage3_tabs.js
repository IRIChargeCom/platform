/**
 * Smart Price Updater - Stage 3 Matching Dashboard & 7 Tabs Engine
 */

// تابع اصلی رندر داشبورد گام سوم
function renderStage3Table(data) {
    if (!data) return;
    window.matchingResults = data;
    const stats = data.stats || {};

    const badgeMatched = document.getElementById('badgeMatchedCount');
    if (badgeMatched) badgeMatched.textContent = `${data.matched_items.length} مچ‌شده`;
    
    // Stats
    const statMaxInc = document.getElementById('statMaxIncrease');
    if (statMaxInc && stats.max_increase) {
        statMaxInc.textContent = `${stats.max_increase.model_name} (+${stats.max_increase.change_percent}%)`;
    }
    const statMaxDec = document.getElementById('statMaxDecrease');
    if (statMaxDec && stats.max_decrease) {
        statMaxDec.textContent = `${stats.max_decrease.model_name} (${stats.max_decrease.change_percent}%)`;
    }
    const statUnchanged = document.getElementById('statUnchanged');
    if (statUnchanged) statUnchanged.textContent = `${stats.unchanged_count || 0} مدل`;
    const statRemoved = document.getElementById('statRemoved');
    if (statRemoved) statRemoved.textContent = `${data.removed_models.length} مدل غایب`;

    // محاسبه آمار تب‌های ۷ گانه
    const conflictsCount = data.matched_items.filter(i => i.has_conflict).length;
    const mixedCount = data.matched_items.filter(i => i.is_mixed_parent).length;
    const unmatchedList = (data.unmatched_items || []);
    const newModelsCount = unmatchedList.filter(u => !!u.is_new_model).length;
    const unmatchedRegularCount = unmatchedList.filter(u => !u.is_new_model).length;

    const approvedCount = data.matched_items.filter(i => !!i.is_approved).length;
    const pendingMatchedCount = data.matched_items.filter(i => !i.is_approved).length;

    const cAll = document.getElementById('countTabAll');
    if (cAll) cAll.textContent = data.matched_items.length + unmatchedList.length;
    const cMatched = document.getElementById('countTabMatched');
    if (cMatched) cMatched.textContent = pendingMatchedCount;
    const cApproved = document.getElementById('countTabApproved');
    if (cApproved) cApproved.textContent = approvedCount;
    const cUnmatched = document.getElementById('countTabUnmatched');
    if (cUnmatched) cUnmatched.textContent = unmatchedRegularCount;
    const cRemoved = document.getElementById('countTabRemoved');
    if (cRemoved) cRemoved.textContent = data.removed_models.length;
    const cNew = document.getElementById('countTabNewModels');
    if (cNew) cNew.textContent = newModelsCount;
    const cMixed = document.getElementById('countTabMixed');
    if (cMixed) cMixed.textContent = mixedCount;
    const cConf = document.getElementById('countTabConflicts');
    if (cConf) cConf.textContent = conflictsCount;
    const cDup = document.getElementById('countTabDuplicates');
    if (cDup) cDup.textContent = (data.duplicate_items || []).length;

    const bConf = document.getElementById('badgeConflictCount');
    if (bConf) {
        if (conflictsCount > 0) {
            bConf.textContent = `${conflictsCount} تداخل سایز`;
            bConf.classList.remove('d-none');
        } else {
            bConf.classList.add('d-none');
        }
    }

    const bMixed = document.getElementById('badgeMixedCount');
    if (bMixed) {
        if (mixedCount > 0) {
            bMixed.textContent = `${mixedCount} والد ترکیبی`;
            bMixed.classList.remove('d-none');
        } else {
            bMixed.classList.add('d-none');
        }
    }

    renderStage3CurrentTab(window.activeFilter || 'all');
}

// رندر پین‌های فلکس‌باکس سایزها بدون تداخل در راست‌چین
function renderSizePills(item, mIdx) {
    if (!item.all_model_sizes || item.all_model_sizes.length === 0) {
        return `<small class="text-muted">${item.variants_count || (item.variants ? item.variants.length : 0)} سایز / متغیر</small>`;
    }

    // مرتب‌سازی عددی و صعودی سایزها (مثلاً: 2526, 2728, 2930 یا 37, 38, 39, 40, 4041, 41, 42, ...)
    const sortedSizes = [...item.all_model_sizes].sort((a, b) => {
        const numA = parseInt(String(a).replace(/[^0-9]/g, '')) || 0;
        const numB = parseInt(String(b).replace(/[^0-9]/g, '')) || 0;
        const valA = (numA > 1000) ? parseInt(String(numA).substring(0, 2)) : numA;
        const valB = (numB > 1000) ? parseInt(String(numB).substring(0, 2)) : numB;
        if (valA === valB) return numA - numB;
        return valA - valB;
    });

    const selectedStrings = new Set((item.selected_sizes || []).map(s => String(s)));
    const pillsHtml = sortedSizes.map(sz => {
        const szStr = String(sz);
        const isChecked = selectedStrings.has(szStr);
        return `
            <label class="size-pill d-inline-flex align-items-center gap-1 border rounded user-select-none ${isChecked ? 'active' : ''}">
                <input class="size-check-box form-check-input" type="checkbox" value="${szStr}" ${isChecked ? 'checked' : ''} data-midx="${mIdx}">
                <span class="font-monospace">${szStr}</span>
            </label>
        `;
    }).join('');

    const isCollapsible = !item.is_mixed_parent && !item.has_saved_override;
    const collapseId = `sizesCollapse_${mIdx}`;

    if (isCollapsible) {
        return `
            <div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-light text-dark border">${item.selected_sizes.length} از ${item.all_model_sizes.length} سایز</span>
                    <button class="btn btn-link btn-xs p-0 text-decoration-none" type="button" data-bs-toggle="collapse" data-bs-target="#${collapseId}">
                        <i class="bi bi-sliders me-1"></i>تفکیک سایزها
                    </button>
                </div>
                <div class="collapse mt-1" id="${collapseId}">
                    <div class="border rounded p-2 bg-white small shadow-sm">
                        <div class="d-flex justify-content-between align-items-center text-muted mb-2 border-bottom pb-1">
                            <span class="small text-dark fw-bold">انتخاب سایزهای مجاز این مدل:</span>
                            <div class="d-flex gap-1 align-items-center">
                                <button type="button" class="btn btn-outline-secondary btn-xs btn-quick-select-all" data-midx="${mIdx}">همه</button>
                                <button type="button" class="btn btn-outline-secondary btn-xs btn-quick-deselect-all" data-midx="${mIdx}">هیچکدام</button>
                                <button type="button" class="btn btn-link btn-xs p-0 text-decoration-none btn-save-override" data-idx="${mIdx}">💾 ذخیره الگو</button>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-1">
                            ${pillsHtml}
                        </div>
                    </div>
                </div>
            </div>
        `;
    }

    return `
        <div class="border rounded p-2 bg-white small mb-1 shadow-sm">
            <div class="d-flex justify-content-between align-items-center text-muted mb-2 border-bottom pb-1">
                <div>
                    ${item.is_mixed_parent ? '<span class="badge bg-primary me-1" role="button" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="top" title="&lt;b&gt;والد ترکیبی چیست؟&lt;/b&gt;&lt;br&gt;این مدل در پاچین شامل چند رده سنی یا جنسیتی است (مثلاً هم زنانه و هم مردانه). کارخانه ممکن است این رده‌ها را با قیمت‌های متفاوت در سطرهای جداگانه بیاورد. با چک‌باکس‌های زیر مشخص می‌کنید این قیمت کارخانه دقیقاً روی کدام رده از سایزها اعمال شود."><i class="bi bi-info-circle me-1"></i>والد ترکیبی</span>' : ''}
                    ${item.has_saved_override ? '<span class="badge bg-success me-1">الگوی ذخیره‌شده</span>' : ''}
                    <span class="small text-dark fw-bold">سایزهای مشمول:</span>
                </div>
                <div class="d-flex gap-1 align-items-center">
                    <button type="button" class="btn btn-outline-secondary btn-xs btn-quick-select-all" data-midx="${mIdx}" title="انتخاب تمام سایزها">همه</button>
                    <button type="button" class="btn btn-outline-secondary btn-xs btn-quick-deselect-all" data-midx="${mIdx}" title="لغو انتخاب تمام سایزها">هیچکدام</button>
                    <button type="button" class="btn btn-link btn-xs p-0 text-decoration-none btn-save-override" data-idx="${mIdx}" title="ذخیره این انتخاب برای استفاده در آپدیت‌های آینده">💾 ذخیره الگو</button>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-1">
                ${pillsHtml}
            </div>
        </div>
    `;
}

// رندر یک ردیف کالا برای تب‌های استاندارد (همه، تطبیق‌داده‌شده، والد ترکیبی، تداخل)
function renderStandardMatchedRow(item, mIdx) {
    const tr = document.createElement('tr');
    tr.dataset.type = item.has_conflict ? 'conflict' : (item.is_mixed_parent ? 'mixed' : 'normal');
    tr.className = item.is_approved 
        ? 'table-success-subtle border-start border-success border-4' 
        : (item.has_conflict ? 'table-danger' : (item.is_mixed_parent ? 'table-warning' : (item.matched_by_code ? 'table-info' : '')));

    // Price change badge
    let chgBadge = '<span class="badge bg-secondary">0%</span>';
    if (item.change_percent > 0) {
        chgBadge = `<span class="badge bg-danger">+${item.change_percent}%</span>`;
    } else if (item.change_percent < 0) {
        chgBadge = `<span class="badge bg-success">${item.change_percent}%</span>`;
    }

    // Supplier code badge
    let codeBadge = '';
    if (item.supplier_code) {
        if (item.matched_by_code) {
            codeBadge = `<span class="badge bg-success ms-1"><i class="bi bi-link-45deg me-1"></i>کد: ${item.supplier_code}</span>`;
        } else {
            codeBadge = `<span class="badge bg-light text-dark border ms-1">کد: ${item.supplier_code}</span>`;
        }
    }

    // Remembered badge (اتصال ذخیره شده در حافظه دیتابیس)
    let rememberedBadge = '';
    if (item.is_remembered) {
        rememberedBadge = `<span class="badge bg-success text-white ms-1" title="اتصال این قلم در لیست‌های قبلی تأیید شده و در حافظه دائمی سیستم ذخیره است"><i class="bi bi-bookmark-check-fill me-1"></i>تأییدشده از قبل</span>`;
    }

    // Conflict html
    let conflictHtml = '';
    if (item.has_conflict && item.conflict_details) {
        const confSize = item.conflict_details[0].conflicting_size;
        conflictHtml = `
            <div class="alert alert-danger p-2 small mb-1">
                <i class="bi bi-exclamation-triangle-fill me-1"></i><b>تداخل سایز ${confSize}:</b> قیمت رده‌های دیگر متفاوت است.
                <div class="d-flex gap-2 mt-1">
                    <label><input type="radio" name="conf_${mIdx}" value="higher" checked> بالاتر</label>
                    <label><input type="radio" name="conf_${mIdx}" value="lower"> پایین‌تر</label>
                    <label><input type="radio" name="conf_${mIdx}" value="average"> میانگین</label>
                </div>
            </div>
        `;
    }

    tr.innerHTML = `
        <td>
            <input type="checkbox" class="match-check-box" data-midx="${mIdx}" checked>
        </td>
        <td>
            <b>${escapeHtml(item.extracted_name)}</b>
            ${item.detected_term ? `<span class="badge bg-light text-dark border ms-1">${escapeHtml(item.detected_term)}</span>` : ''}
            ${codeBadge}
            ${rememberedBadge}
        </td>
        <td>
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="fw-bold text-primary">${escapeHtml(item.model_name)}</span>
                    <small class="text-muted d-block">${item.model_code || ''}</small>
                </div>
                <div class="d-flex gap-1 ms-2 align-items-center">
                    ${item.is_approved ? `
                        <span class="badge bg-success-subtle text-success border border-success px-2 py-1"><i class="bi bi-patch-check-fill me-1"></i>تأییدشده</span>
                        <button type="button" class="btn btn-outline-secondary btn-xs btn-unapprove-match" data-midx="${mIdx}" title="برگشت به لیست تطبیق‌ها و لغو تأیید نهایی">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>لغو تأیید
                        </button>
                    ` : `
                        <button type="button" class="btn btn-outline-success btn-xs btn-approve-match" data-midx="${mIdx}" title="تأیید نهایی این تطبیق و ذخیره در حافظه سیستم">
                            <i class="bi bi-check-lg me-1"></i>تأیید نهایی
                        </button>
                    `}
                    <button type="button" class="btn btn-outline-info btn-xs btn-row-price-chart" data-model-id="${item.model_id}" data-model-name="${escapeHtml(item.model_name)}" title="مشاهده نمودار تاریخچه و روند قیمت این مدل">
                        <i class="bi bi-graph-up me-1"></i>نمودار
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-xs btn-edit-match" data-midx="${mIdx}" title="تغییر یا اصلاح مدل متناظر در پاچین">
                        <i class="bi bi-pencil-square me-1"></i>ویرایش
                    </button>
                    <button type="button" class="btn btn-outline-danger btn-xs btn-detach-match" data-midx="${mIdx}" title="ابطال و لغو این تطبیق و آزادسازی هر دو مدل">
                        <i class="bi bi-x-circle me-1"></i>لغو تطبیق
                    </button>
                </div>
            </div>
        </td>
        <td>
            <small class="text-muted text-decoration-line-through">${Math.round(item.current_purchase_price).toLocaleString()}</small>
            <div class="fw-bold text-dark">${Math.round(item.new_purchase_price).toLocaleString()} تومان</div>
        </td>
        <td class="text-center">${chgBadge}</td>
        <td>
            <div class="input-group input-group-sm">
                <input type="number" class="form-control form-control-sm item-selling-input fw-bold" data-midx="${mIdx}" value="${item.new_selling_price}">
                <span class="input-group-text">ت</span>
            </div>
            <small class="text-muted">سود: ${item.profit_percent}%</small>
        </td>
        <td>
            ${conflictHtml}
            ${renderSizePills(item, mIdx)}
        </td>
    `;

    return tr;
}

// رندر تب فعال
function renderStage3CurrentTab(filter) {
    if (!window.matchingResults) return;
    const theadMatching = document.getElementById('theadMatching');
    const tbodyMatching = document.getElementById('tbodyMatching');
    if (!theadMatching || !tbodyMatching) return;

    // حفظ موقعیت اسکرول قبل از بازرندر شدن
    const scrollContainer = tbodyMatching.closest('.table-responsive') || tbodyMatching.closest('.card-body') || document.scrollingElement || document.documentElement;
    const savedScrollTop = window.scrollY || window.pageYOffset;

    tbodyMatching.innerHTML = '';

    if (filter === 'all') {
        theadMatching.innerHTML = `
            <tr>
                <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                <th>نام در لیست کارخانه</th>
                <th>مدل متناظر در پاچین</th>
                <th width="140">خرید فعلی / جدید</th>
                <th width="80" class="text-center">تغییر</th>
                <th width="140">فروش جدید (تومان)</th>
                <th width="300">سایزبندی / حل تداخل</th>
            </tr>
        `;

        // ۱. ردیف‌های مشکل‌دار با رنگ قرمز در ابتدا طبق درخواست صریح کاربر:
        const unmatchedWithCode = (window.matchingResults.unmatched_items || []).filter(u => !!u.supplier_code);
        if (unmatchedWithCode.length > 0) {
            const sepTr = document.createElement('tr');
            sepTr.className = 'table-danger text-danger fw-bold border-top border-bottom border-danger';
            sepTr.innerHTML = `
                <td colspan="7" class="py-2">
                    <i class="bi bi-exclamation-triangle-fill me-2 fs-6"></i>
                    اقلام دارای کد کارخانه متصل‌نشده (${unmatchedWithCode.length} مورد - با رنگ قرمز در ردیف‌های اول جهت رسیدگی فوری):
                </td>
            `;
            tbodyMatching.appendChild(sepTr);

            unmatchedWithCode.forEach(u => {
                const tr = document.createElement('tr');
                tr.className = 'table-danger border-start border-danger border-4';
                tr.innerHTML = `
                    <td class="text-center"><i class="bi bi-tag-fill text-danger fs-5"></i></td>
                    <td>
                        <b>${escapeHtml(u.extracted_name)}</b>
                        <span class="badge bg-danger fs-6 ms-1"><i class="bi bi-tag-fill me-1"></i>کد: ${escapeHtml(u.supplier_code)}</span>
                        ${u.size_range ? `<span class="badge bg-light text-secondary border ms-1"><i class="bi bi-rulers me-1"></i>${escapeHtml(u.size_range)}</span>` : ''}
                        ${u.pack_info ? `<span class="badge bg-warning-subtle text-dark border ms-1"><i class="bi bi-box-seam me-1"></i>${escapeHtml(u.pack_info)}</span>` : ''}
                    </td>
                    <td colspan="2">
                        <button type="button" class="btn btn-sm btn-danger btn-assign-unmatched" data-code="${escapeHtml(u.supplier_code)}" data-name="${escapeHtml(u.extracted_name)}" data-price="${u.raw_price || 0}">
                            <i class="bi bi-link-45deg me-1"></i>انتخاب مدل پاچین و ذخیره اتصال دائمی
                        </button>
                    </td>
                    <td class="text-center"><span class="badge bg-danger">فاقد اتصال</span></td>
                    <td><b class="text-dark">${Math.round(u.raw_price).toLocaleString()} ریال</b></td>
                    <td><small class="text-muted">پس از اتصال، برای همیشه در تمام لیست‌های بعدی خودکار شناسایی می‌شود.</small></td>
                `;
                tbodyMatching.appendChild(tr);
            });

            if (window.matchingResults.matched_items.length > 0) {
                const sepTr2 = document.createElement('tr');
                sepTr2.className = 'table-light text-muted fw-bold border-top';
                sepTr2.innerHTML = `
                    <td colspan="7" class="py-2">
                        <i class="bi bi-check2-circle me-1 text-success"></i>
                        اقلام تطبیق‌داده‌شده با پاچین (${window.matchingResults.matched_items.length} قلم):
                    </td>
                `;
                tbodyMatching.appendChild(sepTr2);
            }
        }

        // ۲. رندر اقلام مچ شده
        window.matchingResults.matched_items.forEach((item, mIdx) => {
            tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
        });

    } else if (filter === 'matched') {
        const pendingList = window.matchingResults.matched_items
            .map((item, mIdx) => ({ item, mIdx }))
            .filter(entry => !entry.item.is_approved);

        theadMatching.innerHTML = `
            <tr>
                <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                <th>نام در لیست کارخانه</th>
                <th>
                    <div class="d-flex justify-content-between align-items-center">
                        <span>مدل متناظر در پاچین (${pendingList.length} مورد در انتظار بررسی)</span>
                        ${pendingList.length > 0 ? `
                        <button type="button" class="btn btn-xs btn-outline-success py-0 px-2 btn-batch-approve-all" title="تأیید نهایی تمام اقلام جدید این لیست و ذخیره در حافظه سیستم">
                            <i class="bi bi-check2-all me-1"></i>تأیید همه موارد جدید
                        </button>
                        ` : ''}
                    </div>
                </th>
                <th width="140">خرید فعلی / جدید</th>
                <th width="80" class="text-center">تغییر</th>
                <th width="140">فروش جدید (تومان)</th>
                <th width="300">سایزبندی و والدهای ترکیبی</th>
            </tr>
        `;

        if (pendingList.length === 0) {
            tbodyMatching.innerHTML = `
                <tr>
                    <td colspan="7" class="text-center py-5 text-success">
                        <i class="bi bi-patch-check-fill display-6 d-block mb-2 text-success"></i>
                        <span class="fw-bold fs-6">هیچ مدل جدیدی در انتظار بررسی باقی نمانده است!</span><br>
                        <small class="text-muted mt-2 d-inline-block">تمام اقلام تطبیق‌داده‌شده تأیید نهایی شده‌اند و در تب <b>«تأیید شده‌های نهایی»</b> قرار دارند.<br>جهت مشاهده کلیه اقلام لیست کارخانه به تب <b>«همه موارد»</b> مراجعه فرمایید.</small>
                    </td>
                </tr>
            `;
            return;
        }

        pendingList.forEach(({ item, mIdx }) => {
            tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
        });

    } else if (filter === 'approved') {
        theadMatching.innerHTML = `
            <tr>
                <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                <th>نام در لیست کارخانه</th>
                <th>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="text-success fw-bold"><i class="bi bi-patch-check-fill me-1"></i>مدل متناظر تأییدشده در پاچین</span>
                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 btn-batch-unapprove-all" title="خارج کردن تمام اقلام از حالت تأییدشده و بازگرداندن به لیست اصلی">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>لغو تأیید همه
                        </button>
                    </div>
                </th>
                <th width="140">خرید فعلی / جدید</th>
                <th width="80" class="text-center">تغییر</th>
                <th width="140">فروش جدید (تومان)</th>
                <th width="300">سایزبندی و والدهای ترکیبی</th>
            </tr>
        `;

        const approvedList = window.matchingResults.matched_items
            .map((item, mIdx) => ({ item, mIdx }))
            .filter(entry => !!entry.item.is_approved);

        if (approvedList.length === 0) {
            tbodyMatching.innerHTML = `
                <tr>
                    <td colspan="7" class="text-center py-5 text-muted">
                        <i class="bi bi-patch-check text-success display-6 d-block mb-2 opacity-50"></i>
                        <span class="fw-bold">هنوز هیچ کالایی توسط شما تأیید نهایی نشده است.</span><br>
                        <small class="text-muted mt-1 d-inline-block">در تب «تطبیق‌های جدید» یا «همه موارد»، هر مدلی را که کنترل کردید، دکمه سبز <b>[تأیید نهایی]</b> را بزنید تا وارد این لیست شده و برای دفعات بعد نیز به خاطر سپرده شود.</small>
                    </td>
                </tr>
            `;
            return;
        }

        approvedList.forEach(({ item, mIdx }) => {
            const tr = renderStandardMatchedRow(item, mIdx);
            tr.className = 'table-success-subtle border-start border-success border-4';
            tbodyMatching.appendChild(tr);
        });

    } else if (filter === 'unmatched') {
        theadMatching.innerHTML = `
            <tr>
                <th width="50">#</th>
                <th>نام قلم در لیست کارخانه</th>
                <th width="130">کد کارخانه</th>
                <th width="150">قیمت خام کارخانه</th>
                <th width="220">پیشنهاد شباهت سیستم</th>
                <th width="220" class="text-center">عملیات انتساب به پاچین</th>
            </tr>
        `;

        const unList = (window.matchingResults.unmatched_items || []).filter(u => !u.is_new_model);
        if (unList.length === 0) {
            tbodyMatching.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-success"><i class="bi bi-check-circle-fill me-1"></i>تمام اقلام این لیست با موفقیت متناظر شده‌اند!</td></tr>';
            return;
        }

        unList.forEach((u, uIdx) => {
            const tr = document.createElement('tr');
            tr.className = u.supplier_code ? 'table-danger' : 'table-light';
            let candHtml = '<span class="text-muted small">بدون مدل مشابه</span>';
            if (u.candidate_model) {
                candHtml = `<span class="badge bg-light text-dark border">مشابه: ${escapeHtml(u.candidate_model.name)} (${u.similarity_score}%)</span>`;
            }

            tr.innerHTML = `
                <td>${uIdx + 1}</td>
                <td>
                    <b>${escapeHtml(u.extracted_name)}</b>
                    ${u.size_range ? `<span class="badge bg-light text-secondary border ms-1"><i class="bi bi-rulers me-1"></i>${escapeHtml(u.size_range)}</span>` : ''}
                    ${u.pack_info ? `<span class="badge bg-warning-subtle text-dark border ms-1"><i class="bi bi-box-seam me-1"></i>${escapeHtml(u.pack_info)}</span>` : ''}
                </td>
                <td>${u.supplier_code ? `<span class="badge bg-danger">کد: ${escapeHtml(u.supplier_code)}</span>` : '<span class="text-muted">-</span>'}</td>
                <td><b class="text-dark">${Math.round(u.raw_price).toLocaleString()} ریال</b></td>
                <td>${candHtml}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-primary btn-assign-unmatched" data-code="${escapeHtml(u.supplier_code || '')}" data-name="${escapeHtml(u.extracted_name)}" data-price="${u.raw_price || 0}">
                        <i class="bi bi-search me-1"></i>انتخاب و انتساب مدل پاچین
                    </button>
                </td>
            `;
            tbodyMatching.appendChild(tr);
        });

    } else if (filter === 'removed') {
        theadMatching.innerHTML = `
            <tr>
                <th width="50">#</th>
                <th>نام مدل در پاچین</th>
                <th width="130">کد پاچین</th>
                <th width="140">قیمت خرید فعلی</th>
                <th width="140">قیمت فروش فعلی</th>
                <th width="120">تعداد متغیرها</th>
                <th width="240" class="text-center">عملیات (اتصال معکوس به قلم کارخانه)</th>
            </tr>
        `;

        const remList = window.matchingResults.removed_models || [];
        if (remList.length === 0) {
            tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ مدل غایبی شناسایی نشد (تمام مدل‌های پاچین در لیست کارخانه موجودند).</td></tr>';
            return;
        }

        remList.forEach((r, rIdx) => {
            const tr = document.createElement('tr');
            tr.className = 'table-secondary';
            tr.innerHTML = `
                <td>${rIdx + 1}</td>
                <td><b>${escapeHtml(r.name)}</b></td>
                <td><span class="text-muted">${r.code || '-'}</span></td>
                <td><b class="text-muted">${Math.round(r.current_purchase_price).toLocaleString()} تومان</b></td>
                <td><b class="text-muted">${Math.round(r.current_selling_price).toLocaleString()} تومان</b></td>
                <td><small class="text-muted">${r.variants_count} سایز / متغیر</small></td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-dark btn-reverse-link" data-model-id="${r.model_id}" data-model-name="${escapeHtml(r.name)}">
                        <i class="bi bi-link-45deg me-1"></i>اتصال به قلمی از لیست کارخانه
                    </button>
                </td>
            `;
            tbodyMatching.appendChild(tr);
        });

    } else if (filter === 'new_models') {
        theadMatching.innerHTML = `
            <tr>
                <th width="50">#</th>
                <th>نام قلم جدید در کارخانه</th>
                <th width="130">کد کارخانه</th>
                <th width="150">قیمت خام کارخانه</th>
                <th width="180">وضعیت</th>
                <th width="240" class="text-center">عملیات</th>
            </tr>
        `;

        const newList = (window.matchingResults.unmatched_items || []).filter(u => !!u.is_new_model);
        if (newList.length === 0) {
            tbodyMatching.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted">هیچ مدل جدیدی در لیست کارخانه یافت نشد.</td></tr>';
            return;
        }

        newList.forEach((u, uIdx) => {
            const tr = document.createElement('tr');
            tr.className = 'table-info';
            tr.innerHTML = `
                <td>${uIdx + 1}</td>
                <td>
                    <b class="text-dark">${escapeHtml(u.extracted_name)}</b>
                    ${u.size_range ? `<span class="badge bg-light text-secondary border ms-1"><i class="bi bi-rulers me-1"></i>${escapeHtml(u.size_range)}</span>` : ''}
                    ${u.pack_info ? `<span class="badge bg-warning-subtle text-dark border ms-1"><i class="bi bi-box-seam me-1"></i>${escapeHtml(u.pack_info)}</span>` : ''}
                </td>
                <td>${u.supplier_code ? `<span class="badge bg-secondary">کد: ${escapeHtml(u.supplier_code)}</span>` : '<span class="text-muted">-</span>'}</td>
                <td><b class="text-dark">${Math.round(u.raw_price).toLocaleString()} ریال</b></td>
                <td><span class="badge bg-info text-dark"><i class="bi bi-sparkles me-1"></i>مدل جدید کارخانه</span></td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-primary btn-assign-unmatched" data-code="${escapeHtml(u.supplier_code || '')}" data-name="${escapeHtml(u.extracted_name)}" data-price="${u.raw_price || 0}">
                        <i class="bi bi-link-45deg me-1"></i>اتصال به مدل موجود
                    </button>
                </td>
            `;
            tbodyMatching.appendChild(tr);
        });

    } else if (filter === 'mixed') {
        theadMatching.innerHTML = `
            <tr>
                <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                <th>نام در لیست کارخانه</th>
                <th>مدل متناظر در پاچین</th>
                <th width="140">خرید فعلی / جدید</th>
                <th width="80" class="text-center">تغییر</th>
                <th width="140">فروش جدید (تومان)</th>
                <th width="300">سایزبندی والد ترکیبی</th>
            </tr>
        `;

        const mixedList = window.matchingResults.matched_items.filter(i => i.is_mixed_parent);
        if (mixedList.length === 0) {
            tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ والد ترکیبی در این لیست وجود ندارد.</td></tr>';
            return;
        }

        window.matchingResults.matched_items.forEach((item, mIdx) => {
            if (item.is_mixed_parent) {
                tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
            }
        });

    } else if (filter === 'conflicts') {
        theadMatching.innerHTML = `
            <tr>
                <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                <th>نام در لیست کارخانه</th>
                <th>مدل متناظر در پاچین</th>
                <th width="140">خرید فعلی / جدید</th>
                <th width="80" class="text-center">تغییر</th>
                <th width="140">فروش جدید (تومان)</th>
                <th width="300">حل تداخل سایزها</th>
            </tr>
        `;

        const confList = window.matchingResults.matched_items.filter(i => i.has_conflict);
        if (confList.length === 0) {
            tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-success"><i class="bi bi-check-circle me-1"></i>هیچ تداخل سایزی شناسایی نشد!</td></tr>';
            return;
        }

        window.matchingResults.matched_items.forEach((item, mIdx) => {
            if (item.has_conflict) {
                tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
            }
        });

    } else if (filter === 'duplicates') {
        theadMatching.innerHTML = `
            <tr>
                <th width="50">#</th>
                <th>نام در لیست کارخانه</th>
                <th width="130">کد کارخانه</th>
                <th width="150">قیمت خام کارخانه</th>
                <th width="140">بسته / کارتن</th>
                <th>علت تشخیص تکراری</th>
                <th width="200" class="text-center">عملیات</th>
            </tr>
        `;

        const dupList = window.matchingResults.duplicate_items || [];
        if (dupList.length === 0) {
            tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-success"><i class="bi bi-check-circle me-1"></i>هیچ قلم تکراری در این لیست وجود ندارد.</td></tr>';
            return;
        }

        dupList.forEach((d, dIdx) => {
            const tr = document.createElement('tr');
            tr.className = 'table-light border-bottom';
            const dupOfText = d.duplicate_of_name 
                ? `مشابه با ردیف ${d.duplicate_of_row || 'قبل'} (${escapeHtml(d.duplicate_of_name)}${d.duplicate_of_code ? ' - کد: ' + escapeHtml(d.duplicate_of_code) : ''})`
                : 'نام کاملاً یکسان با قلم قبلی';

            tr.innerHTML = `
                <td>${dIdx + 1}</td>
                <td><b class="text-dark">${escapeHtml(d.extracted_name)}</b></td>
                <td>${d.supplier_code ? `<span class="badge bg-secondary">کد: ${escapeHtml(d.supplier_code)}</span>` : '<span class="text-muted">-</span>'}</td>
                <td><b class="text-dark">${Math.round(d.raw_price).toLocaleString()}</b> <small class="text-muted">ریال</small></td>
                <td><small class="text-muted">${escapeHtml(d.pack_info || '-')}</small></td>
                <td><span class="badge bg-warning text-dark"><i class="bi bi-files me-1"></i>${dupOfText}</span></td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-success btn-restore-duplicate fw-bold" data-didx="${dIdx}">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>بازگردانی به لیست اصلی
                    </button>
                </td>
            `;
            tbodyMatching.appendChild(tr);
        });
    }

    attachStage3EventHandlers();

    // بازگرداندن موقعیت اسکرول پس از بازرندر
    requestAnimationFrame(() => {
        window.scrollTo(0, savedScrollTop);
    });
}

function attachStage3EventHandlers() {
    const tbodyMatching = document.getElementById('tbodyMatching');
    if (!tbodyMatching) return;

    // راه‌اندازی تول‌تیپ‌های بوت‌استرپ
    if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
        document.querySelectorAll('#tableMatching [data-bs-toggle="tooltip"], #tabsStage3 [data-bs-toggle="tooltip"]').forEach(el => {
            try { new bootstrap.Tooltip(el); } catch (e) {}
        });
    }

    // بازگردانی قلم تکراری به لیست اصلی
    tbodyMatching.querySelectorAll('.btn-restore-duplicate').forEach(btn => {
        btn.addEventListener('click', function() {
            const dIdx = parseInt(this.getAttribute('data-didx'));
            const dupList = window.matchingResults.duplicate_items || [];
            const dupItem = dupList[dIdx];
            if (!dupItem) return;

            // حذف از لیست تکراری‌ها
            dupList.splice(dIdx, 1);
            
            // افزودن به unmatched_items در نتایج تطبیق
            if (!window.matchingResults.unmatched_items) window.matchingResults.unmatched_items = [];
            window.matchingResults.unmatched_items.push({
                extracted_name: dupItem.extracted_name,
                supplier_code: dupItem.supplier_code,
                raw_price: dupItem.raw_price,
                pack_info: dupItem.pack_info,
                size_range: dupItem.size_range,
                is_duplicate: false
            });

            // به‌روزرسانی جدول و آمار
            renderStage3Table(window.matchingResults);
            showAlert(`قلم «${dupItem.extracted_name}» از لیست تکراری‌ها خارج و به لیست اصلی تطبیق منتقل گردید.`, 'success');
        });
    });

    // ۱. تیک زدن سایزها در والد ترکیبی
    tbodyMatching.querySelectorAll('.size-check-box').forEach(cb => {
        cb.addEventListener('change', e => {
            const mIdx = e.target.dataset.midx;
            const sz = String(e.target.value);
            const parentLabel = e.target.closest('.size-pill');
            if (parentLabel) parentLabel.classList.toggle('active', e.target.checked);

            const item = window.matchingResults.matched_items[mIdx];
            if (!item) return;

            let currentSizes = (item.selected_sizes || []).map(s => String(s));
            if (e.target.checked) {
                if (!currentSizes.includes(sz)) {
                    currentSizes.push(sz);
                }
            } else {
                currentSizes = currentSizes.filter(s => String(s) !== sz);
            }
            item.selected_sizes = currentSizes;

            // بروزرسانی بج تعداد سایزهای انتخابی در صورت وجود
            const badge = parentLabel?.closest('td')?.querySelector('.badge');
            if (badge && item.all_model_sizes) {
                badge.textContent = `${currentSizes.length} از ${item.all_model_sizes.length} سایز`;
            }

            // اگر قلم قبلاً تأیید شده است، بروزرسانی سایزهای تأییدشده در حافظه دیتابیس
            if (item.is_approved || item.is_remembered) {
                const selectBrand = document.getElementById('selectBrand');
                const brandId = selectBrand ? selectBrand.value : '';
                if (brandId && item.model_id) {
                    fetch(getApiUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                        body: JSON.stringify({
                            action: 'save_confirmed_mapping',
                            brand_id: brandId,
                            supplier_name: item.extracted_name,
                            supplier_code: item.supplier_code || null,
                            model_id: item.model_id,
                            model_name: item.model_name,
                            selected_sizes: item.selected_sizes || null,
                            is_confirmed: true
                        })
                    }).catch(err => console.error('Error updating sizes in confirmed mapping:', err));
                }
            }
        });
    });

    // ۲. انتخاب سریع همه / هیچکدام سایزها در والد ترکیبی
    tbodyMatching.querySelectorAll('.btn-quick-select-all').forEach(btn => {
        btn.addEventListener('click', () => {
            const mIdx = btn.dataset.midx;
            const item = window.matchingResults.matched_items[mIdx];
            if (item && item.all_model_sizes) {
                item.selected_sizes = item.all_model_sizes.map(s => String(s));
                renderStage3CurrentTab(window.activeFilter);
            }
        });
    });

    tbodyMatching.querySelectorAll('.btn-quick-deselect-all').forEach(btn => {
        btn.addEventListener('click', () => {
            const mIdx = btn.dataset.midx;
            const item = window.matchingResults.matched_items[mIdx];
            if (item) {
                item.selected_sizes = [];
                renderStage3CurrentTab(window.activeFilter);
            }
        });
    });

    // ۳. ذخیره الگوی سایزبندی برای والدهای ترکیبی
    tbodyMatching.querySelectorAll('.btn-save-override').forEach(btn => {
        btn.addEventListener('click', () => {
            const mIdx = btn.dataset.idx;
            const item = window.matchingResults.matched_items[mIdx];
            btn.disabled = true;
            btn.textContent = 'در حال ذخیره...';

            const normalizedSizes = (item.selected_sizes || []).map(s => String(s));

            fetch(getApiUrl(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                body: JSON.stringify({
                    action: 'save_size_override',
                    override: {
                        brand_id: selectBrand ? selectBrand.value : '',
                        model_id: item.model_id,
                        supplier_term: item.detected_term || 'پیش‌فرض',
                        size_filter: normalizedSizes,
                        conflict_resolution: 'manual'
                    }
                })
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    item.has_saved_override = true;
                    btn.textContent = '✅ ذخیره شد';
                    btn.className = 'btn btn-link btn-xs p-0 text-success fw-bold';

                    // نمایش فوری بج سبز «الگوی ذخیره‌شده سایز» روی همان ردیف
                    const row = btn.closest('tr');
                    if (row) {
                        const modelCell = row.children[0];
                        if (modelCell && !modelCell.querySelector('.badge-saved-override')) {
                            const badge = document.createElement('span');
                            badge.className = 'badge bg-success-subtle text-success border border-success-subtle ms-1 badge-saved-override';
                            badge.innerHTML = '<i class="bi bi-bookmark-check me-1"></i>الگوی ذخیره‌شده سایز';
                            modelCell.querySelector('.fw-bold')?.appendChild(badge);
                        }
                    }
                } else {
                    btn.textContent = 'خطا در ذخیره';
                    btn.disabled = false;
                }
            })
            .catch(() => {
                btn.textContent = 'خطای ارتباط';
                btn.disabled = false;
            });
        });
    });

    // ۳.۵. مشاهده نمودار تاریخچه قیمت مدل
    tbodyMatching.querySelectorAll('.btn-row-price-chart').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const mId = btn.getAttribute('data-model-id');
            const mName = btn.getAttribute('data-model-name');
            if (typeof openModelPriceChart === 'function') {
                openModelPriceChart(mId, mName);
            }
        });
    });

    // ۴. ویرایش تطبیق کالا (تب تطبیق داده شده‌ها)
    tbodyMatching.querySelectorAll('.btn-edit-match').forEach(btn => {
        btn.addEventListener('click', () => {
            const mIdx = btn.dataset.midx;
            const item = window.matchingResults.matched_items[mIdx];
            if (!item) return;

            const selectBrand = document.getElementById('selectBrand');
            const brandId = selectBrand ? selectBrand.value : '';
            const selectCat = document.getElementById('selectCategory');
            const catId = selectCat ? selectCat.value : '';
            const unitRadio = document.querySelector('input[name="priceUnit"]:checked');
            const isToman = (unitRadio && unitRadio.value === 'toman') || (window.currentBrandRule && window.currentBrandRule.price_unit === 'toman');
            const rawPrice = (item.raw_price !== undefined && item.raw_price !== null && item.raw_price > 0)
                ? item.raw_price 
                : (item.new_purchase_price ? (isToman ? item.new_purchase_price : item.new_purchase_price * 10) : 0);

            openModelPicker((selectedModel, extraData) => {
                item.model_id = selectedModel.id;
                item.model_name = selectedModel.name;
                item.model_code = selectedModel.code || '';
                item.matched_by_code = false;

                const preview = extraData?.previewData;
                if (extraData?.selectedSizes) {
                    item.selected_sizes = extraData.selectedSizes;
                } else if (preview?.selected_sizes) {
                    item.selected_sizes = preview.selected_sizes;
                }
                if (extraData?.chosenVariants) {
                    item.variants = extraData.chosenVariants;
                } else if (preview?.variants) {
                    item.variants = preview.variants;
                }
                if (preview?.all_model_sizes) {
                    item.all_model_sizes = preview.all_model_sizes;
                }
                if (extraData?.finalSelling) {
                    item.new_selling_price = extraData.finalSelling;
                } else if (preview?.new_selling_price) {
                    item.new_selling_price = preview.new_selling_price;
                }
                if (extraData?.finalPurchase) {
                    item.new_purchase_price = extraData.finalPurchase;
                } else if (preview?.new_purchase_price) {
                    item.new_purchase_price = preview.new_purchase_price;
                }
                if (preview?.current_purchase_price !== undefined) {
                    item.current_purchase_price = preview.current_purchase_price;
                }
                if (preview?.current_selling_price !== undefined) {
                    item.current_selling_price = preview.current_selling_price;
                }
                if (extraData?.finalChangePercent !== undefined) {
                    item.change_percent = extraData.finalChangePercent;
                } else if (preview?.change_percent !== undefined) {
                    item.change_percent = preview.change_percent;
                }
                if (preview?.profit_percent !== undefined) {
                    item.profit_percent = preview.profit_percent;
                }
                if (preview?.is_mixed_parent !== undefined) {
                    item.is_mixed_parent = preview.is_mixed_parent;
                }

                // اگر قلم قبلاً تأیید شده بود یا در حافظه بود، بروزرسانی فوری در دیتابیس
                if (brandId && (item.is_approved || item.is_remembered)) {
                    fetch(getApiUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                        body: JSON.stringify({
                            action: 'save_confirmed_mapping',
                            brand_id: brandId,
                            supplier_name: item.extracted_name,
                            supplier_code: item.supplier_code || null,
                            model_id: selectedModel.id,
                            model_name: selectedModel.name,
                            selected_sizes: item.selected_sizes || null,
                            is_confirmed: true
                        })
                    }).catch(err => console.error('Error updating confirmed mapping on edit:', err));
                }

                // اگر کد کارخانه داشت، پیشنهاد اتصال کد به این مدل
                if (item.supplier_code) {
                    if (confirm(`آیا مایلید کد کارخانه «${item.supplier_code}» برای همیشه به مدل «${selectedModel.name}» متصل شود؟`)) {
                        saveSupplierCodeBinding(item.supplier_code, selectedModel.id, selectedModel.name, () => {
                            renderStage3CurrentTab(window.activeFilter);
                            showAlert(`مدل ردیف «${item.extracted_name}» به «${selectedModel.name}» تغییر و کد متصل شد.`, 'info');
                        });
                        return;
                    }
                }

                renderStage3CurrentTab(window.activeFilter);
                showAlert(`مدل ردیف «${item.extracted_name}» به «${selectedModel.name}» تغییر داده شد.`, 'info');
            }, item.model_id, `ویرایش مدل متناظر برای: ${item.extracted_name}`, `مدل فعلی: ${item.model_name}`, {
                rawPrice: rawPrice,
                rawName: item.extracted_name,
                supplierCode: item.supplier_code || '',
                brandId: brandId,
                categoryId: catId
            });
        });
    });

    // ۴.۱. لغو تطبیق و آزادسازی هر دو مدل
    tbodyMatching.querySelectorAll('.btn-detach-match').forEach(btn => {
        btn.addEventListener('click', () => {
            const mIdx = parseInt(btn.dataset.midx);
            const item = window.matchingResults.matched_items[mIdx];
            if (!item) return;

            if (!confirm(`آیا از لغو تطبیق قلم «${item.extracted_name}» با مدل «${item.model_name}» اطمینان دارید؟\n\nاین اتصال از حافظه دائمی سیستم خارج شده و هر دو قلم به تب اقلام شناسایی‌نشده و مدل‌های غایب منتقل می‌شوند.`)) {
                return;
            }

            // لغو اتصال از حافظه دائمی دیتابیس
            const selectBrand = document.getElementById('selectBrand');
            const brandId = selectBrand ? selectBrand.value : '';
            if (brandId) {
                fetch(getApiUrl(), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                    body: JSON.stringify({
                        action: 'delete_confirmed_mapping',
                        brand_id: brandId,
                        supplier_name: item.extracted_name,
                        supplier_code: item.supplier_code || null
                    })
                }).catch(err => console.error('Error deleting confirmed mapping on detach:', err));
            }

            // الف) حذف از اقلام مچ‌شده
            window.matchingResults.matched_items.splice(mIdx, 1);

            // ب) انتقال قلم کارخانه به تب اقلام شناسایی‌نشده (تب ۳)
            if (!window.matchingResults.unmatched_items) window.matchingResults.unmatched_items = [];
            window.matchingResults.unmatched_items.unshift({
                index: item.index || 0,
                extracted_name: item.extracted_name,
                supplier_code: item.supplier_code || '',
                has_unbound_code: !!item.supplier_code,
                raw_price: item.raw_price || (item.new_purchase_price * 10),
                suggested_base_name: item.detected_term || '',
                detected_term: item.detected_term || '',
                page: item.page || 1,
                status: 'detached',
                is_new_model: false,
                similarity_score: 0,
                candidate_model: null
            });

            // ج) بازگرداندن مدل پاچین به لیست مدل‌های غایب (تب ۴)
            if (!window.matchingResults.removed_models) window.matchingResults.removed_models = [];
            const existsInRemoved = window.matchingResults.removed_models.some(r => r.model_id == item.model_id);
            if (!existsInRemoved) {
                window.matchingResults.removed_models.unshift({
                    model_id: item.model_id,
                    name: item.model_name,
                    code: item.model_code || '',
                    current_purchase_price: item.current_purchase_price || 0,
                    current_selling_price: item.current_selling_price || 0,
                    variants_count: (item.variants ? item.variants.length : (item.all_model_sizes ? item.all_model_sizes.length : 0))
                });
            }

            // د) بروزرسانی آمار و رندر مجدد
            renderStage3Table(window.matchingResults);
            showAlert(`تطبیق قلم «${item.extracted_name}» لغو و اتصال از حافظه سیستم پاک گردید.`, 'info');
        });
    });

    // ۵. انتساب مدل به قلم شناسایی‌نشده (تب شناسایی‌نشده و مدل‌های جدید)
    tbodyMatching.querySelectorAll('.btn-assign-unmatched').forEach(btn => {
        btn.addEventListener('click', () => {
            const code = btn.dataset.code || '';
            const rawName = btn.dataset.name || '';
            let rawPrice = parseFloat(btn.dataset.price || '0');
            const selectBrand = document.getElementById('selectBrand');
            const brandId = selectBrand ? selectBrand.value : '';
            const selectCat = document.getElementById('selectCategory');
            const catId = selectCat ? selectCat.value : '';

            // خط اطمینان: در صورت نبودن قیمت در دیتاست، قلم از آرایه اقلام استخراجی خوانده شود
            if (!rawPrice || rawPrice <= 0) {
                const uFind = (window.matchingResults?.unmatched_items || []).find(u => 
                    (u.extracted_name === rawName || u.raw_name === rawName) && ((u.supplier_code || '') === code || !code)
                );
                if (uFind && uFind.raw_price > 0) {
                    rawPrice = parseFloat(uFind.raw_price);
                }
            }

            openModelPicker((selectedModel, extraData) => {
                // تابع مشترک: انتقال لوکالی از unmatched به matched با اطلاعات کامل متغیرها، سایزها و قیمت‌ها
                const moveToMatched = () => {
                    // حذف آیتم از unmatched
                    const unmatchedList = window.matchingResults.unmatched_items || [];
                    const uIdx = unmatchedList.findIndex(u => (u.extracted_name === rawName || u.raw_name === rawName) && (u.supplier_code || '') === code);
                    const uObj = (uIdx !== -1) ? unmatchedList[uIdx] : null;
                    if (uIdx !== -1) unmatchedList.splice(uIdx, 1);

                    const preview = extraData?.previewData;
                    const selectedSizes = extraData?.selectedSizes || preview?.selected_sizes || [];
                    const chosenVariants = extraData?.chosenVariants || preview?.variants || [];
                    const finalSelling = extraData?.finalSelling || preview?.new_selling_price || Math.round(rawPrice * 0.18);
                    const finalPurchase = extraData?.finalPurchase || preview?.new_purchase_price || Math.round(rawPrice / 10);

                    // اضافه به matched_items با پکیج ۱۰۰٪ کامل مشخصات و سایزها
                    window.matchingResults.matched_items.push({
                        extracted_name: rawName,
                        supplier_code: code || '',
                        model_id: selectedModel.id,
                        model_name: selectedModel.name,
                        model_code: selectedModel.code || '',
                        match_type: 'manual_assign',
                        confidence: 100,
                        raw_price: rawPrice,
                        is_approved: true,
                        is_remembered: true,
                        matched_by_code: !!code,
                        variants: chosenVariants,
                        selected_sizes: selectedSizes,
                        all_model_sizes: preview?.all_model_sizes || selectedSizes,
                        new_purchase_price: finalPurchase,
                        new_selling_price: finalSelling,
                        current_purchase_price: preview?.current_purchase_price || 0,
                        current_selling_price: preview?.current_selling_price || 0,
                        change_percent: preview?.change_percent || 0,
                        profit_percent: preview?.profit_percent || 80,
                        is_mixed_parent: preview?.is_mixed_parent || false,
                        pack_info: uObj?.pack_info || null,
                        pack_qty: uObj?.pack_qty || null,
                        pack_unit: uObj?.pack_unit || null
                    });

                    window.matchingResults.unmatched_count = unmatchedList.length;
                    updateApprovedBadgeAndCounts();
                    renderStage3Table(window.matchingResults);
                    showAlert(`قلم «${rawName}» با موفقیت به مدل «${selectedModel.name}» با ${selectedSizes.length} سایز متصل و تأیید شد.`, 'success');
                };

                // ذخیره confirmed mapping در سرور به همراه سایزهای انتخابی
                const saveMapping = () => {
                    if (!brandId) { moveToMatched(); return; }
                    const chosenSizes = extraData?.selectedSizes || null;
                    fetch(getApiUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                        body: JSON.stringify({
                            action: 'save_confirmed_mapping',
                            brand_id: brandId,
                            supplier_name: rawName,
                            supplier_code: code || null,
                            model_id: selectedModel.id,
                            model_name: selectedModel.name,
                            selected_sizes: chosenSizes,
                            is_confirmed: true
                        })
                    }).then(() => moveToMatched())
                      .catch(err => { alert('خطا در ذخیره نگاشت: ' + err.message); });
                };

                if (code) {
                    saveSupplierCodeBinding(code, selectedModel.id, selectedModel.name, saveMapping);
                } else {
                    saveMapping();
                }
            }, null, `انتساب مدل پاچین به قلم: ${rawName}`, `قلم کارخانه: «${rawName}» ${code ? `(کد: ${code})` : ''} ${rawPrice > 0 ? `| قیمت کارخانه: ${Math.round(rawPrice).toLocaleString()} ریال` : ''}`, {
                rawPrice: rawPrice,
                rawName: rawName,
                supplierCode: code,
                brandId: brandId,
                categoryId: catId
            });
        });
    });

    // ۶. اتصال معکوس مدل غایب پاچین به قلمی از کارخانه (تب مدل‌های غایب)
    tbodyMatching.querySelectorAll('.btn-reverse-link').forEach(btn => {
        btn.addEventListener('click', () => {
            const modelId = btn.dataset.modelId;
            const modelName = btn.dataset.modelName;
            const selectBrand = document.getElementById('selectBrand');
            const brandId = selectBrand ? selectBrand.value : '';

            openExtractedPicker((extractedItem) => {
                const fCode = extractedItem.code || '';
                const fName = extractedItem.name || extractedItem.raw_name || '';
                const fPrice = parseFloat(extractedItem.raw_price || extractedItem.price || '0');

                // تابع انتقال لوکالی: از removed_models خارج و با دریافت متغیرها به matched اضافه شود
                const moveLocallyToMatched = () => {
                    // حذف مدل از لیست removed_models
                    const removedList = window.matchingResults.removed_models || [];
                    const rIdx = removedList.findIndex(r => String(r.model_id) === String(modelId));
                    if (rIdx !== -1) removedList.splice(rIdx, 1);

                    // اگر آیتم کارخانه در unmatched بود، از آنجا هم حذف
                    const unmatchedList = window.matchingResults.unmatched_items || [];
                    const uIdx = unmatchedList.findIndex(u => (u.extracted_name === fName || u.raw_name === fName));
                    if (uIdx !== -1) unmatchedList.splice(uIdx, 1);

                    const selectCat = document.getElementById('selectCategory');
                    const catId = selectCat ? selectCat.value : '';
                    const profitEl = document.getElementById('inputProfitMargin');
                    const profitPercent = profitEl ? profitEl.value : '';

                    // واکشی مشخصات کامل مدل و متغیرها از سرور
                    fetch(`${getApiUrl()}?action=get_model_match_preview&model_id=${modelId}&raw_price=${fPrice}&brand_id=${brandId}&category_id=${catId}&profit_percent=${profitPercent}`, {
                        headers: { 'X-API-KEY': getApiKey() }
                    })
                    .then(r => r.json())
                    .then(res => {
                        const prev = res.success ? res : null;
                        const finalPurchase = prev?.new_purchase_price || Math.round(fPrice / 10);
                        const finalSelling = prev?.new_selling_price || Math.round(finalPurchase * 1.8);

                        // اضافه به matched_items
                        window.matchingResults.matched_items.push({
                            extracted_name: fName,
                            supplier_code: fCode || '',
                            model_id: modelId,
                            model_name: modelName,
                            model_code: prev?.model?.code || '',
                            match_type: 'manual_reverse_link',
                            confidence: 100,
                            raw_price: fPrice,
                            is_approved: true,
                            is_remembered: true,
                            matched_by_code: !!fCode,
                            variants: prev?.variants || [],
                            selected_sizes: prev?.selected_sizes || [],
                            all_model_sizes: prev?.all_model_sizes || [],
                            new_purchase_price: finalPurchase,
                            new_selling_price: finalSelling,
                            current_purchase_price: prev?.current_purchase_price || 0,
                            current_selling_price: prev?.current_selling_price || 0,
                            change_percent: prev?.change_percent || 0,
                            profit_percent: prev?.profit_percent || 80,
                            is_mixed_parent: prev?.is_mixed_parent || false
                        });

                        updateApprovedBadgeAndCounts();
                        renderStage3Table(window.matchingResults);
                        showAlert(`مدل غایب «${modelName}» با موفقیت به قلم «${fName}» متصل شد.`, 'success');
                    })
                    .catch(() => {
                        window.matchingResults.matched_items.push({
                            extracted_name: fName,
                            supplier_code: fCode || '',
                            model_id: modelId,
                            model_name: modelName,
                            model_code: '',
                            match_type: 'manual_reverse_link',
                            confidence: 100,
                            raw_price: fPrice,
                            is_approved: true,
                            is_remembered: true,
                            matched_by_code: !!fCode,
                            variants: [],
                            selected_sizes: [],
                            all_model_sizes: [],
                            new_purchase_price: Math.round(fPrice / 10),
                            new_selling_price: Math.round((fPrice / 10) * 1.8),
                            current_purchase_price: 0,
                            current_selling_price: 0,
                            change_percent: 0,
                            profit_percent: 80
                        });
                        updateApprovedBadgeAndCounts();
                        renderStage3Table(window.matchingResults);
                    });
                };

                // ذخیره در سرور
                const saveAndMove = () => {
                    if (!brandId) { moveLocallyToMatched(); return; }
                    fetch(getApiUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                        body: JSON.stringify({
                            action: 'save_confirmed_mapping',
                            brand_id: brandId,
                            supplier_name: fName,
                            supplier_code: fCode || null,
                            model_id: modelId,
                            model_name: modelName,
                            is_confirmed: true
                        })
                    }).then(() => moveLocallyToMatched())
                      .catch(err => alert('خطا در برقراری اتصال: ' + err.message));
                };

                if (fCode) {
                    if (confirm(`آیا از اتصال دائمی کد کارخانه «${fCode}» (${fName}) به مدل غایب «${modelName}» اطمینان دارید؟`)) {
                        saveSupplierCodeBinding(fCode, modelId, modelName, saveAndMove);
                    }
                } else {
                    if (confirm(`آیا از اتصال قلم «${fName}» به مدل غایب «${modelName}» اطمینان دارید؟`)) {
                        saveAndMove();
                    }
                }
            }, `اتصال مدل «${modelName}» به قلم کارخانه`, `لطفاً قلم متناظر با مدل «${modelName}» را از لیست کارخانه انتخاب نمایید:`);
        });
    });

    // ۷. انتخاب همه در جدول
    const selectAllCb = document.getElementById('selectAllMatches');
    if (selectAllCb) {
        selectAllCb.addEventListener('change', function() {
            tbodyMatching.querySelectorAll('.match-check-box').forEach(cb => cb.checked = this.checked);
        });
    }

    // ۸. تأیید نهایی تطبیق و لغو تأیید (انتقال به تب تأییدشده‌ها و برگشت)
    tbodyMatching.querySelectorAll('.btn-approve-match').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const mIdx = parseInt(btn.dataset.midx);
            if (window.matchingResults && window.matchingResults.matched_items[mIdx]) {
                const item = window.matchingResults.matched_items[mIdx];
                item.is_approved = true;
                item.is_remembered = true;
                updateApprovedBadgeAndCounts();
                renderStage3CurrentTab(window.activeFilter || 'all');

                // ذخیره در حافظه دائمی سرور
                const selectBrand = document.getElementById('selectBrand');
                const brandId = selectBrand ? selectBrand.value : '';
                if (brandId && item.model_id) {
                    fetch(getApiUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                        body: JSON.stringify({
                            action: 'save_confirmed_mapping',
                            brand_id: brandId,
                            supplier_name: item.extracted_name,
                            supplier_code: item.supplier_code || null,
                            model_id: item.model_id,
                            model_name: item.model_name,
                            selected_sizes: item.selected_sizes || null,
                            is_confirmed: true
                        })
                    }).then(() => {
                        showAlert(`تطبیق قلم «${item.extracted_name}» تأیید شد و در حافظه سیستم ذخیره گردید.`, 'success');
                    }).catch(err => console.error('Error saving confirmed mapping:', err));
                }
            }
        });
    });

    tbodyMatching.querySelectorAll('.btn-unapprove-match').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const mIdx = parseInt(btn.dataset.midx);
            if (window.matchingResults && window.matchingResults.matched_items[mIdx]) {
                const item = window.matchingResults.matched_items[mIdx];
                item.is_approved = false;
                item.is_remembered = false;
                updateApprovedBadgeAndCounts();
                renderStage3CurrentTab(window.activeFilter || 'all');

                // لغو از حافظه سرور
                const selectBrand = document.getElementById('selectBrand');
                const brandId = selectBrand ? selectBrand.value : '';
                if (brandId) {
                    fetch(getApiUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                        body: JSON.stringify({
                            action: 'delete_confirmed_mapping',
                            brand_id: brandId,
                            supplier_name: item.extracted_name,
                            supplier_code: item.supplier_code || null
                        })
                    }).then(() => {
                        showAlert(`تأییدیه قلم «${item.extracted_name}» لغو شد و به لیست تطبیق‌ها بازگشت.`, 'info');
                    }).catch(err => console.error('Error deleting confirmed mapping:', err));
                }
            }
        });
    });

    // ۹. عملیات دسته‌ای تأیید همه یا لغو تأیید همه
    const btnBatchApprove = theadMatching.querySelector('.btn-batch-approve-all');
    if (btnBatchApprove) {
        btnBatchApprove.addEventListener('click', () => {
            if (!window.matchingResults || !window.matchingResults.matched_items) return;
            const selectBrand = document.getElementById('selectBrand');
            const brandId = selectBrand ? selectBrand.value : '';
            const itemsToSave = [];

            window.matchingResults.matched_items.forEach(item => {
                if (!item.is_approved) {
                    item.is_approved = true;
                    item.is_remembered = true;
                    if (brandId && item.model_id) {
                        itemsToSave.push({
                            supplier_name: item.extracted_name,
                            supplier_code: item.supplier_code || null,
                            model_id: item.model_id,
                            model_name: item.model_name,
                            selected_sizes: item.selected_sizes || null,
                            is_confirmed: true
                        });
                    }
                }
            });

            updateApprovedBadgeAndCounts();
            renderStage3CurrentTab(window.activeFilter || 'all');

            if (brandId && itemsToSave.length > 0) {
                fetch(getApiUrl(), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                    body: JSON.stringify({
                        action: 'batch_save_confirmed_mappings',
                        brand_id: brandId,
                        items: itemsToSave
                    })
                }).then(r => r.json()).then(res => {
                    showAlert(`تعداد ${itemsToSave.length} قلم با موفقیت تأیید نهایی شده و در حافظه سیستم ذخیره گردیدند.`, 'success');
                }).catch(err => console.error('Error batch saving confirmed mappings:', err));
            } else {
                showAlert('تمام اقلام با موفقیت تأیید نهایی شدند.', 'success');
            }
        });
    }

    const btnBatchUnapprove = theadMatching.querySelector('.btn-batch-unapprove-all');
    if (btnBatchUnapprove) {
        btnBatchUnapprove.addEventListener('click', () => {
            if (!window.matchingResults || !window.matchingResults.matched_items) return;
            if (!confirm('آیا از لغو تأیید تمام اقلام و بازگرداندن آنها به لیست اولیه اطمینان دارید؟')) return;
            const selectBrand = document.getElementById('selectBrand');
            const brandId = selectBrand ? selectBrand.value : '';

            window.matchingResults.matched_items.forEach(item => {
                if (item.is_approved) {
                    item.is_approved = false;
                    item.is_remembered = false;
                    if (brandId) {
                        fetch(getApiUrl(), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                            body: JSON.stringify({
                                action: 'delete_confirmed_mapping',
                                brand_id: brandId,
                                supplier_name: item.extracted_name,
                                supplier_code: item.supplier_code || null
                            })
                        }).catch(err => {});
                    }
                }
            });
            updateApprovedBadgeAndCounts();
            renderStage3CurrentTab(window.activeFilter || 'all');
            showAlert('تمام اقلام از حالت تأییدشده خارج شدند و به لیست تطبیق‌ها بازگشتند.', 'info');
        });
    }
}

// بروزرسانی شمارنده اقلام تأیید شده و در انتظار بررسی
function updateApprovedBadgeAndCounts() {
    if (!window.matchingResults || !window.matchingResults.matched_items) return;
    const approvedCount = window.matchingResults.matched_items.filter(i => !!i.is_approved).length;
    const pendingCount = window.matchingResults.matched_items.filter(i => !i.is_approved).length;
    const cApproved = document.getElementById('countTabApproved');
    if (cApproved) cApproved.textContent = approvedCount;
    const cMatched = document.getElementById('countTabMatched');
    if (cMatched) cMatched.textContent = pendingCount;
}

// ذخیره اتصال کد تامین‌کننده به مدل پاچین
function saveSupplierCodeBinding(code, modelId, modelName = '', onSuccess = null) {
    if (!code || !modelId) return;
    const selectBrand = document.getElementById('selectBrand');
    fetch(getApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
        body: JSON.stringify({
            action: 'save_supplier_code',
            code_data: {
                brand_id: selectBrand ? selectBrand.value : '',
                supplier_code: code,
                model_id: modelId,
                notes: 'اتصال هوشمند از ویزارد آپدیت قیمت'
            }
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            showAlert(`کد کارخانه ${code} با موفقیت به مدل «${modelName || modelId}» متصل گردید.`, 'success');
            if (onSuccess) onSuccess();
        } else {
            alert(res.error || 'خطا در ذخیره اتصال کد.');
        }
    })
    .catch(err => alert('خطا در ارتباط با سرور: ' + err.message));
}

// Event Listeners for Stage 3
document.addEventListener('DOMContentLoaded', function() {
    // سوئیچ تب‌های ۷ گانه در گام سوم
    document.querySelectorAll('#matchingTabs button').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('#matchingTabs button').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            window.activeFilter = this.dataset.filter;
            renderStage3CurrentTab(window.activeFilter);
        });
    });

    // Back to 2
    const btnBackTo2 = document.getElementById('btnBackTo2');
    if (btnBackTo2) {
        btnBackTo2.addEventListener('click', () => goToStage(2));
    }
});
