<?php
use WP_Arvan\CDN\Domain_Info;
use WP_Arvan\CDN\Acceleration;

$options = Acceleration::get_options();
$ioption = Acceleration::get_img_options();
if (!$options || !isset($options['status'])) {
    wp_safe_redirect(esc_url(admin_url('/admin.php?page=arvancloud-cdn')));
}
$level = Domain_Info::get_domain_info()['plan_level'];
$js_optimization = false;
$css_optimization = false;
$png_optimization = false;
$jpeg_optimization = false;
$gif_optimization = false;
if ($options['status'] == true && isset($options['extensions'])) {
    $js_optimization = in_array('js', $options['extensions']);
    $css_optimization = in_array('css', $options['extensions']);
    $png_optimization = in_array('png', $options['extensions']);
    $jpeg_optimization = in_array('jpeg', $options['extensions']);
    $gif_optimization = in_array('gif', $options['extensions']);
}
?>
<div class="wrap ar-wrap">
    <?php require_once(ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php') ?>
    <br>
    <div class="arvan-wrapper">
        <div class="arvan-card">
            <form class="arvancloud-options-form arvancloud-acceleration-options" method="post"
                  action="<?php echo esc_url(admin_url('/admin.php?page=arvancloud-cdn')); ?>" data-type="acceleration">
                <div class="ar-acceleration">
                    <h1 class="mb-8 acceleration-title"><?php esc_html_e('Web Acceleration', 'arvancloud-cdn'); ?></h1>
                    <p class="font-14 font-weight-medium"><?php echo esc_html__('When this feature is enabled, ArvanCloud\'s edge servers will be shown the latest cache version of your site to the users if your website or web server goes down.', 'arvancloud-cdn') ?></p>
                    <article class="cdn-option-new ar-card p-24 mb-24">
                        <h2 class="mb-8"><?php esc_html_e('CSS and JavaScript Optimization', 'arvancloud-cdn'); ?></h2>
                        <p class="font-14 font-weight-medium mb-16"><?php esc_html_e('With enabling this feature the size of files will decrease by linearizing, summarizing, and removing comments.', 'arvancloud-cdn'); ?></p>
                        <div>
                            <div class="custom-switch custom-switch--large me-24">
                                <input data-label="<?php esc_html_e('CSS Optimization', 'arvancloud-cdn'); ?>"
                                       class="custom-switch-input" type="checkbox" id="css_optimization"
                                       name="css_optimization" <?php echo ($css_optimization == true) ? 'checked' : ''; ?>>
                                <label class="custom-switch-label" for="css_optimization">CSS</label>
                            </div>
                            <div class="custom-switch custom-switch--large">
                                <input data-label="<?php esc_html_e('Javascript Optimization', 'arvancloud-cdn'); ?>"
                                       class="custom-switch-input" type="checkbox" id="js_optimization"
                                       name="js_optimization" <?php echo ($js_optimization == true) ? 'checked' : ''; ?>>
                                <label class="custom-switch-label" for="js_optimization">JavaScript</label>
                            </div>
                        </div>
                    </article>
                    <article class="cdn-option-new ar-card p-24 mb-24">
                        <h2 class="mb-8"><?php esc_html_e('Image Compression', 'arvancloud-cdn'); ?></h2>
                        <p class="font-14 font-weight-medium mb-16"><?php esc_html_e('When enabled, converting images to Webp reduces file size and speeds up loading', 'arvancloud-cdn'); ?> </p>
                        <div>
                            <div class="custom-switch custom-switch--large me-24">
                                <input data-label="<?php esc_html_e('JPG Optimization', 'arvancloud-cdn'); ?>" class="custom-switch-input"  type="checkbox" id="jpeg_optimization" name="jpeg_optimization" <?php echo ($jpeg_optimization == true) ? 'checked' : ''; ?>>
                                <label class="custom-switch-label" for="jpeg_optimization">JPG</label>
                            </div>
                            <div class="custom-switch custom-switch--large me-24">
                                <input data-label="<?php esc_html_e('PNG Optimization', 'arvancloud-cdn'); ?>" class="custom-switch-input" type="checkbox" id="png_optimization" name="png_optimization" <?php echo ($png_optimization == true) ? 'checked' : ''; ?>>
                                <label class="custom-switch-label" for="png_optimization">PNG</label>
                            </div>
                            <div class="custom-switch custom-switch--large">
                                <input data-label="<?php esc_html_e('GIF Optimization', 'arvancloud-cdn'); ?>" class="custom-switch-input"  type="checkbox" id="gif_optimization" name="gif_optimization" <?php echo ($gif_optimization == true) ? 'checked' : ''; ?>>
                                <label class="custom-switch-label" for="gif_optimization">GIF</label>
                            </div>
                        </div>
                    </article>
                    <article class="ar-card p-24 mb-24">
                        <div class="display-flex align-items-start">
                            <div class="flex-grow-1 me-16 mb-16">
                                <div class="cdn-option-new custom-switch custom-switch--large mb-8">
                                    <input class="custom-switch-input" <?php echo $level==1?' disabled="disabled"':''; echo $ioption['status']=='on'?'checked="checked"':'' ?> type="checkbox" name="resize_images" id="custom-checkbox-17">
                                    <label class="custom-switch-label" for="custom-checkbox-17"><h2 class="m-0"><?php esc_html_e('Image Resizing', 'arvancloud-cdn'); ?></h2></label>
                                </div>
                                <p class="font-14 font-weight-medium m-0"><?php esc_html_e('The CDN server displays the images according to the dimensions requested by the user and removes the extra load from your main server. When enabled, add the desired dimensions in the end of the file address. Example:', 'arvancloud-cdn'); ?></p>
                            </div>
                            <a class="btn btn--enterprise btn--medium" href="https://panel.arvancloud.ir/cdn/<?php echo \WP_Arvan\Helper::get_site_domain() ?>/plans"><?php esc_html_e('Upgrade Plan', 'arvancloud-cdn'); ?></a>
                        </div>
                        <p class="m-0 dir-ltr ar-example-msg"><?php echo \WP_Arvan\Helper::get_site_domain(); ?>/imagename.jpg?width=100&height=50</p>
                        <p class="display-flex align-items-start"><?php esc_html_e('This feature is active in professional and higher packages.', 'arvancloud-cdn'); ?></p>
                    </article>
                    <div id="lock-modal"></div>
                    <div id="loading-circle"></div>
                </div>
            </form>
        </div>
    </div>
    <br>
    <?php require_once(ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php'); ?>
</div>