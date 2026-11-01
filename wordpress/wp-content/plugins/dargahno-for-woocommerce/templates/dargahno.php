<?php
$token = sanitize_text_field(get_query_var('dargahno-token'));
$order_id = absint(get_query_var('order-id'));
$order = wc_get_order($order_id);
$register_transaction = $order->get_meta('_dargahno_register_transaction');


if (is_user_logged_in()) {
    update_user_meta(get_current_user_id(), "order_id_zarinLink", $order_id);
} else {
    WC()->session->set('order_id_zarinLink', $order_id);
}


$payment_method = $order->get_payment_method();


$payment_info = dargahno_transaction_info($token);
//ds($payment_info);


// echo "<pre dir='ltr'>";
// print_r($register_transaction);
// echo "</pre>";

$order = wc_get_order($order_id);
$current_email = $order->get_billing_email();
$order_key = encodeNumber($order_id);
$_unique_key = get_post_meta($order_id, "_unique_id", true);
$redirect_true = home_url("/order-dargahno/?order_key=") . $order_key . "&unique_key=" . $_unique_key;
?>
<!DOCTYPE html>
<html lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php wp_head(); ?>
</head>
<body class="dargahno_body">
<div class="container custom-container">
    <!-- Section 1 -->
    <div class="row">
        <div class="col-md-6">
            <div class="p-3">
                <?php if ($payment_method != "dargahno") { ?>
                    <h2>پرداخت آنلاین</h2>
                <?php } else { ?>
                    <h2>در حال انتظار برای انجام عملیات کارت به کارت</h2>
                    <div class="bar-title">زمان باقیمانده:
                        <span class="time" id="minutes">30</span>:<span class="time" id="seconds">00</span>
                    </div>
                    <div class="progress">
                        <div class="progress-bar" role="progressbar" style="width: 0%;" aria-valuenow="0"
                             aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                <?php } ?>
            </div>
        </div>
        <div class="col-md-5 offset-md-1">
            <div class="p-3">
                <table class="store-data">
                    <tr>
                        <th>نام فروشگاه</th>
                        <td class="text-end"><?php echo esc_html($payment_info->store_name); ?></td>
                    </tr>
                    <tr>
                        <th>شماره پشتیبانی</th>
                        <td class="text-end"><?php echo esc_html(dargahno_convert_numbers($payment_info->store_phone)); ?></td>
                    </tr>
                    <tr>
                        <th>سایت پذیرنده</th>
                        <td class="text-end"><a href="https://<?php echo esc_html($payment_info->store_website); ?>"
                                                title="<?php echo esc_html($payment_info->store_name); ?>"
                                                target="_blank"><?php echo esc_html($payment_info->store_website); ?></a>
                        </td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    <div class="border-bottom my-3"></div>
    <?php if ($payment_method != "dargahno") { ?>
        <div class="alert-text">لطفا برای پرداخت روی گزینه رفتن به درگاه پرداخت کلیک کنید و پس از پرداخت توسط درگاه
            منتظر بررسی و تایید پرداخت باشید. در صورتی که بعد از پرداخت تایید دریافت نکردید روی گزینه پرداخت کردم کلیک
            کنید و منتظر تایید بمانید.
            <?php if ($payment_method != "dargahno") : ?>
                <p style="margin: 8px 0 0 0;" class="red">لطفا بعد از پرداخت به این صفحه بازگردید و منتظر بمانید</p>
            <?php else: ?>
                <p style="margin: 8px 0 0 0;" class="red">لطفا به سه رقم آخر مبلغ دقت کنید!</p>
            <?php endif; ?>

        </div>
    <?php } else { ?>
        <div class="alert-text">
            لطفا از طریق موبایل بانک یا اینترنت بانک خود، مبلغ زیر را <span class="red">(کاملا دقیق)</span> به شماره
            کارتی که مشاهده می کنید کارت به کارت کنید و در این صفحه منتظر بمانید تا پرداخت شما به صورت خودکار تایید
            گردد.
            <p style="margin: 8px 0 0 0;" class="red">لطفا به سه رقم آخر مبلغ دقت کنید!</p>
        </div>
    <?php } ?>
    <!-- Section 2 -->
    <div class="row mt-3">
        <div class="col-md-6">
            <div class="p-3">
                <div class="price-title">مبلغ قابل پرداخت:</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="p-3">
                <div class="row">
                    <div class="col price-content">
                        <div class="mb-3">
	        			<span id="copyPrice" class="copy-price-to-clipbord">
									<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor"
                                         class="bi bi-copy" viewBox="0 0 24 24">
									  <path fill-rule="evenodd"
                                            d="M4 2a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2zm2-1a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V2a1 1 0 0 0-1-1zM2 5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1v-1h1v1a2 2 0 0 1-2 2H2a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h1v1z"/>
									</svg>        				
	        			</span>
                            <?php
                            $order_total = $order->get_total();
                            $currency = $order->get_currency();

                            if ($currency === 'IRT' || $currency === 'TOMAN' || $currency === 'Iran TOMAN' || $currency === 'Iranian TOMAN' || $currency === 'Iran-TOMAN' || $currency === 'Iranian-TOMAN' || $currency === 'Iran_TOMAN' || $currency === 'Iranian_TOMAN' || $currency === 'تومان' || $currency === 'تومان ایران') {
                                $order_total_in_rial = $order_total * 10;
                            } elseif ($currency === 'IRHT') {
                                $order_total_in_rial = $order_total * 10000;
                            } elseif ($currency === 'IRHR') {
                                $order_total_in_rial = $order_total * 1000;
                            } else {
                                $order_total_in_rial = $order_total;
                            }

                            $formatted_total_in_rial = number_format($order_total_in_rial);
                            ?>
                            <?php if ($payment_method == "dargahno"): ?>
                                <span class="price"><?php echo esc_html(dargahno_convert_numbers(number_format($register_transaction->new_price))); ?></span>
                            <?php else: ?>
                                <span class="price"><?php echo esc_html(dargahno_convert_numbers($formatted_total_in_rial)); ?></span>
                            <?php endif; ?>
                            <span class="price-prefix">ریال</span>
                        </div>
                        <div class="copy-price-btn">
                            <button id="copyCart" class="cart-btn copy-price-to-clipbord">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor"
                                     class="bi bi-copy" viewBox="0 0 16 16">
                                    <path fill-rule="evenodd"
                                          d="M4 2a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2zm2-1a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V2a1 1 0 0 0-1-1zM2 5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1v-1h1v1a2 2 0 0 1-2 2H2a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h1v1z"/>
                                </svg>
                                <small> کپی مبلغ</small>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="copy-result-text"></div>
    <?php if ($payment_method != "dargahno") { ?>
        <div class="zarin-container">
            <a href="<?php echo esc_html($register_transaction->zarin_link) ?>" class="zarin-btn" target="_blank">رفتن
                به درگاه
                پرداخت</a>
        </div>
    <?php } else { ?>
        <div class="row mt-2">
            <div class="col-md-12">
                <div class="text-center">
                    <div class="cart-title">به شماره کارت:</div>
                    <div class="cart-img">
                        <?php
                        $api_url = "https://www.dargahno.net/api/v3/captcha/generate";

                        $response = wp_remote_get($api_url);

                        if (is_wp_error($response)) {
                            // در صورت بروز خطا در دریافت اطلاعات
                            $error_message = $response->get_error_message();
                            die(esc_html("Error occurred while fetching data: $error_message"));
                        } else {
                            // دریافت محتوای پاسخ
                            $response_body = wp_remote_retrieve_body($response);

                            // تجزیه پاسخ JSON
                            $data = json_decode($response_body, true);

                            // بررسی وجود کلیدها (این قسمت از کد شما نیاز به بررسی و اصلاح دارد)
                            if ($payment_info->bank_frame) {
                                $captcha_image_base64 = $payment_info->bank_frame;
                                // ساخت لینک تصویر
                                $image_type = 'data:image/png;base64,';
                                $image_link = $image_type . $captcha_image_base64;
                            }
                        }


                        // echo "<pre dir='ltr'>";
                        // print_r($image_link);
                        // echo "</pre>";

                        ?>
                        <img src="<?php echo esc_url($image_link, array('http', 'https', 'data')); ?>"
                             alt="<?php echo esc_html($payment_info->bank_name); ?>">
                        <div class="cart-info">
                            <div class="cart-number"
                                 style="color:<?php echo esc_html($payment_info->font_color) ?> !important"><?php echo esc_html(dargahno_convert_numbers(dargahno_add_spaces_every_4_chars($payment_info->card_number))); ?></div>
                            <?php if ($payment_info->shaba_number) { ?>
                                <div class="sheba-number"
                                     style="color:<?php echo esc_html($payment_info->font_color) ?> !important"><?php echo esc_html(dargahno_convert_numbers(dargahno_add_spaces_every_4_chars($payment_info->shaba_number))); ?></div>
                            <?php } ?>
                            <div class="cart-name"
                                 style="color:<?php echo esc_html($payment_info->font_color) ?> !important"><?php echo esc_html($payment_info->account_owner_name); ?></div>
                        </div>
                    </div>
                    <div class="cart-btns">
                        <div class="row">
                            <div class="col">
                                <button id="copyCart" class="cart-btn copy-cart-to-clipbord">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor"
                                         class="bi bi-copy" viewBox="0 0 16 16">
                                        <path fill-rule="evenodd"
                                              d="M4 2a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2zm2-1a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V2a1 1 0 0 0-1-1zM2 5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1v-1h1v1a2 2 0 0 1-2 2H2a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h1v1z"/>
                                    </svg>
                                    <small> کپی شماره کارت</small>
                                </button>
                            </div>
                            <?php if ($payment_info->shaba_number) { ?>
                                <div class="col" style="margin-top: 16px;">
                                    <button id="copyCart" class="cart-btn copy-sheba-to-clipbord">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                             fill="currentColor" class="bi bi-copy" viewBox="0 0 16 16">
                                            <path fill-rule="evenodd"
                                                  d="M4 2a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2zm2-1a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V2a1 1 0 0 0-1-1zM2 5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1v-1h1v1a2 2 0 0 1-2 2H2a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h1v1z"/>
                                        </svg>
                                        <small> کپی شناسه شبا</small>
                                    </button>
                                </div>
                            <?php } ?>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    <?php } ?>
    <div class="text-center mb-3">
        <button id="check-payment" style="display: block;margin: 16px auto;">پرداخت کردم</button>
    </div>
</div>

<div class="row mt-5 w-100">
    <div class="col-md-12">
        <div class="text-center">
            <div class="dargahno-title">
                درگاه نو، شیوه جدید پرداخت
            </div>
            <div class="dargahno-link" style="text-align: center;">
                <a href="https://www.dargahno.com" target="_blank">www.dargahno.com</a>
            </div>
        </div>
    </div>
</div>

</div>
<script>
    jQuery(document).ready(function ($) {
        $(".copy-price-to-clipbord").click(function () {
            var textToCopy = "<?php echo ($payment_method == "dargahno") ? esc_js($payment_info->price) : esc_js($order_total_in_rial); ?>";
            // Create a temporary input element
            var tempInput = $("<input>");
            $("body").append(tempInput);
            // Set the value of the input element to the text you want to copy
            tempInput.val(textToCopy).select();
            // Copy the selected text to the clipboard
            document.execCommand("copy");
            // Remove the temporary input element
            tempInput.remove();
            // Provide feedback to the user (optional)
            //alert("Text copied to clipboard: " + textToCopy);
            addClassAndRemove(".copy-price-to-clipbord", 'copy-done');
        });
        $(".copy-cart-to-clipbord").click(function () {
            var textToCopy = "<?php echo esc_js($payment_info->card_number); ?>";
            // Create a temporary input element
            var tempInput = $("<input>");
            $("body").append(tempInput);
            // Set the value of the input element to the text you want to copy
            tempInput.val(textToCopy).select();
            // Copy the selected text to the clipboard
            document.execCommand("copy");
            // Remove the temporary input element
            tempInput.remove();
            addClassAndRemove(".copy-cart-to-clipbord", 'copy-done');
            // Provide feedback to the user (optional)
            //alert("Text copied to clipboard: " + textToCopy);
        });
        $(".copy-sheba-to-clipbord").click(function () {
            var textToCopy = "<?php echo esc_js($payment_info->shaba_number); ?>";
            // Create a temporary input element
            var tempInput = $("<input>");
            $("body").append(tempInput);
            // Set the value of the input element to the text you want to copy
            tempInput.val(textToCopy).select();
            // Copy the selected text to the clipboard
            document.execCommand("copy");
            // Remove the temporary input element
            tempInput.remove();
            addClassAndRemove(".copy-sheba-to-clipbord", 'copy-done');
            // Provide feedback to the user (optional)
            //alert("Text copied to clipboard: " + textToCopy);
        });
        var duration = 30 * 60 * 1000; // 30 minutes in milliseconds
        var startTime = new Date().getTime();

        function updateProgressBar() {
            var now = new Date().getTime();
            var elapsedTime = now - startTime;
            var progressPercentage = (elapsedTime / duration) * 100;
            $(".progress-bar").css("width", progressPercentage + "%");
            var remainingTime = duration - elapsedTime;
            var minutes = Math.floor((remainingTime / (1000 * 60)) % 60);
            var seconds = Math.floor((remainingTime / 1000) % 60);
            $("#minutes").text(minutes < 10 ? "0" + minutes : minutes);
            $("#seconds").text(seconds < 10 ? "0" + seconds : seconds);
            if (elapsedTime < duration) {
                requestAnimationFrame(updateProgressBar);
            } else {
                $('.alert-text').addClass('text-danger');
                $('.alert-text').html('زمان پرداخت به پایان رسیده است. لطفا مجددا امتحان کنید');
                window.location.href = '<?php echo esc_url($order->get_checkout_order_received_url()); ?>';
            }
        }
    <?php if ($payment_method == "dargahno") { ?>
        updateProgressBar(); // Start the progress bar update loop
        <?php } ?>
    function addClassAndRemove(element, className) {
        // Add the class to the element
        $(element).addClass(className);
        if (element == '.copy-price-to-clipbord') {
            $('.copy-result-text').html('مبلغ کپی شد.');
        } else if (element == '.copy-sheba-to-clipbord') {
            $('.copy-result-text').html('شناسه شبا کپی شد.');
        } else {
            $('.copy-result-text').html('شماره کارت کپی شد.');
        }
        // Set a timeout to remove the class after 5 seconds (5000 milliseconds)
        setTimeout(function () {
            $(element).removeClass(className);
            $('.copy-result-text').html('');
        }, 5000);
    }

    function checkOrderStatus(check_by_api = false) {
        // Make AJAX request to WordPress backend
        $.ajax({
            url: '<?php echo esc_url(admin_url('admin-ajax.php')); ?>',
                method: 'POST',
                data: {
                    action: 'dargahno_check_order_status',
                    by_api: check_by_api,
                    order_id: '<?php echo esc_js($order_id); ?>' // Replace 'YOUR_ORDER_ID' with the actual order ID
                },
                success: function (response) {
                    if (response == 'true') {
                        $('.alert-text').addClass('text-success');
                        $('.alert-text').html('پرداخت شما تایید شد. لطفا منتظر بمانید ...');
    <?php if (is_user_logged_in()): ?>
                        window.location.href = '<?php echo esc_url($order->get_view_order_url()); ?>';
                        <?php else: ?>
                        window.location.href = '<?php echo $redirect_true; ?>';
                        <?php endif; ?>
    }
},
error: function (xhr, status, error) {
    console.error(error); // Log any errors
}
});
}

setTimeout(function () {
$("#check-payment").show();
}, 15000);
// کلیک روی دکمه و غیرفعال کردن آن برای 15 ثانیه
$("#check-payment").click(function () {
var $btn = $(this);
$btn.prop("disabled", true); // غیرفعال کردن دکمه
checkOrderStatus(true);
setTimeout(function () {
$btn.prop("disabled", false); // فعال کردن دوباره دکمه
}, 15000); // 15 ثانیه تاخیر
return false;
});
// Call checkOrderStatus function every 10 seconds
setInterval(checkOrderStatus, 15000); // 10 seconds = 10000 milliseconds
});
</script>
<?php wp_footer(); ?>
</body>
</html>