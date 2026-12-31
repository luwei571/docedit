<?php
/**
 * 轻量数据库限流：固定窗口计数，适合本机/小团队部署。
 * 不依赖缓存服务，失败时放行并写 error_log，避免把正常请求挡死。
 */

require_once __DIR__ . '/db.php';

/**
 * @return array{allowed:bool,hits:int,limit:int,remaining:int,retry_after:int}
 */
function rate_limit_hit(string $key, int $limit, int $windowSeconds): array
{
    $limit = max(1, $limit);
    $windowSeconds = max(1, $windowSeconds);
    $bucket = hash('sha256', $key);
    $pdo = db();
    $result = [
        'allowed' => true,
        'hits' => 0,
        'limit' => $limit,
        'remaining' => $limit,
        'retry_after' => 0,
    ];

    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE rate_key = ? FOR UPDATE');
        $st->execute([$bucket]);
        $row = $st->fetch();

        if (!$row) {
            $pdo->prepare(
                'INSERT INTO rate_limits (rate_key, window_start, hits, updated_at)
                 VALUES (?, NOW(), 1, NOW())'
            )->execute([$bucket]);
            $hits = 1;
        } else {
            $elapsed = time() - (int)strtotime((string)$row['window_start']);
            if ($elapsed >= $windowSeconds) {
                $pdo->prepare(
                    'UPDATE rate_limits SET window_start = NOW(), hits = 1, updated_at = NOW() WHERE rate_key = ?'
                )->execute([$bucket]);
                $hits = 1;
            } elseif ((int)$row['hits'] >= $limit) {
                $pdo->commit();
                return [
                    'allowed' => false,
                    'hits' => (int)$row['hits'],
                    'limit' => $limit,
                    'remaining' => 0,
                    'retry_after' => max(1, $windowSeconds - $elapsed),
                ];
            } else {
                $hits = (int)$row['hits'] + 1;
                $pdo->prepare(
                    'UPDATE rate_limits SET hits = ?, updated_at = NOW() WHERE rate_key = ?'
                )->execute([$hits, $bucket]);
            }
        }

        $pdo->commit();
        $result['hits'] = $hits;
        $result['remaining'] = max(0, $limit - $hits);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('rate_limit_hit failed: ' . $e->getMessage());
    }

    return $result;
}

/**
 * 成功后清掉对应计数，避免正常用户被自己之前的失败拖住。
 */
function rate_limit_clear(string $key): void
{
    try {
        db()->prepare('DELETE FROM rate_limits WHERE rate_key = ?')->execute([hash('sha256', $key)]);
    } catch (Throwable $e) {
        error_log('rate_limit_clear failed: ' . $e->getMessage());
    }
}
