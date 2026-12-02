<?php
/**
 * Nutrition per serving, worked out in the database from each ingredient's amount and unit.
 * Used by the weekly plan (kcal, protein, fiber...) and by recipe cards (kcal, protein).
 */

require_once __DIR__ . '/db.php';

/**
 * SQL for "this ingredient row in grams". Expects the aliases ri (recipe_ingredients) and
 * iu (ingredient_densities). Volumes use the ingredient's density; pieces use its weight per piece.
 */
function ingredientGramsSql(): string {
    return "ri.amount * CASE LOWER(ri.unit)
                WHEN 'g'    THEN 1
                WHEN 'kg'   THEN 1000
                WHEN 'mg'   THEN 0.001
                WHEN 'oz'   THEN 28.35
                WHEN 'lb'   THEN 453.6
                WHEN 'ml'   THEN COALESCE(iu.grams_per_ml, 1)
                WHEN 'cl'   THEN 10   * COALESCE(iu.grams_per_ml, 1)
                WHEN 'dl'   THEN 100  * COALESCE(iu.grams_per_ml, 1)
                WHEN 'l'    THEN 1000 * COALESCE(iu.grams_per_ml, 1)
                WHEN 'tsp'  THEN 5    * COALESCE(iu.grams_per_ml, 1)
                WHEN 'tbsp' THEN 15   * COALESCE(iu.grams_per_ml, 1)
                WHEN 'cup'  THEN 240  * COALESCE(iu.grams_per_ml, 1)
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
