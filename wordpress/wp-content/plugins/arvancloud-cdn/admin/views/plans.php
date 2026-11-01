<?php
namespace WP_Arvan;
use WP_Arvan\CDN\Domain_Info;
use WP_Arvan\API\HTTP\Request_Arvan;

$domain= Helper::get_site_domain();
$plans = Request_Arvan::get("domains/$domain/plans");
$plans = $plans['plans'];
$level = Domain_Info::get_domain_info()['plan_level'];

?>
<form action="https://panel.arvancloud.ir/cdn/<?php echo $domain;?>/plans" method="get" target="_blank">
<div class="wrap ar-wrap">
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php' ) ?>
    <br>
    <div class="arvan-wrapper">
        <div class="arvan-wrapper-card">
            <div class="ar-plans">
                <h1 class="mb-8 plans-title"><?php esc_html_e('Select a Plan For Your Domain', 'arvancloud-cdn') ?></h1>
                <p class="font-14 font-weight-medium mb-24"><?php esc_html_e('Returning to a lower plan is possible once a day, twice a week and 3 times a month. Keep in mind that before doing so, you have to turn off or disable the features in the higher plan', 'arvancloud-cdn') ?></p>
                <div class="ar-plans-row">
                    <div class="ar-plans-col">
                        <article class="ar-plan<?php echo $level==1?' active':''; ?>">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-one.svg'; ?>" alt="cloud icon">
                            <?php esc_html_e('Basic', 'arvancloud-cdn') ?></h2>
                            <div class="ar-plan__price">
                                <span class="price-number"><?php echo helper::digits_enToFa(number_format($plans[1]['monthly_cost'])) ; ?></span>
                                <span class="price-label"><?php esc_html_e('T / Monthly', 'arvancloud-cdn') ?></span>
                            </div>
                            <p class="font-14 font-weight-medium color-gray-700 mb-8"><?php esc_html_e('+ Pay As You Go', 'arvancloud-cdn') ?></p>
                            <button class="btn btn--primary btn--medium mb-24 w-full"><?php echo $level==1?__('Active Plan', 'arvancloud-cdn'):__('Activate', 'arvancloud-cdn'); ?></button>
                            <p class="ar-plan__desc"><?php esc_html_e('For personal and light projects that use basic features and seek to improve security and speed.', 'arvancloud-cdn') ?></p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('DNS management and CDN activation', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Free SSL certificate', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Traffic cache management', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Acceleration of web pages', 'arvancloud-cdn') ?></li>
                            </ul>
                        </article>
                    </div>
                    <div class="ar-plans-col">
                        <article class="ar-plan<?php echo $level==2?' active':''; ?>">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-two.svg'; ?>" alt="cloud icon">
                                <?php esc_html_e('Growth', 'arvancloud-cdn') ?>
                            </h2>
                            <div class="ar-plan__price">
                                <span class="price-number"><?php echo helper::digits_enToFa(number_format($plans[2]['monthly_cost'])); ?></span>
                                <span class="price-label"><?php esc_html_e('T / Monthly', 'arvancloud-cdn') ?></span>
                            </div>
                            <p class="font-14 font-weight-medium color-gray-700 mb-8"><?php esc_html_e('+ Pay As You Go', 'arvancloud-cdn') ?></p>
                            <button class="btn btn--primary btn--medium mb-24 w-full"><?php echo $level==2?__('Active Plan', 'arvancloud-cdn'):__('Activate', 'arvancloud-cdn'); ?></button>
                            <p class="ar-plan__desc"><?php esc_html_e('For start-ups and small-sized products that are growing and developing and need proper security and increased speed', 'arvancloud-cdn') ?></p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-plus"><?php esc_html_e('Basic service facilities', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Basic firewall features', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Dedicated error pages', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Personal SSL certificate', 'arvancloud-cdn') ?></li>
                            </ul>
                        </article>
                    </div>
                    <div class="ar-plans-col">
                        <article class="ar-plan<?php echo $level==3?' active':''; ?>">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-three.svg'; ?>" alt="cloud icon">
                                <?php esc_html_e('Professional', 'arvancloud-cdn') ?>
                            </h2>
                            <div class="ar-plan__price">
                                <span class="price-number"><?php echo helper::digits_enToFa(number_format($plans[3]['monthly_cost'])); ?></span>
                                <span class="price-label"><?php esc_html_e('T / Monthly', 'arvancloud-cdn') ?></span>
                            </div>
                            <p class="font-14 font-weight-medium color-gray-700 mb-8"><?php esc_html_e('+ Pay As You Go', 'arvancloud-cdn') ?></p>
                            <button class="btn btn--primary btn--medium mb-24 w-full"><?php echo $level==3?__('Active Plan', 'arvancloud-cdn'):__('Activate', 'arvancloud-cdn'); ?></button>
                            <p class="ar-plan__desc"><?php esc_html_e('For companies and professional products that have reached a maturity of development and need better management, higher security and high stability.', 'arvancloud-cdn') ?></p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-plus"><?php esc_html_e('Growth service facilities', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Advanced firewall and WAF features', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Request rate limit', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Resize images', 'arvancloud-cdn') ?></li>
                            </ul>
                        </article>
                    </div>
                    <div class="ar-plans-col">
                        <article class="ar-plan<?php echo $level==4?' active':''; ?>">
                            <h2 class="ar-plan__title">
                                <img class="me-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/cloud-four.svg'; ?>" alt="cloud icon">
                                <?php esc_html_e('Enterprise', 'arvancloud-cdn') ?>
                            </h2>
                            <div class="mb-8">
                                <span class="font-16 font-weight-bold color-green-500"><?php esc_html_e('Exclusive', 'arvancloud-cdn') ?></span>
                            </div>
                            <p class="font-16 font-weight-bold color-gray-700 mb-8"><?php esc_html_e('Contract Package', 'arvancloud-cdn') ?></p>
                            <button class="btn btn--primary btn--medium mb-24 w-full"><?php echo $level==4?__('Active Plan', 'arvancloud-cdn'):__('Activate', 'arvancloud-cdn'); ?></button>
                            <p class="ar-plan__desc"><?php esc_html_e('For large companies and organizations that have high traffic, they need customized facilities and the software product is an important part of their business.', 'arvancloud-cdn') ?></p>
                            <ul class="ar-plan__list">
                                <li class="ar-plan__list-item item-icon-plus"><?php esc_html_e('Professional service facilities', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Sending and managing unlimited logs', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Smart routing', 'arvancloud-cdn') ?></li>
                                <li class="ar-plan__list-item item-icon-check"><?php esc_html_e('Ability to distribute and customize traffic', 'arvancloud-cdn') ?></li>
                            </ul>
                        </article>
                    </div>
                </div>
                <div class="text-align-center">
                    <a class="link-with-icon icon-position-start link-icon-external" href="https://panel.arvancloud.ir/cdn/<?php echo $domain;?>/plans">مشاهده جزئیات همه‌ی پلن‌ها</a>
                </div>
            </div>
        </div>
    </div>
    <br>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php' ); ?>
</div>
</form>