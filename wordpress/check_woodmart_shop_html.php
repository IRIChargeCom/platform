<?php
define('WP_USE_THEMES', false);
require_once __DIR__ . '/wp-load.php';

// Render a category or shop page query and print the container wrapper
ob_start();
wc_get_template_part('loop/loop-start');
$start_html = ob_get_clean();

echo "LOOP START HTML:\n";
echo htmlspecialchars($start_html) . "\n";
