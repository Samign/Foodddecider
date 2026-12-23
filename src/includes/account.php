<?php
/**
 * The person's rights over their own data (GDPR articles 15, 16, 17 and 20), used by /account:
 *   accountExport()   everything stored about them, as one JSON document they can download
 *   accountDelete()   remove the account and everything that belongs to it
 *   hasPassword()     whether they can log in with a password (or only with Google)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/upload_image.php';

function hasPassword(PDO $db, string $userId): bool
{
    $stmt = $db->prepare("SELECT 1 FROM auth_providers WHERE user_id = :id AND provider = 'local' AND password_hash IS NOT NULL");
    $stmt->execute([':id' => $userId]);
    return (bool)$stmt->fetchColumn();
}

function hasGoogle(PDO $db, string $userId): bool
{
    $stmt = $db->prepare("SELECT 1 FROM auth_providers WHERE user_id = :id AND provider = 'google'");
    $stmt->execute([':id' => $userId]);
    return (bool)$stmt->fetchColumn();
}

function checkPassword(PDO $db, string $userId, string $password): bool
{
    $stmt = $db->prepare("SELECT password_hash FROM auth_providers WHERE user_id = :id AND provider = 'local'");
    $stmt->execute([':id' => $userId]);
    $hash = $stmt->fetchColumn();
    return $hash && (password_verify($password, $hash) || password_verify(trim($password), $hash));
}

/** Rows of a query as arrays (small helper for the export). */
function rows(PDO $db, string $sql, array $params): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Everything FoodDecider stores about one person, in a form they can read and take elsewhere. */
function accountExport(PDO $db, string $userId): array
{
    $p = [':id' => $userId];
    $base = appUrl();

    $user = rows($db, "SELECT id, username, email, bio, image_base, created_at FROM users WHERE id = :id", $p)[0] ?? null;
    if (!$user) return [];
    $user['profile_picture'] = $user['image_base'] ? "$base/uploads/profile_pictures/{$user['image_base']}.webp" : null;
    unset($user['image_base']);
    $user['login_methods'] = array_column(rows($db, "SELECT provider FROM auth_providers WHERE user_id = :id ORDER BY provider", $p), 'provider');

    $recipes = rows($db, "
        SELECT r.id, r.title, r.description, r.link, r.is_public, ct.name AS course,
               r.prep_time_minutes, r.cook_time_minutes, r.servings, r.original_author,
               r.created_at, r.edited_at, r.imported_at, r.view_count, r.fork_count, r.image_base,
               r.forked_from_recipe_id
        FROM recipes r LEFT JOIN course_types ct ON ct.id = r.course_types
        WHERE r.owner_id = :id ORDER BY r.created_at", $p);
    foreach ($recipes as &$r) {
        $rid = [':r' => $r['id']];
        $r['photo'] = $r['image_base'] ? "$base/uploads/recipe_pictures/{$r['image_base']}.webp" : null;
        unset($r['image_base']);
        $r['url'] = "$base/recipe/{$r['id']}";
        $r['ingredients'] = rows($db, "
            SELECT s.title AS section, ri.raw_input AS line, ri.ingredient_name AS name, ri.amount, ri.unit
            FROM recipe_ingredients ri LEFT JOIN ingredient_sections s ON s.id = ri.section_id
            WHERE ri.recipe_id = :r ORDER BY ri.position NULLS LAST, ri.id", $rid);
        $r['steps'] = rows($db, "
            SELECT s.title AS section, rs.step_number, rs.content
            FROM recipe_steps rs LEFT JOIN step_sections s ON s.id = rs.section_id
            WHERE rs.recipe_id = :r ORDER BY rs.step_number", $rid);
        $r['tags'] = array_column(rows($db, "
            SELECT t.name FROM recipe_tags rt JOIN tags t ON t.id = rt.tag_id WHERE rt.recipe_id = :r ORDER BY t.name", $rid), 'name');
    }
    unset($r);

    $lists = rows($db, "SELECT id, list_name, created_at FROM shopping_lists WHERE user_id = :id ORDER BY created_at", $p);
    foreach ($lists as &$l) {
        $l['items'] = rows($db, "SELECT name, checked_at FROM shopping_items WHERE list_id = :l ORDER BY position, id", [':l' => $l['id']]);
        $l['shared_with_groups'] = array_column(rows($db, "
            SELECT g.group_name FROM shopping_list_groups sg JOIN groups g ON g.id = sg.group_id WHERE sg.list_id = :l", [':l' => $l['id']]), 'group_name');
    }
    unset($l);

    return [
        'exported_at' => date('c'),
        'about' => "Everything FoodDecider stores about you. $base/privacy says what each part is for.",
        'account' => $user,
        'recipes' => $recipes,
        'saved_recipes' => rows($db, "
            SELECT r.id, r.title, u.username AS owner FROM saved_recipes s
            JOIN recipes r ON r.id = s.recipe_id LEFT JOIN users u ON u.id = r.owner_id
            WHERE s.user_id = :id ORDER BY r.title", $p),
        'following' => array_column(rows($db, "
            SELECT u.username FROM followers f JOIN users u ON u.id = f.followed_id WHERE f.follower_id = :id ORDER BY u.username", $p), 'username'),
        'followers' => array_column(rows($db, "
            SELECT u.username FROM followers f JOIN users u ON u.id = f.follower_id WHERE f.followed_id = :id ORDER BY u.username", $p), 'username'),
        'groups' => rows($db, "
            SELECT g.group_name, (g.owner_id = :id) AS you_own_it, gm.edit_rights AS you_can_edit_shared_lists
            FROM group_members gm JOIN groups g ON g.id = gm.group_id WHERE gm.member_id = :id ORDER BY g.group_name", $p),
        'group_invitations' => rows($db, "
            SELECT g.group_name, u.username AS invited_by, gi.status, gi.created_at
            FROM group_invitations gi JOIN groups g ON g.id = gi.group_id JOIN users u ON u.id = gi.invited_by_user_id
            WHERE gi.invited_user_id = :id ORDER BY gi.created_at", $p),
        'shopping_lists' => $lists,
        'weekly_plan' => rows($db, "
            SELECT mp.plan_date, r.title AS recipe, mp.servings, mp.cooked
            FROM meal_plan mp JOIN recipes r ON r.id = mp.recipe_id WHERE mp.user_id = :id ORDER BY mp.plan_date, mp.position", $p),
        'daily_goals' => rows($db, "SELECT kcal, protein, fiber, updated_at FROM meal_plan_goals WHERE user_id = :id", $p)[0] ?? null,
        'recipe_views_last_90_days' => rows($db, "
            SELECT rv.recipe_id, r.title, rv.viewed_at FROM recipe_views rv LEFT JOIN recipes r ON r.id = rv.recipe_id
            WHERE rv.user_id = :id ORDER BY rv.viewed_at DESC", $p),
    ];
}

/**
 * Deletes the account and everything that is only theirs: recipes (with photos), shopping lists,
 * plan, goals, follows, saves, views, logins. Groups they own pass to another member; a group with
 * nobody left is deleted. Copies others forked from their recipes stay (they belong to those people)
 * and just lose the "forked from" link.
 */
function accountDelete(PDO $db, string $userId): void
{
    $user = rows($db, "SELECT username, image_base FROM users WHERE id = :id", [':id' => $userId])[0] ?? null;
    if (!$user) return;
    $recipeImages = array_column(rows($db, "SELECT image_base FROM recipes WHERE owner_id = :id AND image_base IS NOT NULL", [':id' => $userId]), 'image_base');

    $db->beginTransaction();
    try {
        // Groups they own: hand each to the member with edit rights who joined first, else delete it
        foreach (rows($db, "SELECT id FROM groups WHERE owner_id = :id FOR UPDATE", [':id' => $userId]) as $g) {
            $next = $db->prepare("
                SELECT member_id FROM group_members
                WHERE group_id = :g AND member_id <> :id
                ORDER BY edit_rights DESC, member_id
                LIMIT 1");
            $next->execute([':g' => $g['id'], ':id' => $userId]);
            if ($heir = $next->fetchColumn()) {
                $db->prepare("UPDATE groups SET owner_id = :heir WHERE id = :g")->execute([':heir' => $heir, ':g' => $g['id']]);
                $db->prepare("UPDATE group_members SET edit_rights = TRUE WHERE group_id = :g AND member_id = :heir")
                   ->execute([':heir' => $heir, ':g' => $g['id']]);
            } else {
                $db->prepare("DELETE FROM groups WHERE id = :g")->execute([':g' => $g['id']]);
            }
        }

        // Their recipes (steps, ingredients, tags, saves and plan entries of them go with them)
        $db->prepare("DELETE FROM recipes WHERE owner_id = :id")->execute([':id' => $userId]);
        // Views would otherwise stay, with the user id emptied
        $db->prepare("DELETE FROM recipe_views WHERE user_id = :id")->execute([':id' => $userId]);
        // Logins (older databases may not have the foreign key from db/init/006_security.sql yet)
        $db->prepare("DELETE FROM auth_providers WHERE user_id = :id")->execute([':id' => $userId]);
        // The account; follows, group memberships, invitations, shopping lists, plan and goals cascade
        $db->prepare("DELETE FROM users WHERE id = :id")->execute([':id' => $userId]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    // Files last: only once the database no longer points at them
    foreach ($recipeImages as $base) deleteImageFiles('recipe', $base);
    deleteImageFiles('profile', $user['image_base']);
    $avatar = __DIR__ . '/../uploads/profile_pictures/' . basename($user['username']) . '_avatar.svg';
    if (is_file($avatar)) @unlink($avatar);
}
