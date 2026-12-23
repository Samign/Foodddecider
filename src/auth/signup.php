<?php

require_once __DIR__ . '/../includes/session.php';   // also refuses POSTs from other sites
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/upload_image.php';
require_once __DIR__ . '/../includes/identicon.php';
require_once __DIR__ . '/../includes/rate_limit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// Too big for PHP: every field arrives empty, which would otherwise look like a missing email
if ($tooLarge = requestTooLargeMessage()) {
    http_response_code(413);
    exit($tooLarge);
}

// Bots: at most 5 new accounts per address per hour
if (!rateLimitAllow('signup-ip:' . clientIp(), 5, 3600)) {
    rateLimitRefuse('Too many sign-ups from your network. Try again in an hour.', 3600, false);
}

$email = trim($_POST['email'] ?? '');
$username = trim($_POST['username'] ?? '');
$password = (string)($_POST['password'] ?? '');   // never trimmed: spaces are part of a password

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    http_response_code(400);
    exit('Enter a valid email address');
}

// The username ends up in file names, URLs (/user/name) and pages: letters, digits, _ . - only.
// Before this, "../../x" wrote files outside the uploads folder and "<img onerror=...>" was a valid name.
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{2,29}$/', $username)) {
    http_response_code(400);
    exit('Username: 3-30 letters, numbers, dots, dashes or underscores');
}

if (strlen($password) < 8) {
    http_response_code(400);
    exit('Password: at least 8 characters');
}
if (strlen($password) > 72) {   // bcrypt only reads the first 72 bytes
    http_response_code(400);
    exit('Password: at most 72 characters');
}

if (($_POST['accept_terms'] ?? '') !== '1') {
    http_response_code(400);
    exit('Accept the terms and privacy policy to create an account');
}

// Taken? Checked before anything is written, without regard to case (Anna = anna).
// Before, the avatar file was written first, so signing up as an existing name replaced their avatar.
$db = db();
$taken = $db->prepare("SELECT 1 FROM users WHERE lower(email) = lower(:email) OR lower(username) = lower(:username) LIMIT 1");
$taken->execute([':email' => $email, ':username' => $username]);
if ($taken->fetchColumn()) {
    http_response_code(409);
    exit('That email or username is already taken');
}

// A bad photo doesn't stop the sign-up: they get the generated avatar (the page already warned them)
$photo = $_FILES['picture'] ?? null;
$profilePicture = null;

$hash = password_hash($password, PASSWORD_DEFAULT);

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
    INSERT INTO users (email, username)
    VALUES (:email, :username)
    RETURNING id
    ");
    $stmt->execute([
        ':email' => $email,
        ':username' => $username,
    ]);
    $userId = $stmt->fetchColumn();

    $db->prepare("
    INSERT INTO auth_providers (user_id, provider, password_hash)
    VALUES (:user_id, 'local', :passwordhash)"
    )->execute([
        ':user_id' => $userId,
        ':passwordhash' => $hash
    ]);

    $db->commit();

} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();

    if ($e->getCode() === '23505') {   // taken in the moment between the check and the insert
        http_response_code(409);
        exit('That email or username is already taken');
    }
    error_log('signup: ' . $e->getMessage());
    http_response_code(500);
    exit('Something went wrong on our side. Please try again in a moment.');
}

// The account exists and the name is theirs: now the picture files can be written
if (!checkImageUpload($photo)) {
    $profilePicture = processRecipeImage(null, $photo, $username, 'profile');
}
if ($profilePicture) {
    $db->prepare("UPDATE users SET image_base = :b WHERE id = :id")->execute([':b' => $profilePicture, ':id' => $userId]);
} else {
    $dir = __DIR__ . '/../uploads/profile_pictures';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents("$dir/{$username}_avatar.svg", generateIdenticon($email));
}

session_regenerate_id(true);
$_SESSION['user_id'] = $userId;
header('Location: /index.php');
exit;
