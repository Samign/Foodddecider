<?php
/**
 * One-off repair for nutrition, safe to run again any time (e.g. after importing more food data).
 *
 *   1. Fills in kcal for foods that have protein/carbs/fat but no kcal
 *      (USDA Foundation foods and many Open Food Facts products were imported without it).
 *   2. Adds the built-in staple foods (pasta, rice, flour, butter...) and the search index
 *      ingredient_matcher.php uses, so staples are always counted even if the import lacks them.
 *   3. Links every recipe ingredient again with the new matcher, so recipes saved or imported
 *      before it existed get counted too ("Butter" -> "Butter, salted" instead of a shop product).
 *
 * Run (from the project folder):
 *   docker compose exec php php /var/www/html/api/Food_data_Importer/script/fix_nutrition.php
 * Options:
 *   --dry-run      show what would change, change nothing
 *   --recipe=12    only that recipe
 *   --quiet        only the summary
 *   --explain="Pasta shells"   show how one ingredient name gets matched, step by step, and stop
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../includes/ingredient_matcher.php';

$opts     = getopt('', ['dry-run', 'recipe:', 'quiet', 'explain:']);
$dryRun   = isset($opts['dry-run']);
$recipeId = isset($opts['recipe']) ? (int)$opts['recipe'] : null;
$quiet    = isset($opts['quiet']);
$db       = db();

// ── --explain: what does the matcher do with one name? ───────────────────────
if (isset($opts['explain'])) {
    $name = (string)$opts['explain'];
    ensureBasicFoods($db);
    $counts = $db->query("SELECT source, count(*) AS n, count(energy_kcal) AS with_kcal FROM ingredients GROUP BY source ORDER BY source")->fetchAll();
    echo "Foods in the database:\n";
    foreach ($counts as $c) echo "  {$c['source']}: " . number_format($c['n']) . " (" . number_format($c['with_kcal']) . " with kcal)\n";
    $food    = trim(preg_replace('/[,(].*$/u', '', $name)) ?: $name;
    $cleaned = cleanIngredientName($food);
    $search  = ingredientSearchWords($cleaned, $food);
    echo "\nName:            $name\nMatched on:      $food\nCleaned:         $cleaned\n";
    echo "USDA words:      {$search['words']}" . ($search['synonym'] ? '  (from the synonym list)' : '') . "\n";
    foreach (explode('|', $search['words']) as $words) {
        $hit = searchUsda($db, $words);
        echo "  search \"$words\": " . ($hit['name'] ?? 'nothing') . "\n";
    }
    $match = match_ingredient($db, $food);
    if ($match) {
        $row = $db->query("SELECT i.source, i.energy_kcal, i.protein_g, i.carbs_g, i.fat_g, d.grams_per_ml, d.grams_per_piece
                           FROM ingredients i LEFT JOIN ingredient_densities d ON d.id = i.id WHERE i.id = " . (int)$match['id'])->fetch();
        echo "\nResult:          {$match['name']} [{$row['source']}, id {$match['id']}]\n";
        echo "Per 100 g:       " . ($row['energy_kcal'] ?? '?') . " kcal, {$row['protein_g']} g protein, {$row['carbs_g']} g carbs, {$row['fat_g']} g fat\n";
    } else {
        echo "\nResult:          no match\n";
    }
    exit;
}

echo $dryRun ? "Dry run: nothing is saved.\n\n" : '';

// ── 1. kcal from the macros where it's missing ───────────────────────────────
$missing = (int)$db->query("
    SELECT count(*) FROM ingredients
    WHERE energy_kcal IS NULL AND (protein_g IS NOT NULL OR carbs_g IS NOT NULL OR fat_g IS NOT NULL)
")->fetchColumn();
if (!$dryRun && $missing) {
    $db->exec("
        UPDATE ingredients
        SET energy_kcal = ROUND(4 * COALESCE(protein_g, 0) + 4 * COALESCE(carbs_g, 0) + 9 * COALESCE(fat_g, 0), 2)
        WHERE energy_kcal IS NULL AND (protein_g IS NOT NULL OR carbs_g IS NOT NULL OR fat_g IS NOT NULL)
    ");
}
echo "Foods without kcal, now worked out from protein, carbs and fat: " . number_format($missing) . "\n";

// ── 2. Built-in staples and the search index ─────────────────────────────────
if (!$dryRun) {
    ensureBasicFoods($db);
    echo "Making sure the food search index exists (can take a minute the first time)...\n";
    $db->exec("DROP INDEX IF EXISTS idx_ingredients_fts_usda");     // replaced by the one below
    $db->exec("
        CREATE INDEX IF NOT EXISTS idx_ingredients_fts_basics
            ON ingredients USING GIN (to_tsvector('english', coalesce(name_en, '')))
            WHERE source IN ('usda', 'basic')
    ");
}

// ── 3. Link recipe ingredients again ─────────────────────────────────────────
$sql = "
    SELECT ri.id, ri.recipe_id, ri.ingredient_name, ri.ingredient_id, i.name_en AS old_name
    FROM recipe_ingredients ri
    LEFT JOIN ingredients i ON i.id = ri.ingredient_id
" . ($recipeId ? "WHERE ri.recipe_id = :recipe " : '') . "
    ORDER BY ri.recipe_id, ri.position, ri.id
";
$rows = $db->prepare($sql);
$rows->execute($recipeId ? [':recipe' => $recipeId] : []);

$update  = $db->prepare("UPDATE recipe_ingredients SET ingredient_id = :ingredient WHERE id = :id");
$cache   = [];
$changed = $linked = $unlinked = $total = 0;

foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $total++;
    // Same as saveIngredientSections(): match on the food, not the notes ("Mature cheddar, coarsely grated")
    $name = trim(preg_replace('/[,(].*$/u', '', $row['ingredient_name'])) ?: $row['ingredient_name'];
    $key  = mb_strtolower($name, 'UTF-8');
    $cache[$key] ??= match_ingredient($db, $name);
    $match = $cache[$key];
    $newId = $match['id'] ?? null;

    $newId ? $linked++ : $unlinked++;
    if ((int)$row['ingredient_id'] === (int)$newId) continue;
    $changed++;

    if (!$quiet) {
        printf("  recipe %-5d %-34s %s  ->  %s\n",
            $row['recipe_id'],
            mb_strimwidth($row['ingredient_name'], 0, 34, '…'),
            $row['old_name'] ?? '(nothing)',
            $match['name'] ?? '(nothing)');
    }
    if (!$dryRun) {
        $update->execute([':ingredient' => $newId, ':id' => $row['id']]);
    }
}

echo "\nRecipe ingredients: $total, linked to a food: $linked, not linked: $unlinked, changed now: $changed\n";
if ($unlinked && !$quiet) {
    echo "Not linked usually means water, ice or something very unusual. Those count as 0.\n";
}
