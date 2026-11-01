/**
 * Smart Price Updater - Word Corrections Dictionary JS
 * مدیریت کلاینت واژه‌نامه و تصحیح کلمات غلط PDF
 */

let modalWordCorrectionsBs = null;
window.wordCorrectionsList = [];

function populateWordCorrectionBrands(brands) {
    const sel = document.getElementById('selectCorrBrand');
    if (!sel) return;
    sel.innerHTML = '<option value="">عمومی (همه برندها)</option>';
    brands.forEach(b => {
        sel.innerHTML += `<option value="${b.id}">${escapeHtml(b.name)}</option>`;
    });
}

function openWordCorrectionsModal() {
    if (!modalWordCorrectionsBs) {
        const el = document.getElementById('modalWordCorrections');
        if (el) modalWordCorrectionsBs = new bootstrap.Modal(el);
    }
    if (modalWordCorrectionsBs) {
        modalWordCorrectionsBs.show();
        loadWordCorrections();
    }
}

function showWordCorrAlert(msg, type = 'danger') {
    const alertBox = document.getElementById('wordCorrAlert');
    if (!alertBox) return;
    alertBox.innerHTML = `
        <div class="alert alert-${type} alert-dismissible fade show py-2 small" role="alert">
            ${msg}
            <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
        </div>
    `;
}

function clearWordCorrAlert() {
    const alertBox = document.getElementById('wordCorrAlert');
    if (alertBox) alertBox.innerHTML = '';
}

function loadWordCorrections() {
    const tbody = document.getElementById('tbodyWordCorrections');
    if (tbody) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>در حال بارگذاری واژه‌نامه...</td></tr>';
    }

    fetch(`${getApiUrl()}?action=get_word_corrections`, {
        headers: { 'X-API-KEY': getApiKey() }
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            window.wordCorrectionsList = data.corrections || [];
            renderWordCorrectionsTable('');
        } else {
            showWordCorrAlert(data.error || 'خطا در دریافت قوانین واژه‌نامه.', 'danger');
        }
    })
    .catch(err => showWordCorrAlert('خطا در ارتباط با سرور: ' + err.message, 'danger'));
}

function renderWordCorrectionsTable(filter = '') {
    const tbody = document.getElementById('tbodyWordCorrections');
    const badgeCount = document.getElementById('countWordCorrections');
    if (!tbody) return;

    const list = window.wordCorrectionsList || [];
    const q = filter.trim().toLowerCase();
    const filtered = list.filter(item => {
        if (!q) return true;
        const w = String(item.wrong_word || '').toLowerCase();
        const c = String(item.correct_word || '').toLowerCase();
        const d = String(item.description || '').toLowerCase();
        return w.includes(q) || c.includes(q) || d.includes(q);
    });

    if (badgeCount) {
        badgeCount.textContent = `${filtered.length} قاعده از ${list.length}`;
    }

    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-muted py-4">هیچ قاعده‌ای یافت نشد.</td></tr>';
        return;
    }

    tbody.innerHTML = '';
    filtered.forEach((rule, idx) => {
        const tr = document.createElement('tr');
        tr.className = 'word-correction-row';

        let brandBadge = '<span class="badge bg-light text-dark border">عمومی</span>';
        if (rule.brand_id) {
            const bObj = (window.allBrandsList || []).find(b => b.id == rule.brand_id);
            const bName = bObj ? bObj.name : `برند #${rule.brand_id}`;
            brandBadge = `<span class="badge bg-primary">${escapeHtml(bName)}</span>`;
        }

        const typeBadge = rule.is_regex == 1 
            ? '<span class="badge bg-warning text-dark font-monospace">Regex</span>' 
            : '<span class="badge bg-secondary font-monospace">عادی</span>';

        tr.innerHTML = `
            <td>${idx + 1}</td>
            <td class="fw-bold text-danger font-monospace" dir="auto">${escapeHtml(rule.wrong_word)}</td>
            <td class="text-muted"><i class="bi bi-arrow-left text-primary"></i></td>
            <td class="fw-bold text-success font-monospace" dir="auto">${escapeHtml(rule.correct_word)}</td>
            <td>${brandBadge}</td>
            <td>${typeBadge}</td>
            <td class="small text-muted">${escapeHtml(rule.description || '-')}</td>
            <td>
                <button type="button" class="btn btn-outline-danger btn-xs btn-del-word-corr" data-id="${rule.id}" title="حذف این قاعده">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;
        tbody.appendChild(tr);
    });

    // Event listeners for delete
    tbody.querySelectorAll('.btn-del-word-corr').forEach(btn => {
        btn.addEventListener('click', function() {
            const ruleId = this.dataset.id;
            if (!confirm('آیا از حذف این قاعده تصحیح کلمه اطمینان دارید؟')) return;
            deleteWordCorrectionRule(ruleId);
        });
    });
}

function deleteWordCorrectionRule(id) {
    clearWordCorrAlert();
    fetch(getApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
        body: JSON.stringify({
            action: 'delete_word_correction',
            id: id
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            showWordCorrAlert('قاعده با موفقیت حذف شد.', 'success');
            loadWordCorrections();
        } else {
            showWordCorrAlert(res.error || 'خطا در حذف قاعده.', 'danger');
        }
    })
    .catch(err => showWordCorrAlert('خطا در ارتباط با سرور: ' + err.message, 'danger'));
}

document.addEventListener('DOMContentLoaded', function() {
    const modalEl = document.getElementById('modalWordCorrections');
    if (modalEl) {
        modalWordCorrectionsBs = new bootstrap.Modal(modalEl);
    }

    // Button to open modal from header
    const btnOpen = document.getElementById('btnOpenWordCorrections');
    if (btnOpen) {
        btnOpen.addEventListener('click', openWordCorrectionsModal);
    }

    // Search filter
    const searchInput = document.getElementById('searchWordCorr');
    if (searchInput) {
        searchInput.addEventListener('input', function() {
            renderWordCorrectionsTable(this.value);
        });
    }

    // Add form submit
    const formAdd = document.getElementById('formAddWordCorrection');
    if (formAdd) {
        formAdd.addEventListener('submit', function(e) {
            e.preventDefault();
            clearWordCorrAlert();

            const wrongWord = document.getElementById('inputWrongWord').value.trim();
            const correctWord = document.getElementById('inputCorrectWord').value.trim();
            const brandId = document.getElementById('selectCorrBrand').value;
            const isRegex = document.getElementById('checkCorrRegex').checked;
            const description = document.getElementById('inputCorrDesc').value.trim();

            if (!wrongWord || !correctWord) {
                showWordCorrAlert('کلمه اشتباه و کلمه صحیح الزامی هستند.', 'warning');
                return;
            }

            const btnSave = document.getElementById('btnSaveWordCorrection');
            if (btnSave) {
                btnSave.disabled = true;
                btnSave.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>در حال ثبت...';
            }

            fetch(getApiUrl(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                body: JSON.stringify({
                    action: 'save_word_correction',
                    correction: {
                        wrong_word: wrongWord,
                        correct_word: correctWord,
                        brand_id: brandId || null,
                        is_regex: isRegex ? 1 : 0,
                        description: description || null
                    }
                })
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    showWordCorrAlert('قاعده جدید با موفقیت به واژه‌نامه اضافه شد.', 'success');
                    document.getElementById('inputWrongWord').value = '';
                    document.getElementById('inputCorrectWord').value = '';
                    document.getElementById('inputCorrDesc').value = '';
                    document.getElementById('checkCorrRegex').checked = false;
                    loadWordCorrections();
                } else {
                    showWordCorrAlert(res.error || 'خطا در ثبت قاعده.', 'danger');
                }
            })
            .catch(err => showWordCorrAlert('خطای ارتباط با سرور: ' + err.message, 'danger'))
            .finally(() => {
                if (btnSave) {
                    btnSave.disabled = false;
                    btnSave.innerHTML = '<i class="bi bi-check-lg me-1"></i>ثبت قاعده';
                }
            });
        });
    }

    // فعال‌سازی پاپ‌اور راهنما برای گزینه Regex
    const helpEl = document.getElementById('btnRegexHelp');
    if (helpEl && typeof bootstrap !== 'undefined' && bootstrap.Popover) {
        new bootstrap.Popover(helpEl);
    }
});
