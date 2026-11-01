<?php
/**
 * Template Name: Sandals Store Home
 * Description: Custom home page for the sandals store with premium layout.
 */

get_header(); ?>

<div class="sandals-home-wrapper">
    <?php echo do_shortcode('[sandals_home_hero]'); ?>
    <?php echo do_shortcode('[sandals_discount_banner]'); ?>
    <?php echo do_shortcode('[sandals_category_grid]'); ?>
    <?php echo do_shortcode('[digikala_category_showcase category="men-slippers-sandals" limit="8" title="پیشنهادهای ویژه"]'); ?>
</div>

<?php get_footer(); ?>
