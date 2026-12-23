<?php
// Who runs the site and how to reach them: shown in the privacy policy, the terms and the footer,
// and used for reports of illegal content (EU Digital Services Act). CONTACT_EMAIL in .env overrides.
const SITE_OWNER_NAME = 'Samuel Ignell';
const SITE_CONTACT_EMAIL_DEFAULT = 'samuelignell@hotmail.com';

function siteContactEmail(): string
{
    $email = getenv('CONTACT_EMAIL');
    return ($email !== false && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : SITE_CONTACT_EMAIL_DEFAULT;
}

function env(string $key, bool $required = true): string
{
    $value = getenv($key);

    if ($required && ($value === false || $value == '')) {
        throw new RuntimeException("Missing environment varible {$key}");
    }

    return $value === false ? '' : $value;
}

/**
 * The site's public address without a trailing slash, e.g. "https://fooddecider.com".
 * Set APP_URL in .env on the server: Google sign-in and link previews need the real address.
 * Without it (local development) it's worked out from the request.
 */
function appUrl(): string
{
    $url = rtrim(env('APP_URL', false), '/');
    if ($url !== '') return $url;

    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) $host = 'localhost';   // the Host header is the visitor's to set
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** True when the site is served over HTTPS (then cookies are only ever sent over HTTPS). */
function siteIsHttps(): bool
{
    return str_starts_with(appUrl(), 'https://');
}
