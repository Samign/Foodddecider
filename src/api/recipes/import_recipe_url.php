<?php
require_once __DIR__ . '/../../includes/json_response.php';   // JSON content type (see the file)
require_once __DIR__ . '/../../includes/require_login.php';     // imports run the LLM: logged-in users only
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/recipe_adder.php';
require_once __DIR__ . '/../../includes/upload_image.php';
require_once __DIR__ . '/../../includes/helpers/recipe_helper.php';
require_once __DIR__ . '/../../includes/rate_limit.php';

header('Content-Type: application/json; charset=utf-8');
requirePost();

// Each import runs the LLM for up to two minutes: a few per user, so nobody can tie up the GPU
$who = 'import-user:' . $_SESSION['user_id'];
if (!rateLimitAllow($who . ':min', 3, 60) || !rateLimitAllow($who . ':hour', 30, 3600)) {
    rateLimitRefuse('You’ve imported a lot of recipes in a short time. Wait a few minutes and try again.', 300);
}

/**
 * Ask the parser service (src/api/LLM_Parser) to read a recipe page.
 * Returns ['ok' => true, 'data' => [...]] or ['ok' => false, 'error' => '...'].
 */
function parseRecipeFromPythonAPI(string $targetUrl): array {
    $ch = curl_init('http://api:8001/parse');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['url' => $targetUrl]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 150,       // the service gives the model up to 110 s, plus fetching the page
    ]);

    $response = curl_exec($ch);
    $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_errno($ch) ? curl_error($ch) : null;
    unset($ch);

    if ($curlErr) {
        error_log('Recipe import, cURL error: ' . $curlErr);
        return ['ok' => false, 'error' => 'The recipe reader is not responding. Try again in a minute.'];
    }

    $data = json_decode((string)$response, true);
    if (!is_array($data)) {
        error_log('Recipe import, bad JSON from parser: ' . json_last_error_msg());
        return ['ok' => false, 'error' => 'The recipe reader returned something unreadable.'];
    }

    // FastAPI errors come back as {"detail": "..."} with a 4xx/5xx status
    if ($status >= 400 || empty($data['recipe'])) {
        $detail = is_string($data['detail'] ?? null) ? $data['detail'] : '';
        error_log('Recipe import, parser said: ' . ($detail ?: $response));
        return ['ok' => false, 'error' => $status === 400 ? fetchErrorMessage($detail) : 'Could not find a recipe on that page.'];
    }

    return ['ok' => true, 'data' => $data];
}

/** The parser's "fetch: ..." reason -> something the person can act on. */
function fetchErrorMessage(string $detail): string {
    // The parser's own sentences ("That site could not be found") are already written for people
    if ($detail !== '' && !str_starts_with($detail, 'fetch:') && mb_strlen($detail) < 120) return $detail;
    if (preg_match('/http (\d{3})/', $detail, $m)) {
        $code = (int)$m[1];
        if ($code === 404 || $code === 410) return 'That page doesn’t exist any more. Check the link.';
        if (in_array($code, [401, 403, 429, 503], true)) {
            return "That site blocks automatic readers (it answered $code). Try again in a while, or add the recipe by hand.";
        }
        return "That site answered with an error ($code). Try again later.";
    }
    if (str_contains($detail, 'timeout')) return 'That site took too long to answer. Try again in a minute.';
    if (str_contains($detail, 'private') || str_contains($detail, 'not allowed')) return 'That link can’t be opened from here.';
    return 'Could not open that page. Check the link.';
}

/** The parser's sections -> the shape saveIngredientSections() reads (needs a 'raw' line per ingredient). */
function importIngredientSections(array $sections): array {
    $out = [];
    foreach ($sections as $section) {
        $items = [];
        foreach ($section['ingredients'] ?? [] as $ing) {
            $name = trim((string)($ing['ingredient'] ?? ''));
            if ($name === '') continue;

            $raw = trim((string)($ing['raw'] ?? ''));
            if ($raw === '') {
                $raw = trim(implode(' ', array_filter([$ing['amount'] ?? null, $ing['unit'] ?? null, $name])));
                if (!empty($ing['notes'])) $raw .= ', ' . $ing['notes'];
            }

            $items[] = [
                'raw'        => $raw,
                'notes'      => $ing['notes'] ?? null,
                'amount'     => $ing['amount'] ?? null,
                'unit'       => $ing['unit'] ?? null,
                'size'       => null,
                'ingredient' => $name,
                'name_en'    => isset($ing['name_en']) ? mb_substr(trim((string)$ing['name_en']), 0, 120) : null,
                'soft'       => false,
            ];
        }
        if ($items) $out[] = ['title' => $section['title'] ?? null, 'ingredients' => $items];
    }
    return $out;
}

$targetUrl = trim((string)($_POST['url'] ?? ''));
if (!filter_var($targetUrl, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $targetUrl)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'That doesn’t look like a web link.']);
    exit;
}

$result = parseRecipeFromPythonAPI($targetUrl);
if (!$result['ok']) {
    http_response_code(502);
    echo json_encode(['success' => false, 'error' => $result['error']]);
    exit;
}

$recipe = $result['data']['recipe'];

// The page's canonical address (no tracking parameters), when the parser found one on the same site
$sourceUrl = (string)($recipe['source_url'] ?? '');
if (!filter_var($sourceUrl, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $sourceUrl)) {
    $sourceUrl = $targetUrl;
}

$recipeId = addRecipe([
    'name'                => $recipe['title'] ?? 'Untitled Recipe',
    'description'         => $recipe['description'] ?? null,
    'link'                => $sourceUrl,
    'source_name'         => $recipe['site_name'] ?? null,     // "BBC Good Food"
    'original_author'     => $recipe['author'] ?? null,        // who wrote the original
    'imported'            => true,
    'public'              => '1',
    'course'              => $recipe['course_type'] ?? 4,
    'prep'                => wholeNumberOrNull($recipe['prep_time'] ?? null),   // null when the page only gives a total
    'cook'                => wholeNumberOrNull($recipe['cook_time'] ?? null),
    'picture'             => null,
    'servings'            => wholeNumberOrNull($recipe['servings'] ?? null),
    'tags'                => array_slice((array)($recipe['tags'] ?? []), 0, 6),    // names: saveTags reuses existing ones by slug
    'step_sections'       => $recipe['step_sections'] ?? [],                       // the keys addRecipe() reads
    'ingredient_sections' => importIngredientSections($recipe['ingredient_sections'] ?? []),
]);

if (!$recipeId) {
    exit;   // addRecipe() already sent a 500 with the error
}

if (!empty($recipe['image_url'])) {
    try {
        $recipePicture = processRecipeImage($recipe['image_url'], null, $recipeId, "recipe");
        if ($recipePicture) {
            db()->prepare("UPDATE recipes SET image_base = :image_base WHERE id = :id")
                ->execute([':image_base' => $recipePicture, ':id' => $recipeId]);
        }
    } catch (Throwable $e) {
        error_log('Recipe import, image failed: ' . $e->getMessage());   // keep the recipe, just without a photo
    }
}

echo json_encode(['success' => true, 'recipe_id' => $recipeId]);
