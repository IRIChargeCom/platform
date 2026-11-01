<?php include 'includes/header.php'; ?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">صدور و مدیریت فاکتور دستی</h1>
    <div class="btn-toolbar mb-2 mb-md-0 d-flex gap-2">
        <a href="purchase_order_wizard.php" class="btn btn-sm btn-success shadow-sm">
            <i class="bi bi-cart-plus"></i> رسید خرید هوشمند (V2)
        </a>
        <button type="button" class="btn btn-sm btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#createInvoiceModal">
            <i class="bi bi-plus-circle"></i> صدور فاکتور جدید
        </button>
    </div>
</div>

<!-- Invoice List Table -->
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>شماره سفارش</th>
                        <th>تاریخ</th>
                        <th>تعداد اقلام</th>
                        <th>مبلغ کل (تومان)</th>
                        <th>وضعیت</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody id="invoicesTableBody">
                    <tr><td colspan="6" class="text-center">در حال بارگذاری...</td></tr>
                </tbody>
            </table>
        </div>
        <nav>
            <ul class="pagination justify-content-center" id="pagination"></ul>
        </nav>
    </div>
</div>

<!-- Create Invoice Modal -->
<div class="modal fade" id="createInvoiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title">صدور پیش‌فاکتور جدید</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="invoiceForm">
                    <!-- Customer Info -->
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="form-label">نام مشتری (اختیاری)</label>
                            <input type="text" class="form-control" id="customerName" placeholder="مثلاً: علی رضایی">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">توضیحات</label>
                            <input type="text" class="form-control" id="invoiceDescription" placeholder="توضیحات فاکتور">
                        </div>
                    </div>

                    <hr>

                    <!-- Add Item Section -->
                    <h6 class="mb-3">افزودن کالا</h6>
                    <div class="card bg-light border-0 mb-3">
                        <div class="card-body">
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small">جستجوی محصول (SKU یا نام)</label>
                                    <div class="position-relative">
                                        <input type="text" class="form-control" id="productSearch" placeholder="نام یا کد محصول..." autocomplete="off">
                                        <select class="form-select position-absolute start-0 w-100 mt-1 d-none shadow" id="productSelect" style="z-index: 1050; border-top: none;"></select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small">تعداد</label>
                                    <input type="number" class="form-control" id="itemQty" value="1" min="1">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small">قیمت واحد (تومان)</label>
                                    <input type="text" class="form-control" id="itemPrice" placeholder="قیمت">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small">انبار</label>
                                    <select class="form-select" id="warehouseSelect">
                                        <!-- Options populated via JS -->
                                    </select>
                                </div>
                                <div class="col-md-6 d-flex align-items-end">
                                    <button type="button" class="btn btn-success w-100" id="btnAddItem">
                                        <i class="bi bi-plus"></i> افزودن به لیست
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Items Table -->
                    <div class="table-responsive mb-3" style="max-height: 250px; overflow-y: auto;">
                        <table class="table table-sm table-bordered">
                            <thead class="table-secondary sticky-top">
                                <tr>
                                    <th>محصول</th>
                                    <th>انبار</th>
                                    <th>تعداد</th>
                                    <th>قیمت واحد</th>
                                    <th>جمع</th>
                                    <th>حذف</th>
                                </tr>
                            </thead>
                            <tbody id="invoiceItemsBody">
                                <!-- Dynamic Items -->
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th colspan="4" class="text-end">جمع کل فاکتور:</th>
                                    <th colspan="2" id="totalInvoiceAmount">0</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-primary" id="btnSubmitInvoice">ثبت نهایی فاکتور</button>
            </div>
        </div>
    </div>
</div>

<script>
    // State
    let cartItems = [];
    let warehouses = [];
    let selectedProduct = null;
    let searchTimeout = null;

    // --- Initialization ---
    document.addEventListener('DOMContentLoaded', function() {
        loadInvoices();
        loadWarehouses();
        
        // Live Search Listener with Debounce
        document.getElementById('productSearch').addEventListener('input', function(e) {
            clearTimeout(searchTimeout);
            const query = e.target.value.trim();
            
            if (query.length < 3) {
                document.getElementById('productSelect').classList.add('d-none');
                return;
            }

            searchTimeout = setTimeout(() => {
                performLiveSearch(query);
            }, 400); // 400ms delay
        });

        // Hide dropdown when clicking outside
        document.addEventListener('click', function(e) {
            if (!e.target.closest('#productSearch') && !e.target.closest('#productSelect')) {
                document.getElementById('productSelect').classList.add('d-none');
            }
        });

        // Handle selection
        document.getElementById('productSelect').addEventListener('change', selectProduct);
        // Also handle click on option for better UX
        document.getElementById('productSelect').addEventListener('click', function(e) {
            if(e.target.tagName === 'OPTION') {
                selectProduct();
            }
        });

        document.getElementById('btnAddItem').addEventListener('click', addItemToCart);
        document.getElementById('btnSubmitInvoice').addEventListener('click', submitInvoice);
    });

    // --- Helper Functions ---
    function formatPrice(price) {
        return new Intl.NumberFormat('fa-IR').format(price);
    }

    // --- API Calls ---

    async function loadWarehouses() {
        try {
            const data = await api_get_js('/warehouses.php');
            warehouses = data;
            const select = document.getElementById('warehouseSelect');
            select.innerHTML = '';
            warehouses.forEach(w => {
                const opt = document.createElement('option');
                opt.value = w.id;
                opt.textContent = w.name + (w.is_linked_to_accounting ? '' : ' (مجازی)');
                select.appendChild(opt);
            });
        } catch (error) {
            console.error('Error loading warehouses:', error);
        }
    }

    async function loadInvoices(page = 1) {
        const tbody = document.getElementById('invoicesTableBody');
        tbody.innerHTML = '<tr><td colspan="6" class="text-center">در حال بارگذاری...</td></tr>';

        try {
            const response = await api_get_js(`/manual_invoices_list.php?page=${page}`);
            const { data, pagination } = response;

            tbody.innerHTML = '';
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center">هیچ فاکتوری یافت نشد.</td></tr>';
                return;
            }

            data.forEach(order => {
                let actionBtn = '';
                if (order.current_status === 'pending_approval') {
                    actionBtn = `<button class="btn btn-sm btn-success" onclick="approveInvoice('${order.id}')">تایید نهایی</button>`;
                } else if (order.current_status === 'processing') {
                    actionBtn = `<span class="badge bg-info">در حسابداری</span>`;
                } else {
                    actionBtn = `<span class="badge bg-secondary">تکمیل شده</span>`;
                }

                let statusBadge = '';
                switch(order.current_status) {
                    case 'pending_approval': statusBadge = '<span class="badge bg-warning text-dark">منتظر تایید</span>'; break;
                    case 'processing': statusBadge = '<span class="badge bg-info">ارسال به حسابداری</span>'; break;
                    case 'completed': statusBadge = '<span class="badge bg-success">تایید شده</span>'; break;
                    default: statusBadge = `<span class="badge bg-secondary">${order.current_status}</span>`;
                }

                const tr = `
                    <tr>
                        <td>${order.id}</td>
                        <td>${order.formatted_date}</td>
                        <td>${order.items_count}</td>
                        <td>${formatPrice(order.total_amount)}</td>
                        <td>${statusBadge}</td>
                        <td>${actionBtn}</td>
                    </tr>
                `;
                tbody.innerHTML += tr;
            });

            setupPagination(pagination);

        } catch (error) {
            console.error('Error loading invoices:', error);
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-danger">خطا در بارگذاری اطلاعات.</td></tr>';
        }
    }

    async function performLiveSearch(query) {
        const select = document.getElementById('productSelect');
        // Show loading state in placeholder or a small indicator
        // select.classList.remove('d-none'); // Optional: show empty list while loading? better wait for results.

        try {
            const data = await api_get_js(`/variants.php?search=${query}&limit=20`);
            
            select.innerHTML = '';
            if (data.length === 0) {
                select.classList.add('d-none');
                return;
            }

            // Populate options
            data.forEach(p => {
                const opt = document.createElement('option');
                opt.value = JSON.stringify(p);
                // Create a readable label
                const stockInfo = p.inventory ? JSON.parse(p.inventory).reduce((acc, curr) => acc + parseInt(curr.quantity), 0) : '؟';
                opt.textContent = `${p.full_name} | موجودی: ${stockInfo}`;
                select.appendChild(opt);
            });
            
            // Show the dropdown list
            select.classList.remove('d-none');
            // Make it look like a dropdown list by setting size
            select.setAttribute('size', Math.min(data.length, 10)); 

        } catch (error) {
            console.error('Search error:', error);
        }
    }

    function selectProduct() {
        const select = document.getElementById('productSelect');
        if (select.value && select.value !== '{}') {
            try {
                selectedProduct = JSON.parse(select.value);
                
                // Update Inputs
                document.getElementById('itemPrice').value = selectedProduct.base_selling_price;
                document.getElementById('productSearch').value = selectedProduct.full_name; // Put selected name in search box
                
                // Auto select warehouse
                if (selectedProduct.default_accounting_warehouse_id) {
                    document.getElementById('warehouseSelect').value = selectedProduct.default_accounting_warehouse_id;
                }
                
                // Hide dropdown after selection
                select.classList.add('d-none');
                
            } catch(e) { console.error(e); }
        }
    }

    function addItemToCart() {
        if (window.isAddingItem) return; // Prevent double-click
        if (!selectedProduct) return alert('لطفا یک محصول انتخاب کنید');
        
        window.isAddingItem = true;
        const btn = document.getElementById('btnAddItem');
        btn.disabled = true;
        
        const qty = parseInt(document.getElementById('itemQty').value);
        const price = parseInt(document.getElementById('itemPrice').value);
        const warehouseId = parseInt(document.getElementById('warehouseSelect').value);
        const warehouseName = document.getElementById('warehouseSelect').options[document.getElementById('warehouseSelect').selectedIndex].text;

        if (qty <= 0) {
            alert('تعداد نامعتبر است');
            window.isAddingItem = false;
            btn.disabled = false;
            return;
        }

        cartItems.push({
            sku: selectedProduct.sku,
            name: selectedProduct.full_name,
            quantity: qty,
            price: price,
            warehouse_id: warehouseId,
            warehouse_name: warehouseName,
            total: qty * price
        });

        renderCart();
        
        // Reset inputs
        document.getElementById('productSearch').value = '';
        document.getElementById('productSelect').classList.add('d-none');
        selectedProduct = null;
        
        // Re-enable button after 300ms
        setTimeout(() => {
            window.isAddingItem = false;
            btn.disabled = false;
        }, 300);
    }

    function renderCart() {
        const tbody = document.getElementById('invoiceItemsBody');
        tbody.innerHTML = '';
        let total = 0;

        cartItems.forEach((item, index) => {
            total += item.total;
            tbody.innerHTML += `
                <tr>
                    <td>${item.name}<br><small class="text-muted">${item.sku}</small></td>
                    <td>${item.warehouse_name}</td>
                    <td>${item.quantity}</td>
                    <td>${formatPrice(item.price)}</td>
                    <td>${formatPrice(item.total)}</td>
                    <td><button type="button" class="btn btn-sm btn-danger" onclick="removeCartItem(${index})"><i class="bi bi-trash"></i></button></td>
                </tr>
            `;
        });

        document.getElementById('totalInvoiceAmount').textContent = formatPrice(total) + ' تومان';
    }

    window.removeCartItem = function(index) {
        cartItems.splice(index, 1);
        renderCart();
    };

    async function submitInvoice() {
        if (cartItems.length === 0) return alert('سبد خرید خالی است');

        const btn = document.getElementById('btnSubmitInvoice');
        btn.disabled = true;
        btn.textContent = 'در حال ثبت...';

        const payload = {
            customer_name: document.getElementById('customerName').value,
            description: document.getElementById('invoiceDescription').value,
            items: cartItems.map(i => ({
                sku: i.sku,
                quantity: i.quantity,
                price: i.price,
                warehouse_id: i.warehouse_id
            }))
        };

        try {
            const data = await api_post_js('/create_invoice.php', payload);
            
            if (data.success) {
                let msg = 'فاکتور(ها) با موفقیت ثبت شد.\n';
                if (data.order_ids && Array.isArray(data.order_ids)) {
                    msg += 'شماره فاکتورها: ' + data.order_ids.join(' , ') + '\n';
                }
                msg += (data.details ? data.details.join('\n') : '');
                
                alert(msg);
                
                // Close modal and refresh
                const modal = bootstrap.Modal.getInstance(document.getElementById('createInvoiceModal'));
                modal.hide();
                cartItems = [];
                renderCart();
                loadInvoices();
            } else {
                alert('خطا: ' + data.message);
            }
        } catch (error) {
            alert('خطا در ارتباط با سرور: ' + error.message);
        } finally {
            btn.disabled = false;
            btn.textContent = 'ثبت نهایی فاکتور';
        }
    }

    window.approveInvoice = async function(orderId) {
        if (!confirm('آیا از تایید این فاکتور و کسر موجودی مطمئن هستید؟')) return;

        try {
            const data = await api_post_js('/manual_invoice_approve.php', { order_id: orderId });
            if (data.success) {
                alert(data.message);
                loadInvoices(); // Refresh list
            } else {
                alert('خطا: ' + data.error);
            }
        } catch (error) {
            alert('خطا در تایید فاکتور: ' + error.message);
        }
    };

    function setupPagination(pagination) {
        const nav = document.getElementById('pagination');
        nav.innerHTML = '';
        if (pagination.pages <= 1) return;

        for (let i = 1; i <= pagination.pages; i++) {
            nav.innerHTML += `
                <li class="page-item ${i === pagination.page ? 'active' : ''}">
                    <a class="page-link" href="#" onclick="loadInvoices(${i}); return false;">${i}</a>
                </li>
            `;
        }
    }
</script>

<?php include 'includes/footer.php'; ?>
