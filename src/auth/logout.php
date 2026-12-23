<?php
require_once __DIR__ . '/../includes/session.php';   // also refuses POSTs from other sites

// POST only: a plain link (GET) could be triggered by any other site to log people out
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the Log out button.');
}

$_SESSION = [];
session_destroy();

header('Location: /index.php');
exit;
