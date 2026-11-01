<?php
$credentials_status = get_option('arvan-cloud-cdn-status');
?>
<div class="wrap ar-wrap">
    <form class="arvancloud-cdn-config-form" method="post"
          action="<?php echo esc_url(admin_url('/admin.php?page=arvancloud-cdn')); ?>">
        <div class="arvan-card">
            <div class="ar-auth">
                <?php require_once(ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php') ?>
                <article class="ar-card p-24">
                    <h2 class="mb-8"><?php esc_html_e('CDN API Key', 'arvancloud-cdn') ?></h2>
                    <p class="font-14 font-weight-medium mb-8"><?php
                        esc_html_e('To get the access key, it is necessary to create a new access key by referring to the settings and adding a new machine users and enter it in the section below.', 'arvancloud-cdn')
                    ?></p>
                    <a class="link-with-icon icon-end mb-16" href="" target="_blank"><?php esc_html_e('Login to the panel', 'arvancloud-cdn') ?></a>
                    <p class="mb-8 color-gray-900 font-weight-medium"><?php esc_html_e('Access key', 'arvancloud-cdn') ?></p>
                    <div class="auth-field-group">
                        <input class="auth-input form-text-input dir-ltr" value="" autocomplete="off"
                               name="accdn-api-key" type="text"
                               placeholder="<?php echo !empty($credentials_status) ? esc_html_e("-- not shown --", 'arvancloud-cdn') : 'Apikey ********-****-****-****-************' ?>">
                        <button class="btn btn--primary btn--medium ms-16" name="config_arvancloud_api_key"
                                value="1"><?php echo esc_html_e("Save", 'arvancloud-cdn') ?></button>
                    </div>
                </article>
            </div>
        </div>
    </form>
    <br>
    <br>
    <br>
    <?php require_once(ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php'); ?>
</div>
