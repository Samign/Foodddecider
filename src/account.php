<?php
// /account: your details, download your data, change email or password, connect Google, delete the account.
// The forms post to api/account/account.php (and auth/google.php for Google).
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/modules.php';
require_once __DIR__ . '/includes/account.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: /?login=1');
    exit;
}

$user = getUser();
$db = db();
$withPassword = hasPassword($db, (string)$user['id']);
$withGoogle = hasGoogle($db, (string)$user['id']);
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <?php getHeadAssets(); ?>
    <title>Account and privacy - FoodDecider</title>
</head>
<body>
    <div class="modal-overlay hidden" id="modal-overlay"></div>
    <?php getNavBar(); ?>
    <?php getExpandedModal(); ?>

    <main class="text-page">
        <h1>Account and privacy</h1>
        <p class="rv-muted">Your details, a copy of your data, and the way out. What we keep and why is in the <a href="/privacy">privacy policy</a>.</p>

        <section class="account-card">
            <h2>Your account</h2>
            <dl class="account-facts">
                <dt>Username</dt><dd><?= $e($user['username']) ?></dd>
                <dt>Email</dt><dd><?= $e($user['email']) ?></dd>
                <dt>Log in with</dt><dd><?= $e(implode(' and ', array_filter([$withPassword ? 'password' : null, $withGoogle ? 'Google' : null]))) ?></dd>
            </dl>
        </section>

        <section class="account-card">
            <h2>Download your data</h2>
            <p>One file with everything FoodDecider stores about you: account, recipes, saved recipes, follows, groups, shopping lists, weekly plan, goals and recently viewed recipes.</p>
            <a class="btn" href="/api/account/account.php?download=1"><span class="material-symbols-outlined" aria-hidden="true">download</span>Download (JSON)</a>
        </section>

        <?php if ($withPassword): ?>
        <section class="account-card">
            <h2>Change email</h2>
            <form method="POST" action="/api/account/account.php" class="fm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="change_email">
                <div><label class="l" for="new-email">New email</label>
                    <input class="in-t" id="new-email" type="email" name="email" autocomplete="email" required></div>
                <div><label class="l" for="email-password">Your password</label>
                    <input class="in-t" id="email-password" type="password" name="password" autocomplete="current-password" required></div>
                <button type="submit" class="btn p"><span class="material-symbols-outlined" aria-hidden="true">mail</span>Change email</button>
            </form>
        </section>

        <section class="account-card">
            <h2>Change password</h2>
            <form method="POST" action="/api/account/account.php" class="fm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="change_password">
                <div><label class="l" for="current-password">Current password</label>
                    <input class="in-t" id="current-password" type="password" name="password" autocomplete="current-password" required></div>
                <div><label class="l" for="new-password">New password</label>
                    <input class="in-t" id="new-password" type="password" name="new_password" autocomplete="new-password" minlength="8" maxlength="72" required>
                    <small class="field-hint">At least 8 characters</small></div>
                <button type="submit" class="btn p"><span class="material-symbols-outlined" aria-hidden="true">lock</span>Change password</button>
            </form>
        </section>
        <?php endif; ?>

        <?php if (googleConfigured() && !$withGoogle): ?>
        <section class="account-card">
            <h2>Connect Google</h2>
            <p>Log in with your Google account from now on, as well as with your password.</p>
            <form method="POST" action="/auth/google.php">
                <?= csrfField() ?>
                <input type="hidden" name="connect" value="1">
                <button type="submit" class="btn"><span class="material-symbols-outlined" aria-hidden="true">link</span>Connect Google</button>
            </form>
        </section>
        <?php endif; ?>

        <section class="account-card danger">
            <h2>Delete your account</h2>
            <p>This deletes your account, your recipes and their photos, your shopping lists, weekly plan, goals, follows and saves, straight away. It can’t be undone. Groups you own pass to another member. Copies other people forked from your recipes are theirs and stay.</p>
            <form method="POST" action="/api/account/account.php" class="fm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <?php if ($withPassword): ?>
                    <div><label class="l" for="delete-password">Your password</label>
                        <input class="in-t" id="delete-password" type="password" name="password" autocomplete="current-password" required></div>
                <?php else: ?>
                    <div><label class="l" for="delete-username">Type your username (<?= $e($user['username']) ?>)</label>
                        <input class="in-t" id="delete-username" type="text" name="username" autocomplete="off" required></div>
                <?php endif; ?>
                <label class="check"><input type="checkbox" name="confirm" value="1" required> Yes, delete my account and everything in it</label>
                <button type="submit" class="btn danger-quiet"><span class="material-symbols-outlined" aria-hidden="true">delete</span>Delete my account</button>
            </form>
        </section>
    </main>

    <?php addEditModal(); ?>
    <?php getFooter(); ?>
    <script type="module" src="/assets/main.js"></script>
</body>
</html>
