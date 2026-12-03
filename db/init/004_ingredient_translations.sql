-- English names for ingredients, so nutrition matching works for recipes in any language.
-- (includes/ingredient_translator.php also creates these on first use, and fix_nutrition.php fills them.)
--
-- Existing database:
--   docker compose exec -T db psql -U "$POSTGRES_USER" -d fooddecider < db/init/004_ingredient_translations.sql

ALTER TABLE recipe_ingredients ADD COLUMN IF NOT EXISTS ingredient_name_en TEXT;

CREATE TABLE IF NOT EXISTS ingredient_translations (
    source_name TEXT PRIMARY KEY,          -- the recipe's name for it, lowercase ("vita bönor")
    name_en     TEXT NOT NULL,             -- plain English food name ("white beans, canned")
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
