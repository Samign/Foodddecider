-- Security fixes (December 2026). New databases run this automatically.
-- For an existing database run it once (safe to run again):
--   docker compose exec -T db psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" < db/init/006_security.sql

-- ── Usernames and emails are unique whatever the case ("Anna" = "anna") ──────────────
-- Before, "Anna" and "anna" could be two accounts, which helps people pretend to be someone else.
-- If two existing accounts already differ only in case, the index is skipped with a notice:
-- rename one of them and run this file again.
DO $$
BEGIN
    CREATE UNIQUE INDEX IF NOT EXISTS users_username_lower ON users (lower(username));
EXCEPTION WHEN unique_violation THEN
    RAISE NOTICE 'Two usernames differ only in case; users_username_lower not created. %', SQLERRM;
END $$;

DO $$
BEGIN
    CREATE UNIQUE INDEX IF NOT EXISTS users_email_lower ON users (lower(email));
EXCEPTION WHEN unique_violation THEN
    RAISE NOTICE 'Two emails differ only in case; users_email_lower not created. %', SQLERRM;
END $$;

-- ── Logins belong to a user: deleting the user deletes them ──────────────────────────
DELETE FROM auth_providers ap WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = ap.user_id);
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'auth_providers_user_fk') THEN
        ALTER TABLE auth_providers
            ADD CONSTRAINT auth_providers_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
    END IF;
END $$;

-- ── Views: no raw session ids in the database ────────────────────────────────────────
-- api/recipes/register_view.php stores sha256(session id) now. A raw id is as good as being
-- logged in as that person, so the ones already stored are hashed the same way.
UPDATE recipe_views
SET session_id = encode(sha256(convert_to(session_id, 'UTF8')), 'hex')
WHERE session_id IS NOT NULL AND session_id !~ '^[0-9a-f]{64}$';

-- Views are kept 90 days (privacy policy, "How long we keep it"); register_view.php
-- removes older ones now and then.
DELETE FROM recipe_views WHERE viewed_at < now() - interval '90 days';

-- ── Rate limits (includes/rate_limit.php) ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS rate_limit_hits (
    bucket  TEXT        NOT NULL,     -- sha256 of e.g. "login-ip:1.2.3.4": no IPs or emails in clear
    hit_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS rate_limit_hits_bucket ON rate_limit_hits (bucket, hit_at);
