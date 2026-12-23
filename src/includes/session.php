<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/csrf.php';

function sessionOptions(): array
{
    return [
        'cookie_httponly' => true,
        'cookie_secure' => siteIsHttps(),   // on the real site (APP_URL=https://...) the cookie never travels unencrypted
        'use_strict_mode' => true,
        'cookie_samesite' => 'Lax',   // the cookie isn't sent on cross-site POSTs (basic CSRF protection)
    ];
}

if (session_status() === PHP_SESSION_NONE) {
    session_start(sessionOptions());
}

// Every page and API includes this file, so every POST/PUT/DELETE is checked here: it must come
// from a page on this site. SameSite=Lax alone still lets other sites send top-level GETs and
// same-site (subdomain) requests. See includes/csrf.php.
requireSameOrigin();
