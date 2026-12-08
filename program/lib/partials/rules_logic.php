<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

if (!fm_installed()) fm_redirect('install.php');
fm_require_login();
$db = fm_db();

$fields = ['from' => fm_t('差出人'), 'subject' => fm_t('件名'), 'body' => fm_t('本文'), 'to' => fm_t('宛先')];
$matchTypes = ['contains' => fm_t('含む'), 'equals' => fm_t('一致する'), 'domain' => fm_t('ドメインが一致'), 'regex' => fm_t('正規表現')];
$actions = ['keep' => fm_t('要'), 'drop' => fm_t('不要')];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    fm_csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if ($_POST['action'] === 'delete') {
        $db->prepare('DELETE FROM rules WHERE id = ?')->execute([$id]);
        if (fm_ajax()) fm_ajax_reply(true, fm_t('削除しました。'));
        fm_flash(fm_t('ルールを削除しました。'));
    } elseif ($_POST['action'] === 'toggle') {
        $db->prepare('UPDATE rules SET enabled = 1 - enabled WHERE id = ?')->execute([$id]);
        if (fm_ajax()) fm_ajax_reply(true, fm_t('更新しました。'));
        fm_flash(fm_t('有効／無効を切り替えました。'));
    }
    fm_redirect($fmSelf ?? 'rules.php');
}

$edit = null;
if (isset($_GET['edit'])) {
    $st = $db->prepare('SELECT * FROM rules WHERE id = ?');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['mode'] ?? '') === 'save') {
    fm_csrf_check();
    $field = isset($fields[$_POST['field'] ?? '']) ? $_POST['field'] : 'from';
    $mt = isset($matchTypes[$_POST['match_type'] ?? '']) ? $_POST['match_type'] : 'contains';
    $act = isset($actions[$_POST['action_select'] ?? '']) ? $_POST['action_select'] : 'drop';
    $pattern = trim($_POST['pattern'] ?? '');
    $priority = (int)($_POST['priority'] ?? 100);
    $enabled = isset($_POST['enabled']) ? 1 : 0;
    $id = (int)($_POST['id'] ?? 0);
    if ($pattern === '') {
        if (fm_ajax()) fm_ajax_reply(false, fm_t('パターンは必須です。'));
        fm_flash(fm_t('パターンは必須です。'), 'err');
        $edit = array_merge($edit ?? [], $_POST, ['id' => $id ?: null, 'action' => $act]);
    } elseif ($mt === 'regex' && @preg_match($pattern, '') === false) {
        if (fm_ajax()) fm_ajax_reply(false, fm_t('正規表現が不正です。'));
        fm_flash(fm_t('正規表現が不正です。'), 'err');
        $edit = array_merge($edit ?? [], $_POST, ['id' => $id ?: null, 'action' => $act]);
    } elseif ($id > 0) {
        $db->prepare('UPDATE rules SET field=?, match_type=?, pattern=?, action=?, priority=?, enabled=? WHERE id=?')
            ->execute([$field, $mt, $pattern, $act, $priority, $enabled, $id]);
        if (fm_ajax()) fm_ajax_reply(true, fm_t('更新しました。'));
        fm_flash(fm_t('ルールを更新しました。'));
        fm_redirect($fmSelf ?? 'rules.php');
    } else {
        $db->prepare('INSERT INTO rules (field, match_type, pattern, action, priority, enabled, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$field, $mt, $pattern, $act, $priority, $enabled, date('Y-m-d H:i:s')]);
        if (fm_ajax()) fm_ajax_reply(true, fm_t('更新しました。'));
        fm_flash(fm_t('ルールを追加しました。'));
        fm_redirect($fmSelf ?? 'rules.php');
    }
}

$rules = $db->query('SELECT * FROM rules ORDER BY priority ASC, id ASC')->fetchAll();
