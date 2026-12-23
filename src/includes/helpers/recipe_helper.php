<?php

require_once __DIR__ . '/../ingredient_matcher.php';
require_once __DIR__ . '/../ingredient_translator.php';

function extractSourceKey(string $url): ?string {
    $host = parse_url(trim($url), PHP_URL_HOST);
    if (!$host) {
        return '';
    }

    $host = strtolower($host);
    $host = preg_replace('/^www\./', '', $host);

    return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        ? $host
        : '';
}

/**
 * The sources row for a recipe link ("bbcgoodfood.com"), created when new. null when there is no link.
 * $displayName is the site's own name ("BBC Good Food") when the importer read it from the page;
 * it replaces the guessed name ("Bbcgoodfood.com") but never a name someone already set.
 */
function findOrCreateSource(PDO $db, ?string $link, ?string $displayName = null): ?int {
    $slug = extractSourceKey($link ?? '');
    if ($slug === '' || $slug === null) return null;

    $guess = ucfirst($slug);
    $name  = trim((string)$displayName) !== '' ? mb_substr(trim($displayName), 0, 255) : $guess;

    $stmt = $db->prepare("
        INSERT INTO sources (slug, display_name) VALUES (:slug, :name)
        ON CONFLICT (slug) DO UPDATE
            SET display_name = CASE WHEN sources.display_name = :guess THEN EXCLUDED.display_name
                                    ELSE sources.display_name END
        RETURNING id
    ");
    $stmt->execute([':slug' => $slug, ':name' => $name, ':guess' => $guess]);
    return (int)$stmt->fetchColumn();
}

/** "" or junk -> null, otherwise a whole number (never negative). Used for minutes and servings. */
function wholeNumberOrNull($value): ?int {
    if ($value === null || trim((string)$value) === '' || !is_numeric($value)) return null;
    return max(0, (int)$value);
}

/** Adds the cookbook columns (book_title, book_page) once on databases made before they existed. */
function ensureBookColumns(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $has = $db->query("
            SELECT 1 FROM information_schema.columns
            WHERE table_name = 'recipes' AND column_name = 'book_title'
        ")->fetchColumn();
        if (!$has) {
            $db->exec("ALTER TABLE recipes ADD COLUMN IF NOT EXISTS book_title VARCHAR(255)");
            $db->exec("ALTER TABLE recipes ADD COLUMN IF NOT EXISTS book_page VARCHAR(20)");
        }
    } catch (PDOException $e) {
        error_log('ensureBookColumns: ' . $e->getMessage());
    }
}

/**
 * Where the recipe is from, as the form sent it: a website (link) or a book (title, author, page).
 * Only one of the two is kept, so switching from "Book" back to "Website" clears the book and the other way round.
 * Returns ['link', 'book_title', 'book_author', 'book_page'], unused ones null.
 */
function recipeOrigin(array $input): array {
    $clean = fn($v, $max) => ($v = trim(preg_replace('/\s+/u', ' ', (string)$v))) === '' ? null : mb_substr($v, 0, $max);
    $bookTitle = $clean($input['book_title'] ?? '', 255);

    if (($input['origin'] ?? 'link') === 'book' && $bookTitle !== null) {
        return [
            'link'        => null,
            'book_title'  => $bookTitle,
            'book_author' => $clean($input['book_author'] ?? '', 255),
            'book_page'   => $clean(preg_replace('/^(p|s|pp|sid|page|sida)\.?\s*/iu', '', (string)($input['book_page'] ?? '')), 20),
        ];
    }
    return ['link' => $clean($input['link'] ?? '', 2000), 'book_title' => null, 'book_author' => null, 'book_page' => null];
}

// Limits for one recipe. Before there were none, so a single request could store megabytes of text
// and run thousands of inserts. The save functions below also cut to these as a backstop.
const RECIPE_LIMITS = [
    'title'       => 255,
    'description' => 5000,
    'link'        => 2000,
    'sections'    => 30,     // per kind (steps, ingredients)
    'steps'       => 150,    // in total
    'step_chars'  => 3000,
    'ingredients' => 200,    // in total
    'line_chars'  => 500,    // one ingredient line
    'tags'        => 15,
];

/** Why the form's recipe can't be saved, in words for the person, or null when it's fine. */
function recipeInputProblem(array $input): ?string {
    $L = RECIPE_LIMITS;
    $name = trim((string)$input['name']);
    if ($name === '') return 'Give the recipe a name.';
    if (mb_strlen($name) > $L['title']) return "The name is too long (at most {$L['title']} characters).";
    if (mb_strlen((string)$input['description']) > $L['description']) {
        return "The description is too long (at most {$L['description']} characters).";
    }
    // The link only counts when "Website" is chosen (with "Book" a leftover link is dropped: recipeOrigin())
    $link = ($input['origin'] ?? 'link') === 'book' ? '' : trim((string)$input['link']);
    if ($link !== '' && (mb_strlen($link) > $L['link'] || !filter_var($link, FILTER_VALIDATE_URL)
                         || !preg_match('~^https?://~i', $link))) {
        return 'The link must be a web address starting with http:// or https://.';
    }
    foreach (['steps' => ['steps', 'step_chars', 'steps'], 'ingredients' => ['ingredients', 'line_chars', 'ingredient lines']] as $key => [$field, $chars, $words]) {
        $sections = is_array($input[$key] ?? null) ? $input[$key] : [];
        if (count($sections) > $L['sections']) return "At most {$L['sections']} sections.";
        $count = 0;
        foreach ($sections as $section) {
            if (!is_array($section)) continue;
            if (mb_strlen((string)($section['title'] ?? '')) > 255) return 'A section title is too long (at most 255 characters).';
            foreach ((array)($section[$field] ?? []) as $line) {
                $text = is_array($line) ? (string)($line['raw'] ?? '') : (string)$line;
                if (mb_strlen($text) > $L[$chars]) return "One of the $words is too long (at most {$L[$chars]} characters).";
                $count++;
            }
        }
        if ($count > $L[$field]) return "At most {$L[$field]} $words.";
    }
    if (is_array($input['tags'] ?? null) && count($input['tags']) > $L['tags']) return "At most {$L['tags']} tags.";
    return null;
}

function fetchRecipeInput() {
    return [
        'name' => $_POST['name'] ?? '',
        'description' => $_POST['description'] ?? '',
        'link' => $_POST['link'] ?? '',
        // "link" (a website) or "book"; the book fields are only used with "book"
        'origin' => ($_POST['origin'] ?? 'link') === 'book' ? 'book' : 'link',
        'book_title' => $_POST['book_title'] ?? '',
        'book_author' => $_POST['book_author'] ?? '',
        'book_page' => $_POST['book_page'] ?? '',
        'public' => (($_POST['public'] ?? '0') === '1') ? '1' : '0',      // anything else was a database error
        'course' => filter_var($_POST['course'] ?? 4, FILTER_VALIDATE_INT) ?: 4,
        // Prep is optional: the form sends only a total (as `cook`) unless "Split into prep and cook" is on
        'prep' => wholeNumberOrNull($_POST['prep'] ?? null),
        'cook' => wholeNumberOrNull($_POST['cook'] ?? null),
        'picture' => $_FILES['picture'] ?? null,
        'servings' => wholeNumberOrNull($_POST['servings'] ?? null),   // empty field would break the INT column
        'steps' => is_array($_POST['step_sections'] ?? null) ? $_POST['step_sections'] : [],
        'ingredients' => is_array($_POST['ingredient_sections'] ?? null) ? $_POST['ingredient_sections'] : [],
        'tags' => is_array($_POST['tags'] ?? null) ? $_POST['tags'] : [],
        'forked_from_recipe_id' => $_POST['forked_from_recipe_id'] ?? null
    ];
}

/** "1/2", "1 1/2", "½", "0,5", "2-3" -> 0.5, 1.5, 0.5, 0.5, 2. The old regex turned "1/2" into 1. */
function parseAmount($value): ?float {
    if ($value === null || $value === '') return null;
    $s = strtr((string)$value, ['½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅓' => ' 1/3', '⅔' => ' 2/3', ',' => '.']);
    if (preg_match('~(\d+)\s+(\d+)/(\d+)~', $s, $m) && (int)$m[3] > 0) return $m[1] + $m[2] / $m[3];
    if (preg_match('~(\d+)/(\d+)~', $s, $m)) return (int)$m[2] > 0 ? $m[1] / $m[2] : null;
    if (preg_match('~\d+(?:\.\d+)?~', $s, $m)) return (float)$m[0];
    return null;
}

function normalizeName($name) {
    $name = strtolower($name);
    // Replace non-alphanumeric characters with spaces (NOT hyphens)
    $name = preg_replace('/[^a-z0-9\s]+/', ' ', $name);
    // Remove common culinary modifiers
    $name = preg_replace('/\b(of|fresh|chopped|diced|sliced|minced|grated|large|small|medium|extra large|extra small)\b/', '', $name);
    // Collapse multiple spaces into a single space and trim edges
    $name = preg_replace('/\s+/', ' ', $name);
    return trim($name);
}

function slugify(string $string): string {
    $text = strtolower(trim($string));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

function saveTags(PDO $db, int $recipeId, array $tags): void {
    $db->prepare("DELETE FROM recipe_tags WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
 
    if (empty($tags)) {
        return;
    }
 
    $stmt = $db->prepare("
        INSERT INTO recipe_tags (recipe_id, tag_id)
        VALUES (:recipe_id, :tag_id)
        ON CONFLICT DO NOTHING
    ");
 
    foreach (array_slice($tags, 0, RECIPE_LIMITS['tags']) as $tag) {
        if (!is_scalar($tag)) continue;
        $tagId = ctype_digit((string) $tag) ? (int) $tag : findOrCreateTag($db, mb_substr((string) $tag, 0, 50));
 
        $stmt->execute([
            ':recipe_id' => $recipeId,
            ':tag_id'    => $tagId,
        ]);
    }
}

function findOrCreateTag(PDO $db, string $tagName): int {
    $name = trim($tagName);
    $slug = slugify($name);
 
    if ($slug === '') {
        throw new InvalidArgumentException('Invalid tag name');
    }
 
    $stmt = $db->prepare("SELECT id FROM tags WHERE slug = :slug");
    $stmt->execute([':slug' => $slug]);
    $existingTagId = $stmt->fetchColumn();
 
    if ($existingTagId) {
        return (int) $existingTagId;
    }
 
    $stmt = $db->prepare("INSERT INTO tags (name, slug, is_featured, usage_count) VALUES (:name, :slug, :is_featured, :usage_count) ON CONFLICT (slug) DO UPDATE SET name = tags.name RETURNING id");
    $stmt->execute([':name' => $name, ':slug' => $slug, ':is_featured' => 0, ':usage_count' => 1]);
    return (int) $stmt->fetchColumn();
}

// match_ingredient() lives in includes/ingredient_matcher.php

function saveStepSections(PDO $db, int $recipeId, array $stepSections): void {

    $db->prepare("DELETE FROM recipe_steps WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
    $db->prepare("DELETE FROM step_sections WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
 
    if (empty($stepSections)) {
        return;
    }
 
    $sectionStmt = $db->prepare("
        INSERT INTO step_sections (recipe_id, title, position)
        VALUES (:recipe_id, :title, :position)
        RETURNING id
    ");
 
    $stepStmt = $db->prepare("
        INSERT INTO recipe_steps (recipe_id, section_id, step_number, content)
        VALUES (:recipe_id, :section_id, :step_number, :content)
    ");
 
    $sectionPosition = 1;
    $globalStepNumber = 1;
 
    foreach (array_slice($stepSections, 0, RECIPE_LIMITS['sections']) as $section) {
        if (!is_array($section)) continue;
        $sectionStmt->execute([
            ':recipe_id' => $recipeId,
            ':title'     => isset($section['title']) ? mb_substr((string)$section['title'], 0, 255) : null,
            ':position'  => $sectionPosition++,
        ]);
        $sectionId = $sectionStmt->fetchColumn();
        $sectionStmt->closeCursor();
 
        if (!empty($section['steps']) && is_array($section['steps'])) {
            foreach ($section['steps'] as $step) {
                if (!is_string($step) || trim($step) === '') continue;
                if ($globalStepNumber > RECIPE_LIMITS['steps']) break 2;
 
                $stepStmt->execute([
                    ':recipe_id'   => $recipeId,
                    ':section_id'  => $sectionId,
                    ':step_number' => $globalStepNumber++,
                    ':content'     => mb_substr($step, 0, RECIPE_LIMITS['step_chars']),
                ]);
            }
        }
    }
}

/** Every plain-text line in the sections -> the same shape as an imported ingredient (one call for all). */
function parseTypedIngredients(array $sections): array {
    require_once __DIR__ . '/../ingredient_lines.php';
    $typed = [];
    foreach ($sections as $s => $section) {
        foreach ((array)($section['ingredients'] ?? []) as $i => $ing) {
            if (is_string($ing) && trim($ing) !== '') $typed[] = [$s, $i, $ing];
        }
    }
    if (!$typed) return $sections;

    $parsed = parseIngredientLines(array_column($typed, 2));
    foreach ($typed as $k => [$s, $i, $line]) {
        $p = $parsed[$k] ?? null;
        $sections[$s]['ingredients'][$i] = $p
            ? ['raw' => trim($line), 'ingredient' => $p['ingredient'], 'amount' => $p['amount'],
               'unit' => $p['unit'], 'notes' => $p['notes'] ?? null]
            : $line;
    }
    return $sections;
}

/**
 * $learnAliases: remember "the recipe's word -> the matched food" in ingredient_aliases, which every
 * user's nutrition matching uses. Only for imports (text from published recipe pages): from hand-typed
 * recipes anyone could teach the matcher wrong links for everybody.
 */
function saveIngredientSections(PDO $db, int $recipeId, array $ingredientSections, bool $learnAliases = false): void {
    // Limits first (RECIPE_LIMITS), before the lines go to the parser service
    $ingredientSections = array_values(array_filter(array_slice($ingredientSections, 0, RECIPE_LIMITS['sections']), 'is_array'));
    $room = RECIPE_LIMITS['ingredients'];
    foreach ($ingredientSections as &$section) {
        $lines = array_slice(array_values((array)($section['ingredients'] ?? [])), 0, max(0, $room));
        $room -= count($lines);
        $section['ingredients'] = $lines;
    }
    unset($section);
    $db->prepare("DELETE FROM recipe_ingredients WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
    $db->prepare("DELETE FROM ingredient_sections WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
 
    if (empty($ingredientSections)) {
        return;
    }

    // Lines typed in the form arrive as plain text ("1 1/4 dl grädde"): read amount, unit and name
    // from them, or nutrition has nothing to count (see includes/ingredient_lines.php)
    $ingredientSections = parseTypedIngredients($ingredientSections);
 
    $sectionStmt = $db->prepare("
        INSERT INTO ingredient_sections (recipe_id, title, position)
        VALUES (:recipe_id, :title, :position)
        RETURNING id
    ");
 
    ensureTranslationSchema($db);
    $ingStmt = $db->prepare("
        INSERT INTO recipe_ingredients
        (recipe_id, section_id, ingredient_name, ingredient_name_en, ingredient_id, amount, unit, size, position, raw_input, is_soft)
        VALUES (:recipe_id, :section_id, :ingredient_name, :ingredient_name_en, :ingredient_id, :amount, :unit, :size, :position, :raw_input, :is_soft)
    ");

    // English names: from the import (name_en), else ones translated before. Missing ones are
    // translated after the response (queueIngredientTranslation), see includes/ingredient_translator.php
    $foodName = fn(string $name) => trim(preg_replace('/[,(].*$/u', '', $name)) ?: $name;
    $allNames = [];
    $fromImport = [];
    foreach ($ingredientSections as $section) {
        foreach ((array)($section['ingredients'] ?? []) as $ing) {
            $n = is_string($ing) ? $ing : (string)($ing['ingredient'] ?? $ing['raw'] ?? '');
            if (trim($n) === '') continue;
            $allNames[] = $foodName($n);
            if (is_array($ing) && !empty($ing['name_en'])) $fromImport[$foodName($n)] = (string)$ing['name_en'];
        }
    }
    rememberTranslations($db, $fromImport);
    $english = $fromImport + cachedTranslations($db, $allNames);
    $missingEnglish = false;
 
    $sectionPosition = 1;
    $globalIngPosition = 1;
 
    foreach ($ingredientSections as $section) {
        $sectionStmt->execute([
            ':recipe_id' => $recipeId,
            ':title'     => isset($section['title']) ? mb_substr((string)$section['title'], 0, 255) : null,
            ':position'  => $sectionPosition++,
        ]);
        $sectionId = $sectionStmt->fetchColumn();
        $sectionStmt->closeCursor();
 
        if (!empty($section['ingredients']) && is_array($section['ingredients'])) {
            foreach ($section['ingredients'] as $ingredient) {
                if ($globalIngPosition > RECIPE_LIMITS['ingredients']) break 2;
                if (!is_string($ingredient) && !is_array($ingredient)) continue;
                if (is_string($ingredient)) $ingredient = mb_substr($ingredient, 0, RECIPE_LIMITS['line_chars']);
                if (is_string($ingredient)) {
                    $raw = trim($ingredient);
                    if ($raw === '') continue;
                    $amount = null; $unit = null; $size = null; $name = $raw; $isSoft = '0';
                } else {
                    $raw = mb_substr((string)($ingredient['raw'] ?? ''), 0, RECIPE_LIMITS['line_chars']);
                    if (trim($raw) === '') continue;
 
                    $amount = parseAmount($ingredient['amount'] ?? null);
                    $unit   = isset($ingredient['unit']) ? mb_substr((string)$ingredient['unit'], 0, 50) : null;
                    $size   = isset($ingredient['size']) ? mb_substr((string)$ingredient['size'], 0, 50) : null;
                    $name   = (string)($ingredient['ingredient'] ?? $raw);
                    $isSoft = !empty($ingredient['soft']) ? '1' : '0';
                }
 
                // Match on the food itself: "mature cheddar, coarsely grated" -> "mature cheddar",
                // trying its English name first ("kycklinglårfilé" -> "chicken thigh fillet")
                $nameEn         = $english[$foodName($name)] ?? null;
                $missingEnglish = $missingEnglish || $nameEn === null;
                // A food name picked from the suggestions ("Cheese, feta") is used as it is
                $notesText      = is_array($ingredient) ? trim((string)($ingredient['notes'] ?? '')) : '';
                $match          = exactFoodMatch($db, $name . ($notesText !== '' ? ", $notesText" : ''))
                               ?? exactFoodMatch($db, $name)
                               ?? match_ingredient($db, $foodName($name), $nameEn);
                $ingredientId   = $match ? $match['id'] : null;
                // Show the recipe's own words ("Mature cheddar"), not the database's name ("Cheese, cheddar");
                // the match is only the link to nutrition data
                $ingredientName = mb_substr(trim($name), 0, 255);
                $notes          = trim((string)($ingredient['notes'] ?? ''));
                if (!is_string($ingredient) && $notes !== '') {
                    $ingredientName = mb_substr($ingredientName . ', ' . $notes, 0, 255);
                }
 
                $ingStmt->execute([
                    ':recipe_id'       => $recipeId,
                    ':section_id'      => $sectionId,
                    ':ingredient_name' => $ingredientName,
                    ':ingredient_name_en' => $nameEn !== null ? mb_substr($nameEn, 0, 120) : null,
                    ':ingredient_id'   => $ingredientId,
                    ':amount'          => $amount,
                    ':unit'            => $unit,
                    ':size'            => $size,
                    ':position'        => $globalIngPosition++,
                    ':raw_input'       => $raw,
                    ':is_soft'         => $isSoft,
                ]);
 
                $matchedOn = trim(preg_replace('/[,(].*$/u', '', $name)) ?: $name;
                if ($learnAliases && $ingredientId && $match['name'] && normalizeName($match['name']) !== normalizeName($matchedOn)) {
                    $aliasStmt = $db->prepare("
                        INSERT INTO ingredient_aliases (ingredient_id, alias)
                        VALUES (:ingredient_id, :alias)
                        ON CONFLICT DO NOTHING
                    ");
                    $aliasStmt->execute([
                        ':ingredient_id' => $ingredientId,
                        ':alias'         => normalizeName($matchedOn),
                    ]);
                }
            }
        }
    }

    if ($missingEnglish) {
        queueIngredientTranslation($recipeId);
    }
}