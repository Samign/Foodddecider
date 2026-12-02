<?php
/**
 * Weekly plan API (assets/plan.js, and "Plan" in the recipe view).
 *
 * GET  ?start=YYYY-MM-DD        the week containing that date (Monday to Sunday), items with
 *                               per-serving nutrition, and the person's daily goals
 * GET  ?picker=1&q=text         recipes they can add: their own and saved first, then public ones
 * POST {action: 'add',    recipe_id, plan_date, servings?}
 *      {action: 'update', id, servings?, cooked?, plan_date?}
 *      {action: 'remove', id}
 *      {action: 'goals',  kcal?, protein?, fiber?}          (null clears a goal)
 *      {action: 'copy_week', from_start, to_start}          repeat a week's plan
 */
require_once __DIR__ . '/../../includes/json_response.php';
require_once __DIR__ . '/../../includes/require_login.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/nutrition.php';

$db = db();
$userId = $_SESSION['user_id'];

function fail(string $message, int $status = 400): never {
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

function validDate($value): ?string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$value);
    return $d && $d->format('Y-m-d') === $value ? $value : null;
}

function mondayOf(string $date): DateTimeImmutable {
    $d = new DateTimeImmutable($date);
    return $d->modify('-' . ((int)$d->format('N') - 1) . ' days');
}

/** Items (with recipe info and nutrition) for a user between two dates. */
function planItems(PDO $db, $userId, string $from, string $to, ?int $onlyId = null): array {
    $stmt = $db->prepare("
        SELECT mp.id, mp.recipe_id, mp.plan_date, mp.servings::float AS servings, mp.cooked, mp.position,
               r.title, r.image_base, r.course_types, r.total_time_minutes
        FROM meal_plan mp
        JOIN recipes r ON r.id = mp.recipe_id
        WHERE mp.user_id = :user AND mp.plan_date BETWEEN :from AND :to
          AND (:only::int IS NULL OR mp.id = :only::int)
          AND (r.is_public = '1' OR r.owner_id = :user)        -- a recipe made private later drops out
        ORDER BY mp.plan_date, mp.position, mp.id
    ");
    $stmt->execute([':user' => $userId, ':from' => $from, ':to' => $to, ':only' => $onlyId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $nutrition = recipeNutrition(array_column($items, 'recipe_id'));
    foreach ($items as &$item) {
        $item['id'] = (int)$item['id'];
        $item['recipe_id'] = (int)$item['recipe_id'];
        $item['cooked'] = (bool)$item['cooked'];
        $item['nutrition'] = $nutrition[$item['recipe_id']] ?? null;   // per serving
    }
    return $items;
}

function goals(PDO $db, $userId): array {
    $stmt = $db->prepare("SELECT kcal, protein, fiber FROM meal_plan_goals WHERE user_id = :user");
    $stmt->execute([':user' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['kcal' => null, 'protein' => null, 'fiber' => null];
    return array_map(fn($v) => $v === null ? null : (int)$v, $row);
}

function canSeeRecipe(PDO $db, $userId, int $recipeId): bool {
    $stmt = $db->prepare("SELECT 1 FROM recipes WHERE id = :id AND (is_public = '1' OR owner_id = :user)");
    $stmt->execute([':id' => $recipeId, ':user' => $userId]);
    return (bool)$stmt->fetchColumn();
}

function servingsValue($value): ?float {
    if ($value === null || $value === '') return null;
    $n = round((float)$value * 2) / 2;          // whole and half servings
    return ($n > 0 && $n <= 50) ? $n : null;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['picker'])) {
            $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60));
            $stmt = $db->prepare("
                SELECT r.id, r.title, r.image_base, r.course_types, r.total_time_minutes,
                       (r.owner_id = :user) AS is_mine,
                       EXISTS (SELECT 1 FROM saved_recipes s WHERE s.recipe_id = r.id AND s.user_id = :user) AS is_saved
                FROM recipes r
                WHERE (r.is_public = '1' OR r.owner_id = :user)
                  AND (:q = '' OR r.title ILIKE '%' || :q || '%')
                ORDER BY (r.owner_id = :user OR EXISTS (SELECT 1 FROM saved_recipes s WHERE s.recipe_id = r.id AND s.user_id = :user)) DESC,
                         r.title
                LIMIT 40
            ");
            $stmt->execute([':user' => $userId, ':q' => addcslashes($q, '%_\\')]);
            $recipes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $nutrition = recipeNutrition(array_column($recipes, 'id'));
            foreach ($recipes as &$r) {
                $r['id'] = (int)$r['id'];
                $r['nutrition'] = $nutrition[$r['id']] ?? null;
            }
            echo json_encode(['success' => true, 'recipes' => $recipes]);
            exit;
        }

        $start = mondayOf(validDate($_GET['start'] ?? '') ?? date('Y-m-d'));
        $end = $start->modify('+6 days');
        echo json_encode([
            'success'    => true,
            'week_start' => $start->format('Y-m-d'),
            'week_end'   => $end->format('Y-m-d'),
            'items'      => planItems($db, $userId, $start->format('Y-m-d'), $end->format('Y-m-d')),
            'goals'      => goals($db, $userId),
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed', 405);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) fail('Invalid request');

    switch ($in['action'] ?? '') {
        case 'add': {
            $recipeId = (int)($in['recipe_id'] ?? 0);
            $date = validDate($in['plan_date'] ?? null) ?? fail('Pick a day');
            $servings = servingsValue($in['servings'] ?? 1) ?? fail('Servings must be between 0.5 and 50');
            if (!canSeeRecipe($db, $userId, $recipeId)) fail('That recipe isn’t available', 404);

            $stmt = $db->prepare("
                INSERT INTO meal_plan (user_id, recipe_id, plan_date, servings, position)
                VALUES (:user, :recipe, :date, :servings,
                        COALESCE((SELECT MAX(position) + 1 FROM meal_plan WHERE user_id = :user AND plan_date = :date), 0))
                RETURNING id
            ");
            $stmt->execute([':user' => $userId, ':recipe' => $recipeId, ':date' => $date, ':servings' => $servings]);
            $id = (int)$stmt->fetchColumn();
            echo json_encode(['success' => true, 'item' => planItems($db, $userId, $date, $date, $id)[0] ?? null]);
            exit;
        }

        case 'update': {
            $id = (int)($in['id'] ?? 0);
            $sets = [];
            $params = [':id' => $id, ':user' => $userId];
            if (array_key_exists('servings', $in)) {
                $params[':servings'] = servingsValue($in['servings']) ?? fail('Servings must be between 0.5 and 50');
                $sets[] = 'servings = :servings';
            }
            if (array_key_exists('cooked', $in)) {
                $params[':cooked'] = $in['cooked'] ? 'true' : 'false';
                $sets[] = 'cooked = :cooked';
            }
            if (array_key_exists('plan_date', $in)) {
                $params[':date'] = validDate($in['plan_date']) ?? fail('Pick a day');
                $sets[] = 'plan_date = :date';
            }
            if (!$sets) fail('Nothing to change');

            $stmt = $db->prepare('UPDATE meal_plan SET ' . implode(', ', $sets) . ' WHERE id = :id AND user_id = :user');
            $stmt->execute($params);
            if (!$stmt->rowCount()) fail('That plan entry no longer exists', 404);
            echo json_encode(['success' => true]);
            exit;
        }

        case 'remove': {
            $stmt = $db->prepare('DELETE FROM meal_plan WHERE id = :id AND user_id = :user');
            $stmt->execute([':id' => (int)($in['id'] ?? 0), ':user' => $userId]);
            echo json_encode(['success' => true]);
            exit;
        }

        case 'goals': {
            $goal = function ($key, $max) use ($in) {
                $v = $in[$key] ?? null;
                if ($v === null || $v === '') return null;
                if (!is_numeric($v) || $v < 0 || $v > $max) fail("That {$key} goal doesn’t look right");
                return (int)round($v);
            };
            $values = ['kcal' => $goal('kcal', 20000), 'protein' => $goal('protein', 1000), 'fiber' => $goal('fiber', 500)];
            $db->prepare("
                INSERT INTO meal_plan_goals (user_id, kcal, protein, fiber, updated_at)
                VALUES (:user, :kcal, :protein, :fiber, NOW())
                ON CONFLICT (user_id) DO UPDATE SET kcal = EXCLUDED.kcal, protein = EXCLUDED.protein,
                                                    fiber = EXCLUDED.fiber, updated_at = NOW()
            ")->execute([':user' => $userId, ':kcal' => $values['kcal'], ':protein' => $values['protein'], ':fiber' => $values['fiber']]);
            echo json_encode(['success' => true, 'goals' => $values]);
            exit;
        }

        case 'copy_week': {
            $from = mondayOf(validDate($in['from_start'] ?? null) ?? fail('Missing week'));
            $to = mondayOf(validDate($in['to_start'] ?? null) ?? fail('Missing week'));
            $days = (int)$from->diff($to)->format('%r%a');
            if ($days === 0) fail('Pick another week');

            $stmt = $db->prepare("
                INSERT INTO meal_plan (user_id, recipe_id, plan_date, servings, position)
                SELECT user_id, recipe_id, plan_date + CAST(:days AS int), servings, position
                FROM meal_plan
                WHERE user_id = :user AND plan_date BETWEEN :from AND :from_end
            ");
            $stmt->execute([':days' => $days, ':user' => $userId,
                            ':from' => $from->format('Y-m-d'), ':from_end' => $from->modify('+6 days')->format('Y-m-d')]);
            echo json_encode(['success' => true, 'copied' => $stmt->rowCount()]);
            exit;
        }
    }
    fail('Unknown action');
} catch (PDOException $e) {
    error_log('plan api: ' . $e->getMessage());
    if ($e->getCode() === '42P01') fail('The weekly plan isn’t set up yet: run db/init/004_meal_plan.sql', 500);
    fail('Something went wrong with the plan. Try again.', 500);
}
