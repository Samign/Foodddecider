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
    'sweetcorn|\\mcorn|majs'                                    => 0.7,
    'peas|ärtor'                                                 => 0.6,
    'yogh?urt|crème|creme|gräddfil'                              => 1.03,
    'vinegar|vinäger|soy|soja|juice|saft|wine|vin\\M'          => 1.02,
    'tomato|tomat|passata'                                       => 1.03,
    'baking powder|bakpulver|bicarbonate|baking soda|bikarbonat' => 0.9,
    'spice|cumin|paprika|cinnamon|kanel|pepper|peppar|curry|oregano|thyme|timjan|chilli|chili' => 0.5,
];

/** SQL for the ingredient's g/ml: the database's, else the list above, else NULL (not counted). */
function densitySql(): string {
    $cases = '';
    foreach (FALLBACK_DENSITY as $pattern => $density) {
        $cases .= "\n                    WHEN " . nameForFallbackSql() . " ~* '" . str_replace("'", "''", $pattern) . "' THEN $density";
    }
    return "COALESCE(iu.grams_per_ml, CASE$cases\n                END)";
}

/**
 * Typical weight of one, for ingredients the database has no piece weight for ("2 eggs", "3 garlic cloves").
 * Checked in order on the recipe's own ingredient name, specific names first.
 */
const FALLBACK_PIECE = [
    'spring onion|scallion|salladslök'            => 15,
    'avocado|avokado'                             => 150,
    'burger bun|hamburger|hamburgerbröd|bun\\M'  => 60,
    'garlic|vitlök'                               => 5,
    '\\megg|\\mägg'                           => 50,
    'onion|\\mlök'                              => 110,
    'shallot|schalottenlök'                       => 30,
    'sweet potato|sötpotatis'                     => 200,
    'potato|potatis'                              => 170,
    'carrot|morot|morötter'                       => 60,
    'cherry tomato|körsbärstomat'                 => 15,
    'tomato|tomat'                                => 120,
    'lemon|citron'                                => 85,
    '\\mlime'                                   => 65,
    'chicken breast|kycklingbröst|kycklingfilé'   => 170,
    'schnitzel|kotlett|cutlet|chop'               => 125,
    'chicken thigh|kycklinglår'                   => 110,
    'sausage|korv'                                => 60,
    'avocado'                                     => 150,
    'banana|banan'                                => 120,
    'apple|äpple'                                 => 180,
    'pepper|paprika'                              => 150,
    'courgette|zucchini'                          => 200,
    'aubergine|eggplant'                          => 300,
    'chilli|chili'                                => 15,
    'tortilla|wrap'                               => 45,
    'stock cube|buljongtärning'                   => 10,
];

/** Fixed weights for units that don't depend much on what's in them. */
const UNIT_GRAMS = [
    'can' => 400, 'tin' => 400, 'pinch' => 0.4, 'stick' => 113, 'handful' => 30,
    'bunch' => 30, 'sprig' => 1, 'knob' => 15,
];

/**
 * The text the fallback lists are checked against: the recipe's own words plus the English name of
 * the food it's linked to ("Avokador" + "Avocados, raw, all commercial varieties"), so the English
 * patterns work for recipes in any language. Expects the aliases ri and i.
 */
function nameForFallbackSql(): string {
    return "(ri.ingredient_name || ' ' || COALESCE(i.name_en, ''))";
}

/**
 * Weight of a pack ("1 förp vita bönor", "1 pack spinach") when the recipe doesn't say. Only for foods
 * that nearly always come in the same size; anything else stays uncounted rather than guessed.
 */
const PACK_GRAMS = [
    'tuna|tonfisk'                                                          => 150,
    'bean|böna|bönor|chickpea|kikärt|lentil|linser|tomato|tomat|passata|corn|majs|coconut|kokos' => 400,
    'cream|grädde|crème|creme|gräddfil|yogh?urt|kvarg|quark'                => 200,
    'halloumi|feta|mozzarella'                                              => 200,
    'spinach|spenat|rucola|arugula|salad|sallad'                            => 65,
    'puff pastry|smördeg|filodeg'                                           => 300,
    'tofu'                                                                  => 400,
];

/** One portion ("4 port ris"), uncooked weight, for the sides recipes count in portions. */
const PORTION_GRAMS = [
    'rice|\\mris'                          => 75,
    'pasta|spaghetti|nudlar|noodle'         => 100,
    'couscous|bulgur|quinoa'                => 70,
    'potatis|potato'                        => 200,
    'bröd|bread'                            => 50,
];

/** Weight of a whole head: lettuce, garlic, cabbage... Used for the unit 'head' ("1 huvud isbergssallad"). */
const HEAD_GRAMS = [
    'garlic|vitlök'                         => 50,
    'cabbage|kål|broccoli'                  => 600,
    'cauliflower|blomkål'                   => 600,
    'lettuce|sallad|romaine|iceberg'        => 450,
];

/** SQL for the weight of one piece: the database's, else the list above, else NULL. */
function pieceSql(): string {
    $cases = '';
    foreach (FALLBACK_PIECE as $pattern => $grams) {
        $cases .= "\n                    WHEN " . nameForFallbackSql() . " ~* '" . str_replace("'", "''", $pattern) . "' THEN $grams";
    }
    return "COALESCE(iu.grams_per_piece, CASE$cases\n                END)";
}

/**
 * SQL for kcal per 100 g. Many rows have no kcal stored: USDA Foundation foods report energy under
 * other nutrient numbers and shop products often only in kJ. Then it's worked out from the macros
 * (4 kcal per g protein and carbs, 9 per g fat), which is how food labels do it.
 */
function kcalSql(string $i = 'i'): string {
    return "COALESCE($i.energy_kcal, CASE WHEN $i.protein_g IS NOT NULL OR $i.carbs_g IS NOT NULL OR $i.fat_g IS NOT NULL
                THEN 4 * COALESCE($i.protein_g, 0) + 4 * COALESCE($i.carbs_g, 0) + 9 * COALESCE($i.fat_g, 0) END)";
}

/**
 * SQL for "this ingredient row in grams". Expects the aliases ri (recipe_ingredients) and
 * iu (ingredient_densities). Volumes use the ingredient's density (1 dl flour is ~53 g, not 100 g);
 * without one the row gives NULL and is left out of the totals, rather than weighed as water.
 * Pieces use its weight per piece; a can is 400 g, a clove of garlic 5 g.
 */
function ingredientGramsSql(): string {
    $d = densitySql();
    $piece = pieceSql();
    $fixed = '';
    foreach (UNIT_GRAMS as $unit => $grams) {
        $fixed .= "\n                WHEN '$unit' THEN $grams";
    }
    $head = '';
    foreach (HEAD_GRAMS as $pattern => $grams) {
        $head .= " WHEN " . nameForFallbackSql() . " ~* '" . str_replace("'", "''", $pattern) . "' THEN $grams";
    }
    $fixed .= "\n                WHEN 'head' THEN CASE$head ELSE 400 END";
    $pack = '';
    foreach (PACK_GRAMS as $pattern => $grams) {
        $pack .= " WHEN " . nameForFallbackSql() . " ~* '" . str_replace("'", "''", $pattern) . "' THEN $grams";
    }
    $fixed .= "\n                WHEN 'pack' THEN CASE$pack END";
    $portion = '';
    foreach (PORTION_GRAMS as $pattern => $grams) {
        $portion .= " WHEN " . nameForFallbackSql() . " ~* '" . str_replace("'", "''", $pattern) . "' THEN $grams";
    }
    $fixed .= "\n                WHEN 'portion' THEN CASE$portion END";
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
                WHEN 'pint' THEN 568   * $d$fixed
                ELSE $piece      -- pieces, cloves, slices, no unit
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
               COUNT(g.grams) FILTER (WHERE k.kcal IS NOT NULL) AS matched,
               SUM(g.grams * k.kcal / 100.0) AS kcal,
               SUM(g.grams * i.protein_g   / 100.0) AS protein,
               SUM(g.grams * i.fiber_g     / 100.0) AS fiber,
               SUM(g.grams * i.carbs_g     / 100.0) AS carbs,
               SUM(g.grams * i.fat_g       / 100.0) AS fat
        FROM recipes r
        LEFT JOIN recipe_ingredients ri ON ri.recipe_id = r.id
        LEFT JOIN ingredients i ON i.id = ri.ingredient_id
        LEFT JOIN ingredient_densities iu ON iu.id = ri.ingredient_id
        LEFT JOIN LATERAL (SELECT $grams AS grams) g ON true
        LEFT JOIN LATERAL (SELECT " . kcalSql() . " AS kcal) k ON true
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
