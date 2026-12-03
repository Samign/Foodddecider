<?php
/**
 * English names for ingredients, so nutrition matching works for recipes in any language.
 *
 *   Imported recipes: the parser service already translated every ingredient (name_en in its reply).
 *   Recipes typed in by hand: the recipe is saved and the page answers straight away; then, after the
 *   response has gone out, the names are sent to the parser service (/translate, uses the same local
 *   model) and the ingredients are linked again with the English names. See queueIngredientTranslation().
 *
 * Every answer is kept in ingredient_translations, so each name is only ever translated once.
 * Nothing here can break a save: if the service is down, matching just uses the original names.
 */

require_once __DIR__ . '/ingredient_matcher.php';

define('TRANSLATE_URL', getenv('TRANSLATE_URL') ?: 'http://api:8001/translate');

/** Adds the table and column this needs, once (cheap check, safe to call on every save). */
function ensureTranslationSchema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $has = $db->query("
            SELECT 1 FROM information_schema.columns
            WHERE table_name = 'recipe_ingredients' AND column_name = 'ingredient_name_en'
        ")->fetchColumn();
        if (!$has) {
            $db->exec("ALTER TABLE recipe_ingredients ADD COLUMN IF NOT EXISTS ingredient_name_en TEXT");
        }
        $db->exec("
            CREATE TABLE IF NOT EXISTS ingredient_translations (
                source_name TEXT PRIMARY KEY,
                name_en     TEXT NOT NULL,
                created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
        ");
    } catch (PDOException $e) {
        error_log('ensureTranslationSchema: ' . $e->getMessage());
    }
}

function translationKey(string $name): string {
    return mb_substr(preg_replace('/\s+/u', ' ', mb_strtolower(trim($name), 'UTF-8')), 0, 200);
}

/** Known translations for these names: [original name => english]. Only looks in the database. */
function cachedTranslations(PDO $db, array $names): array {
    ensureTranslationSchema($db);
    $keys = array_values(array_unique(array_filter(array_map('translationKey', $names))));
    if (!$keys) return [];
    $in = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare("SELECT source_name, name_en FROM ingredient_translations WHERE source_name IN ($in)");
    $stmt->execute($keys);
    $byKey = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    foreach ($names as $name) {
        $key = translationKey($name);
        if (isset($byKey[$key])) $out[$name] = $byKey[$key];
    }
    return $out;
}

function rememberTranslations(PDO $db, array $pairs): void {
    if (!$pairs) return;
    ensureTranslationSchema($db);
    $stmt = $db->prepare("
        INSERT INTO ingredient_translations (source_name, name_en) VALUES (:k, :en)
        ON CONFLICT (source_name) DO UPDATE SET name_en = EXCLUDED.name_en
    ");
    foreach ($pairs as $name => $english) {
        $english = trim((string)$english);
        if ($english === '' || mb_strlen($english) > 60) continue;
        $stmt->execute([':k' => translationKey((string)$name), ':en' => $english]);
    }
}

/**
 * English names for these ingredient names, asking the parser service for the ones not seen before.
 * $lines (same order, optional): the full lines ("1 burk vita bönor"), which help the model.
 * Returns [original name => english]; names the model couldn't do are left out.
 */
function translateIngredientNames(PDO $db, array $names, array $lines = [], int $timeout = 60): array {
    $names = array_values(array_filter(array_map('trim', $names), fn($n) => $n !== ''));
    $known = cachedTranslations($db, $names);
    $todo = [];
    foreach ($names as $i => $name) {
        if (!isset($known[$name]) && !isset($todo[$name])) $todo[$name] = $lines[$i] ?? $name;
    }
    if (!$todo) return $known;

    foreach (array_chunk($todo, 30, true) as $chunk) {
        $ch = curl_init(TRANSLATE_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['names' => array_keys($chunk), 'lines' => array_values($chunk)]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => $timeout,
        ]);
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $data = json_decode((string)$response, true);
        if ($status !== 200 || !isset($data['translations']) || !is_array($data['translations'])) {
            error_log('Ingredient translation unavailable (status ' . $status . ')');
            break;                                   // service down: try again next time
        }
        $new = [];
        foreach (array_keys($chunk) as $i => $name) {
            $english = $data['translations'][$i] ?? null;
            if (is_string($english) && trim($english) !== '') $new[$name] = trim($english);
        }
        rememberTranslations($db, $new);
        $known += $new;
    }
    return $known;
}

/**
 * For recipes typed in by hand: after the page has had its answer, translate the ingredient names
 * that have no English name yet and link those ingredients again. Called by saveIngredientSections().
 */
function queueIngredientTranslation(int $recipeId): void {
    static $queued = [];
    if (isset($queued[$recipeId])) return;
    $first = !$queued;
    $queued[$recipeId] = true;
    if (!$first) return;

    register_shutdown_function(function () use (&$queued) {
        // Send the response now, so nobody waits for the model
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        ignore_user_abort(true);
        set_time_limit(180);
        try {
            $db = db();
            foreach (array_keys($queued) as $id) {
                translateAndRelink($db, (int)$id);
            }
        } catch (Throwable $e) {
            error_log('Background ingredient translation: ' . $e->getMessage());
        }
    });
}

/** Translate a recipe's ingredients that have no English name yet, then link them again. */
function translateAndRelink(PDO $db, int $recipeId): int {
    ensureTranslationSchema($db);
    $rows = $db->prepare("
        SELECT id, ingredient_name, raw_input, ingredient_id
        FROM recipe_ingredients
        WHERE recipe_id = :id AND ingredient_name_en IS NULL
        ORDER BY position
    ");
    $rows->execute([':id' => $recipeId]);
    $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    $food = fn(string $name) => trim(preg_replace('/[,(].*$/u', '', $name)) ?: $name;
    $names = array_map(fn($r) => $food($r['ingredient_name']), $rows);
    $lines = array_map(fn($r) => $r['raw_input'] ?: $r['ingredient_name'], $rows);
    $english = translateIngredientNames($db, $names, $lines);

    $update = $db->prepare("UPDATE recipe_ingredients SET ingredient_name_en = :en, ingredient_id = :ing WHERE id = :id");
    $changed = 0;
    foreach ($rows as $i => $row) {
        $en = $english[$names[$i]] ?? null;
        if ($en === null) continue;
        $match = match_ingredient($db, $names[$i], $en);
        $update->execute([':en' => $en, ':ing' => $match['id'] ?? $row['ingredient_id'], ':id' => $row['id']]);
        $changed++;
    }
    return $changed;
}
