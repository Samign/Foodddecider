-- "Continue with Google": a user can have a password AND a Google login.
-- auth_providers.user_id was UNIQUE (one login per user) and had nowhere to keep Google's account id.
-- The PHP side does the same on first use (ensureGoogleAuthSchema in includes/google_auth.php),
-- so existing databases are updated without running this by hand.

ALTER TABLE auth_providers ADD COLUMN IF NOT EXISTS provider_user_id TEXT;
ALTER TABLE auth_providers DROP CONSTRAINT IF EXISTS auth_providers_user_id_key;
CREATE UNIQUE INDEX IF NOT EXISTS auth_providers_user_provider ON auth_providers (user_id, provider);
CREATE UNIQUE INDEX IF NOT EXISTS auth_providers_provider_uid ON auth_providers (provider, provider_user_id)
    WHERE provider_user_id IS NOT NULL;
