<?php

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

function fetchRecipeInput() {
    return [
        'name' => $_POST['name'] ?? '',
        'description' => $_POST['description'] ?? '',
        'link' => $_POST['link'] ?? '',
        'public' => $_POST['public'] ?? '0',
        'course' => $_POST['course'] ?? '4',
        // Prep is optional: the form sends only a total (as `cook`) unless "Split into prep and cook" is on
        'prep' => wholeNumberOrNull($_POST['prep'] ?? null),
        'cook' => wholeNumberOrNull($_POST['cook'] ?? null),
        'picture' => $_FILES['picture'] ?? null,
        'servings' => wholeNumberOrNull($_POST['servings'] ?? null),   // empty field would break the INT column
        'steps' => $_POST['step_sections'] ?? [],
        'ingredients' => $_POST['ingredient_sections'] ?? [],
        'tags' => $_POST['tags'] ?? [],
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
 
    foreach ($tags as $tag) {
        $tagId = ctype_digit((string) $tag) ? (int) $tag : findOrCreateTag($db, (string) $tag);
 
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

function match_ingredient($db, $ingredient) {
    $normalized = normalizeName($ingredient);
    
    if (empty($normalized)) {
        return null;
    }
    
    // Exact match (using LOWER to ensure it matches regardless of DB casing)
    $stmt = $db->prepare("
        SELECT id, name_en
        FROM ingredients 
        WHERE LOWER(name_sv) = :name OR LOWER(name_en) = :name
        LIMIT 1
    ");

    $stmt->execute([':name' => $normalized]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC); 

    if ($result) {
        return [
            'id' => $result['id'],
            'name' => $result['name_en'] // Standardizing return to always use English base name if preferred
        ];
    }

    // Fuzzy match (Using GREATEST to score against both languages accurately)
    $stmt = $db->prepare("
        SELECT 
            id, 
            name_en, 
            name_sv, 
            name_de, 
            GREATEST(similarity(name_en, :name), similarity(name_sv, :name)) AS score 
        FROM ingredients 
        WHERE name_sv % :name OR name_en % :name
        ORDER BY score DESC
        LIMIT 1
    ");

    $stmt->execute([':name' => $normalized]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC); 

    if ($result && $result['score'] > 0.4) {
        return [
            'id' => $result['id'],
            'name' => $result['name_en']
        ];
    }
    
    return null;
}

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
 
    foreach ($stepSections as $section) {
        $sectionStmt->execute([
            ':recipe_id' => $recipeId,
            ':title'     => $section['title'] ?? null,
            ':position'  => $sectionPosition++,
        ]);
        $sectionId = $sectionStmt->fetchColumn();
        $sectionStmt->closeCursor();
 
        if (!empty($section['steps']) && is_array($section['steps'])) {
            foreach ($section['steps'] as $step) {
                if (!is_string($step) || trim($step) === '') continue;
 
                $stepStmt->execute([
                    ':recipe_id'   => $recipeId,
                    ':section_id'  => $sectionId,
                    ':step_number' => $globalStepNumber++,
                    ':content'     => $step,
                ]);
            }
        }
    }
}

function saveIngredientSections(PDO $db, int $recipeId, array $ingredientSections): void {
    $db->prepare("DELETE FROM recipe_ingredients WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
    $db->prepare("DELETE FROM ingredient_sections WHERE recipe_id = :recipe_id")
       ->execute([':recipe_id' => $recipeId]);
 
    if (empty($ingredientSections)) {
        return;
    }
 
    $sectionStmt = $db->prepare("
        INSERT INTO ingredient_sections (recipe_id, title, position)
        VALUES (:recipe_id, :title, :position)
        RETURNING id
    ");
 
    $ingStmt = $db->prepare("
        INSERT INTO recipe_ingredients
        (recipe_id, section_id, ingredient_name, ingredient_id, amount, unit, size, position, raw_input, is_soft)
        VALUES (:recipe_id, :section_id, :ingredient_name, :ingredient_id, :amount, :unit, :size, :position, :raw_input, :is_soft)
    ");
 
    $sectionPosition = 1;
    $globalIngPosition = 1;
 
    foreach ($ingredientSections as $section) {
        $sectionStmt->execute([
            ':recipe_id' => $recipeId,
            ':title'     => $section['title'] ?? null,
            ':position'  => $sectionPosition++,
        ]);
        $sectionId = $sectionStmt->fetchColumn();
        $sectionStmt->closeCursor();
 
        if (!empty($section['ingredients']) && is_array($section['ingredients'])) {
            foreach ($section['ingredients'] as $ingredient) {
                if (is_string($ingredient)) {
                    $raw = trim($ingredient);
                    if ($raw === '') continue;
                    $amount = null; $unit = null; $size = null; $name = $raw; $isSoft = '0';
                } else {
                    $raw = $ingredient['raw'] ?? '';
                    if (trim($raw) === '') continue;
 
                    $amount = parseAmount($ingredient['amount'] ?? null);
                    $unit   = $ingredient['unit'] ?? null;
                    $size   = $ingredient['size'] ?? null;
                    $name   = $ingredient['ingredient'] ?? $raw;
                    $isSoft = !empty($ingredient['soft']) ? '1' : '0';
                }
 
                // Match on the food itself: "mature cheddar, coarsely grated" -> "mature cheddar"
                $match          = match_ingredient($db, trim(preg_replace('/[,(].*$/u', '', $name)) ?: $name);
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
                    ':ingredient_id'   => $ingredientId,
                    ':amount'          => $amount,
                    ':unit'            => $unit,
                    ':size'            => $size,
                    ':position'        => $globalIngPosition++,
                    ':raw_input'       => $raw,
                    ':is_soft'         => $isSoft,
                ]);
 
                $matchedOn = trim(preg_replace('/[,(].*$/u', '', $name)) ?: $name;
                if ($ingredientId && $match['name'] && normalizeName($match['name']) !== normalizeName($matchedOn)) {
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
}