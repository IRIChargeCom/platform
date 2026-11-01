<section class="order-dargahno">
                <div class="bx__heder">
                    <img src="https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcT73K-H-MJTBiFuTtYU_2ALkLCuef57rDY1sg&s"
                         alt=""/>
                    <p>پرداخت موفق</p>
                </div>
                <div class="bx__body">
                    <ul>
                        <li>
                            <span>نام و نام خانوادگی:</span>
                            <span><?php echo esc_html($order['billing_name'])?></span>
                        </li>
                        <li>
                            <span>ایمیل:</span>
                            <span><?php echo esc_html($order['billing_email']) ?></span>
                        </li>


                        <li>
                            <span>نام محصول:</span>
                            <span><?php
                                foreach ($order['products'] as $product):
                                    echo esc_html($product);
                                endforeach;
                                ?></span>
                        </li>

                        <li>
                            <span>شماره سفارش:</span>
                            <span><?php echo esc_html($order_id) ?></span>
                        </li>

                        <li>
                            <span>تاریخ سفارش:</span>
                            <span style="direction: ltr;"><?php echo esc_html($order_date) ?></span>
                        </li>


                        <li>
                            <span>مبلغ پرداخت:</span>
                            <span dir='ltr'><?php echo wc_price($order['total_amount']) ?></span>
                        </li>
                    </ul>
                </div>
            </section>
            <style>


                .order-dargahno {
                    width: 100%;
                    float: right;
                    display: flex;
                    justify-content: center;
                    align-items: center;
                    flex-direction: column;
                }

                .order-dargahno .bx__heder {
                    width: 375px;
                    background: #fff;
                    border-radius: 8px 8px 0 0;
                    padding: 8px;
                    display: flex;
                    justify-content: center;
                    flex-direction: column;
                    align-items: center;
                    border: 1px solid #d9d9d9;
                    border-bottom: none;
                }

                .order-dargahno .bx__body ul li span:last-child bdi {
                    display: flex;
                    flex-direction: unset;
                }

.order-dargahno .bx__body ul li span:last-child bdi > span {
  margin: 0 4px;
}

                .order-dargahno .bx__heder img {
                    width: 100px;
                }

                .order-dargahno .bx__heder p {
                    font-size: 22px;
                    font-weight: 600;
                    color: #444;
                }

                .order-dargahno .bx__body {
                    width: 375px;
                    background: #fff;
                    border-radius: 0 0 8px 8px;
                    padding: 8px;
                    display: flex;
                    justify-content: center;
                    flex-direction: column;
                    align-items: center;
                    border: 1px solid #d9d9d9;
                    border-top: none;
                    padding-bottom: 24px
                }

                .order-dargahno .bx__body ul {
                    padding: 0 !important;
                    margin: 0 !important;
                    width: 100%;
                }

                .order-dargahno .bx__body ul li {
                    list-style: none;
                    display: flex;
                    justify-content: space-between;
                    padding: 12px 8px;
                    border-bottom: 1px solid #eee
                }

                .order-dargahno .bx__body ul li:last-child {
                    border: none !important;
                    padding-bottom: 0 !important
                }

                .order-dargahno .bx__body ul li span {
                    font-size: 15px !important;
                    color: #444;

                }

                .order-dargahno .bx__body ul li span:last-child {
                    color: #000 !important;
                    font-weight: 500
                }
            
            </style>