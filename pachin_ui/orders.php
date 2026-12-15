<?php
$page_title = "مدیریت سفارشات";
require_once 'includes/header.php';
require_once 'config.php';

// Access Control
$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
if (!pachin_has_effective_permission('orders_manage', [], $user_perms, $user_role_slug)) {
    echo '<div class="basalam-container" style="margin-top: 40px;"><div class="alert alert-danger">دسترسی غیرمجاز. شما مجوز مشاهده سفارشات را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}
?>

<div class="basalam-container">
    <div class="basalam-header">
        <div class="basalam-header-data" style="display: flex; justify-content: space-between; align-items: center;">
            <div style="text-align: right; flex: 1;">
                <h2 class="basalam-h" style="margin-bottom: 8px !important;" data-rbac-section="module_orders">مدیریت سفارشات</h2>
                <p class="basalam-p" style="text-align: right;">
                    لیست سفارشات دریافتی از ووکامرس و سایر کانال‌ها.
                </p>
            </div>
            <div>
                <a href="print_queue.php" class="btn btn-primary" style="font-family: inherit; font-size: 13px;">
                    <i class="bi bi-printer-fill"></i> صف چاپ فاکتورها (۵۷mm)
                </a>
            </div>
        </div>
    </div>

    <!-- Orders List -->
    <div class="basalam-setup-wizard">
        <div class="basalam-step" style="opacity: 1;">
            <h3 class="basalam-h" style="margin-bottom: 16px !important; text-align: right;">لیست سفارشات</h3>
            
            <div id="orders-container">
                <div class="loading-spinner" style="text-align: center; padding: 40px; font-family: PelakFA;">
                    <span class="spinner-border spinner-border-sm"></span>
                    در حال بارگذاری سفارشات...
                </div>
            </div>

            <!-- Pagination -->
            <div class="basalam-pagination" id="pagination-container"></div>
        </div>
    </div>
</div>

<!-- Order Details Modal -->
<div id="order-details-modal" class="basalam-modal" style="display: none;">
    <div class="basalam-modal-content" style="max-width: 800px;">
        <div class="basalam-modal-header" style="display:flex; justify-content:space-between; align-items:center; padding:15px; border-bottom:1px solid #eee;">
            <h3 class="basalam-h" style="margin:0; font-size:18px;">جزئیات سفارش <span id="modal-order-id"></span></h3>
            <button class="basalam-modal-close" style="background:none; border:none; font-size:24px; cursor:pointer;">&times;</button>
        </div>
        <div class="basalam-modal-body" style="padding:20px;">
            <div id="modal-loading" style="text-align:center;">
                <span class="spinner-border spinner-border-sm"></span> در حال دریافت اطلاعات...
            </div>
            <div id="modal-content" style="display:none;">
                <table class="table table-bordered" style="width:100%; font-family: PelakFA;" dir="rtl">
                    <thead>
                        <tr style="background:#f9f9f9;">
                            <th style="text-align:right">SKU</th>
                            <th style="text-align:center">تعداد</th>
                            <th style="text-align:left">قیمت واحد</th>
                            <th style="text-align:left">جمع کل</th>
                        </tr>
                    </thead>
                    <tbody id="modal-items-body">
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<style>
    /* Custom Styles inheriting from Basalam theme */
    .orders-table {
        width: 100%;
        border-collapse: collapse;
        font-family: PelakFA;
        font-size: 14px;
        direction: rtl; /* راست‌چین کردن جدول */
    }
    .orders-table th {
        background: #f4f6f8;
        padding: 12px 15px;
        text-align: right;
        font-weight: 600;
        color: #555;
        border-bottom: 2px solid #e0e0e0;
    }
    .orders-table td {
        padding: 12px 15px;
        border-bottom: 1px solid #eee;
        color: #333;
        text-align: right;
    }
    .orders-table tr:hover {
        background-color: #f9f9f9;
    }
    .status-badge {
        padding: 4px 8px;
        border-radius: 4px;
        font-size: 12px;
        font-weight: 600;
        display: inline-block;
    }
    .status-processing { background: #e3f2fd; color: #0d47a1; }
    .status-completed { background: #e8f5e9; color: #1b5e20; }
    .status-failed { background: #ffebee; color: #b71c1c; }
    .status-cancelled { background: #e0e0e0; color: #616161; }
    .status-pending { background: #fff8e1; color: #f57f17; }
    .status-on-hold { background: #fff3e0; color: #e65100; }
    
    .btn-details {
        background: #fff;
        border: 1px solid #0073aa;
        color: #0073aa;
        padding: 5px 10px;
        border-radius: 4px;
        cursor: pointer;
        transition: all 0.2s;
        font-family: inherit;
    }
    .btn-details:hover {
        background: #0073aa;
        color: #fff;
    }

    /* Modal Styles */
    .basalam-modal {
        position: fixed;
        top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(0,0,0,0.5);
        z-index: 1000;
        display: flex;
        align-items: center;
        justify-content: center;
        direction: rtl;
    }
    .basalam-modal-content {
        background: #fff;
        border-radius: 8px;
        width: 90%;
        box-shadow: 0 4px 20px rgba(0,0,0,0.2);
        animation: slideDown 0.3s ease;
    }
    @keyframes slideDown {
        from { transform: translateY(-50px); opacity: 0; }
        to { transform: translateY(0); opacity: 1; }
    }
</style>

<script>
(function() {
    const initOrdersPage = function() {
        const container = document.getElementById('orders-container');
        const paginationContainer = document.getElementById('pagination-container');
        const modal = document.getElementById('order-details-modal');
        const modalContent = document.getElementById('modal-content');
        const modalLoading = document.getElementById('modal-loading');
        const modalItemsBody = document.getElementById('modal-items-body');
        
        // Guard clause
        if (!container) return;

        // --- Close Modal Logic ---
        const closeBtn = document.querySelector('.basalam-modal-close');
        if(closeBtn) closeBtn.onclick = () => modal.style.display = 'none';
        
        window.onclick = (e) => {
            if(e.target === modal) modal.style.display = 'none';
        };

        // --- Load Orders ---
        window.loadOrders = function(page = 1) {
            container.innerHTML = '<div class="loading-spinner" style="text-align: center; padding: 40px;"><span class="spinner-border spinner-border-sm"></span> در حال بارگذاری...</div>';
            
            // Add timestamp to prevent caching
            api_get_js(`/orders.php?page=${page}&limit=10&_t=${Date.now()}`)
                .then(response => {
                    renderOrders(response.data);
                    renderPagination(response.pagination);
                })
                .catch(err => {
                    container.innerHTML = `<div class="alert alert-danger">خطا در دریافت سفارشات: ${err.message}</div>`;
                });
        };

        function renderOrders(orders) {
            if (orders.length === 0) {
                container.innerHTML = '<div class="alert alert-info text-center">هیچ سفارشی یافت نشد.</div>';
                return;
            }

            let html = `
                <div class="card shadow-sm border-0">
                    <div class="card-body p-0">
                        <table class="table table-striped table-hover mb-0 table-responsive-card">
                            <thead class="table-light">
                                <tr>
                                    <th>شناسه سفارش</th>
                                    <th>کانال</th>
                                    <th>نام مشتری</th>
                                    <th>کد پیگیری خارجی</th>
                                    <th>تاریخ ثبت</th>
                                    <th>مبلغ کل</th>
                                    <th>وضعیت</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody>
            `;

            orders.forEach(order => {
                const dateDisplay = order.formatted_date || order.order_date;
                const amount = new Intl.NumberFormat('fa-IR').format(order.total_amount);
                const channelName = order.channel_id == 1 ? 'ووکامرس' : (order.channel_id == 2 ? 'باسلام' : 'سایر');
                const buyerName = order.snapp_buyer_name || '-';
                const trackingNum = order.snapp_order_number || '-';
                const statusLabel = getStatusLabel(order.current_status);
                
                let badgeClass = 'bg-secondary';
                if(order.current_status.includes('completed')) badgeClass = 'bg-success';
                else if(order.current_status.includes('processing')) badgeClass = 'bg-primary';
                else if(order.current_status.includes('cancelled') || order.current_status.includes('failed')) badgeClass = 'bg-danger';
                else if(order.current_status.includes('pending') || order.current_status.includes('on-hold')) badgeClass = 'bg-warning text-dark';

                html += `
                    <tr>
                        <td data-label="شناسه سفارش"><span class="badge bg-light text-dark border">${order.id}</span></td>
                        <td data-label="کانال">${channelName}</td>
                        <td data-label="نام مشتری">${buyerName}</td>
                        <td data-label="کد پیگیری خارجی"><code>${trackingNum}</code></td>
                        <td data-label="تاریخ ثبت" dir="ltr" class="text-end">${dateDisplay}</td>
                        <td data-label="مبلغ کل" class="fw-bold text-success">${amount} تومان</td>
                        <td data-label="وضعیت"><span class="badge ${badgeClass}">${statusLabel}</span></td>
                        <td data-label="عملیات">
                            <button class="btn btn-sm btn-outline-primary w-100" onclick="window.openDetails('${order.id}')">
                                <i class="bi bi-eye"></i> جزئیات
                            </button>
                        </td>
                    </tr>
                `;
            });

            html += '</tbody></table></div></div>';
            container.innerHTML = html;
        }

        function renderPagination(pagination) {
            let html = '';
            if (pagination.total_pages > 1) {
                if (pagination.current_page > 1) {
                    html += `<a class="basalam-page-link" onclick="window.loadOrders(${pagination.current_page - 1})">قبلی</a>`;
                }
                
                for (let i = 1; i <= pagination.total_pages; i++) {
                    if (i === pagination.current_page) {
                        html += `<span class="basalam-page-link basalam-active">${i}</span>`;
                    } else {
                        if(i === 1 || i === pagination.total_pages || (i >= pagination.current_page - 1 && i <= pagination.current_page + 1)) {
                            html += `<a class="basalam-page-link" onclick="window.loadOrders(${i})">${i}</a>`;
                        } else if(i === pagination.current_page - 2 || i === pagination.current_page + 2) {
                            html += `<span>...</span>`;
                        }
                    }
                }

                if (pagination.current_page < pagination.total_pages) {
                    html += `<a class="basalam-page-link" onclick="window.loadOrders(${pagination.current_page + 1})">بعدی</a>`;
                }
            }
            paginationContainer.innerHTML = html;
        }

        function getStatusLabel(status) {
            const cleanStatus = status ? status.replace('wc-', '') : '';
            const map = {
                'processing': 'در حال پردازش',
                'completed': 'تکمیل شده',
                'failed': 'ناموفق',
                'pending': 'در انتظار پرداخت',
                'on-hold': 'در انتظار بررسی',
                'cancelled': 'لغو شده',
                'refunded': 'مسترد شده',
                'pending-payment': 'در انتظار پرداخت'
            };
            return map[cleanStatus] || cleanStatus;
        }

        // Expose function to global scope for onclick
        window.openDetails = function(orderId) {
            modal.style.display = 'flex';
            document.getElementById('modal-order-id').innerText = orderId;
            modalLoading.style.display = 'block';
            modalContent.style.display = 'none';

            api_get_js(`/order_items.php?order_id=${orderId}`)
                .then(items => {
                    let html = '';
                    items.forEach(item => {
                        const total = new Intl.NumberFormat('fa-IR').format(item.quantity * item.price_per_item);
                        const price = new Intl.NumberFormat('fa-IR').format(item.price_per_item);
                        html += `
                            <tr>
                                <td style="text-align:right">${item.sku}</td>
                                <td style="text-align:center">${item.quantity}</td>
                                <td style="text-align:left">${price} تومان</td>
                                <td style="text-align:left">${total} تومان</td>
                            </tr>
                        `;
                    });
                    modalItemsBody.innerHTML = html;
                    modalLoading.style.display = 'none';
                    modalContent.style.display = 'block';
                })
                .catch(err => {
                    modalLoading.innerHTML = `<div class="text-danger">خطا: ${err.message}</div>`;
                });
        };

        // Initial Load
        window.loadOrders();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initOrdersPage);
    } else {
        initOrdersPage();
    }
})();
</script>

<?php
require_once 'includes/footer.php';
?>