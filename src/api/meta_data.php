<?php
require_once __DIR__ . '/../includes/json_response.php';   // JSON content type (see the file)
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/session.php';

header('Content-type: application/json');

$userId = $_SESSION['user_id'] ?? null;

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare("
    SELECT json_build_object(
        'courseTypes',
         (SELECT json_agg(ct order by ct.display_order)
          FROM course_types ct)
    ) AS form_metadata
    ");

    // SELECT json_build_object(
    //     'courseTypes',
    //      (SELECT json_agg(ct order by ct.display_order)
    //       FROM course_types ct),
    //     'attributes',
    //      (SELECT json_agg(a order by a.display_order)
    //       FROM attributes a)
    // ) AS form_metadata
    // ");

    $stmt->execute();

    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    echo json_encode(json_decode($row['form_metadata']));
    exit;
}

// Tags are created when a recipe is saved (saveTags() in includes/helpers/recipe_helper.php).
// The POST that used to be here let anyone, logged in or not, add tags directly.
http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
