<?php
/**
 * 文档访问权限、文件夹、收藏、最近访问。
 *
 * 权限口径：
 *   owner     文档作者 / 管理员：可编辑、可管理成员、可分享
 *   editor    被邀请可编辑：可改正文、可评论，不能管理成员/分享
 *   commenter 被邀请可评论：只读正文 + 可评论
 *   viewer    被邀请只读：只读正文
 *   none      无权限
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

function doc_role(array $doc, ?array $user): string
{
    if (!$user) {
        return 'none';
    }
    $uid = (int)$user['id'];
    if ((int)$doc['user_id'] === $uid || is_admin($user)) {
        return 'owner';
    }
    static $cache = [];
    $key = (int)$doc['id'] . ':' . $uid;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $stmt = db()->prepare('SELECT role FROM doc_members WHERE doc_id = ? AND user_id = ?');
    $stmt->execute([(int)$doc['id'], $uid]);
    $role = (string)($stmt->fetchColumn() ?: 'none');
    if (!in_array($role, ['viewer', 'commenter', 'editor'], true)) {
        $role = 'none';
    }
    // 文档没有显式成员时，继承所在文件夹的角色。
    if ($role === 'none' && (int)($doc['folder_id'] ?? 0) > 0) {
        $role = folder_role((int)$doc['folder_id'], $uid);
    }
    $cache[$key] = $role;
    return $role;
}

function doc_role_label(string $role): string
{
    switch ($role) {
        case 'owner':     return '所有者';
        case 'editor':    return '可编辑';
        case 'commenter': return '可评论';
        case 'viewer':    return '只读';
        default:          return '无权限';
    }
}

function doc_can_edit(string $role): bool
{
    return in_array($role, ['owner', 'editor'], true);
}

function doc_can_comment(string $role): bool
{
    return in_array($role, ['owner', 'editor', 'commenter'], true);
}

function doc_can_manage(string $role): bool
{
    return $role === 'owner';
}

/** 给界面用的一句话权限说明，避免各页面各写一套 */
function doc_role_summary(string $role): string
{
    switch ($role) {
        case 'owner':     return '你是所有者：可编辑正文、管理成员、创建分享链接';
        case 'editor':    return '你是编辑者：可修改正文和评论，不能管理成员或分享';
        case 'commenter': return '你是评论者：正文只读，可以发表评论';
        case 'viewer':    return '你是只读成员：只能阅读正文';
        default:          return '没有访问权限';
    }
}

/**
 * 读取当前账号可见的文档（含作者名、我的角色、收藏状态）。
 */
function doc_get_for_user(int $docId, array $user): ?array
{
    $stmt = db()->prepare(
        'SELECT d.*, u.username AS owner_name,
                (SELECT COUNT(*) FROM favorites f WHERE f.doc_id = d.id AND f.user_id = ?) AS is_fav
         FROM documents d JOIN users u ON u.id = d.user_id
         WHERE d.id = ? AND d.deleted_at IS NULL'
    );
    $stmt->execute([(int)$user['id'], $docId]);
    $doc = $stmt->fetch();
    if (!$doc) {
        return null;
    }
    $doc['role'] = doc_role($doc, $user);
    $doc['role_label'] = doc_role_label($doc['role']);
    $doc['is_fav'] = (int)($doc['is_fav'] ?? 0) > 0;
    return $doc['role'] === 'none' ? null : $doc;
}

/** 记录“最近打开”，同一用户同一篇只留一行 */
function doc_touch_visit(int $docId, int $userId): void
{
    if ($docId <= 0 || $userId <= 0) {
        return;
    }
    try {
        db()->prepare(
            'INSERT INTO doc_visits (user_id, doc_id, visited_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE visited_at = NOW()'
        )->execute([$userId, $docId]);
    } catch (Throwable $e) {
        // 访问记录失败不影响打开文档
    }
}

function doc_favorite_set(int $docId, int $userId, bool $on): bool
{
    if ($on) {
        db()->prepare('INSERT IGNORE INTO favorites (user_id, doc_id, created_at) VALUES (?, ?, NOW())')
            ->execute([$userId, $docId]);
        return true;
    }
    db()->prepare('DELETE FROM favorites WHERE user_id = ? AND doc_id = ?')->execute([$userId, $docId]);
    return false;
}

/**
 * 一次查询算出当前用户对全部文件夹的角色，避免逐文件夹递归查父级。
 * 规则与 folder_role 一致：自己的文件夹是 owner；显式成员角色优先；
 * 没有显式角色时向父文件夹继承。
 *
 * @return array<int,string> folder_id => owner/editor/commenter/viewer/none
 */
function folder_roles_for_user(int $userId): array
{
    static $cache = [];
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }

    $stmt = db()->prepare(
        'SELECT f.id, f.user_id, f.parent_id, fm.role AS member_role
         FROM folders f
         LEFT JOIN folder_members fm ON fm.folder_id = f.id AND fm.user_id = ?
         ORDER BY f.id'
    );
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();
    $byId = [];
    foreach ($rows as $row) {
        $byId[(int)$row['id']] = $row;
    }

    $roles = [];
    $visiting = [];
    $resolve = function (int $id) use (&$resolve, &$roles, &$visiting, $byId, $userId): string {
        if (isset($roles[$id])) {
            return $roles[$id];
        }
        if (isset($visiting[$id])) {
            return 'none'; // 环状 parent_id：停止继承，避免死循环
        }
        $visiting[$id] = true;
        $role = 'none';
        $row = $byId[$id] ?? null;
        if ($row) {
            if ((int)$row['user_id'] === $userId) {
                $role = 'owner';
            } elseif (in_array((string)($row['member_role'] ?? ''), ['viewer', 'commenter', 'editor'], true)) {
                $role = (string)$row['member_role'];
            } elseif ((int)($row['parent_id'] ?? 0) > 0) {
                $role = $resolve((int)$row['parent_id']);
            }
        }
        unset($visiting[$id]);
        $roles[$id] = $role;
        return $role;
    };

    foreach (array_keys($byId) as $id) {
        $resolve((int)$id);
    }
    $cache[$userId] = $roles;
    return $roles;
}

/** 文件夹角色：文件夹创建者是 owner；成员角色向子文件夹继承；显式文档成员优先于文件夹继承。 */
function folder_role(int $folderId, int $userId): string
{
    if ($folderId <= 0 || $userId <= 0) {
        return 'none';
    }
    $roles = folder_roles_for_user($userId);
    return $roles[$folderId] ?? 'none';
}

/** 当前账号能看到的文件夹 ID（含通过成员权限继承得到的子文件夹）。 */
function folder_accessible_ids(int $userId): array
{
    $roles = folder_roles_for_user($userId);
    $out = [];
    foreach ($roles as $id => $role) {
        if ($role !== 'none') {
            $out[] = (int)$id;
        }
    }
    return $out;
}

/** 当前账号可访问的文件夹（自己的 + 被共享的），按树形排序。 */
function folder_list_visible(int $userId): array
{
    $rows = db()->query(
        'SELECT f.id, f.user_id, f.name, f.parent_id, f.created_at, f.updated_at,
                (SELECT COUNT(*) FROM documents d WHERE d.folder_id = f.id AND d.deleted_at IS NULL) AS doc_count
         FROM folders f ORDER BY f.name ASC, f.id ASC'
    )->fetchAll();
    $visible = [];
    foreach ($rows as $row) {
        $role = folder_role((int)$row['id'], $userId);
        if ($role === 'none') {
            continue;
        }
        $row['folder_role'] = $role;
        $row['is_owner'] = $role === 'owner';
        $visible[] = $row;
    }
    return $visible;
}

/** 我的文件夹列表（只含自己创建的文件夹，用于新建/移动文档下拉） */
function folder_list(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT f.id, f.name, f.parent_id, f.created_at, f.updated_at,
                (SELECT COUNT(*) FROM documents d WHERE d.folder_id = f.id AND d.user_id = ? AND d.deleted_at IS NULL) AS doc_count
         FROM folders f WHERE f.user_id = ? ORDER BY f.name ASC, f.id ASC'
    );
    $stmt->execute([$userId, $userId]);
    return $stmt->fetchAll();
}

function folder_get(int $folderId, int $userId): ?array
{
    $stmt = db()->prepare('SELECT * FROM folders WHERE id = ? AND user_id = ?');
    $stmt->execute([$folderId, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** 文件夹成员列表 */
function folder_members_for_folder(int $folderId): array
{
    $stmt = db()->prepare(
        'SELECT fm.id, fm.user_id, fm.role, fm.created_at, u.username
         FROM folder_members fm JOIN users u ON u.id = fm.user_id
         WHERE fm.folder_id = ?
         ORDER BY FIELD(fm.role, "editor", "commenter", "viewer"), u.username'
    );
    $stmt->execute([$folderId]);
    return $stmt->fetchAll();
}

/** 设置/更新文件夹成员，返回状态；只有文件夹创建者可以调用。 */
function folder_member_set(int $folderId, int $userId, string $role, int $byUserId): array
{
    if (!in_array($role, ['viewer', 'commenter', 'editor'], true)) {
        return ['ok' => false, 'error' => '角色不正确'];
    }
    $folder = folder_get($folderId, $byUserId);
    if (!$folder) {
        return ['ok' => false, 'error' => '只有文件夹创建者可以添加成员'];
    }
    if ($userId === (int)$folder['user_id']) {
        return ['ok' => false, 'error' => '文件夹创建者本人已经是所有者'];
    }
    $stmt = db()->prepare('SELECT id, username, disabled_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $target = $stmt->fetch();
    if (!$target || !empty($target['disabled_at'])) {
        return ['ok' => false, 'error' => '账号不存在或已停用'];
    }
    db()->prepare(
        'INSERT INTO folder_members (folder_id, user_id, role, created_by, created_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE role = VALUES(role)'
    )->execute([$folderId, $userId, $role, $byUserId]);
    return ['ok' => true, 'username' => (string)$target['username']];
}

/** 当前账号能访问的文件夹（含被共享文件夹），不要求自己是创建者。 */
function folder_get_for_user(int $folderId, int $userId): ?array
{
    $stmt = db()->prepare('SELECT * FROM folders WHERE id = ?');
    $stmt->execute([$folderId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $role = folder_role($folderId, $userId);
    if ($role === 'none') {
        return null;
    }
    $row['folder_role'] = $role;
    $row['is_owner'] = $role === 'owner';
    return $row;
}

/** 把扁平文件夹列表整理成带深度的树，供左侧空间栏渲染 */
function folder_tree_rows(array $folders): array
{
    $children = [];
    foreach ($folders as $f) {
        $parent = (int)($f['parent_id'] ?? 0);
        $children[$parent][] = $f;
    }
    $out = [];
    $seen = [];
    $walk = function (int $parent, int $depth) use (&$walk, &$out, &$seen, $children): void {
        foreach ($children[$parent] ?? [] as $f) {
            $id = (int)$f['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $f['depth'] = $depth;
            $out[] = $f;
            $walk($id, $depth + 1);
        }
    };
    $walk(0, 0);
    // 老数据里 parent_id 指向不存在文件夹时，仍作为根节点显示，避免“消失”
    foreach ($folders as $f) {
        if (!isset($seen[(int)$f['id']])) {
            $f['depth'] = 0;
            $out[] = $f;
        }
    }
    return $out;
}

/** 首页/文件夹页的文档列表。mode: all / recent / favorites / shared / folder */
function docs_list(int $userId, string $mode = 'all', int $folderId = 0, string $q = '', int $page = 1, int $perPage = 0, array $filters = []): array
{
    $pdo = db();
    $page = max(1, $page);
    $perPage = $perPage > 0 ? $perPage : page_size();
    $offset = ($page - 1) * $perPage;
    $q = trim($q);
    $q = mb_substr($q, 0, 50, 'UTF-8');

    $kind = (string)($filters['kind'] ?? '');
    $status = (string)($filters['status'] ?? '');
    $tag = trim((string)($filters['tag'] ?? ''));
    $time = (int)($filters['time'] ?? 0);
    $scope = (string)($filters['scope'] ?? 'all');
    $sort = (string)($filters['sort'] ?? '');
    $onlyFav = !empty($filters['fav']);
    $validKinds = ['note', 'file', 'imported'];
    $validStatuses = ['draft', 'in_review', 'approved', 'rejected', 'archived'];
    if (!in_array($kind, $validKinds, true)) $kind = '';
    if (!in_array($status, $validStatuses, true)) $status = '';
    if (!in_array($scope, ['all', 'mine', 'shared'], true)) $scope = 'all';
    if (!in_array($sort, ['updated', 'created', 'title', 'pinned', 'relevance'], true)) $sort = '';

    // 只有真正需要文件夹继承的分支才加载文件夹权限；scope=mine / 未分类文件夹不需要。
    $needsFolderAccess = ($mode === 'recent' || $mode === 'favorites' || $mode === 'shared')
        || ($mode === 'all' && $scope !== 'mine')
        || ($mode === 'folder' && $folderId > 0);
    $folderIds = $needsFolderAccess ? folder_accessible_ids($userId) : [];
    $folderIn = $folderIds ? implode(',', array_map('intval', $folderIds)) : '';

    $baseJoin = 'JOIN users u ON u.id = d.user_id LEFT JOIN folders fl ON fl.id = d.folder_id';
    $baseWhere = ['d.deleted_at IS NULL'];
    $baseParams = [];
    $join = $baseJoin;
    $order = 'd.updated_at DESC';

    $docMemberExpr = 'EXISTS (SELECT 1 FROM doc_members dm WHERE dm.doc_id = d.id AND dm.user_id = ?)';
    $folderExpr = $folderIn !== '' ? 'd.folder_id IN (' . $folderIn . ')' : '0';

    switch ($mode) {
        case 'recent':
            $join .= ' JOIN doc_visits v ON v.doc_id = d.id AND v.user_id = ?';
            $baseParams[] = $userId;
            $baseWhere[] = '(d.user_id = ? OR ' . $docMemberExpr . ' OR ' . $folderExpr . ')';
            $baseParams[] = $userId;
            $baseParams[] = $userId;
            $order = 'v.visited_at DESC';
            break;

        case 'favorites':
            $join .= ' JOIN favorites f ON f.doc_id = d.id AND f.user_id = ?';
            $baseParams[] = $userId;
            $baseWhere[] = '(d.user_id = ? OR ' . $docMemberExpr . ' OR ' . $folderExpr . ')';
            $baseParams[] = $userId;
            $baseParams[] = $userId;
            $order = 'f.created_at DESC';
            break;

        case 'shared':
            $baseWhere[] = 'd.user_id <> ? AND (' . $docMemberExpr . ' OR ' . $folderExpr . ')';
            $baseParams[] = $userId;
            $baseParams[] = $userId;
            $order = 'd.updated_at DESC';
            break;

        case 'folder':
            $baseWhere[] = $folderId > 0 ? 'd.folder_id = ?' : 'd.folder_id IS NULL';
            if ($folderId > 0) {
                $baseParams[] = $folderId;
                $baseWhere[] = '(d.user_id = ? OR ' . $docMemberExpr . ' OR ' . $folderExpr . ')';
                $baseParams[] = $userId;
                $baseParams[] = $userId;
            } else {
                $baseWhere[] = 'd.user_id = ?';
                $baseParams[] = $userId;
            }
            $order = 'd.updated_at DESC';
            break;

        case 'all':
        default:
            if ($scope === 'mine') {
                $baseWhere[] = 'd.user_id = ?';
                $baseParams[] = $userId;
            } elseif ($scope === 'shared') {
                $baseWhere[] = 'd.user_id <> ? AND (' . $docMemberExpr . ' OR ' . $folderExpr . ')';
                $baseParams[] = $userId;
                $baseParams[] = $userId;
            } else {
                $baseWhere[] = '(d.user_id = ? OR ' . $docMemberExpr . ' OR ' . $folderExpr . ')';
                $baseParams[] = $userId;
                $baseParams[] = $userId;
            }
            $order = 'd.updated_at DESC';
            break;
    }

    if ($kind !== '') {
        $baseWhere[] = 'd.kind = ?';
        $baseParams[] = $kind;
    }
    if ($status !== '') {
        $baseWhere[] = 'd.review_status = ?';
        $baseParams[] = $status;
    }
    if ($tag !== '') {
        // tags 是逗号分隔，FIND_IN_SET 做精确标签匹配；LIKE 会让“会”命中“会议”。
        $baseWhere[] = 'FIND_IN_SET(?, d.tags)';
        $baseParams[] = $tag;
    }
    if ($time > 0) {
        $days = in_array($time, [7, 30, 90], true) ? $time : 30;
        $baseWhere[] = 'd.updated_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)';
    }
    if ($onlyFav) {
        $baseWhere[] = 'EXISTS (SELECT 1 FROM favorites fv WHERE fv.doc_id = d.id AND fv.user_id = ?)';
        $baseParams[] = $userId;
    }

    $useFulltext = $q !== '' && mb_strlen($q, 'UTF-8') >= 2;
    $attempts = $useFulltext ? [true, false] : [false];
    $result = null;

    foreach ($attempts as $ftAttempt) {
        $where = $baseWhere;
        $params = $baseParams;
        $selectScore = '';
        $scoreParams = [];
        $searchOrder = '';

        if ($q !== '') {
            if ($ftAttempt) {
                // ngram 全文索引会把长中文词拆成多个 bigram，单独用 MATCH 会召回“只命中其中两个字”的文档。
                // 这里保留 MATCH 做相关度预筛，再用整串 LIKE 做精确子串校验；0 结果时再退回纯 LIKE。
                $like = '%' . addcslashes($q, '%_\\') . '%';
                $where[] = 'MATCH(d.title, d.content) AGAINST (? IN NATURAL LANGUAGE MODE)';
                $where[] = '(d.title LIKE ? OR d.content LIKE ?)';
                $params[] = $q;
                $params[] = $like;
                $params[] = $like;
                $selectScore = ', MATCH(d.title, d.content) AGAINST (? IN NATURAL LANGUAGE MODE) AS search_score';
                $scoreParams[] = $q;
                if ($sort === '' || $sort === 'relevance') {
                    $searchOrder = 'search_score DESC';
                }
            } else {
                $like = '%' . addcslashes($q, '%_\\') . '%';
                $where[] = '(d.title LIKE ? OR d.content LIKE ?)';
                $params[] = $like;
                $params[] = $like;
            }
        }

        $sqlWhere = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM documents d $join WHERE $sqlWhere");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        if ($total === 0 && $ftAttempt) {
            continue;
        }

        $orderParts = [];
        if ($mode !== 'recent' && $mode !== 'favorites') {
            $orderParts[] = 'd.pinned_at IS NULL ASC';
            $orderParts[] = 'd.pinned_at DESC';
        }
        if ($searchOrder !== '') {
            $orderParts[] = $searchOrder;
        }
        if ($sort === 'created') {
            $orderParts[] = 'd.created_at DESC';
        } elseif ($sort === 'title') {
            $orderParts[] = 'd.title ASC';
        } elseif ($sort === 'pinned') {
            $orderParts[] = 'd.pinned_at DESC';
            $orderParts[] = 'd.updated_at DESC';
        } elseif ($sort === 'updated' || $sort === '') {
            $orderParts[] = $order;
        }
        $orderParts[] = 'd.id DESC';

        $contentExpr = $q !== '' ? 'd.content' : 'LEFT(d.content, 1000)';
        $sql = "SELECT d.id, d.user_id, d.folder_id, d.title, $contentExpr AS content, d.doc_format, d.kind, d.primary_file_id,
                       d.review_status, d.tags, d.cover_tone, d.pinned_at,
                       d.review_assignee_id, d.review_due_at, d.created_at, d.updated_at,
                       u.username AS owner_name, fl.name AS folder_name,
                       (SELECT COUNT(*) FROM favorites fx WHERE fx.doc_id = d.id AND fx.user_id = ?) AS is_fav"
            . $selectScore . "
                FROM documents d $join
                WHERE $sqlWhere
                ORDER BY " . implode(', ', $orderParts) . "
                LIMIT $perPage OFFSET $offset";
        $listParams = array_merge([$userId], $scoreParams, $params);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($listParams);
        $rows = $stmt->fetchAll();

        $result = [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int)ceil($total / $perPage)),
            'per_page' => $perPage,
            'mode' => $mode,
            'fulltext' => $ftAttempt,
        ];
        break;
    }

    return $result ?? [
        'rows' => [], 'total' => 0, 'page' => $page, 'pages' => 1,
        'per_page' => $perPage, 'mode' => $mode, 'fulltext' => false,
    ];
}

/** 客户端/接口共用的成员列表 */
function doc_members_for_doc(int $docId): array
{
    $stmt = db()->prepare(
        'SELECT m.id, m.user_id, m.role, m.created_at, u.username
         FROM doc_members m JOIN users u ON u.id = m.user_id
         WHERE m.doc_id = ? ORDER BY FIELD(m.role, "editor", "commenter", "viewer"), u.username'
    );
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

function doc_member_set(int $docId, int $memberId, string $role, int $byUserId): array
{
    if (!in_array($role, ['viewer', 'commenter', 'editor'], true)) {
        return ['ok' => false, 'error' => '角色不正确'];
    }
    $stmt = db()->prepare('SELECT id, username, disabled_at FROM users WHERE id = ?');
    $stmt->execute([$memberId]);
    $u = $stmt->fetch();
    if (!$u || !empty($u['disabled_at'])) {
        return ['ok' => false, 'error' => '账号不存在或已停用'];
    }
    db()->prepare(
        'INSERT INTO doc_members (doc_id, user_id, role, created_by, created_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE role = VALUES(role)'
    )->execute([$docId, $memberId, $role, $byUserId]);
    return ['ok' => true, 'username' => $u['username'], 'role' => $role];
}
