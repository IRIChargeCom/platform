<?php
define('WP_USE_THEMES', false);
require_once __DIR__ . '/wp-load.php';

$args = [
    'post_type'      => 'product',
    'posts_per_page' => 1,
    'status'         => 'publish',
];

$query = new WP_Query($args);
if ($query->have_posts()) {
    $query->the_post();
    wc_set_loop_prop('columns', 4);
    ob_start();
    wc_get_template_part('content', 'product');
    $html = ob_get_clean();
    echo "HTML OUTPUT:\n";
    echo htmlspecialchars($html) . "\n";
}
