#!/bin/bash
# Database roles with only the rights the app needs (December 2026 security fixes).
#
# Before, PHP and the parser logged in as POSTGRES_USER, the database superuser. A superuser can
# also read and write files on the database server and run programs there (COPY ... PROGRAM), so
# any SQL bug would have been a way into the server itself.
#
#   fooddecider_app     PHP. Owns the tables (it adds columns and tables as features arrive),
#                       but is not a superuser.
#   fooddecider_parser  The Python parser. Read only: it reads course types and tags.
#
# New databases run this automatically (it's in /docker-entrypoint-initdb.d). For an existing one,
# put APP_DB_PASSWORD and PARSER_DB_PASSWORD in .env, recreate the db container so it sees them
# (docker compose up -d db), then run it once (safe to run again, it also changes the passwords):
#
#   docker compose exec -T db bash -s < db/init/007_roles.sh
#
set -euo pipefail

: "${APP_DB_PASSWORD:?Set APP_DB_PASSWORD in .env (see .env.example)}"
: "${PARSER_DB_PASSWORD:?Set PARSER_DB_PASSWORD in .env (see .env.example)}"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
     -v app_pw="$APP_DB_PASSWORD" -v parser_pw="$PARSER_DB_PASSWORD" -v db="$POSTGRES_DB" <<'SQL'
-- Create the roles, or update their passwords
SELECT 'CREATE ROLE fooddecider_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE'
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'fooddecider_app') \gexec
SELECT 'CREATE ROLE fooddecider_parser LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE'
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'fooddecider_parser') \gexec
SELECT format('ALTER ROLE fooddecider_app PASSWORD %L', :'app_pw') \gexec
SELECT format('ALTER ROLE fooddecider_parser PASSWORD %L', :'parser_pw') \gexec

SELECT format('GRANT CONNECT ON DATABASE %I TO fooddecider_app, fooddecider_parser', :'db') \gexec

-- The app owns the schema and every table in it (and with them their sequences and indexes)
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO fooddecider_app;
SELECT format('ALTER TABLE public.%I OWNER TO fooddecider_app', tablename)
FROM pg_tables WHERE schemaname = 'public' \gexec
SELECT format('ALTER SEQUENCE public.%I OWNER TO fooddecider_app', sequencename)
FROM pg_sequences
WHERE schemaname = 'public'
  AND NOT EXISTS (                      -- sequences owned by a table moved with it above
      SELECT 1 FROM pg_depend d JOIN pg_class c ON c.oid = d.objid
      WHERE c.relname = sequencename AND d.deptype IN ('a', 'i')) \gexec

-- The parser may only read, also tables the app adds later
GRANT USAGE ON SCHEMA public TO fooddecider_parser;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO fooddecider_parser;
ALTER DEFAULT PRIVILEGES FOR ROLE fooddecider_app IN SCHEMA public GRANT SELECT ON TABLES TO fooddecider_parser;
SQL

echo "Roles fooddecider_app and fooddecider_parser are ready."
