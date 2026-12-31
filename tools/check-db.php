<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../lib/db.php';

$pdo = db();
echo 'db=' . DB_NAME . ' user=' . DB_USER . PHP_EOL;
echo 'tables=' . $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn() . PHP_EOL;
echo 'visibility=' . $pdo->query("SHOW COLUMNS FROM doc_comments LIKE 'visibility'")->rowCount() . PHP_EOL;
foreach ($pdo->query('SELECT id, doc_id, visibility, user_id, guest_name FROM doc_comments ORDER BY id') as $row) {
    echo json_encode($row, JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
