<?php
require_once __DIR__ . '/config.php';

session_start([
    'cookie_httponly' => true,
    'cookie_secure' => siteIsHttps(),   // on the real site (APP_URL=https://...) the cookie never travels unencrypted
    'use_strict_mode' => true,
    'cookie_samesite' => 'Lax',   // the cookie isn't sent on cross-site POSTs (basic CSRF protection)
]);
