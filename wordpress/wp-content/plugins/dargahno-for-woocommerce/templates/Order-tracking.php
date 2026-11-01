<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پیگیری سفارش</title>
    <style>
      
      .Order-tracking.container {
            background-color: #fff;
            padding: 30px;
            border-radius: 5px;
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
            text-align: center;
            width:450px;
            margin:64px auto;
        }
        
        @media screen and (max-width:768px){
            .Order-tracking.container {
            width:300px !important;
        }
        }

        .Order-tracking h2 {
            color: #333;
        }

    .Order-tracking    input[type="text"] {
            width: 100%;
            padding: 12px 20px;
            margin: 8px 0;
            box-sizing: border-box;
            border: 2px solid #ccc;
            border-radius: 4px;
        }

    .Order-tracking    button {
            background-color: #4CAF50 !important;
            color: white;
            padding: 14px 20px;
            margin: 8px 0;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            width: 100%;
        }
    </style>
</head>
<body >
    <div class="container Order-tracking">
        <h2>پیگیری سفارش</h2>
        <form action="" method="post"> 
            <label for="order-id">شماره سفارش:</label>
            <input type="text" id="order-id" name="order-id" placeholder="شماره سفارش خود را وارد کنید">
            <button type="submit" id="submit_Order_tracking">پیگیری</button>
        </form>
    </div>
    
    
    <script>
     jQuery(document).ready(function($) {
            $('.Order-tracking form #submit_Order_tracking').closest('form').submit(function(event) {
            event.preventDefault(); // Prevent default form submission
            var orderId = $('#order-id').val();
            var btn = $(".Order-tracking form #submit_Order_tracking");
            btn.text("در حال برسی...")
        $.ajax({
            url: dargahno_ajax_object_user.ajax_url, // WordPress AJAX URL
            type: 'POST',
            data: {
                action: 'track_order', // Name of the AJAX action
                order_id: orderId
            },
            success: function(response) {
                if (response == true) {
                    alert("پرداخت با موفقیت انجام شده");
                } else if(response == false) {
                    alert("پرداخت انجام نشده لطفا در صورتی که خطایی رخ داده با مدیریت سایت تماس فرمایید ");
                }else{
                 alert(response);   
                }
                btn.text("پیگیری");
            },
            error: function(error) {
                console.log(error);
                alert('An error occurred.');
                btn.text("پیگیری");
            }
        });
    });
});
    </script>
    
</body>
</html>