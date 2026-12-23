<?php
require_once __DIR__ . '/../../includes/json_response.php';   // JSON content type (see the file)
require_once __DIR__ . '/../../includes/require_login.php';   // members of a group are private: logged in only
require_once __DIR__ . '/../../includes/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$groupId = filter_var($_GET['group_id'] ?? null, FILTER_VALIDATE_INT);
if (!$groupId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Valid group_id is required.']);
    exit;
}

try {
    $db = db();

    // Only people in the group may see who else is in it. Same answer for "no such group"
    // and "not your group", so group ids can't be probed.
    $stmt = $db->prepare("SELECT 1 FROM group_members WHERE group_id = :group_id AND member_id = :user_id");
    $stmt->execute([':group_id' => $groupId, ':user_id' => $_SESSION['user_id']]);
    if (!$stmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Group not found.']);
        exit;
    }

    $stmt = $db->prepare("
        SELECT u.username, u.image_base, gm.edit_rights
        FROM group_members gm
        JOIN users u ON u.id = gm.member_id
        WHERE gm.group_id = :group_id
        ORDER BY u.username
    ");
    $stmt->execute([':group_id' => $groupId]);
    echo json_encode(['success' => true, 'members' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
} catch (Throwable $e) {
    error_log('group_members: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not load the group members.']);
}
