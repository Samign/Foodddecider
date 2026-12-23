<?php
require_once __DIR__ . '/../../includes/json_response.php';   // JSON content type (see the file)
// Shared by shopping_lists.php and shopping_items.php
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/db.php';

header('Content-Type: application/json');

function respond(array $data, int $status = 200) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function bindAll(PDOStatement $stmt, array $values): void {
    foreach ($values as $name => $value) {
        $stmt->bindValue(":$name", $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    }
}

/** The logged-in user's id (a UUID), or a 401. */
function requireUser() {
    $userId = $_SESSION['user_id'] ?? null;
    if (!$userId) respond(['error' => 'Not logged in'], 401);
    return $userId;
}

/**
 * A user can use a list if they own it, or if it is shared with a group they are in.
 * Every list and item call goes through this, including polling.
 * Returns whether they may also change it: the owner always, a group member only with edit rights
 * in a group the list is shared with (group_members.edit_rights, set when they were invited).
 */
function requireListAccess(PDO $db, $userId, int $listId): bool {
    $stmt = $db->prepare("
        SELECT (l.user_id = :user) AS is_owner,
               COALESCE(BOOL_OR(gm.edit_rights), false) AS group_edit,
               COUNT(gm.member_id) AS via_groups
        FROM shopping_lists l
        LEFT JOIN shopping_list_groups sg ON sg.list_id = l.id
        LEFT JOIN group_members gm ON gm.group_id = sg.group_id AND gm.member_id = :user
        WHERE l.id = :list
        GROUP BY l.id, l.user_id
    ");
    bindAll($stmt, ['list' => $listId, 'user' => $userId]);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (!$row['is_owner'] && (int)$row['via_groups'] === 0)) respond(['error' => 'Forbidden'], 403);
    return (bool)$row['is_owner'] || (bool)$row['group_edit'];
}
