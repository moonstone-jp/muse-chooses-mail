<?php
// Muse Chooses Mail フォルダ方針 ロジック（folders.php と設定タブで共用）
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../schema.php';
require_once __DIR__ . '/../imap.php';

fm_require_login();
fm_ensure_pending_table(fm_db());
$db = fm_db();

$POLICIES = ['watch' => fm_t('監視する'), 'report' => fm_t('判定だけ'), 'ignore' => fm_t('監視しない')];
$MODES = ['junk' => fm_t('不要を迷惑フォルダへ移動'), 'report' => fm_t('何も動かさない・判定だけ')];
$fmFoldersRedirect = $fmFoldersRedirect ?? 'folders.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act']) && in_array($_POST['act'], ['bulk', 'save'], true)) {
    fm_csrf_check();
    $accountId = (int)($_POST['account_id'] ?? 0);
    $act = (string)$_POST['act'];
    $isAjax = (($_POST['ajax'] ?? '') === '1');
    $msg = null;
    if ($accountId > 0 && $act === 'bulk') {
        $p = (string)($_POST['bulk_policy'] ?? '');
        if (isset($POLICIES[$p])) {
            $db->prepare('UPDATE folder_state SET policy = ? WHERE account_id = ?')->execute([$p, $accountId]);
            $msg = fm_t('全フォルダの方針を「%s」に反映しました。', $POLICIES[$p]);
        }
    } elseif ($accountId > 0 && $act === 'save') {
        $mode = (string)($_POST['action_mode'] ?? '');
        if (isset($MODES[$mode])) {
            $db->prepare('UPDATE accounts SET action_mode = ? WHERE id = ?')->execute([$mode, $accountId]);
        }
        $pol = $_POST['policy'] ?? [];
        if (is_array($pol)) {
            $up = $db->prepare('UPDATE folder_state SET policy = ? WHERE account_id = ? AND folder = ?');
            foreach ($pol as $raw => $p) {
                if (isset($POLICIES[$p])) $up->execute([$p, $accountId, (string)$raw]);
            }
        }
        $msg = fm_t('保存しました。');
    }
    if ($isAjax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => $msg !== null, 'msg' => $msg ?? fm_t('保存できませんでした。')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($msg !== null) fm_flash($msg);
    fm_redirect($fmFoldersRedirect);
}

$accounts = $db->query('SELECT * FROM accounts ORDER BY id ASC')->fetchAll();
$stF = $db->prepare('SELECT * FROM folder_state WHERE account_id = ? ORDER BY folder ASC');
