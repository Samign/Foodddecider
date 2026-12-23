<?php

require_once __DIR__ . '/../includes/session.php';   // also refuses POSTs from other sites (login CSRF)
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/rate_limit.php';

// The login form posts with fetch() and wants JSON back; without JavaScript it's a normal form post.
$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function loginFailed(bool $json, string $message, int $status): never {
    http_response_code($status);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $message]);
    } else {
        echo htmlspecialchars($message);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    loginFailed($wantsJson, 'Use the login form.', 405);
}

$identifier = trim($_POST['user'] ?? '');
$password = (string)($_POST['password'] ?? '');

if ($identifier === '' || $password === '') {
    loginFailed($wantsJson, 'Fill in your email or username and your password.', 400);
}

// Password guessing: at most 30 tries per address per 15 minutes, and 10 failed tries per account
// per 15 minutes (from any address). nginx adds a per-second limit in front (nginx.conf).
$accountBucket = 'login-fail:' . mb_strtolower($identifier);
if (!rateLimitAllow('login-ip:' . clientIp(), 30, 900) || rateLimitExceeded($accountBucket, 10, 900)) {
    rateLimitRefuse('Too many login attempts. Wait 15 minutes and try again.', 900, $wantsJson);
}

// Email and username are matched without regard to case (Anna = anna); an exact match wins if both exist
$stmt = db()->prepare("
    SELECT u.id, ap.password_hash
    FROM users u
    JOIN auth_providers ap ON ap.user_id = u.id AND ap.provider = 'local'
    WHERE lower(u.email) = lower(:user) OR lower(u.username) = lower(:user)
    ORDER BY (u.email = :user OR u.username = :user) DESC
    LIMIT 1
");
$stmt->execute([':user' => $identifier]);
$user = $stmt->fetch();

// Older sign-ups trimmed spaces off the password before hashing it; accept those as typed too
$exact = $user && password_verify($password, $user['password_hash']);
$trimmed = $user && !$exact && trim($password) !== $password && password_verify(trim($password), $user['password_hash']);
$ok = $exact || $trimmed;

if (!$ok) {
    if (!$user) password_verify($password, '$2y$10$aNwayCd3C58AtMJXYvWJYeGoNreQ6b6KtztzQE9QCcsLXQzoKgX/6');   // same timing either way
    rateLimitHit($accountBucket);
    // One message whatever went wrong, so the form can't be used to find out which accounts exist
    loginFailed($wantsJson, 'That email/username and password don’t match. If you signed up with Google, use “Continue with Google”.', 401);
}

// Keep the hash up to date when PHP's default algorithm or cost changes
if ($trimmed || password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {   // from now on the password as typed
    db()->prepare("UPDATE auth_providers SET password_hash = :h WHERE user_id = :id AND provider = 'local'")
        ->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $user['id']]);
}

rateLimitReset($accountBucket);
session_regenerate_id(true);   // a new session id on login, so an old (possibly planted) one is worthless
$_SESSION['user_id'] = $user['id'];

if ($wantsJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true]);
    exit;
}
header('Location: /index.php');
exit;
