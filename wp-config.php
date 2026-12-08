<?php
/** Fresh-site configuration. Set your own database and domain before use. */
define('DB_NAME', 'local');
define('DB_USER', 'root');
define('DB_PASSWORD', 'root');
define('DB_HOST', 'localhost');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

// Replace both URLs with the real address of this installation.
//define( 'WP_HOME', 'https://moghaddasi-wordpress.local/' );
//define( 'WP_SITEURL', 'https://moghaddasi-wordpress.local/' );

define('AUTH_KEY', 'NqI5g_Es2xhU0-QpVCDvnVjg7V9ImhOohi3a7HbANpE1jQ7pn9oExwjHxYTp-PxV');
define('SECURE_AUTH_KEY', '_U0e3WDhN5WFddwjlLiqrH2yu1fH7OJubMAzIuva4rmHyngn4hCgUflyd7Inp0W_');
define('LOGGED_IN_KEY', 'yPKJiuizZ2inrAiZ7alLUPc8N5I66bE6iSCvK12aHTrCGIAroQM4UyT8ugQjinXt');
define('NONCE_KEY', 'g7Etwh4spS8rBmICSY1T2FiLk5GB13p8H8l_sIzVa-yFMvGHztI5Yo19r4ggI0G8');
define('AUTH_SALT', '81DYJvOgmsRGxPSGIUUyETYMh0ikdoAI63-vArVd6ccvbDFbFBGF2spkdCIlPv9Q');
define('SECURE_AUTH_SALT', '0ep_d6dFjlJsPHaR5bQuF0xlBOdpjFZ064lUY6SXWVRhw16Bic-byTuT8lqUvOVb');
define('LOGGED_IN_SALT', '5MqP8QOPxrLJxNR3BZBql0XuiiSjNasVlnon7C2H9naPHHgHjQ80rUCyyH8Gjj6m');
define('NONCE_SALT', 'cU893qBXgF8bBK-qR3Tph0WhUXsGBtgrT9P_MyCo4npLfAcxuGvv3jQB8UTw61-q');

$table_prefix = 'wp_';
define('WP_DEBUG', false);
define('WP_ENVIRONMENT_TYPE', 'production');
define('DISALLOW_FILE_EDIT', true);
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
