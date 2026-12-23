<?php
/**
 * Cross-site request forgery (CSRF) protection, two layers. Every POST/PUT/DELETE must pass both:
 *
 * 1. Where it came from. Browsers say so in Sec-Fetch-Site and Origin; a request either of them
 *    says came from another site is refused.
 * 2. A secret token. Each session has a random token, printed into every page
 *    (<meta name="csrf-token">, and a hidden csrf_token field in forms: csrfField()).
 *    assets/csrf.js adds it to every fetch() to this site as the X-CSRF-Token header.
 *    Another site can't read our pages, so it can't know the token. This also covers old
 *    browsers that send neither header.
 *
 * Reading (GET/HEAD/OPTIONS) is never refused, so every state-changing endpoint must
 * use POST (delete_recipe.php and logout.php were GET before).
 */

/** This session's token (made on first use). */
function csrfToken(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) return '';
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** The hidden field for a <form method="POST">. */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">';
}

function hasValidCsrfToken(): bool
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    $expected = $_SESSION['csrf_token'] ?? '';
    return is_string($sent) && is_string($expected) && $expected !== '' && hash_equals($expected, $sent);
}

function requestHost(): string
{
    return strtolower($_SERVER['HTTP_HOST'] ?? '');
}

/** host[:port] of an absolute URL, lower case, default ports dropped. */
function hostOf(string $url): string
{
    $p = parse_url($url);
    if (!$p || empty($p['host'])) return '';
    $host = strtolower($p['host']);
    $port = $p['port'] ?? null;
    $default = ($p['scheme'] ?? '') === 'https' ? 443 : 80;
    return $port && $port !== $default ? "$host:$port" : $host;
}

function isSameOriginRequest(): bool
{
    $site = strtolower($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site !== '' && $site !== 'same-origin' && $site !== 'none') {
        return false;   // cross-site, or same-site from another subdomain
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $origin !== 'null') {
        $allowed = array_filter([requestHost(), hostOf(appUrl())]);
        return in_array(hostOf($origin), $allowed, true);
    }
    if ($origin === 'null') return false;   // sandboxed frames, privacy redirects: never trusted

    return true;   // no browser headers at all: not a cross-site browser request
}

function requireSameOrigin(): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (PHP_SAPI === 'cli' || in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return;

    if (!isSameOriginRequest()) {
        $error = 'This request came from another site and was blocked.';
    } elseif (!hasValidCsrfToken()) {
        // Usually a page left open across a logout or a server restart
        $error = 'This page has expired. Reload it and try again.';
    } else {
        return;
    }

    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'error' => $error]);
    exit;
}

/** For endpoints that must only ever change data on POST. */
function requirePost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Use POST.']);
        exit;
    }
}
