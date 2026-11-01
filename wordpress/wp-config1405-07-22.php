<?php

// === WSC MEMORY WATCHDOG ===
register_shutdown_function( function() {
    $error = error_get_last();
    if ( $error && $error['type'] === E_ERROR ) {
        $peak = round( memory_get_peak_usage() / 1048576, 1 );
        error_log( "[WSC-WATCHDOG] FATAL CRASH | peak={$peak}MB | file={$error['file']} | line={$error['line']} | msg={$error['message']}" );
    }
});



/**
 * The base configuration for WordPress
 *
 * The wp-config.php creation script uses this file during the installation.
 * You don't have to use the web site, you can copy this file to "wp-config.php"
 * and fill in the values.
 *
 * This file contains the following configurations:
 *
 * * MySQL settings
 * * Secret keys
 * * Database table prefix
 * * ABSPATH
 *
 * @link https://wordpress.org/support/article/editing-wp-config-php/
 *
 * @package WordPress
 */

// ** MySQL settings - You can get this info from your web host ** //
/** The name of the database for WordPress */
define( 'DB_NAME', "dafeir_siteasli" );

/** MySQL database username */
define( 'DB_USER', "root" );

/** MySQL database password */
define( 'DB_PASSWORD', "" );

/** MySQL hostname */
define( 'DB_HOST', "localhost" );

/** Database charset to use in creating database tables. */
define( 'DB_CHARSET', 'utf8mb4' );

/** The database collate type. Don't change this if in doubt. */
define( 'DB_COLLATE', '' );

/**#@+
 * Authentication unique keys and salts.
 *
 * Change these to different unique phrases! You can generate these using
 * the {@link https://api.wordpress.org/secret-key/1.1/salt/ WordPress.org secret-key service}.
 *
 * You can change these at any point in time to invalidate all existing cookies.
 * This will force all users to have to log in again.
 *
 * @since 2.6.0
 */
define( 'AUTH_KEY',         '}5c=YeA,=fRwuI+,[a`cGHg=jk@e]C4,%jaw=w?m:wSY,3e*qIP]dPa`Gw!4,UeM' );
define( 'SECURE_AUTH_KEY',  '+2EYL,%eviwCm.]9P`v9vo[zJXYyuZ7 B]0-xcA=#j;77|]wcw?D-@q.{TOWrWtN' );
define( 'LOGGED_IN_KEY',    'ZV6Qgn;y`O{l@Vf@??92Y$HH@mp=t!TjHZWb+=WR3abW7+?Sug1uJaLrclnIpRq-' );
define( 'NONCE_KEY',        'fhrmY14jl #ba5iTwt#|iyeJz([;@ZLB.BU1I#Jx>Mki9jf-[()tL}<?-SldMZS&' );
define( 'AUTH_SALT',        'kXU&7u+Vl`@q<yCHBP *tjR?D^R!==o;ECEF:}?Cp(EB$)^5c;9Lbxai?9&HXnnr' );
define( 'SECURE_AUTH_SALT', 'L]4J!a2rQ)kps{)rk@9[C^-}+0JhRCF;NTIqOfZtBSF#R;fh=@1~`j~C2Re$(@MN' );
define( 'LOGGED_IN_SALT',   '$G-byg4_h2nQe83fXw29hR~^`D)j,F[!Wjuq#UJuQWl6:s;pu#m 9(my5aJr3Ea_' );
define( 'NONCE_SALT',       'dqkz.:`XncF>g2:b|sZ`s_8IG/I1JT,;Gsxa@WCq ~^5@x>|Z:h]12/3r0apvdgZ' );

/**#@-*/

/**
 * WordPress database table prefix.
 *
 * You can have multiple installations in one database if you give each
 * a unique prefix. Only numbers, letters, and underscores please!
 */
$table_prefix = 'wp_';

/**
 * For developers: WordPress debugging mode.
 *
 * Change this to true to enable the display of notices during development.
 * It is strongly recommended that plugin and theme developers use WP_DEBUG
 * in their development environments.
 *
 * For information on other constants that can be used for debugging,
 * visit the documentation.
 *
 * @link https://wordpress.org/support/article/debugging-in-wordpress/
 */
define( 'WP_DEBUG', true);
define('WP_DEBUG_LOG', true);
define('WP_DEBUG_DISPLAY', false);
define('ALLOW_UNFILTERED_UPLOADS', true);
/* Add any custom values between this line and the "stop editing" line. */

//DISABLE_WP_CRON اضافه کردن بصورت دستی در تسک ویندوز
//define('DISABLE_WP_CRON', true);

//define( 'WP_SITEURL', 'http://1dafe.ir' );
/* That's all, stop editing! Happy publishing. */
// ============================================================
// PROTOCOL & DOMAIN DETECTION (با پشتیبانی از شرایط قطع اینترنت و عدم تمدید SSL)
// در شرایط اضطراری یا انقضای SSL، اگر دسترسی روی HTTP باشد یا فلگ زیر true شود،
// کل سیستم به‌طور خودکار روی HTTP کار می‌کند و اجبار SSL ادمین غیرفعال خواهد بود.
// ============================================================
$emergency_disable_ssl = false; // در صورت نیاز به کارکرد اضطراری اجباری بدون SSL روی true بگذارید

if ($emergency_disable_ssl) {
    define('WP_HOME',    'http://1dafe.ir');
    define('WP_SITEURL', 'http://1dafe.ir');
    $_SERVER['HTTPS'] = 'off';
    define('FORCE_SSL_ADMIN', false);
} else {
    $is_https = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
        (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on')
    );
//2taye avali https , 2taye 2vomi http
    if ( $is_https ) {
        define('WP_HOME',    'http://1dafe.ir');
        define('WP_SITEURL', 'http://1dafe.ir');
        $_SERVER['HTTPS'] = 'on';
        // برای جلوگیری از قفل شدن ادمین در صورت انقضای ناگهانی SSL، اجبار SSL فعال نمی‌شود
        define('FORCE_SSL_ADMIN', false);
    } else {
        define('WP_HOME',    'http://1dafe.ir');
        define('WP_SITEURL', 'http://1dafe.ir');
        $_SERVER['HTTPS'] = 'off';
        define('FORCE_SSL_ADMIN', false);
    }
}

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname(__FILE__) . '/' );
}

/** Sets up WordPress vars and included files. */
require_once ABSPATH . 'wp-settings.php';

define('WP_AUTO_UPDATE_CORE', false);
define('AUTOMATIC_UPDATER_DISABLED', true);


// غیرفعال کردن QM برای AJAX و Cron
if ( defined('DOING_AJAX') || defined('DOING_CRON') ) {
    define( 'QM_DISABLED', true );
}

