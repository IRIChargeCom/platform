<?php
use WP_Arvan\CDN\CDN_Options;
use WP_Arvan\CDN\Cache\Page_Rules;
//use WP_Arvan\Security\DDoS_Protection;

$automatic_cleaning = get_option( 'arvan-cloud-cdn-automatic-cleaning' );
$options = CDN_Options::get_cdn_options();
if(!$options) {
    //wp_safe_redirect( esc_url( admin_url( '/admin.php?page=arvancloud-cdn' ) ) );
}
$development_mode = $options ? ( $options['cache_developer_mode'] ?? null) : false;
$cache_consistent_uptime = $options ? ($options['cache_consistent_uptime']??null) : false;
$nonce_purge_cache = wp_create_nonce('arvan_purge_cache');

$setup_recommended_rules = Page_Rules::is_recommended_rule_enabled();

/*$ddos = new DDoS_Protection;
$ddos_status = $ddos->get_status();

$cache_setting = \WP_Arvan\CDN\Cache\Caching_Settings::get_options();
$cache_status = $cache_setting['cache_status'];*/

?>


<div class="wrap ar-wrap">
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php' ) ?>
    <br>
    <div class="arvan-wrapper">
        <div class="arvan-card">
            <form class="arvancloud-options-form arvancloud-cdn-options-form" method="post" action="<?php echo esc_url( admin_url( '/admin.php?page=arvancloud-cdn' )); ?>" data-type="cdn_options">
                <div class="ar-dashboard">
                <article class="cdn-option-new ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title"><?php esc_html_e( 'Optimum settings for WordPress', 'arvancloud-cdn' ) ?></h2>
                        <p class="action-card__desc"><?php echo esc_html_e( 'By clicking on the opposite button, the optimal settings for WordPress will be automatically applied to you.', 'arvancloud-cdn' ) ?></p>
                    </div>
                    <div class="action-card__action">
                        <button type="button" class="btn btn--primary btn--medium px-24 checkbox" name="setup_recommended_rules" id="setup_recommended_rules"><?php  esc_html_e( 'Apply settings', 'arvancloud-cdn' ) ?></button>
                    </div>
                </article>
                <article class="cdn-option-new ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title"><?php  esc_html_e( 'DDoS Protection', 'arvancloud-cdn' ) ?></h2>
                        <p class="action-card__desc"><?php  esc_html_e( 'All ArvanCloud servers automatically prevent DDoS attacks in the network layer. This work is done with the help and combination of several different methods to prevent the arrival of manipulated and multiple packets from the same source.You can also prevent higher layer attacks by activating this service.', 'arvancloud-cdn' ) ?>

                        </p>
                        <p class="desc-with-dot"><?php  esc_html_e( 'To apply more advanced settings, you can refer to Arvan cloud\'s panel.', 'arvancloud-cdn' ) ?></p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large mb-16">
                            <input class="custom-switch-input" type="checkbox" id="ddos_protection_mode" name="ddos_protection_mode" <?php echo $ddos_status ? 'checked' : ''; ?>>
                            <label class="custom-switch-label" for="ddos_protection_mode">
                                <span class="active-label"><?php  esc_html_e( 'Enable', 'arvancloud-cdn' ) ?></span>
                                <span class="inactive-label"><?php  esc_html_e( 'Disable', 'arvancloud-cdn' ) ?></span>
                            </label>
                        </div>
                        <a class="btn btn--outline-primary btn--medium" href="https://panel.arvancloud.ir/cdn/<?php echo \WP_Arvan\Helper::get_site_domain() ?>/ddos" target="_blank"><?php  esc_html_e( 'Panel', 'arvancloud-cdn' ) ?></a>
                    </div>
                </article>
                <article class="cdn-option-new ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title"><?php  esc_html_e( 'Caching Settings', 'arvancloud-cdn' ) ?></h2>
                        <p class="action-card__desc">
                            <?php  esc_html_e( 'By selecting the cache level, you can determine what content will be cached from your website in Arvan cloud', 'arvancloud-cdn' ) ?>
                        </p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" type="checkbox" id="cache_status" name="cache_status" <?php echo $cache_status == 'off' ? '' : 'checked'; ?>>
                            <label class="custom-switch-label" for="cache_status">
                                <span class="active-label"><?php  esc_html_e( 'Enable', 'arvancloud-cdn' ) ?></span>
                                <span class="inactive-label"><?php  esc_html_e( 'Disable', 'arvancloud-cdn' ) ?></span>
                            </label>
                        </div>
                    </div>
                </article>
                <article class="ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title"><?php esc_html_e('Purge Cache', 'arvancloud-cdn'); ?></h2>
                        <p class="action-card__desc">
                            <?php esc_html_e('Purging cached files, forces ArvanCloud to fetch a fresh version of those files from your origin server.', 'arvancloud-cdn'); ?>
                        </p>
                        <p class="desc-with-dot">
                            <?php esc_html_e('Clean everything', 'arvancloud-cdn') ?>: <span class="font-weight-medium"><?php esc_html_e('No content will be cached on Arvan\'s side. Requests are sent directly to the main servers.', 'arvancloud-cdn') ?></span>
                        </p>
                        <p class="desc-with-dot"><span class="font-weight-medium"><?php echo esc_html_e('Clear everything', 'arvancloud-cdn'); ?>: </span>
                            <?php esc_html_e('All cached content on ArvanCloud\'s edge servers will be deleted. Requests are sent directly to the main servers', 'arvancloud-cdn'); ?>
                        </p>
                    </div>
                    <div class="action-card__action">
                        <button class="btn btn--outline-red btn--medium ar-modal-toggle" data-modal="modal-one" onclick="return false;"><?php echo esc_html_e('Clean Everything', 'arvancloud-cdn'); ?></button>
                    </div>
                </article>

                <div class="ar-modal" id="modal-one">
                    <header class="ar-modal__header">
                        <div class="ar-modal__title"><?php esc_html_e('Purge all?', 'arvancloud-cdn') ?></div>
                        <button class="ar-modal__close" data-action="close">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M16 8L8 16M16 16L8 8" stroke="#647E9A" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </button>
                    </header>
                    <div class="ar-modal__content">
                        <div class="ar-mddal__icon">
                            <svg width="32" height="28" viewBox="0 0 32 28" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M13.7195 3.14718L2.42621 22.0005C2.19336 22.4037 2.07016 22.8609 2.06886 23.3265C2.06755 23.7922 2.18819 24.25 2.41877 24.6546C2.64936 25.0591 2.98184 25.3962 3.38315 25.6323C3.78446 25.8685 4.24061 25.9954 4.70621 26.0005H27.2929C27.7585 25.9954 28.2146 25.8685 28.6159 25.6323C29.0172 25.3962 29.3497 25.0591 29.5803 24.6546C29.8109 24.25 29.9315 23.7922 29.9302 23.3265C29.9289 22.8609 29.8057 22.4037 29.5729 22.0005L18.2795 3.14718C18.0418 2.75533 17.7072 2.43134 17.3078 2.2065C16.9084 1.98165 16.4579 1.86353 15.9995 1.86353C15.5412 1.86353 15.0906 1.98165 14.6913 2.2065C14.2919 2.43134 13.9572 2.75533 13.7195 3.14718V3.14718Z" stroke="#EE5353" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M16 10V15.3333" stroke="#EE5353" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M16 20.6667H16.0133" stroke="#EE5353" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <h2 class="mb-8"><?php esc_html_e('Are You Sure You Want To Purge All Files?', 'arvancloud-cdn') ?></h2>
                        <p class="font-12 font-weight-medium m-0 text-align-center">
                            <?php esc_html_e('Purging cache may slow down your website temporarily.', 'arvancloud-cdn') ?>
                        </p>
                    </div>
                    <footer class="ar-modal__footer">
                        <button class="btn btn--outline-gray btn--medium me-16" data-action="close"><?php esc_html_e('Cancel', 'arvancloud-cdn'); ?></button>
                        <a class="btn btn--red btn--medium" href="<?php echo esc_url('admin.php?page=' . ACCDN_SLUG . '&purge_arvan_cache=1' . '&_wpnonce=' . esc_attr( $nonce_purge_cache )); ?>"><?php esc_html_e('Delete', 'arvancloud-cdn'); ?></a>

                    </footer>
                </div>
                <article class="cdn-option-new ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title"><?php esc_html_e('Development Mode', 'arvancloud-cdn'); ?></h2>
                        <p class="action-card__desc ">
                            <?php esc_html_e('Activating Development Mode will temporarily stop caching so that developers can work easier. Web optimization will also be disabled.', 'arvancloud-cdn'); ?>
                        </p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" type="checkbox" id="cache_developer_mode" name="cache_developer_mode" <?php echo $development_mode ? 'checked' : ''; ?>>
                            <label class="custom-switch-label" for="cache_developer_mode">
                                <span class="active-label"><?php  esc_html_e( 'Enable', 'arvancloud-cdn' ) ?></span>
                                <span class="inactive-label"><?php  esc_html_e( 'Disable', 'arvancloud-cdn' ) ?></span>
                            </label>
                        </div>
                    </div>
                </article>
                <article class="cdn-option-new ar-card action-card">
                    <div class="action-card__content">
                        <h2 class="action-card__title"><?php esc_html_e('Always Online', 'arvancloud-cdn'); ?></h2>
                        <p class="action-card__desc">
                            <?php esc_html_e('After activating of this feature, in case of website or webserver tome out, the last saved version in arvancloud will be shown to the user. Arvancloud can only show the main page or dynamic pages if it has the permission to cache.', 'arvancloud-cdn'); ?>
                        </p>
                    </div>
                    <div class="action-card__action">
                        <div class="custom-switch custom-switch--large">
                            <input class="custom-switch-input" type="checkbox" id="cache_consistent_uptime" name="cache_consistent_uptime" <?php echo $cache_consistent_uptime ? 'checked' : ''; ?>>
                            <label class="custom-switch-label" for="cache_consistent_uptime">
                                <span class="active-label"><?php  esc_html_e( 'Enable', 'arvancloud-cdn' ) ?></span>
                                <span class="inactive-label"><?php  esc_html_e( 'Disable', 'arvancloud-cdn' ) ?></span>
                            </label>
                        </div>
                    </div>
                </article>


                <div id="lock-modal"></div>
                <div id="loading-circle"></div>
                </div>
            </form>
        </div>
    </div>
    <br>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php' ); ?>
</div>
