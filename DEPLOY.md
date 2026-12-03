# Deploying FoodDecider

This puts the site on your own domain over HTTPS, with Google sign-in and link previews
(the card you see when a recipe link is pasted into Discord, iMessage, Slack, WhatsApp...).

## 1. Choose where it runs

The recipe import uses a local LLM (Ollama, llama3.1 8B). That decides most of it:

| Where | Cost | Recipe import | Setup |
|---|---|---|---|
| **Your own PC with the GPU + Cloudflare Tunnel** | free (+ domain) | fast | `docker-compose.tunnel.yml`, no router changes |
| **A normal VPS** (Hetzner CX32 / CPX31, DigitalOcean 4–8 GB) | ~€8–20/month | slow on CPU: about 1–3 min per import | `docker-compose.prod.yml` |
| **A GPU VPS** | €100+/month | fast | `docker-compose.prod.yml` |

For a hobby site the first option is usually the best. The PC has to stay on, though.
Give the machine at least **8 GB RAM**, because the model alone needs about 5 GB, and **25 GB disk**.

## 2. A domain

Buy one from any registrar (Cloudflare, Namecheap, Porkbun...). In the examples it's `fooddecider.com`.

- **VPS:** add an `A` record `fooddecider.com → your server's IP`. Optionally add `www` too.
- **Cloudflare Tunnel:** move the domain's DNS to Cloudflare. The tunnel then makes the record for you (step 4b).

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

- `POSTGRES_PASSWORD`: make it long and random (`openssl rand -base64 32`).
- `APP_URL=https://fooddecider.com`: the exact public address, with no slash at the end.
- `DOMAIN=fooddecider.com`
- `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`: from step 5. Until you fill them in, the Google button is hidden.

Uploaded photos are written by PHP (user `www-data`, id 33):

```bash
mkdir -p src/uploads && sudo chown -R 33:33 src/uploads
```

Then pull the model once with `./setup.sh`. On a machine without a GPU, it also switches Ollama to CPU.

## 4a. Start it: VPS (Caddy does HTTPS)

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

Caddy answers on ports 80 and 443, fetches the HTTPS certificate by itself the first time the
site is opened, and renews it. Open the firewall for web and SSH only:

```bash
sudo ufw allow OpenSSH && sudo ufw allow 80,443/tcp && sudo ufw allow 443/udp && sudo ufw enable
```

Docker skips `ufw` for published ports. That's why adminer, grafana, prometheus, ollama and
the parser API are bound to `127.0.0.1` in `docker-compose.yml`, so only the server itself can reach them.
To look at them from your own computer, use an SSH tunnel:
`ssh -L 3000:localhost:3000 -L 8080:localhost:8080 you@server`, then open http://localhost:3000.

## 4b. Start it: home PC (Cloudflare Tunnel)

1. In the Cloudflare dashboard, go to **Zero Trust → Networks → Tunnels → Create a tunnel** (Cloudflared).
2. Copy the token into `.env` as `CLOUDFLARE_TUNNEL_TOKEN=...`.
3. Under **Public hostname**, add: domain `fooddecider.com`, service type `HTTP`, URL `nginx:80`.
4. Start it:

```bash
docker compose -f docker-compose.yml -f docker-compose.tunnel.yml up -d --build
```

You don't need to open any ports on the router. Cloudflare handles HTTPS.

## 5. Google sign-in

1. Go to https://console.cloud.google.com and create a project (for example "FoodDecider").
2. Open **APIs & Services → OAuth consent screen** (also called "Google Auth Platform → Branding"):
   - User type **External**, app name **FoodDecider**, your support email.
   - Authorized domain: `fooddecider.com`.
   - Scopes: `openid`, `email`, `profile`. These are the default ones and need no review from Google.
   - **Publish the app** ("In production"). While it's in "Testing", only the test users you list can sign in.
3. Open **Credentials → Create credentials → OAuth client ID**:
   - Application type **Web application**.
   - Authorized JavaScript origins: `https://fooddecider.com`
   - **Authorized redirect URIs:** `https://fooddecider.com/auth/google_callback.php`
     This must match `APP_URL` + `/auth/google_callback.php` character for character.
   - For testing locally, also add `http://localhost:8081/auth/google_callback.php` and set
     `APP_URL=http://localhost:8081` in your local `.env`.
4. Copy the client ID and secret into `.env`, then restart PHP:
   `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d php`

How accounts work:

- **New Google user:** they get an account with a username from their name (`anna.svensson`) and their Google photo as profile picture.
- **Existing account with the same email:** Google is added to that account, so they can log in either way. This only happens when Google has verified the email.
- **Google-only users:** if they try the password form, they're told to use "Continue with Google".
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
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

(Use the tunnel file instead of the prod file if that's how you run it.)

## Troubleshooting

| What you see | Why / fix |
|---|---|
| Google: `Error 400: redirect_uri_mismatch` | The redirect URI in Google Cloud doesn't exactly match `APP_URL/auth/google_callback.php` (check http vs https, www, trailing slash). |
| Google: "Access blocked: app is in testing" | Publish the app on the consent screen (step 5.2). |
| Logging in "works" but you're not logged in | `APP_URL` is `https://...`, so the session cookie is HTTPS-only. Open the site over https, or set `APP_URL=http://localhost:8081` locally. |
| No Google button | `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` are empty, or PHP wasn't restarted after editing `.env`. |
| Discord shows no picture | The recipe has no photo, or it's private. Check with the `curl` above. The `og:image` address must start with your real `https://` domain, which comes from `APP_URL`. |
| Caddy can't get a certificate | The DNS record doesn't point at the server yet, or ports 80/443 are blocked. Check with `docker logs recipe_caddy`. |
| Photos fail to save | `sudo chown -R 33:33 src/uploads` |
