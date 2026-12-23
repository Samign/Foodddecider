<?php
/**
 * Ingredient lines typed by hand ("1 1/4 dl vispgrädde", "2 cloves garlic, crushed") -> amount, unit, name.
 *
 * Without this, the add/edit form's lines were saved as text only: no amount and no unit, so the
 * nutrition of every hand-typed recipe (and of an imported recipe once it had been edited) was empty.
 *
 * The parser service does the real work (/parse_lines: the same rules as imported recipes, many
 * languages and units, packs, "(à 380 g)"...). It's plain text rules, no model, so it answers at once.
 * If the service is down, a smaller parser here still gets amount, unit and name for ordinary lines.
 */

require_once __DIR__ . '/helpers/recipe_helper.php';   // parseAmount()

define('PARSE_LINES_URL', getenv('PARSE_LINES_URL') ?: 'http://api:8001/parse_lines');

/**
 * One result per line, same order: ['ingredient', 'amount', 'unit', 'notes', 'raw'], or null for an empty line.
 */
function parseIngredientLines(array $lines): array {
    $lines = array_values(array_map(fn($l) => trim((string)$l), $lines));
    if (!$lines) return [];

    $ch = curl_init(PARSE_LINES_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['lines' => $lines]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT        => 5,
    ]);
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    $data = json_decode((string)$response, true);
    if ($status === 200 && isset($data['ingredients']) && is_array($data['ingredients'])
        && count($data['ingredients']) === count($lines)) {
        return array_map(fn($p, $line) => is_array($p) ? $p + ['raw' => $line] : ($line === '' ? null : simpleIngredientLine($line)),
                         $data['ingredients'], $lines);
    }

    error_log('parse_lines unavailable (status ' . $status . '), using the simple parser');
    return array_map(fn($line) => $line === '' ? null : simpleIngredientLine($line), $lines);
}

/** Unit words -> the units nutrition.php knows. A short list of the common ones (the service knows more). */
const SIMPLE_UNITS = [
    'g' => 'g', 'gr' => 'g', 'gram' => 'g', 'grams' => 'g', 'kg' => 'kg', 'kilo' => 'kg', 'mg' => 'mg',
    'ml' => 'ml', 'cl' => 'cl', 'dl' => 'dl', 'l' => 'l', 'liter' => 'l', 'litre' => 'l',
    'tsk' => 'tsp', 'tsp' => 'tsp', 'teaspoon' => 'tsp', 'teaspoons' => 'tsp',
    'msk' => 'tbsp', 'tbsp' => 'tbsp', 'tablespoon' => 'tbsp', 'tablespoons' => 'tbsp',
    'krm' => 'krm', 'cup' => 'cup', 'cups' => 'cup', 'oz' => 'oz', 'lb' => 'lb', 'lbs' => 'lb',
    'nypa' => 'pinch', 'pinch' => 'pinch', 'burk' => 'can', 'burkar' => 'can', 'can' => 'can', 'tin' => 'can',
    'förp' => 'pack', 'paket' => 'pack', 'pack' => 'pack', 'klyfta' => 'clove', 'klyftor' => 'clove',
    'clove' => 'clove', 'cloves' => 'clove', 'skiva' => 'slice', 'skivor' => 'slice', 'slice' => 'slice', 'slices' => 'slice',
    'st' => null, 'pcs' => null,
];

function simpleIngredientLine(string $line): ?array {
    $raw = trim(preg_replace('/\s+/u', ' ', $line));
    $text = strtr($raw, ['½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅓' => ' 1/3', '⅔' => ' 2/3', '⅛' => ' 1/8',
                         '⅜' => ' 3/8', '⅝' => ' 5/8', '⅞' => ' 7/8', '⅕' => ' 1/5', '⅙' => ' 1/6', '⁄' => '/']);
    $text = trim(preg_replace('/\s+/u', ' ', preg_replace('/^[\s•\-*–·]+/u', '', $text)));
    if ($text === '') return null;

    $amount = null;
    $unit = null;
    $rest = $text;
    // "1 1/4", "1/2", "1,5", "2-3" (the lower bound)
    if (preg_match('~^(\d+\s+\d+/\d+|\d+/\d+|\d+(?:[.,]\d+)?)(?:\s*[-–]\s*\d+(?:[.,]\d+)?)?\s*~u', $text, $m)) {
        $amount = parseAmount($m[1]);
        $rest = substr($text, strlen($m[0]));
        if (preg_match('~^([a-zåäö]+)\.?(?=\s|$)~iu', $rest, $u) && array_key_exists(mb_strtolower($u[1]), SIMPLE_UNITS)) {
            $unit = SIMPLE_UNITS[mb_strtolower($u[1])];
            $rest = ltrim(substr($rest, strlen($u[0])));
        }
    }
    $rest = preg_replace('/^(?:of|av)\s+/iu', '', trim($rest, " ,;:-"));
    $notes = null;
    if (str_contains($rest, ', ')) {
        [$rest, $notes] = explode(', ', $rest, 2);
    }
    if ($rest === '') return null;
    return [
        'ingredient' => mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1),
        'amount'     => $amount,
        'unit'       => $unit,
        'notes'      => $notes,
        'raw'        => $raw,
    ];
}
