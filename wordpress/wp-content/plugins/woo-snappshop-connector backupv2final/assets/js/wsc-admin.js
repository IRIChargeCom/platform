// File: assets/js/wsc-admin.js
jQuery(document).ready(function($) {
    const nonce = wsc_ajax.nonce;
    const ajaxUrl = wsc_ajax.ajax_url;

    function getSelectedVendorId() {
        const $sel = $('#wsc-manual-vendor-select');
        return $sel.length ? (parseInt($sel.val(), 10) || 0) : 0;
    }

    // تابع کمکی برای استخراج خطاها از پاسخ
    function getErrorsFromResponse(response, maxErrors = 5) {
        let errors = [];
        if (response && response.data && response.data.details) {
            let details = response.data.details;
            for (let pid in details) {
                if (details.hasOwnProperty(pid)) {
                    let items = details[pid];
                    for (let i = 0; i < items.length; i++) {
                        if (items[i].status === 'failed') {
                            let sku = items[i].sku || 'نامشخص';
                            let errMsg = items[i].error_message || 'خطای نامشخص';
                            errors.push('SKU: ' + sku + ' -> ' + errMsg);
                            if (errors.length >= maxErrors) {
                                return errors;
                            }
                        }
                    }
                }
            }
        }
        return errors;
    }

    // ========== همگام‌سازی تکی ==========
    $('.wsc-sync-single').on('click', function(e) {
        e.preventDefault();
        const $btn = $(this);
        const productId = $btn.data('product-id');
        const vendorId = $btn.data('vendor-id') || getSelectedVendorId();
        if (!productId) return;

        $btn.prop('disabled', true).text('در حال همگام‌سازی...');

        $.post(ajaxUrl, {
            action: 'wsc_sync_single',
            product_id: productId,
            vendor_account_id: vendorId,
            nonce: nonce
        }, function(response) {
            if (typeof response === 'string') {
                try {
                    response = JSON.parse(response);
                } catch (e) {
                    alert('خطای نامشخص در پاسخ سرور');
                    return;
                }
            }
            if (response && response.success) {
                alert(response?.data?.message || 'عملیات با موفقیت انجام شد');
                location.reload();
            } else {
                alert('خطا: ' + (response?.data?.message || 'خطای سرور'));
            }
        }).fail(function() {
            alert('خطا در ارتباط با سرور');
        }).always(function() {
            $btn.prop('disabled', false).text('همگام‌سازی');
        });
    });

    // ========== فعال/غیرفعال کردن محصول روی هر پنل (Active-only) ==========
    $(document).on('click', '.wsc-toggle-active-btn', function(e) {
        e.preventDefault();
        const $btn = $(this);
        const snappId = $btn.data('snapp-id');
        const vendorId = parseInt($btn.data('vendor-id'), 10) || 1;
        const nextActive = parseInt($btn.data('next-active'), 10) === 1 ? 1 : 0;
        if (!snappId) return;

        const origText = $btn.text();
        $btn.prop('disabled', true).text('...');
        $.post(ajaxUrl, {
            action: 'wsc_toggle_product_active',
            nonce: nonce,
            snapp_id: snappId,
            vendor_account_id: vendorId,
            active: nextActive
        }, function(response) {
            if (response && response.success) {
                location.reload();
            } else {
                alert('خطا: ' + (response?.data?.message || 'خطا در تغییر وضعیت'));
                $btn.prop('disabled', false).text(origText);
            }
        }).fail(function() {
            alert('خطا در ارتباط با سرور');
            $btn.prop('disabled', false).text(origText);
        });
    });

    // ========== Bulk Actions (یک handler واحد) ==========
    $('#doaction, #doaction2').on('click', function(e) {
        const $form = $(this).closest('form');
        const action = $form.find('select[name="action"]').val() || $form.find('select[name="action2"]').val();
        
        if (action === 'sync_selected') {
            e.preventDefault();
            const productIds = [];
            $('input[name="product_ids[]"]:checked').each(function() {
                productIds.push($(this).val());
            });
            if (productIds.length === 0) {
                alert('لطفاً حداقل یک محصول را انتخاب کنید.');
                return;
            }
            if (confirm('آیا از همگام‌سازی ' + productIds.length + ' محصول اطمینان دارید؟')) {
                const $btn = $(this);
                $btn.prop('disabled', true).text('در حال همگام‌سازی...');
                $.post(ajaxUrl, {
                    action: 'wsc_sync_batch',
                    product_ids: productIds,
                    vendor_account_id: getSelectedVendorId(),
                    nonce: nonce
                }, function(response) {
                    if (typeof response === 'string') {
                        try {
                            response = JSON.parse(response);
                        } catch (e) {
                            alert('خطای نامشخص در پاسخ سرور');
                            return;
                        }
                    }
                    if (response) {
                        var msg = response.data?.message || response.message || '';
                        if (!msg) {
                            msg = response.success ? 'عملیات با موفقیت انجام شد' : 'عملیات با خطا مواجه شد';
                        }
                        var errors = getErrorsFromResponse(response, 5);
                        if (errors.length > 0) {
                            msg += '\n\nبرخی از خطاها (حداکثر ۵ مورد):\n' + errors.join('\n');
                        }
                        alert(msg);
                        location.reload();
                    } else {
                        alert('خطا: پاسخ نامعتبر از سرور دریافت شد.');
                    }
                }).fail(function(xhr, textStatus, errorThrown) {
                    var errMsg = 'خطا در ارتباط با سرور';
                    if (xhr.status) {
                        errMsg += ' (کد: ' + xhr.status + ')';
                    }
                    if (errorThrown) {
                        errMsg += ' - ' + errorThrown;
                    }
                    alert(errMsg);
                }).always(function() {
                    $btn.prop('disabled', false).text('اعمال');
                });
            }
        } else if (action === 'live_check_selected') {
            e.preventDefault();
            const productIds = [];
            $('input[name="product_ids[]"]:checked').each(function() {
                productIds.push($(this).val());
            });
            if (productIds.length === 0) {
                alert('لطفاً حداقل یک محصول را انتخاب کنید.');
                return;
            }
            if (confirm('آیا از بررسی و بروزرسانی لایو ' + productIds.length + ' محصول اطمینان دارید؟')) {
                const $btn = $(this);
                $btn.prop('disabled', true).text('در حال بررسی لایو...');
                $.post(ajaxUrl, {
                    action: 'wsc_live_check_batch',
                    product_ids: productIds,
                    vendor_account_id: getSelectedVendorId(),
                    nonce: nonce
                }, function(response) {
                    if (typeof response === 'string') {
                        try {
                            response = JSON.parse(response);
                        } catch (e) {
                            alert('خطای نامشخص در پاسخ سرور');
                            return;
                        }
                    }
                    if (response && response.success) {
                        alert(response?.data?.message || 'عملیات با موفقیت انجام شد');
                        location.reload();
                    } else {
                        alert('خطا: ' + (response?.data?.message || 'خطای سرور'));
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                }).always(function() {
                    $btn.prop('disabled', false).text('اعمال');
                });
            }
        } else if (action === 'activate_selected' || action === 'deactivate_selected') {
            e.preventDefault();
            const productIds = [];
            $('input[name="product_ids[]"]:checked').each(function() {
                productIds.push($(this).val());
            });
            if (productIds.length === 0) {
                alert('لطفاً حداقل یک محصول را انتخاب کنید.');
                return;
            }
            const activeFlag = (action === 'activate_selected') ? 1 : 0;
            const confirmMsg = activeFlag
                ? 'آیا از فعال‌سازی ' + productIds.length + ' محصول در اسنپ اطمینان دارید؟'
                : 'آیا از غیرفعال‌سازی ' + productIds.length + ' محصول در اسنپ اطمینان دارید؟';
            if (confirm(confirmMsg)) {
                const $btn = $(this);
                $btn.prop('disabled', true).text('در حال اجرا...');
                $.post(ajaxUrl, {
                    action: 'wsc_toggle_product_active',
                    product_ids: productIds,
                    vendor_account_id: getSelectedVendorId(),
                    active: activeFlag,
                    nonce: nonce
                }, function(response) {
                    if (response && response.success) {
                        alert(response?.data?.message || 'عملیات با موفقیت انجام شد');
                        location.reload();
                    } else {
                        alert('خطا: ' + (response?.data?.message || 'خطای سرور'));
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                }).always(function() {
                    $btn.prop('disabled', false).text('اعمال');
                });
            }
        } else if (action === 'delete') {
            e.preventDefault();
            const logIds = [];
            $('input[name="log_ids[]"]:checked').each(function() {
                logIds.push($(this).val());
            });
            if (logIds.length === 0) {
                alert('لطفاً حداقل یک لاگ را انتخاب کنید.');
                return;
            }
            if (confirm('آیا از حذف ' + logIds.length + ' لاگ اطمینان دارید؟')) {
                const $btn = $(this);
                $btn.prop('disabled', true).text('در حال حذف...');
                $.post(ajaxUrl, {
                    action: 'wsc_delete_logs',
                    log_ids: logIds,
                    nonce: nonce
                }, function(response) {
                    if (response.success) {
                        alert(response.data.message);
                        location.reload();
                    } else {
                        alert('خطا: ' + response.data.message);
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                }).always(function() {
                    $btn.prop('disabled', false).text('اعمال');
                });
            }
        }
    });    // Sync All Mapped Products Logic
    $('#wsc-sync-all-btn').on('click', function() {
        if (!confirm('آیا مطمئن هستید که می‌خواهید همه محصولات مپ شده را همگام‌سازی کنید؟ این عملیات ممکن است زمان‌بر باشد.')) {
            return;
        }

        var $btn = $(this);
        var $progress = $('#wsc-sync-all-progress');
        var $progressText = $progress.find('.text');

        $btn.prop('disabled', true);
        $progress.show();
        $progressText.text('در حال دریافت لیست محصولات...');

        $.post(ajaxUrl, {
            action: 'wsc_get_all_mapped_products',
            vendor_account_id: getSelectedVendorId(),
            nonce: nonce
        }, function(response) {
            if (typeof response === 'string') {
                try {
                    response = JSON.parse(response);
                } catch (e) {
                    alert('خطای نامشخص در پاسخ سرور هنگام دریافت لیست');
                    resetSyncAll();
                    return;
                }
            }

            if (response && response.success && response.data.product_ids) {
                var productIds = response.data.product_ids;
                var total = productIds.length;
                var chunkSize = 50;
                var currentIndex = 0;
                var successCount = 0;
                var failCount = 0;
                var errorList = [];

                $progressText.text('0 / ' + total);

                function syncNextChunk() {
                    if (currentIndex >= total) {
                        var msg = 'عملیات به پایان رسید.\nموفق: ' + successCount + '\nناموفق: ' + failCount;
                        if (errorList.length > 0) {
                            msg += '\n\nبرخی از خطاها (حداکثر ۵ مورد):\n' + errorList.slice(0, 5).join('\n');
                        }
                        alert(msg);
                        location.reload();
                        return;
                    }

                    var chunk = productIds.slice(currentIndex, currentIndex + chunkSize);
                    
                    $.post(ajaxUrl, {
                        action: 'wsc_sync_batch',
                        product_ids: chunk,
                        vendor_account_id: getSelectedVendorId(),
                        nonce: nonce
                    }, function(chunkResponse) {
                        if (typeof chunkResponse === 'string') {
                            try { chunkResponse = JSON.parse(chunkResponse); } catch (e) {}
                        }
                        
                        currentIndex += chunk.length;
                        
                        if (chunkResponse) {
                            var hasStats = chunkResponse.data && chunkResponse.data.stats;
                            var sCount = hasStats ? parseInt(chunkResponse.data.stats.success) : (chunkResponse.success ? chunk.length : 0);
                            var fCount = hasStats ? parseInt(chunkResponse.data.stats.failed) : (chunkResponse.success ? 0 : chunk.length);
                            
                            successCount += sCount;
                            failCount += fCount;
                            
                            // استخراج خطاهای خاص هر محصول
                            if (errorList.length < 5) {
                                var newErrors = getErrorsFromResponse(chunkResponse, 5 - errorList.length);
                                if (newErrors && newErrors.length > 0) {
                                    errorList = errorList.concat(newErrors);
                                }
                            }
                            
                            // اگر خطا داشتیم و هنوز ظرفیت لیست خطاها پر نشده، خطای عمومی پیام را هم ثبت کن
                            if (!chunkResponse.success && errorList.length < 5) {
                                var genMsg = chunkResponse.data?.message || chunkResponse.message;
                                if (genMsg) {
                                    errorList.push('خطای عمومی بسته: ' + genMsg);
                                }
                            }
                        } else {
                            failCount += chunk.length;
                            if (errorList.length < 5) {
                                errorList.push('خطای سرور: پاسخ نامعتبر دریافت شد.');
                            }
                        }

                        $progressText.text(Math.min(currentIndex, total) + ' / ' + total);
                        
                        // وقفه کوتاه بین درخواست‌ها
                        setTimeout(syncNextChunk, 1000);
                        
                    }).fail(function(xhr, textStatus, errorThrown) {
                        failCount += chunk.length;
                        currentIndex += chunk.length;
                        $progressText.text(Math.min(currentIndex, total) + ' / ' + total);
                        if (errorList.length < 5) {
                            var errMsg = 'خطای ارتباط با سرور';
                            if (xhr.status) {
                                errMsg += ' (کد: ' + xhr.status + ')';
                            }
                            if (errorThrown) {
                                errMsg += ' - ' + errorThrown;
                            }
                            errorList.push(errMsg);
                        }
                        setTimeout(syncNextChunk, 1000);
                    });
                }

                syncNextChunk();

            } else {
                alert('خطا: ' + (response?.data?.message || 'محصولی یافت نشد.'));
                resetSyncAll();
            }
        }).fail(function() {
            alert('خطا در ارتباط با سرور هنگام دریافت لیست');
            resetSyncAll();
        });

        function resetSyncAll() {
            $btn.prop('disabled', false);
            $progress.hide();
        }
    });

    // ========== بررسی و بروزرسانی لایو تکی ==========
    $(document).on('click', '.wsc-live-check-single', function(e) {
        e.preventDefault();
        const $btn = $(this);
        const productId = $btn.data('product-id');
        const vendorId = $btn.data('vendor-id') || getSelectedVendorId();
        if (!productId) return;

        $btn.prop('disabled', true).text('در حال بررسی...');

        $.post(ajaxUrl, {
            action: 'wsc_live_check_single',
            product_id: productId,
            vendor_account_id: vendorId,
            nonce: nonce
        }, function(response) {
            if (typeof response === 'string') {
                try {
                    response = JSON.parse(response);
                } catch (e) {
                    alert('خطای نامشخص در پاسخ سرور');
                    return;
                }
            }
            if (response && response.success) {
                alert(response?.data?.message || 'عملیات با موفقیت انجام شد');
                location.reload();
            } else {
                alert('خطا: ' + (response?.data?.message || 'خطای سرور'));
            }
        }).fail(function() {
            alert('خطا در ارتباط با سرور');
        }).always(function() {
            $btn.prop('disabled', false).text('بررسی لایو اسنپ');
        });
    });

    // ========== بررسی و بروزرسانی لایو همه محصولات ==========
    $('#wsc-live-check-all-btn').on('click', function() {
        if (!confirm('آیا مطمئن هستید که می‌خواهید همه محصولات مپ شده را بررسی لایو کنید؟ این عملیات ممکن است زمان‌بر باشد.')) {
            return;
        }

        var $btn = $(this);
        var $progress = $('#wsc-sync-all-progress');
        var $progressText = $progress.find('.text');

        $btn.prop('disabled', true);
        $progress.show();
        $progressText.text('در حال دریافت لیست محصولات...');

        $.post(ajaxUrl, {
            action: 'wsc_get_all_mapped_products',
            vendor_account_id: getSelectedVendorId(),
            nonce: nonce
        }, function(response) {
            if (typeof response === 'string') {
                try {
                    response = JSON.parse(response);
                } catch (e) {
                    alert('خطای نامشخص در پاسخ سرور هنگام دریافت لیست');
                    resetLiveCheckAll();
                    return;
                }
            }

            if (response && response.success && response.data.product_ids) {
                var productIds = response.data.product_ids;
                var total = productIds.length;
                var chunkSize = 20; // Chunk size smaller for live check because of API calls
                var currentIndex = 0;
                var successCount = 0;
                var failCount = 0;

                $progressText.text('0 / ' + total);

                function liveCheckNextChunk() {
                    if (currentIndex >= total) {
                        alert('عملیات بررسی لایو به پایان رسید.\nموفق: ' + successCount + '\nناموفق: ' + failCount);
                        location.reload();
                        return;
                    }

                    var chunk = productIds.slice(currentIndex, currentIndex + chunkSize);
                    
                    $.post(ajaxUrl, {
                        action: 'wsc_live_check_batch',
                        product_ids: chunk,
                        vendor_account_id: getSelectedVendorId(),
                        nonce: nonce
                    }, function(chunkResponse) {
                        if (typeof chunkResponse === 'string') {
                            try { chunkResponse = JSON.parse(chunkResponse); } catch (e) {}
                        }
                        
                        currentIndex += chunk.length;
                        
                        if (chunkResponse) {
                            var hasStats = chunkResponse.data && chunkResponse.data.stats;
                            var sCount = hasStats ? parseInt(chunkResponse.data.stats.success) : (chunkResponse.success ? chunk.length : 0);
                            var fCount = hasStats ? parseInt(chunkResponse.data.stats.failed) : (chunkResponse.success ? 0 : chunk.length);
                            successCount += sCount;
                            failCount += fCount;
                        } else {
                            failCount += chunk.length;
                        }

                        $progressText.text(Math.min(currentIndex, total) + ' / ' + total);
                        
                        setTimeout(liveCheckNextChunk, 1000);
                        
                    }).fail(function(xhr, textStatus, errorThrown) {
                        failCount += chunk.length;
                        currentIndex += chunk.length;
                        $progressText.text(Math.min(currentIndex, total) + ' / ' + total);
                        setTimeout(liveCheckNextChunk, 1000);
                    });
                }

                liveCheckNextChunk();

            } else {
                alert('خطا: ' + (response?.data?.message || 'محصولی یافت نشد.'));
                resetLiveCheckAll();
            }
        }).fail(function() {
            alert('خطا در ارتباط با سرور هنگام دریافت لیست');
            resetLiveCheckAll();
        });

        function resetLiveCheckAll() {
            $btn.prop('disabled', false);
            $progress.hide();
        }
    });

    // ========== همگام‌سازی محصولات دارای مغایرت ==========
    $('#wsc-sync-mismatch-btn').on('click', function() {
        if (!confirm('آیا مطمئن هستید که می‌خواهید همه محصولات دارای مغایرت را همگام‌سازی کنید؟')) {
            return;
        }

        var $btn = $(this);
        var $progress = $('#wsc-sync-all-progress');
        var $progressText = $progress.find('.text');

        $btn.prop('disabled', true);
        $progress.show();
        $progressText.text('در حال دریافت لیست محصولات دارای مغایرت...');

        $.post(ajaxUrl, {
            action: 'wsc_get_all_mismatched_products',
            vendor_account_id: getSelectedVendorId(),
            nonce: nonce
        }, function(response) {
            if (typeof response === 'string') {
                try {
                    response = JSON.parse(response);
                } catch (e) {
                    alert('خطای نامشخص در پاسخ سرور هنگام دریافت لیست');
                    resetSyncMismatch();
                    return;
                }
            }

            if (response && response.success && response.data.product_ids) {
                var productIds = response.data.product_ids;
                var total = productIds.length;
                var chunkSize = 50;
                var currentIndex = 0;
                var successCount = 0;
                var failCount = 0;
                var errorList = [];

                $progressText.text('0 / ' + total);

                function syncNextMismatchChunk() {
                    if (currentIndex >= total) {
                        var msg = 'همگام‌سازی محصولات دارای مغایرت به پایان رسید.\nموفق: ' + successCount + '\nناموفق: ' + failCount;
                        if (errorList.length > 0) {
                            msg += '\n\nبرخی از خطاها (حداکثر ۵ مورد):\n' + errorList.slice(0, 5).join('\n');
                        }
                        alert(msg);
                        location.reload();
                        return;
                    }

                    var chunk = productIds.slice(currentIndex, currentIndex + chunkSize);
                    
                    $.post(ajaxUrl, {
                        action: 'wsc_sync_batch',
                        product_ids: chunk,
                        vendor_account_id: getSelectedVendorId(),
                        nonce: nonce
                    }, function(chunkResponse) {
                        if (typeof chunkResponse === 'string') {
                            try { chunkResponse = JSON.parse(chunkResponse); } catch (e) {}
                        }
                        
                        currentIndex += chunk.length;
                        
                        if (chunkResponse) {
                            var hasStats = chunkResponse.data && chunkResponse.data.stats;
                            var sCount = hasStats ? parseInt(chunkResponse.data.stats.success) : (chunkResponse.success ? chunk.length : 0);
                            var fCount = hasStats ? parseInt(chunkResponse.data.stats.failed) : (chunkResponse.success ? 0 : chunk.length);
                            
                            successCount += sCount;
                            failCount += fCount;
                            
                            // استخراج خطاهای خاص هر محصول
                            if (errorList.length < 5) {
                                var newErrors = getErrorsFromResponse(chunkResponse, 5 - errorList.length);
                                if (newErrors && newErrors.length > 0) {
                                    errorList = errorList.concat(newErrors);
                                }
                            }
                            
                            // اگر خطا داشتیم و هنوز ظرفیت لیست خطاها پر نشده، خطای عمومی پیام را هم ثبت کن
                            if (!chunkResponse.success && errorList.length < 5) {
                                var genMsg = chunkResponse.data?.message || chunkResponse.message;
                                if (genMsg) {
                                    errorList.push('خطای عمومی بسته: ' + genMsg);
                                }
                            }
                        } else {
                            failCount += chunk.length;
                            if (errorList.length < 5) {
                                errorList.push('خطای سرور: پاسخ نامعتبر دریافت شد.');
                            }
                        }

                        $progressText.text(Math.min(currentIndex, total) + ' / ' + total);
                        
                        setTimeout(syncNextMismatchChunk, 1000);
                        
                    }).fail(function(xhr, textStatus, errorThrown) {
                        failCount += chunk.length;
                        currentIndex += chunk.length;
                        $progressText.text(Math.min(currentIndex, total) + ' / ' + total);
                        if (errorList.length < 5) {
                            var errMsg = 'خطای ارتباط با سرور';
                            if (xhr.status) {
                                errMsg += ' (کد: ' + xhr.status + ')';
                            }
                            if (errorThrown) {
                                errMsg += ' - ' + errorThrown;
                            }
                            errorList.push(errMsg);
                        }
                        setTimeout(syncNextMismatchChunk, 1000);
                    });
                }

                syncNextMismatchChunk();

            } else {
                alert('خطا: ' + (response?.data?.message || 'محصول دارای مغایرتی یافت نشد.'));
                resetSyncMismatch();
            }
        }).fail(function() {
            alert('خطا در ارتباط با سرور هنگام دریافت لیست');
            resetSyncMismatch();
        });

        function resetSyncMismatch() {
            $btn.prop('disabled', false);
            $progress.hide();
        }
    });

});