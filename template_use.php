<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    redirect('templates.php');
}

$id = (int)($_POST['id'] ?? 0);
$stmt = db()->prepare(
    'SELECT id, user_id, name, content, content_json, doc_format
     FROM templates WHERE id = ? AND (user_id IS NULL OR user_id = ? OR is_public = 1)'
);
$stmt->execute([$id, $user['id']]);
$tpl = $stmt->fetch();
if (!$tpl) {
    redirect('templates.php');
}

$title = mb_substr((string)$tpl['name'], 0, TITLE_MAX, 'UTF-8');
$content = sanitize_html((string)$tpl['content']);
$json = null;
$format = 'html';
if (($tpl['doc_format'] ?? '') === 'json' && !empty($tpl['content_json'])) {
    $decoded = json_decode($tpl['content_json'], true);
    if (is_array($decoded) && isset($decoded['type'])) {
        $json = $tpl['content_json'];
        $format = 'json';
    }
}

$pdo = db();
$pdo->prepare(
    'INSERT INTO documents (user_id, title, content, content_json, doc_format, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, NOW(), NOW())'
)->execute([$user['id'], $title, $content, $json, $format]);

redirect('editor.php?id=' . (int)$pdo->lastInsertId());
