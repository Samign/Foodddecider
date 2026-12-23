# Security

## Reporting a vulnerability

Email samuelignell@hotmail.com with what you found and how to reproduce it. Please don't open a
public GitHub issue for it, and give us a reasonable time to fix it before publishing.

## What protects the site

| Threat | Protection | Where |
| --- | --- | --- |
| SQL injection | Prepared statements only, no emulated prepares | `includes/db.php`, every query |
| XSS | Escaping in PHP and JS, a CSP without inline scripts or inline styles | `nginx.conf`, `assets/recipe-cards.js` (`escapeHtml`) |
| CSRF | Every POST needs the same-origin check and the session's token (header from `assets/csrf.js` or a form field); changes are POST only; `SameSite=Lax` cookies | `includes/csrf.php`, `assets/csrf.js` |
| Password guessing, spam sign-ups, importer abuse | nginx per-IP limits, plus per-account and per-user limits in PHP | `nginx.conf`, `includes/rate_limit.php` |
| Account takeover through Google sign-in | Google is never linked to an existing account by email, only by the logged-in owner | `includes/google_auth.php` |
| Server-side request forgery (importer) | Public addresses only, connecting to the checked IP, every redirect checked | `includes/upload_image.php`, `recipe_parser_service.py` (`PublicOnlyTransport`) |
| Malicious images | Type checked from the content, size and pixel caps, re-encoded, metadata stripped, ImageMagick policy | `includes/upload_image.php`, `docker/imagemagick-policy.xml` |
| A bug turning into control of the database server | PHP and the parser use limited roles, not the superuser | `db/init/007_roles.sh` |
| Leaking internals | Errors only in logs (`display_errors=Off`), internal folders not served | `docker/php-security.ini`, `nginx.conf` |
| Secrets in images | `.env`, `.git` and uploads never copied into images | `.dockerignore` |
| Outdated dependencies | Pinned versions, Dependabot pull requests | `requirements.txt`, `.github/dependabot.yml` |

## If personal data leaks (breach plan)

GDPR articles 33 and 34. Personal data here: emails, usernames, password hashes, recipes, groups,
shopping lists, plans and goals, recipe views, IP addresses in logs.

1. **Stop it.** Take the site offline if needed (`docker compose stop nginx`), close the hole,
   and change every password in `.env` plus the Google client secret and the Cloudflare tunnel token.
   Log everyone out: `docker compose restart php` and clear the sessions
   (`docker compose exec php sh -c 'rm -f /tmp/sess_*'`).
2. **Write down** what happened, when, what data and how many people, and what you did. Keep this
   record even when you don't have to report (article 33(5)).
3. **Within 72 hours** of finding out, report it to IMY (https://www.imy.se, "Anmäl
   personuppgiftsincident") unless it is unlikely to put anyone at risk. Report what you know; add the
   rest later.
4. **Tell the people affected** without delay when the risk to them is high (for example passwords or
   private content exposed): what happened, what it means for them, what you did, and what they should
   do (change the same password elsewhere).
5. **Afterwards:** fix the cause properly and update this file.

## OWASP ZAP baseline (17 December 2026)

A ZAP scan of the live site, before these fixes, and what became of each alert:

| Alert | Outcome |
| --- | --- |
| SQL Injection (`time` in fetch_recipes.php) | False positive: the value is a bound parameter cast to a number ("30/2" became 30, never 15). `time` is now validated as a whole number. |
| Absence of Anti-CSRF Tokens | Token added on top of the origin check (`includes/csrf.php`). |
| CSP: style-src unsafe-inline | Removed: no inline styles are left. |
| Sub Resource Integrity Attribute Missing | Gone: no third-party stylesheets or scripts (fonts self-hosted). |
| X-Powered-By | Off (`docker/php-security.ini`). |
| Strict-Transport-Security Header Not Set | Sent by nginx when Cloudflare reports HTTPS. |
| Sensitive Information in URL | The sign-up form had no `method`, so before its script loaded Enter sent the password in the URL. It is a POST form now. |
| Re-examine Cache-control Directives | API answers are `Cache-Control: no-store, private`. |
| Retrieved from Cache, Suspicious Comments, Authentication/Session identified, User Controllable Attribute | Informational. Only public static files are cached; the reflected `return=` value is URL-encoded and limited to local paths. |
