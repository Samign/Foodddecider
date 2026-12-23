<?php
require_once __DIR__ . '/../../includes/json_response.php';   // JSON content type (see the file)
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/rate_limit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Use POST']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$recipe_id = filter_var(is_array($data) ? ($data['recipe_id'] ?? null) : null, FILTER_VALIDATE_INT);

if (!$recipe_id) {
    http_response_code(400);
    echo json_encode(['error' => 'Recipe ID is required']);
    exit;
}

$user_id = $_SESSION['user_id'] ?? null;
// Never the raw session id: anyone who read it from the database could use it to be logged in as
// this person. A hash still tells one visitor's views apart.
$session_hash = hash('sha256', session_id());

// A script making a new session for every request could pump up a recipe's views: count at most
// 60 views per address per hour
if (!rateLimitAllow('view-ip:' . clientIp(), 60, 3600)) {
    echo json_encode(['success' => true, 'counted' => false]);
    exit;
}

$db = db();
$db->beginTransaction();

try {
    // Only recipes this visitor can see (a private recipe's views can't be counted by others)
    $stmt = $db->prepare("
        INSERT INTO recipe_views (recipe_id, user_id, session_id)
        SELECT r.id, CAST(:user_id AS uuid), CAST(:session_id AS text)
        FROM recipes r
        WHERE r.id = :recipe_id AND (r.is_public = '1' OR r.owner_id = CAST(:user_id AS uuid))
        ON CONFLICT DO NOTHING
        RETURNING 1
    ");
    $stmt->execute([
        ':recipe_id' => $recipe_id,
        ':user_id' => $user_id,
        ':session_id' => $session_hash
    ]);

    $counted = (bool)$stmt->fetch();
    if ($counted) {
        $db->prepare("UPDATE recipes SET view_count = view_count + 1 WHERE id = :recipe_id")
           ->execute([':recipe_id' => $recipe_id]);
    }

    $db->commit();

    // Views say which recipes someone looked at: kept 90 days (privacy policy). Now and then,
    // forget older ones. view_count keeps the totals.
    if (random_int(1, 500) === 1) {
        $db->exec("DELETE FROM recipe_views WHERE viewed_at < now() - interval '90 days'");
    }

    echo json_encode(['success' => true, 'counted' => $counted]);   // the page adds 1 to the views it shows

} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('register_view: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not count the view']);
}
