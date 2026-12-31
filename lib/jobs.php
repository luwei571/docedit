<?php
/**
 * 低配版文档任务队列：目前只承载 mPDF 渲染。
 * Web 请求只入队，tools/worker.php 在 systemd 下常驻消费。
 */

require_once __DIR__ . '/db.php';

function doc_job_add_pdf(int $docId, int $userId): int
{
    return doc_job_add_kind($docId, $userId, 'pdf');
}

/** 交付包队列；同一文档同一用户只保留一个未完成任务。 */
function doc_job_add_bundle(int $docId, int $userId): int
{
    return doc_job_add_kind($docId, $userId, 'bundle');
}

function doc_job_add_kind(int $docId, int $userId, string $kind): int
{
    if ($docId <= 0 || $userId <= 0) {
        return 0;
    }
    $stmt = db()->prepare(
        "SELECT id FROM doc_jobs
         WHERE doc_id = ? AND user_id = ? AND kind = ?
           AND status IN ('queued','running')
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$docId, $userId, $kind]);
    $existing = (int)$stmt->fetchColumn();
    if ($existing > 0) {
        return $existing;
    }
    $pdo = db();
    $pdo->prepare(
        "INSERT INTO doc_jobs (doc_id, user_id, kind, status, attempts, created_at)
         VALUES (?, ?, ?, 'queued', 0, NOW())"
    )->execute([$docId, $userId, $kind]);
    return (int)$pdo->lastInsertId();
}

/**
 * worker 重启时把长时间停在 running 的任务放回队列。
 * 2C4G 上 worker 可能被 OOM kill；如果不回收，任务会永远显示「mPDF 正在排版」。
 */
function doc_job_reset_stale(int $minutes = 15): int
{
    $minutes = max(1, min(120, $minutes));
    $cutoff = date('Y-m-d H:i:s', time() - $minutes * 60);
    $stmt = db()->prepare(
        "UPDATE doc_jobs
         SET status = 'queued', error = 'worker 曾中断，任务已重新排队', started_at = NULL
         WHERE status = 'running' AND started_at < ?"
    );
    $stmt->execute([$cutoff]);
    return $stmt->rowCount();
}

/** 取一条待处理任务并标记 running；没有任务返回 null。 */
function doc_job_claim(): ?array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->query(
            "SELECT * FROM doc_jobs WHERE status = 'queued'
             ORDER BY id ASC LIMIT 1 FOR UPDATE /* SKIP LOCKED dropped for MySQL 5.7 */"
        );
        $job = $stmt->fetch();
        if (!$job) {
            $pdo->commit();
            return null;
        }
        $pdo->prepare(
            "UPDATE doc_jobs SET status = 'running', attempts = attempts + 1, started_at = NOW()
             WHERE id = ?"
        )->execute([(int)$job['id']]);
        $pdo->commit();
        $job['status'] = 'running';
        return $job;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function doc_job_finish(int $jobId, bool $ok, string $error = '', string $resultPath = ''): void
{
    db()->prepare(
        "UPDATE doc_jobs
         SET status = ?, error = ?, result_path = ?, finished_at = NOW()
         WHERE id = ?"
    )->execute([
        $ok ? 'done' : 'failed',
        $ok ? null : mb_substr($error, 0, 500, 'UTF-8'),
        $resultPath !== '' ? $resultPath : null,
        $jobId,
    ]);
}

/** 只允许任务所属账号读取；管理员也不应看到别人的 PDF 队列结果。 */
function doc_job_get_for_user(int $jobId, int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM doc_jobs WHERE id = ? AND user_id = ?'
    );
    $stmt->execute([$jobId, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function doc_job_cleanup_file(array $job): void
{
    $path = (string)($job['result_path'] ?? '');
    if ($path === '') {
        return;
    }
    $root = realpath(DATA_DIR . '/tmp/pdf');
    $real = realpath($path);
    if ($root !== false && $real !== false && strpos($real, $root . DIRECTORY_SEPARATOR) === 0 && is_file($real)) {
        @unlink($real);
    }
}
