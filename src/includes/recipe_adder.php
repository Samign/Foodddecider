<?php 
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/helpers/recipe_helper.php';

function addRecipe($recipeData) {
    
    $db = db();
    ensureBookColumns($db);

    $db->beginTransaction();

    try {

        $stmt = $db->prepare("
            INSERT INTO recipes 
            (title, owner_id, description, link, is_public, course_types, prep_time_minutes, cook_time_minutes, image_base, servings, source_id, forked_from_recipe_id, original_author, imported_at, book_title, book_page) 
            values(:title, :owner_id, :description, :link, :is_public, :course_types, :prep_time, :cook_time, :image_base, :servings, :source_id, :forked_from_recipe_id, :original_author, :imported_at, :book_title, :book_page)
            RETURNING id
        ");

        $source_id = findOrCreateSource($db, $recipeData['link'] ?? null, $recipeData['source_name'] ?? null);

        // A fork keeps the credit of the recipe it was copied from
        $originalAuthor = $recipeData['original_author'] ?? null;
        if ($originalAuthor === null && empty($recipeData['book_title']) && !empty($recipeData['forked_from_recipe_id'])) {
            $parent = $db->prepare("SELECT original_author, link FROM recipes WHERE id = :id");
            $parent->execute([':id' => $recipeData['forked_from_recipe_id']]);
            $p = $parent->fetch(PDO::FETCH_ASSOC);
            if ($p && $p['original_author'] && ($p['link'] ?? '') === ($recipeData['link'] ?? '')) {
                $originalAuthor = $p['original_author'];
            }
        }

        $stmt->execute([
            ':title' => mb_substr(trim((string)($recipeData['name'] ?? '')), 0, RECIPE_LIMITS['title']) ?: 'Untitled Recipe',
            ':owner_id' => $_SESSION['user_id'],
            ':description' => isset($recipeData['description']) ? mb_substr((string)$recipeData['description'], 0, RECIPE_LIMITS['description']) : null,
            ':link' => isset($recipeData['link']) ? mb_substr((string)$recipeData['link'], 0, RECIPE_LIMITS['link']) : null,
            ':is_public' => $recipeData['public'] ?? '0',
            ':course_types' => $recipeData['course'] ?? '4',
            ':prep_time' => $recipeData['prep'] ?? null,
            ':cook_time' => $recipeData['cook'] ?? null,
            ':image_base' => $recipeData['picture'] ?? null,
            ':source_id' => $source_id,
            ':servings' => $recipeData['servings'] ?? null,
            ':forked_from_recipe_id' => $recipeData['forked_from_recipe_id'] ?? null,
            ':original_author' => $originalAuthor !== null ? mb_substr(trim($originalAuthor), 0, 255) : null,
            ':imported_at' => !empty($recipeData['imported']) ? date('c') : null,
            ':book_title' => $recipeData['book_title'] ?? null,
            ':book_page' => $recipeData['book_page'] ?? null,
        ]);

        $recipeId = $stmt->fetchColumn();

        // A fork: count it on the original (shown as "Forked N times")
        if (!empty($recipeData['forked_from_recipe_id'])) {
            $db->prepare("UPDATE recipes SET fork_count = fork_count + 1 WHERE id = :id")
               ->execute([':id' => $recipeData['forked_from_recipe_id']]);
        }

        if (!empty($recipeData['tags'])) {
            saveTags($db, $recipeId, $recipeData['tags']);
        }

        if (!empty($recipeData['step_sections'])) {
            saveStepSections($db, $recipeId, $recipeData['step_sections']);
        }
        
        if (!empty($recipeData['ingredient_sections'])) {
            saveIngredientSections($db, $recipeId, $recipeData['ingredient_sections'], !empty($recipeData['imported']));
        }

        $db->commit();

        return $recipeId;

    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        // The details go to the log only: the exception text holds SQL, file paths and the stack trace
        error_log('addRecipe: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'The recipe could not be saved. Check the fields and try again.']);
        return null;
    }

}