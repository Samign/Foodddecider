<?php
// "Continue with Google": off to Google's account picker. ?return=/recipe/12 brings them back there afterwards.

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/google_auth.php';

if (!googleConfigured()) {
    http_response_code(503);
    exit('Google sign-in is not set up on this site yet.');
}

if (isset($_SESSION['user_id'])) {                  // already logged in
    header('Location: ' . safeReturnPath($_GET['return'] ?? '/'));
    exit;
}

header('Cache-Control: no-store');
header('Location: ' . googleStartUrl($_GET['return'] ?? '/'));
exit;
