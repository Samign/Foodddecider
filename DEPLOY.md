# Deploying FoodDecider

This puts the site on your own domain over HTTPS, with Google sign-in and link previews
(the card you see when a recipe link is pasted into Discord, iMessage, Slack, WhatsApp...).

## 1. Choose where it runs

The recipe import uses a local LLM (Ollama, llama3.1 8B). That decides most of it:

| Where | Cost | Recipe import | Setup |
|---|---|---|---|
| **Your own PC with the GPU** | free (+ domain) | fast | no router changes |
| **A normal VPS** (Hetzner CX32 / CPX31, DigitalOcean 4–8 GB) | ~€8–20/month | slow on CPU: about 1–3 min per import | no open ports needed either |
| **A GPU VPS** | €100+/month | fast | |

All of them run the same way: behind a Cloudflare Tunnel (`docker-compose.tunnel.yml`), which does
HTTPS and means no port on the machine is open to the internet.
For a hobby site the first option is usually the best. The PC has to stay on, though.
Give the machine at least **8 GB RAM**, because the model alone needs about 5 GB, and **25 GB disk**.

## 2. A domain

Buy one from any registrar (Cloudflare, Namecheap, Porkbun...). In the examples it's `fooddecider.com`.

Move the domain's DNS to Cloudflare. The tunnel then makes the record for you (step 4).

## 3. Get the code and the settings onto the server

```bash
# Docker (Ubuntu/Debian)
curl -fsSL https://get.docker.com | sh

git clone https://github.com/Samign/Foodddecider.git fooddecider
cd fooddecider
cp .env.example .env
nano .env            # fill in everything, see below
```

In `.env`:

- `POSTGRES_PASSWORD`, `APP_DB_PASSWORD`, `PARSER_DB_PASSWORD`, `GRAFANA_ADMIN_PASSWORD`: four different
  long random passwords, letters and digits only (`openssl rand -hex 32`; base64 passwords can contain
  `/`, which breaks the database URL). The site and the parser log in with their own limited database
  roles, not the superuser (`db/init/007_roles.sh`).
- `APP_URL=https://fooddecider.com`: the exact public address, with no slash at the end.
- `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`: from step 5. Until you fill them in, the Google button is hidden.

Uploaded photos are written by PHP (user `www-data`, id 33):

```bash
mkdir -p src/uploads && sudo chown -R 33:33 src/uploads
```

Then pull the model once with `./setup.sh`. On a machine without a GPU, it also switches Ollama to CPU.

## 4. Start it (Cloudflare Tunnel)

1. In the Cloudflare dashboard, go to **Zero Trust → Networks → Tunnels → Create a tunnel** (Cloudflared).
2. Copy the token into `.env` as `CLOUDFLARE_TUNNEL_TOKEN=...`.
3. Under **Public hostname**, add: domain `fooddecider.com`, service type `HTTP`, URL `nginx:80`.
4. Start it:

```bash
docker compose -f docker-compose.yml -f docker-compose.tunnel.yml up -d --build
```

You don't need to open any ports on the router or the server. Cloudflare handles HTTPS.

Everything else (adminer, grafana, prometheus, ollama, the parser API and nginx itself) is bound to
`127.0.0.1` in `docker-compose.yml`, so only the machine itself can reach it. On a VPS, use an SSH
tunnel to look at them from your own computer: `ssh -L 3000:localhost:3000 -L 8080:localhost:8080 you@server`,
then open http://localhost:3000.

In the Cloudflare dashboard, also turn on **SSL/TLS → Edge Certificates → Always Use HTTPS**. nginx
sends the HSTS header itself when Cloudflare reports the visit came over HTTPS.

## 5. Google sign-in

1. Go to https://console.cloud.google.com and create a project (for example "FoodDecider").
2. Open **APIs & Services → OAuth consent screen** (also called "Google Auth Platform → Branding"):
   - User type **External**, app name **FoodDecider**, your support email.
   - Authorized domain: `fooddecider.com`.
   - Scopes: `openid`, `email`, `profile`. These are the default ones and need no review from Google.
   - App home page `https://fooddecider.com`, privacy policy `https://fooddecider.com/privacy`,
     terms of service `https://fooddecider.com/terms`.
   - **Publish the app** ("In production"). While it's in "Testing", only the test users you list can sign in.
3. Open **Credentials → Create credentials → OAuth client ID**:
   - Application type **Web application**.
   - Authorized JavaScript origins: `https://fooddecider.com`
   - **Authorized redirect URIs:** `https://fooddecider.com/auth/google_callback.php`
     This must match `APP_URL` + `/auth/google_callback.php` character for character.
   - For testing locally, also add `http://localhost:8081/auth/google_callback.php` and set
     `APP_URL=http://localhost:8081` in your local `.env`.
4. Copy the client ID and secret into `.env`, then restart PHP:
   `docker compose -f docker-compose.yml -f docker-compose.tunnel.yml up -d php`

How accounts work:

- **New Google user:** they get an account with a username from their name (`anna.svensson`) and their Google photo as profile picture.
- **Existing account with the same email:** refused, with a message to log in with the password and then
  choose **Connect Google** under Account and privacy (`/account`). It is never linked automatically:
  sign-up doesn't verify email addresses, so someone could have registered that address with a
  password they know, and would then have shared the real owner's account.
- **Google-only users:** the password form says the email/password don't match, and to use "Continue with Google" if they signed up with it.
- The database change this needs (one user can have a password *and* Google) is made automatically
  on the first Google login. It's also in `db/init/005_google_auth.sql`, which a new database runs automatically.

## 6. Link previews (Discord, iMessage, Slack...)

Nothing to set up beyond `APP_URL`. Every `/recipe/123` and `/user/name` page now has the tags in its
HTML, and the first time a recipe is shared, a 1200×630 JPEG copy of its photo is made in
`uploads/preview_pictures/`. Private recipes show only the generic site card.

To check:

```bash
curl -s -A "Discordbot/2.0" https://fooddecider.com/recipe/12 | grep 'og:'
```

or paste the link into https://www.opengraph.xyz.
Discord and Facebook cache a card for a while. To see a change right away, paste the link with something on the end, like `.../recipe/12?v=2`.

## 7. Moving your existing recipes over

On your current machine:

```bash
docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > fooddecider.dump
tar czf uploads.tgz -C src uploads
```

Copy both to the server (`scp`). Start only the database first (`docker compose up -d db`), then:

```bash
docker compose exec -T db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists' < fooddecider.dump
tar xzf uploads.tgz -C src && sudo chown -R 33:33 src/uploads
```

Then start everything (step 4).

## 8. Backups

The database and `src/uploads` are the only things you can't get back from git. Create the folder with `mkdir backups`, then add a nightly dump with cron (`crontab -e`):

```
30 3 * * * cd /home/you/fooddecider && docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > backups/db-$(date +\%a).dump
```

That keeps one dump per weekday. Copy `backups/` and `src/uploads` somewhere off the server now and then,
for example with rclone to Backblaze B2 or Google Drive.

## 9. Updating

```bash
git pull
docker compose -f docker-compose.yml -f docker-compose.tunnel.yml up -d --build
```

## Troubleshooting

| What you see | Why / fix |
|---|---|
| Google: `Error 400: redirect_uri_mismatch` | The redirect URI in Google Cloud doesn't exactly match `APP_URL/auth/google_callback.php` (check http vs https, www, trailing slash). |
| Google: "Access blocked: app is in testing" | Publish the app on the consent screen (step 5.2). |
| Logging in "works" but you're not logged in | `APP_URL` is `https://...`, so the session cookie is HTTPS-only. Open the site over https, or set `APP_URL=http://localhost:8081` locally. |
| No Google button | `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` are empty, or PHP wasn't restarted after editing `.env`. |
| Discord shows no picture | The recipe has no photo, or it's private. Check with the `curl` above. The `og:image` address must start with your real `https://` domain, which comes from `APP_URL`. |
| Photos fail to save | `sudo chown -R 33:33 src/uploads` |


## Security fixes of December 2026: upgrading an existing install

The site now uses its own database roles, a separate Grafana password, self-hosted fonts and a few new
tables. New installs get all of it from `db/init/`. For a site that is already running:

```bash
git pull                                  # or apply the patch
nano .env                                 # add APP_DB_USER=fooddecider_app, APP_DB_PASSWORD,
                                          # PARSER_DB_PASSWORD, GRAFANA_ADMIN_PASSWORD (see .env.example)

# 1. Pin the database image to the major version your data was made with
docker compose exec db postgres --version   # e.g. "postgres (PostgreSQL) 18.1" -> image: postgres:18
nano docker-compose.yml

# 2. Database changes, then the roles (the db container must be recreated to see the new passwords)
docker compose exec -T db psql -U "$(grep ^POSTGRES_USER .env | cut -d= -f2)" \
    -d "$(grep ^POSTGRES_DB .env | cut -d= -f2)" < db/init/006_security.sql
docker compose -f docker-compose.yml -f docker-compose.tunnel.yml up -d db
docker compose exec -T db bash -s < db/init/007_roles.sh

# 3. Rebuild and restart everything (new PHP settings, new Python packages, new nginx rules)
docker compose -f docker-compose.yml -f docker-compose.tunnel.yml up -d --build
```

`006_security.sql` prints a notice if two existing usernames or emails differ only in case
("Anna" and "anna"); rename one and run it again. Until `APP_DB_PASSWORD` is set, PHP still works with
the superuser and writes a warning to the log (`docker compose logs php`).

In Google Cloud, add the privacy policy and terms links to the OAuth consent screen (step 5.2).
If the site runs on a rented server (VPS), add the hosting company next to Cloudflare in `src/privacy.php`
("Other companies involved"): it holds the data too.

See `SECURITY.md` for how to report a vulnerability and what to do if data leaks.
