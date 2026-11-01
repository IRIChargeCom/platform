<?php
// config.php

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https" : "http";
$host = $_SERVER['HTTP_HOST'];

$api_host = '1dafe.ir';

define('API_BASE_URL', $protocol . "://" . $api_host . "/central_api/api");
define('UI_API_KEY', 'P@ch!n_U!_S3cr3t_K$y_2024');

$GLOBALS['users'] = [];
?>