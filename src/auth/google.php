<?php
// "Continue with Google": off to Google's account picker. ?return=/recipe/12 brings them back there afterwards.

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/google_auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';

if (!rateLimitAllow('google-start:' . clientIp(), 30, 600)) {
    rateLimitRefuse('Too many sign-in attempts. Wait a few minutes and try again.', 600, false);
}

if (!googleConfigured()) {
    http_response_code(503);
    exit('Google sign-in is not set up on this site yet.');
}

header('Cache-Control: no-store');

if (isset($_SESSION['user_id'])) {
    // Logged in: only "Connect Google" (a POST from /account) goes on to Google, to add it to this account.
    // A POST, so another site can't start it; session.php has already checked it came from this site.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['connect'] ?? '') === '1') {
        header('Location: ' . googleStartUrl('/account', (string)$_SESSION['user_id']), true, 303);
        exit;
    }
    header('Location: ' . safeReturnPath($_GET['return'] ?? '/'));   // already logged in
    exit;
}

header('Location: ' . googleStartUrl($_GET['return'] ?? '/'));
exit;
