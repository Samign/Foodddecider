<?php
/**
 * Simple rate limits kept in the database, so they hold across PHP workers and restarts.
 *
 *   if (!rateLimitAllow('login-ip:' . clientIp(), 20, 600)) rateLimitRefuse('Too many attempts...', 600);
 *
 * nginx also limits /auth/ and the importer per IP (nginx.conf); these limits add per-account and
 * per-user counts that nginx can't see (a password guessed from many addresses, imports per user).
 */

require_once __DIR__ . '/db.php';

/** The visitor's IP. nginx puts the real one in REMOTE_ADDR (set_real_ip_from in nginx.conf). */
function clientIp(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

function ensureRateLimitSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if ($db->query("SELECT to_regclass('public.rate_limit_hits')")->fetchColumn()) return;
    $db->exec("CREATE TABLE IF NOT EXISTS rate_limit_hits (
                   bucket  TEXT        NOT NULL,
                   hit_at  TIMESTAMPTZ NOT NULL DEFAULT now()
               )");
    $db->exec("CREATE INDEX IF NOT EXISTS rate_limit_hits_bucket ON rate_limit_hits (bucket, hit_at)");
}

/**
 * Counts one hit for $bucket and says whether it's within $max hits per $seconds.
 * Refused hits count too, so hammering doesn't reopen the door sooner.
 * Buckets are hashed: no email addresses or IPs are stored in clear.
 */
function rateLimitAllow(string $bucket, int $max, int $seconds): bool
{
    try {
        $db = db();
        ensureRateLimitSchema($db);
        $key = hash('sha256', $bucket);

        $count = $db->prepare("SELECT COUNT(*) FROM rate_limit_hits
                               WHERE bucket = :b AND hit_at > now() - make_interval(secs => :s)");
        $count->execute([':b' => $key, ':s' => $seconds]);
        $n = (int)$count->fetchColumn();

        $db->prepare("INSERT INTO rate_limit_hits (bucket) VALUES (:b)")->execute([':b' => $key]);

        if (random_int(1, 200) === 1) {   // now and then, forget hits older than a day
            $db->exec("DELETE FROM rate_limit_hits WHERE hit_at < now() - interval '1 day'");
        }
        return $n < $max;
    } catch (Throwable $e) {
        error_log('rate limit: ' . $e->getMessage());
        return true;   // a broken limiter must not lock everyone out
    }
}

/** Only look: true when $bucket already has $max hits in the last $seconds (nothing is counted). */
function rateLimitExceeded(string $bucket, int $max, int $seconds): bool
{
    try {
        $db = db();
        ensureRateLimitSchema($db);
        $count = $db->prepare("SELECT COUNT(*) FROM rate_limit_hits
                               WHERE bucket = :b AND hit_at > now() - make_interval(secs => :s)");
        $count->execute([':b' => hash('sha256', $bucket), ':s' => $seconds]);
        return (int)$count->fetchColumn() >= $max;
    } catch (Throwable $e) {
        error_log('rate limit: ' . $e->getMessage());
        return false;
    }
}

/** Only count (e.g. a failed login). */
function rateLimitHit(string $bucket): void
{
    try {
        $db = db();
        ensureRateLimitSchema($db);
        $db->prepare("INSERT INTO rate_limit_hits (bucket) VALUES (:b)")->execute([':b' => hash('sha256', $bucket)]);
    } catch (Throwable $e) {
        error_log('rate limit: ' . $e->getMessage());
    }
}

/** Forget a bucket (a successful login clears that account's failed attempts). */
function rateLimitReset(string $bucket): void
{
    try {
        db()->prepare("DELETE FROM rate_limit_hits WHERE bucket = :b")->execute([':b' => hash('sha256', $bucket)]);
    } catch (Throwable $e) {
        error_log('rate limit reset: ' . $e->getMessage());
    }
}

function rateLimitRefuse(string $message, int $retryAfterSeconds, bool $json = true): never
{
    http_response_code(429);
    header('Retry-After: ' . $retryAfterSeconds);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $message]);
    } else {
        echo htmlspecialchars($message);
    }
    exit;
}
