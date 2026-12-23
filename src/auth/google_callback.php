<?php
// Google sends people back here after they picked an account (see includes/google_auth.php).

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/google_auth.php';

header('Cache-Control: no-store');

function googleLoginProblem(string $message, int $status = 400): never {
    http_response_code($status);
    require_once __DIR__ . '/../includes/modules.php';
    ?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <?php getHeadAssets(); ?>
    <title>Sign-in problem - FoodDecider</title>
</head>
<body>
    <main class="auth-problem">
        <h1>Couldn’t sign you in with Google</h1>
        <p><?= htmlspecialchars($message) ?></p>
        <p><a class="btn p" href="/">Back to FoodDecider</a> <a class="btn" href="/auth/google.php">Try again</a></p>
    </main>
</body>
</html><?php
    exit;
}

$returnTo = safeReturnPath($_SESSION['google_oauth']['return'] ?? '/');

// They pressed Cancel on Google's page: just go back
if (isset($_GET['error'])) {
    unset($_SESSION['google_oauth']);
    header('Location: ' . $returnTo);
    exit;
}

if (!googleConfigured() || !isset($_GET['code'], $_GET['state']) || !is_string($_GET['code']) || !is_string($_GET['state'])) {
    googleLoginProblem('The sign-in link was incomplete. Please try again.');
}

try {
    $claims = googleFinish($_GET['code'], $_GET['state']);
} catch (Throwable $e) {
    error_log('Google sign-in: ' . $e->getMessage());
    googleLoginProblem('The sign-in expired or was started in another tab. Please try again.');
}

// "Connect Google": only for the same user who started it and is still logged in
$connectUser = $claims['connect_user'] ?? null;
if ($connectUser !== null && (string)($_SESSION['user_id'] ?? '') !== (string)$connectUser) {
    googleLoginProblem('You were logged out before Google answered. Log in and try again.');
}

try {
    $user = userForGoogle(db(), $claims, $connectUser);
} catch (GoogleLoginRefused $e) {
    googleLoginProblem($e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('Google sign-in, account: ' . $e->getMessage());
    googleLoginProblem('Something went wrong on our side. Please try again in a moment.', 500);
}

session_regenerate_id(true);   // new session id on login
$_SESSION['user_id'] = $user['id'];
if ($connectUser !== null) $_SESSION['flash'] = 'Google is now connected to your account.';

header('Location: ' . $claims['return']);
exit;
