<?php
use WP_Arvan\Helper;
?>
<div class="arvan-wrapper">
    <div class="arvan-footer arvan-wrapper-card">
        <div class="ar-footer-row">
            <div class="ar-footer-col">
                <a class="ar-footer-link me-24" href="mailto:support@arvancloud.ir">
                    <svg class="me-8" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M2.66668 2.66669H13.3333C14.0667 2.66669 14.6667 3.26669 14.6667 4.00002V12C14.6667 12.7334 14.0667 13.3334 13.3333 13.3334H2.66668C1.93334 13.3334 1.33334 12.7334 1.33334 12V4.00002C1.33334 3.26669 1.93334 2.66669 2.66668 2.66669Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M14.6667 4L8.00001 8.66667L1.33334 4" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <?php echo esc_html_e( 'Email Us', 'arvancloud-cdn' ) ?>
                </a>
                <a class="ar-footer-link me-24" href="https://forum.arvancloud.ir/c/cdn/47" target="_blank">
                    <svg class="me-8" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M10.0333 3.33335C10.6845 3.4604 11.2829 3.77886 11.752 4.24798C12.2211 4.7171 12.5396 5.31553 12.6666 5.96669M10.0333 0.666687C11.3862 0.816978 12.6477 1.4228 13.6108 2.38469C14.5739 3.34658 15.1813 4.60736 15.3333 5.96002M14.6666 11.28V13.28C14.6674 13.4657 14.6294 13.6495 14.555 13.8196C14.4806 13.9897 14.3715 14.1424 14.2347 14.2679C14.0979 14.3934 13.9364 14.489 13.7605 14.5485C13.5846 14.608 13.3982 14.6301 13.2133 14.6134C11.1619 14.3904 9.19131 13.6895 7.45998 12.5667C5.84919 11.5431 4.48353 10.1775 3.45998 8.56669C2.33329 6.82749 1.63214 4.84735 1.41331 2.78669C1.39665 2.60233 1.41856 2.41653 1.47764 2.2411C1.53673 2.06568 1.63169 1.90448 1.75649 1.76777C1.88128 1.63106 2.03318 1.52183 2.2025 1.44704C2.37183 1.37224 2.55487 1.33353 2.73998 1.33335H4.73998C5.06351 1.33017 5.37717 1.44474 5.62248 1.65571C5.8678 1.86668 6.02803 2.15965 6.07331 2.48002C6.15772 3.12006 6.31428 3.74851 6.53998 4.35335C6.62967 4.59197 6.64908 4.8513 6.59591 5.10061C6.54274 5.34992 6.41922 5.57876 6.23998 5.76002L5.39331 6.60669C6.34235 8.27572 7.72428 9.65765 9.39331 10.6067L10.24 9.76002C10.4212 9.58078 10.6501 9.45725 10.8994 9.40408C11.1487 9.35091 11.408 9.37032 11.6466 9.46002C12.2515 9.68572 12.8799 9.84227 13.52 9.92669C13.8438 9.97237 14.1396 10.1355 14.351 10.385C14.5624 10.6345 14.6748 10.9531 14.6666 11.28Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg> 
                    <?php echo esc_html_e( 'Support', 'arvancloud-cdn' ) ?>
                </a>
                <a class="ar-footer-link me-24" href="https://panel.arvancloud.ir/cdn/<?php echo Helper::get_site_domain(); ?>/plans" target="_blank">
                    <svg class="me-8" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M12 8.66667V12.6667C12 13.0203 11.8595 13.3594 11.6095 13.6095C11.3594 13.8595 11.0203 14 10.6667 14H3.33333C2.97971 14 2.64057 13.8595 2.39052 13.6095C2.14048 13.3594 2 13.0203 2 12.6667V5.33333C2 4.97971 2.14048 4.64057 2.39052 4.39052C2.64057 4.14048 2.97971 4 3.33333 4H7.33333" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M10 2H14V6" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M6.66669 9.33333L14 2" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <?php echo esc_html_e( 'CDN Plans', 'arvancloud-cdn' ) ?>
                </a>
            </div>
            <div class="ar-footer-col">
                <a 
                    class="ar-footer-social me-8" 
                    href="<?php echo esc_url(get_locale() == 'fa_IR' ? 'https://twitter.com/ArvanCloud_fa' : 'https://twitter.com/ArvanCloud') ?>"
                    target="_blank">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M15.3333 1.99999C14.6949 2.45031 13.988 2.79473 13.24 3.01999C12.8385 2.55833 12.3048 2.23112 11.7113 2.08261C11.1178 1.9341 10.493 1.97145 9.92135 2.18963C9.34974 2.4078 8.85892 2.79626 8.51528 3.30247C8.17164 3.80868 7.99176 4.40821 7.99996 5.01999V5.68666C6.82838 5.71704 5.66748 5.4572 4.62063 4.93029C3.57379 4.40338 2.6735 3.62575 1.99996 2.66666C1.99996 2.66666 -0.666707 8.66666 5.33329 11.3333C3.96031 12.2653 2.32473 12.7326 0.666626 12.6667C6.66663 16 14 12.6667 14 4.99999C13.9993 4.81429 13.9815 4.62905 13.9466 4.44666C14.627 3.77565 15.1072 2.92847 15.3333 1.99999V1.99999Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                </a>
                <a 
                    class="ar-footer-social me-8" 
                    href="https://github.com/arvancloud"
                    target="_blank">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M6.00004 12.6667C2.66671 13.6667 2.66671 11 1.33337 10.6667M10.6667 14.6667V12.0867C10.6917 11.7688 10.6488 11.4492 10.5407 11.1492C10.4327 10.8492 10.262 10.5756 10.04 10.3467C12.1334 10.1133 14.3334 9.32 14.3334 5.68C14.3332 4.74922 13.9752 3.85413 13.3334 3.18C13.6373 2.36567 13.6158 1.46557 13.2734 0.666666C13.2734 0.666666 12.4867 0.433332 10.6667 1.65333C9.13871 1.23921 7.52804 1.23921 6.00004 1.65333C4.18004 0.433332 3.39337 0.666666 3.39337 0.666666C3.05096 1.46557 3.02947 2.36567 3.33337 3.18C2.68679 3.85913 2.32839 4.76231 2.33337 5.7C2.33337 9.31333 4.53337 10.1067 6.62671 10.3667C6.40737 10.5933 6.23822 10.8636 6.13025 11.1599C6.02228 11.4563 5.97791 11.772 6.00004 12.0867V14.6667" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                </a>
                <a 
                    class="ar-footer-social me-8" 
                    href="<?php echo esc_url(get_locale() == 'fa_IR' ? 'https://instagram.com/arvancloud_fa' : 'https://www.instagram.com/arvancloud') ?>"
                    target="_blank">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M11.3334 1.33331H4.66671C2.82576 1.33331 1.33337 2.8257 1.33337 4.66665V11.3333C1.33337 13.1743 2.82576 14.6666 4.66671 14.6666H11.3334C13.1743 14.6666 14.6667 13.1743 14.6667 11.3333V4.66665C14.6667 2.8257 13.1743 1.33331 11.3334 1.33331Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M10.6667 7.58002C10.7489 8.13485 10.6542 8.7015 10.3958 9.19936C10.1375 9.69723 9.72877 10.101 9.22776 10.3531C8.72675 10.6053 8.15897 10.6931 7.6052 10.604C7.05143 10.5149 6.53985 10.2534 6.14323 9.85679C5.74662 9.46018 5.48516 8.9486 5.39605 8.39483C5.30694 7.84105 5.39472 7.27328 5.64689 6.77227C5.89907 6.27125 6.3028 5.86251 6.80066 5.60418C7.29853 5.34585 7.86518 5.25108 8.42001 5.33335C8.98596 5.41727 9.50991 5.68099 9.91447 6.08556C10.319 6.49012 10.5828 7.01407 10.6667 7.58002Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M11.6666 4.33331H11.6733" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                </a>
                <a 
                    class="ar-footer-social me-8" 
                    href="<?php echo esc_url(get_locale() == 'fa_IR' ? 'https://www.linkedin.com/company/arvancloud-fa' : 'https://www.linkedin.com/company/arvancloud') ?>"
                    target="_blank">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M10.6666 5.33331C11.7275 5.33331 12.7449 5.75474 13.4951 6.50489C14.2452 7.25503 14.6666 8.27245 14.6666 9.33331V14H12V9.33331C12 8.97969 11.8595 8.64055 11.6094 8.3905C11.3594 8.14046 11.0202 7.99998 10.6666 7.99998C10.313 7.99998 9.97387 8.14046 9.72382 8.3905C9.47377 8.64055 9.33329 8.97969 9.33329 9.33331V14H6.66663V9.33331C6.66663 8.27245 7.08805 7.25503 7.8382 6.50489C8.58834 5.75474 9.60576 5.33331 10.6666 5.33331V5.33331Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M4.00004 6H1.33337V14H4.00004V6Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M2.66671 3.99998C3.40309 3.99998 4.00004 3.40303 4.00004 2.66665C4.00004 1.93027 3.40309 1.33331 2.66671 1.33331C1.93033 1.33331 1.33337 1.93027 1.33337 2.66665C1.33337 3.40303 1.93033 3.99998 2.66671 3.99998Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                </a>
                <a 
                    class="ar-footer-social me-8" 
                    href="https://t.me/arvancloud"
                    target="_blank">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M14.6667 1.33331L7.33337 8.66665" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M14.6667 1.33331L10 14.6666L7.33337 8.66665L1.33337 5.99998L14.6667 1.33331Z" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg> 
                </a>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
    jQuery('#wpcontent').addClass('background-gray-200');
</script>