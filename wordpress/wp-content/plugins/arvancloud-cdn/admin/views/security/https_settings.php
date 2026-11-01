<?php
namespace WP_Arvan;
use WP_Arvan\Security\HTTPS_Settings;
use WP_Arvan\CDN\Domain_Info;
use WP_Arvan\API\HTTP\Request_Arvan;

$domain  = helper::get_site_domain();
$HTTPS   = new HTTPS_Settings(true);
$is_DNS_Cloud_enabled = Domain_Info::$DNS_Cloud;
$fcolor  = $HTTPS->data['ssl_status']?'green':'red';
$balance = Request_Arvan::get("domains/$domain/load-balancers/settings");
$rcolor  = $balance['protocol']=='https'?'green':'red';

$HSTS_duration = [
    '1mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 1),
    '2mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 2),
    '3mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 3),
    '4mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 4),
    '5mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 5),
    '6mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 6),
    '12mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 12),
    '24mo'    => sprintf( __('%s Month', 'arvancloud-cdn'), 24),
];
?>

<div class="wrap ar-wrap">
    <?php
    if ( !$is_DNS_Cloud_enabled  )
        echo wp_kses_post('<div class="notice notice-error is-dismissible"><p>'. esc_html__( 'HTTP Protocol will only be activated for the records with an enabled cloud icon. ', 'arvancloud-cdn' ) .'</p></div>');
    ?>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php' ) ?>
    <br>

    <div class="arvan-wrapper">
            <form class="arvancloud-options-form arvancloud-acceleration-options" method="post" action="<?php echo esc_url( admin_url( '/admin.php?page=arvancloud-cdn' )); ?>" data-type="https">


        <div class="arvan-wrapper-card">
            <div class="ar-https-visual">
                <div>
                    <img class="mb-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/browser.png'; ?>" alt="browser">
                    <div class="https-visual__text">Browser</div>
                </div>
                <div class="display-flex">
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-'.$fcolor.'.svg'; ?>" alt="">
                    </span>
                    <span class="https-visual__text mx-40 color-<?php echo $fcolor; ?>-500 font-14"><?php echo $HTTPS->data['ssl_status']?'HTTPS':'HTTP'; ?></span>
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-'.$fcolor.'.svg'; ?>" alt="">
                    </span>
                </div>
                <div>
                    <img class="mb-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/arvan-logo.svg'; ?>" alt="arvan logo">
                    <div class="https-visual__text font-weight-bold color-green-500">ArvanCloud</div>
                </div>
                <div class="display-flex">
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-'.$rcolor.'.svg'; ?>" alt="">
                    </span>
                    <span class="https-visual__text mx-40 color-green-500 font-14"><?php echo strtoupper($balance['protocol']) ; ?></span>
                    <span>
                        <img src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/direction-'.$rcolor.'.svg'; ?>" alt="">
                    </span>
                </div>
                <div>
                    <img class="mb-8" src="<?php echo ACCDN_PLUGIN_ROOT_URL . 'assets/images/server.png'; ?>" alt="">
                    <div class="https-visual__text">Servers</div>
                </div>
            </div>
        </div>

        <div class="arvan-wrapper-card">
            <div class="ar-https">
                <div class="custom-switch custom-switch--large mb-8 cdn-option-new">
                    <input class="custom-switch-input cdn-option" type="checkbox" id="HTTPS_Rewrite" name="ssl_status" <?php echo $HTTPS->is_HTTPS ? 'checked="checked"' : ''; ?>>
                    <label class="custom-switch-label" for="HTTPS_Rewrite">
                        <h1 class="m-0"><?php esc_html_e('Activate HTTPS', 'arvancloud-cdn') ?></h1>
                    </label>
                </div>
                <p class="mb-24 font-14 font-weight-medium"><?php esc_html_e('SSL/TLS secure protocol will be activated for your domain To enable HTTPS on the domain, you need to replace your name servers with ArvanCloud NSs and enable the cloud icon for the domain.', 'arvancloud-cdn') ?></p>
                <article class="ar-card p-24">
                    <header class="display-flex align-items-start mb-24">
                        <div class="me-16 flex-grow-1">
                            <h2 class="mb-8"><?php esc_html_e('Certificates', 'arvancloud-cdn') ?></h2>
                            <p class="font-14 font-weight-medium m-0"><?php esc_html_e('To activate HTTPS, you need to have an active certificate.', 'arvancloud-cdn') ?> </p>
                        </div>
                        <a class="btn btn--outline-primary btn--medium certificate-button" href="https://panel.arvancloud.ir/cdn/<?php echo Helper::get_site_domain(); ?>/https" target="_blank"><?php esc_html_e('Private Certificate', 'arvancloud-cdn') ?></a>
                    </header>
                    <div class="certificate-table">
                        <div class="certificate-table__row header-row">
                            <div class="certificate-table__col type-col"><?php esc_html_e('Type', 'arvancloud-cdn') ?></div>
                            <div class="certificate-table__col domain-col"><?php esc_html_e('Subdomains', 'arvancloud-cdn') ?></div>
                            <div class="certificate-table__col status-col"><?php esc_html_e('Status', 'arvancloud-cdn') ?></span></div>
                            <div class="certificate-table__col duration-col"><?php esc_html_e('Validity Duration', 'arvancloud-cdn') ?> </div>
                        </div>
                        <?php
                        if(!empty($HTTPS->data['certificates'])){
                            foreach($HTTPS->data['certificates'] as $cert){

                                $date = strtotime(substr($cert['expiry_date'],0,10))-time();
                                $days = floor($date / 86400);
                        ?>
                        <div class="ar-card ar-accordion certificate-accordion">
                            <div class="certificate-table__row certificate-row">
                                    <div class="certificate-table__col type-col">
                                        <div class="custom-checkbox">
                                        <input class="custom-checkbox-input" <?php echo $cert['active']?'checked="checked"':''; ?> type="checkbox" id="custom-checkbox-18">
                                        <label class="custom-checkbox-label" for="custom-checkbox-18"><?php esc_html_e('ArvanCloud Certificate', 'arvancloud-cdn') ?></label>
                                    </div>
                                </div>
                                <div class="certificate-table__col domain-col"><?php echo implode(', ',$cert['domain_names']); ?></div>
                                <div class="certificate-table__col status-col"><span class="ar-status ar-status--success"><?php echo $cert['active']?__('Valid', 'arvancloud-cdn'):__('Invalid', 'arvancloud-cdn'); ?></span></div>
                                <div class="certificate-table__col duration-col"><?php echo $days; ?> <?php esc_html_e('day', 'arvancloud-cdn') ?></div>
                                <div class="certificate-table__arrow ar-accordion__toggle"></div>
                            </div>
                            <div class="ar-accordion__content certificate-accordion__content">
                                <div class="certificate-accordion__content-box">
                                    <p class="mb-8 font-14 color-gray-900">
                                        <span class="font-weight-bold me-4"><?php esc_html_e('Issued by:', 'arvancloud-cdn') ?> </span>
                                        <span><?php echo $cert['issuer']; ?></span>
                                    </p>
                                    <p class="m-0 font-14 color-gray-900">
                                        <span class="font-weight-bold me-4"><?php esc_html_e('Valid until date:', 'arvancloud-cdn') ?> </span>
                                        <span><bdi><?php echo str_replace(['T','Z'],' ',$cert['expiry_date']); ?></bdi></span>
                                    </p>
                                </div>
                            </div>
                        </div>
                        <?php
                            }
                        }
                        ?>
                    </div>
                </article>
            </div>
        </div>

            </form>
    </div>

    <br>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php' ); ?>
</div>