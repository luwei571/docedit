<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    redirect('index.php');
}
$docId = (int)($_POST['doc'] ?? 0);
$versionId = (int)($_POST['version'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc || !doc_can_manage($doc['role'])) {
    http_response_code(403);
    echo '只有文档所有者可以命名版本。';
    exit;
}
$name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60, 'UTF-8');
db()->prepare('UPDATE doc_versions SET name = ? WHERE id = ? AND doc_id = ?')
    ->execute([$name !== '' ? $name : null, $versionId, $docId]);
redirect('history.php?doc=' . $docId . '&renamed=1&version=' . $versionId);
