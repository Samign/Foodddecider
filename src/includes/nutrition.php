<?php
/**
 * Nutrition per serving, worked out in the database from each ingredient's amount and unit.
 * Used by the weekly plan (kcal, protein, fiber...) and by recipe cards (kcal, protein).
 */

require_once __DIR__ . '/db.php';

/**
 * Grams per ml for common pantry items, for ingredients the database has no density for.
 * Keep in step with FALLBACK_DENSITY in assets/measure.js (the unit switch uses the same values).
 * Checked in order: the specific names come before the general ones ("brown sugar" before "sugar").
 */
const FALLBACK_DENSITY = [
    'powdered sugar|icing sugar|florsocker'                      => 0.5,
    'brown sugar|farinsocker|muscovado'                          => 0.83,
    'sugar|socker'                                               => 0.85,
    'flour|mjöl'                                                 => 0.53,
    'cocoa|kakao'                                                => 0.42,
    'oats|havregryn'                                             => 0.41,
    '\\mrice\\M|\\mris\\M'                                    => 0.85,
    'honey|honung|syrup|sirap'                                   => 1.4,
    'butter|smör'                                                => 0.91,
    '\\moil\\M|olja'                                             => 0.92,
    'cream|grädde|crème fraîche|creme fraiche'                   => 1.0,
    'milk|mjölk|yogh?urt|filmjölk'                               => 1.03,
    'water|vatten|stock|buljong|broth'                           => 1.0,
    '\\msalt\\M'                                                 => 1.2,
    'grated cheese|parmesan|riven ost'                           => 0.4,
];

/** SQL for the ingredient's g/ml: the database's, else the list above, else NULL (not counted). */
function densitySql(): string {
    $cases = '';
    foreach (FALLBACK_DENSITY as $pattern => $density) {
        $cases .= "\n                    WHEN ri.ingredient_name ~* '" . str_replace("'", "''", $pattern) . "' THEN $density";
    }
    return "COALESCE(iu.grams_per_ml, CASE$cases\n                END)";
}

/**
 * SQL for "this ingredient row in grams". Expects the aliases ri (recipe_ingredients) and
 * iu (ingredient_densities). Volumes use the ingredient's density (1 dl flour is ~53 g, not 100 g);
 * without one the row gives NULL and is left out of the totals, rather than weighed as water.
 * Pieces use its weight per piece.
 */
function ingredientGramsSql(): string {
    $d = densitySql();
    return "ri.amount * CASE LOWER(ri.unit)
                WHEN 'g'    THEN 1
                WHEN 'kg'   THEN 1000
                WHEN 'mg'   THEN 0.001
                WHEN 'oz'   THEN 28.35
                WHEN 'lb'   THEN 453.6
                WHEN 'ml'   THEN 1     * $d
                WHEN 'cl'   THEN 10    * $d
                WHEN 'dl'   THEN 100   * $d
                WHEN 'l'    THEN 1000  * $d
                WHEN 'krm'  THEN 1     * $d
                WHEN 'tsp'  THEN 5     * $d
                WHEN 'tbsp' THEN 15    * $d
                WHEN 'cup'  THEN 240   * $d
                WHEN 'fl_oz' THEN 29.57 * $d
                WHEN 'pint' THEN 568   * $d
                ELSE iu.grams_per_piece      -- pieces / no unit
            END";
}

/**
 * Per-serving nutrition for several recipes at once.
 * Returns [recipe_id => ['kcal'=>, 'protein'=>, 'fiber'=>, 'carbs'=>, 'fat'=>, 'matched'=>, 'total'=>]]
 * 'matched' of 'total' ingredients could be counted; the rest had no data or no usable amount,
 * so the numbers are a lower bound when matched < total.
 */
function recipeNutrition(array $recipeIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $recipeIds))));
    if (!$ids) return [];

    $grams = ingredientGramsSql();
    $stmt = db()->prepare("
        SELECT r.id,
               GREATEST(COALESCE(r.servings, 1), 1) AS servings,
               COUNT(ri.id)                                            AS total,
               COUNT(g.grams) FILTER (WHERE i.energy_kcal IS NOT NULL) AS matched,
               SUM(g.grams * i.energy_kcal / 100.0) AS kcal,
               SUM(g.grams * i.protein_g   / 100.0) AS protein,
               SUM(g.grams * i.fiber_g     / 100.0) AS fiber,
               SUM(g.grams * i.carbs_g     / 100.0) AS carbs,
               SUM(g.grams * i.fat_g       / 100.0) AS fat
        FROM recipes r
        LEFT JOIN recipe_ingredients ri ON ri.recipe_id = r.id
        LEFT JOIN ingredients i ON i.id = ri.ingredient_id
        LEFT JOIN ingredient_densities iu ON iu.id = ri.ingredient_id
        LEFT JOIN LATERAL (SELECT $grams AS grams) g ON true
        WHERE r.id = ANY(CAST(:ids AS int[]))
        GROUP BY r.id
    ");
    $stmt->execute([':ids' => '{' . implode(',', $ids) . '}']);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $per = fn($v) => $v === null ? null : round((float)$v / (float)$row['servings'], 1);
        $out[(int)$row['id']] = [
            'kcal'    => $row['kcal'] === null ? null : (int)round((float)$row['kcal'] / (float)$row['servings']),
            'protein' => $per($row['protein']),
            'fiber'   => $per($row['fiber']),
            'carbs'   => $per($row['carbs']),
            'fat'     => $per($row['fat']),
            'matched' => (int)$row['matched'],
            'total'   => (int)$row['total'],
        ];
    }
    return $out;
}
