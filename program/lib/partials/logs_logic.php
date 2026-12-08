<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../schema.php';

if (!fm_installed()) fm_redirect('install.php');
fm_require_login();
$db = fm_db();
fm_ensure_pending_table($db);

$accounts = $db->query('SELECT id, name FROM accounts ORDER BY id ASC')->fetchAll();
$filterAccount = isset($_GET['account']) ? (int)$_GET['account'] : 0;
$filterStatus = in_array($_GET['status'] ?? '', ['pending', 'keep', 'drop'], true) ? $_GET['status'] : '';

$filterQ = trim((string)($_GET['q'] ?? ''));
$where = [];
$args = [];
if ($filterAccount > 0) { $where[] = 'p.account_id = ?'; $args[] = $filterAccount; }
if ($filterStatus !== '') { $where[] = 'p.status = ?'; $args[] = $filterStatus; }
if ($filterQ !== '') {
    $terms = preg_split('/[\s\x{3000}]+/u', $filterQ, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($terms as $t) {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $t) . '%';
        $where[] = "(p.subject LIKE ? OR p.from_addr LIKE ? OR IFNULL(p.judge_reason, '') LIKE ?)";
        array_push($args, $like, $like, $like);
    }
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$ppRaw = (int)($_GET['pp'] ?? 20);
$perPage = in_array($ppRaw, [20, 50, 100], true) ? $ppRaw : 20;
$stc = $db->prepare('SELECT COUNT(*) FROM pending_mails p' . $whereSql);
$stc->execute($args);
$totalRows = (int)$stc->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min(max(1, (int)($_GET['p'] ?? 1)), $totalPages);
$offset = ($page - 1) * $perPage;

$sql = 'SELECT p.*, a.name AS account_name FROM pending_mails p JOIN accounts a ON a.id = p.account_id'
     . $whereSql . ' ORDER BY p.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;
$st = $db->prepare($sql);
$st->execute($args);
$logs = $st->fetchAll();

$fmSelfForPager = $fmSelf ?? 'logs.php';
$fmSepForPager = str_contains($fmSelfForPager, '?') ? '&' : '?';
$pageUrl = static function (int $n) use ($fmSelfForPager, $fmSepForPager, $filterAccount, $filterStatus, $perPage, $filterQ): string {
    $q = ['p' => $n, 'pp' => $perPage];
    if ($filterAccount > 0) $q['account'] = $filterAccount;
    if ($filterStatus !== '') $q['status'] = $filterStatus;
    if ($filterQ !== '') $q['q'] = $filterQ;
    return $fmSelfForPager . $fmSepForPager . http_build_query($q);
};

$badge = static function (string $s): string {
    return match ($s) {
        'forwarded' => '<span class="badge keep">' . h(fm_t('要')) . '</span>', // 旧・転送済の記録は「要」として表示
        'keep' => '<span class="badge keep">' . h(fm_t('要')) . '</span>',
        'drop' => '<span class="badge drop">' . h(fm_t('不要')) . '</span>',
        default => '<span class="badge off">' . h(fm_t('未判定')) . '</span>',
    };
};
