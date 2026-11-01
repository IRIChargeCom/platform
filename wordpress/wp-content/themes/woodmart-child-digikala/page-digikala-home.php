<?php
/**
 * Template Name: Digikala Home Page
 *
 * Clean minimal template for Sandals Store using custom shortcodes.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

<?php get_header(); ?>

<div class="main-page-wrapper dk-home-wrapper">
    <div class="container main-templated-container">
        <div class="row">
            <div class="site-content col-lg-12 col-md-12 col-12" role="main">
                <?php echo do_shortcode('[sandals_home_hero]'); ?>
                <?php echo do_shortcode('[sandals_discount_banner]'); ?>
                <?php echo do_shortcode('[sandals_category_grid]'); ?>
            </div>
        </div>
    </div>
</div>

<?php get_footer(); ?>
