<?php
/**
 * Actions from the /account page (account.php). Plain form posts: each ends with a redirect back
 * to /account and a message, so it works without JavaScript.
 *
 *   GET  ?download=1                      everything stored about you, as a JSON file
 *   POST action=change_email     password, email
 *   POST action=change_password  password, new_password
 *   POST action=delete           password (or username, for Google-only accounts), confirm=1
 *
 * session.php has already refused posts from other sites. Password checks are rate limited.
 */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/account.php';
require_once __DIR__ . '/../../includes/rate_limit.php';

$userId = $_SESSION['user_id'] ?? null;
if (!$userId) {
    header('Location: /?login=1', true, 303);
    exit;
}
$db = db();

function backToAccount(?string $message = null, ?string $error = null): never
{
    if ($message) $_SESSION['flash'] = $message;
    if ($error) $_SESSION['flash_error'] = $error;
    header('Location: /account', true, 303);
    exit;
}

// ── Download my data ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['download'])) {
    if (!rateLimitAllow('export:' . $userId, 10, 3600)) {
        backToAccount(null, 'You’ve downloaded your data many times in the last hour. Try again later.');
    }
    $data = accountExport($db, (string)$userId);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="fooddecider-my-data-' . date('Y-m-d') . '.json"');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    backToAccount();
}

$action = (string)($_POST['action'] ?? '');
$password = (string)($_POST['password'] ?? '');
$withPassword = hasPassword($db, (string)$userId);

/** For the actions that need it: the current password, at most 10 wrong tries per 15 minutes. */
$requirePassword = function () use ($db, $userId, $password, $withPassword) {
    if (!$withPassword) return;
    $bucket = 'account-pw:' . $userId;
    if (rateLimitExceeded($bucket, 10, 900)) {
        backToAccount(null, 'Too many wrong passwords. Wait 15 minutes and try again.');
    }
    if (!checkPassword($db, (string)$userId, $password)) {
        rateLimitHit($bucket);
        backToAccount(null, 'That password isn’t right.');
    }
};

try {
    switch ($action) {
        case 'change_email': {
            if (!$withPassword) {
                backToAccount(null, 'Your account uses Google sign-in, so its email comes from Google. Write to us if it needs changing.');
            }
            $requirePassword();
            $email = trim((string)($_POST['email'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                backToAccount(null, 'Enter a valid email address.');
            }
            $taken = $db->prepare("SELECT 1 FROM users WHERE lower(email) = lower(:e) AND id <> :id");
            $taken->execute([':e' => $email, ':id' => $userId]);
            if ($taken->fetchColumn()) backToAccount(null, 'Another account already uses that email.');

            $db->prepare("UPDATE users SET email = :e WHERE id = :id")->execute([':e' => $email, ':id' => $userId]);
            backToAccount('Your email is changed.');
        }

        case 'change_password': {
            if (!$withPassword) {
                backToAccount(null, 'Your account uses Google sign-in and has no password to change.');
            }
            $requirePassword();
            $new = (string)($_POST['new_password'] ?? '');
            if (strlen($new) < 8) backToAccount(null, 'The new password needs at least 8 characters.');
            if (strlen($new) > 72) backToAccount(null, 'The new password can be at most 72 characters.');

            $db->prepare("UPDATE auth_providers SET password_hash = :h WHERE user_id = :id AND provider = 'local'")
               ->execute([':h' => password_hash($new, PASSWORD_DEFAULT), ':id' => $userId]);
            session_regenerate_id(true);
            backToAccount('Your password is changed.');
        }

        case 'delete': {
            if (($_POST['confirm'] ?? '') !== '1') {
                backToAccount(null, 'Tick the box to confirm that you want to delete your account.');
            }
            if ($withPassword) {
                $requirePassword();
            } else {
                // Google-only accounts have no password: typing the username shows it's deliberate
                $name = $db->prepare("SELECT username FROM users WHERE id = :id");
                $name->execute([':id' => $userId]);
                if (mb_strtolower(trim((string)($_POST['username'] ?? ''))) !== mb_strtolower((string)$name->fetchColumn())) {
                    backToAccount(null, 'Type your username exactly to confirm.');
                }
            }

            accountDelete($db, (string)$userId);

            $_SESSION = [];
            session_destroy();
            session_start(sessionOptions());   // a fresh, empty session just to carry the goodbye message
            $_SESSION['flash'] = 'Your account and everything in it has been deleted.';
            header('Location: /', true, 303);
            exit;
        }
    }
} catch (Throwable $e) {
    error_log("account $action: " . $e->getMessage());
    backToAccount(null, 'Something went wrong on our side. Nothing was changed. Try again in a moment.');
}

backToAccount();
