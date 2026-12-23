<?php
/**
 * "Continue with Google": log in or sign up with a Google account (OAuth 2.0 / OpenID Connect).
 *
 *   /auth/google.php           sends the visitor to Google, with a one-time state + PKCE code
 *   /auth/google_callback.php  Google sends them back here with a code; we swap it for their
 *                              id token (server to server, with our client secret), then log them in
 *
 * Accounts:
 *   - Seen this Google account before (auth_providers.provider_user_id = Google's "sub") -> that user.
 *   - Started while logged in ("Connect Google" on /account) -> Google is added to that account.
 *   - Else an account with the same email already exists -> refused, NOT linked. Sign-up doesn't
 *     verify email addresses, so anyone could have created that account with someone else's address
 *     and a password they know; linking would hand them the real owner's account later.
 *     The owner logs in with their password and connects Google from /account instead.
 *   - Else a new account: username from their name, their Google photo as profile picture.
 *
 * Needs in .env: GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET and APP_URL (see DEPLOY.md).
 * No library needed: two HTTPS requests with curl.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

const GOOGLE_AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const GOOGLE_ISSUERS   = ['https://accounts.google.com', 'accounts.google.com'];

/** Google sign-in is only offered when it's set up in .env. */
function googleConfigured(): bool {
    return env('GOOGLE_CLIENT_ID', false) !== '' && env('GOOGLE_CLIENT_SECRET', false) !== '';
}

/** Must be listed exactly like this under "Authorized redirect URIs" in Google Cloud Console. */
function googleRedirectUri(): string {
    return appUrl() . '/auth/google_callback.php';
}

/** Only paths on this site, so the return address can't send people somewhere else. */
function safeReturnPath(?string $path): string {
    $path = (string)$path;
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, '\\')
        || preg_match('/[\x00-\x1F]/', $path) || str_starts_with($path, '/auth/')) {
        return '/';
    }
    return $path;
}

function base64UrlEncode(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function base64UrlDecode(string $text): string|false {
    return base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
}

/**
 * The Google address to send the visitor to. Remembers state, nonce and PKCE verifier in the session.
 * $connectUserId: the logged-in user who asked to add Google to their account (null = log in / sign up).
 */
function googleStartUrl(string $returnPath, ?string $connectUserId = null): string {
    $state    = base64UrlEncode(random_bytes(24));
    $nonce    = base64UrlEncode(random_bytes(24));
    $verifier = base64UrlEncode(random_bytes(48));

    $_SESSION['google_oauth'] = [
        'state'    => $state,
        'nonce'    => $nonce,
        'verifier' => $verifier,
        'return'   => safeReturnPath($returnPath),
        'started'  => time(),
        'connect'  => $connectUserId,
    ];

    return GOOGLE_AUTH_URL . '?' . http_build_query([
        'client_id'             => env('GOOGLE_CLIENT_ID'),
        'redirect_uri'          => googleRedirectUri(),
        'response_type'         => 'code',
        'scope'                 => 'openid email profile',
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => base64UrlEncode(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
        'prompt'                => 'select_account',
    ]);
}

/**
 * Swap the code from Google for the person's details. Returns the id token's claims
 * (sub, email, email_verified, name, given_name, picture...) or throws with a reason for the log.
 */
function googleFinish(string $code, string $state): array {
    $saved = $_SESSION['google_oauth'] ?? null;
    unset($_SESSION['google_oauth']);                       // one use only

    if (!$saved || !hash_equals($saved['state'], $state)) {
        throw new RuntimeException('state does not match (expired, or opened in another browser)');
    }
    if (time() - $saved['started'] > 600) {
        throw new RuntimeException('sign-in took longer than 10 minutes');
    }

    $ch = curl_init(GOOGLE_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'code'          => $code,
            'client_id'     => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
            'redirect_uri'  => googleRedirectUri(),
            'grant_type'    => 'authorization_code',
            'code_verifier' => $saved['verifier'],
        ]),
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    unset($ch);

    $data = json_decode((string)$body, true);
    if ($status !== 200 || empty($data['id_token'])) {
        $why = $data['error_description'] ?? $data['error'] ?? $curlError ?: "HTTP $status";
        throw new RuntimeException("token exchange failed: $why");
    }

    // The token came straight from Google over HTTPS in answer to our secret, so (as OpenID Connect
    // allows) we don't need to check its signature, but we do check it's for us and still valid.
    $parts = explode('.', $data['id_token']);
    $claims = count($parts) === 3 ? json_decode((string)base64UrlDecode($parts[1]), true) : null;
    if (!is_array($claims)) throw new RuntimeException('unreadable id token');

    $aud = (array)($claims['aud'] ?? []);
    if (!in_array(env('GOOGLE_CLIENT_ID'), $aud, true))              throw new RuntimeException('token is for another app');
    if (!in_array($claims['iss'] ?? '', GOOGLE_ISSUERS, true))        throw new RuntimeException('token not from Google');
    if (($claims['exp'] ?? 0) < time() - 60)                          throw new RuntimeException('token expired');
    if (!hash_equals($saved['nonce'], (string)($claims['nonce'] ?? ''))) throw new RuntimeException('nonce does not match');
    if (empty($claims['sub']) || empty($claims['email']))             throw new RuntimeException('no account id or email');

    $claims['return'] = $saved['return'];
    $claims['connect_user'] = $saved['connect'] ?? null;
    return $claims;
}

/**
 * auth_providers was made for one password per user (user_id UNIQUE, no column for Google's id).
 * This lets a user have both a password and Google. Safe to call every time; does nothing once done.
 * (db/init/005_google_auth.sql does the same for new databases.)
 */
function ensureGoogleAuthSchema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;

    $has = $db->query("
        SELECT 1 FROM information_schema.columns
        WHERE table_name = 'auth_providers' AND column_name = 'provider_user_id'
    ")->fetchColumn();
    if ($has) return;

    $db->exec("ALTER TABLE auth_providers ADD COLUMN IF NOT EXISTS provider_user_id TEXT");
    $db->exec("ALTER TABLE auth_providers DROP CONSTRAINT IF EXISTS auth_providers_user_id_key");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS auth_providers_user_provider ON auth_providers (user_id, provider)");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS auth_providers_provider_uid ON auth_providers (provider, provider_user_id)
               WHERE provider_user_id IS NOT NULL");
}

/** A free username from their Google name ("Anna Svensson" -> "anna.svensson", "anna.svensson2"...). */
function usernameFromGoogle(PDO $db, array $claims): string {
    $source = $claims['name'] ?? $claims['given_name'] ?? '';
    if (trim($source) === '') $source = explode('@', $claims['email'])[0];

    // Same rules as signup.php: letters, digits, _ . - only (used in URLs and file names)
    $ascii = function_exists('transliterator_transliterate')
        ? transliterator_transliterate('Any-Latin; Latin-ASCII', $source)
        : (@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $source) ?: $source);
    $name = strtolower(preg_replace('/\s+/', '.', trim((string)$ascii)));
    $name = preg_replace('/[^a-z0-9_.-]/', '', $name);
    $name = preg_replace('/^[^a-z0-9]+|[._-]+$/', '', $name);
    $name = substr($name, 0, 24);
    if (strlen($name) < 3) $name = 'cook';

    $taken = $db->prepare("SELECT 1 FROM users WHERE lower(username) = lower(:u)");
    for ($i = 0; $i < 50; $i++) {
        $candidate = $i === 0 ? $name : $name . ($i < 20 ? $i + 1 : '-' . bin2hex(random_bytes(2)));
        $taken->execute([':u' => $candidate]);
        if (!$taken->fetchColumn()) return $candidate;
    }
    return $name . '-' . bin2hex(random_bytes(4));
}

/**
 * The user id for this Google account: existing, connected to the logged-in user, or newly created.
 * Throws GoogleLoginRefused with a message for the visitor when it can't be done.
 * $connectUserId: set when a logged-in user started "Connect Google" (see googleStartUrl()).
 */
class GoogleLoginRefused extends RuntimeException {}

function userForGoogle(PDO $db, array $claims, ?string $connectUserId = null): array {
    ensureGoogleAuthSchema($db);
    $sub = (string)$claims['sub'];
    $email = trim((string)$claims['email']);

    // 1. Seen before
    $stmt = $db->prepare("SELECT user_id FROM auth_providers WHERE provider = 'google' AND provider_user_id = :sub");
    $stmt->execute([':sub' => $sub]);
    if ($id = $stmt->fetchColumn()) {
        if ($connectUserId !== null && (string)$id !== (string)$connectUserId) {
            throw new GoogleLoginRefused('That Google account is already used by another FoodDecider account.');
        }
        return ['id' => $id, 'new' => false];
    }

    // 2. A logged-in user connecting Google to their own account (they proved who they are by logging in)
    if ($connectUserId !== null) {
        $other = $db->prepare("SELECT 1 FROM auth_providers WHERE user_id = :id AND provider = 'google'");
        $other->execute([':id' => $connectUserId]);
        if ($other->fetchColumn()) {
            throw new GoogleLoginRefused('Your account is already connected to a different Google account.');
        }
        $db->prepare("INSERT INTO auth_providers (user_id, provider, provider_user_id) VALUES (:id, 'google', :sub)")
           ->execute([':id' => $connectUserId, ':sub' => $sub]);
        return ['id' => $connectUserId, 'new' => false];
    }

    $db->beginTransaction();
    try {
        // 3. Same email as an existing account: never linked automatically (see the top of this file)
        $stmt = $db->prepare("SELECT 1 FROM users WHERE lower(email) = lower(:email) LIMIT 1");
        $stmt->execute([':email' => $email]);
        if ($stmt->fetchColumn()) {
            throw new GoogleLoginRefused('There is already a FoodDecider account with this email. Log in with your password, '
                . 'then choose “Connect Google” under Account and privacy to use Google from then on.');
        }

        // 4. New account
        $username = usernameFromGoogle($db, $claims);
        $stmt = $db->prepare("INSERT INTO users (email, username) VALUES (:email, :username) RETURNING id");
        $stmt->execute([':email' => $email, ':username' => $username]);
        $id = $stmt->fetchColumn();
        $db->prepare("INSERT INTO auth_providers (user_id, provider, provider_user_id) VALUES (:id, 'google', :sub)")
           ->execute([':id' => $id, ':sub' => $sub]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    saveGoogleProfilePicture($db, $id, $username, $email, $claims['picture'] ?? null);
    return ['id' => $id, 'new' => true];
}

/** Their Google photo as profile picture; the generated avatar if there isn't one (or it can't be fetched). */
function saveGoogleProfilePicture(PDO $db, string $userId, string $username, string $email, ?string $picture): void {
    require_once __DIR__ . '/upload_image.php';
    require_once __DIR__ . '/identicon.php';

    $base = null;
    if ($picture && preg_match('~^https://[a-z0-9.-]+\.googleusercontent\.com/~i', $picture)) {
        // Google gives a 96 px picture; "=s512-c" asks for the same picture at 512 px
        $big = preg_replace('/=s\d+(-c)?$/', '=s512-c', $picture);
        try {
            $base = processRecipeImage($big, null, $username, 'profile');
        } catch (Throwable $e) {
            error_log('Google profile picture: ' . $e->getMessage());
        }
    }

    if ($base) {
        $db->prepare("UPDATE users SET image_base = :b WHERE id = :id")->execute([':b' => $base, ':id' => $userId]);
        return;
    }
    $dir = __DIR__ . '/../uploads/profile_pictures';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents("$dir/{$username}_avatar.svg", generateIdenticon($email));
}
