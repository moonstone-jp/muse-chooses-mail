<?php
// Muse Chooses Mail 巡回ランナー
// 使い方1: run.php?token=<秘密トークン>（外部トリガー / cron 用）
// 使い方2: ログイン中のダッシュボードから POST（CSRF 必須）
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/collect.php';

if (!fm_installed()) { http_response_code(503); exit('not installed'); }

$viaToken = false;
if (isset($_GET['token'])) {
    $saved = fm_setting('run_token', '');
    if ($saved === '' || !hash_equals($saved, (string)$_GET['token'])) {
        http_response_code(403);
        exit('invalid token');
    }
    $viaToken = true;
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    fm_require_login();
    fm_csrf_check();
} else {
    fm_require_login();
    fm_redirect('index.php');
}

// 多重実行の簡易ロック
// 落ちた巡回がロックを持ち続けた場合に備え、保持が10分を超えたロックは
// 残骸とみなしてファイルごと付け替えて奪う（自己回復）
$lockPath = FM_STORAGE . '/run.lock';
$lock = null;
for ($attempt = 0; $attempt < 2; $attempt++) {
    $fp = @fopen($lockPath, 'c');
    if ($fp && flock($fp, LOCK_EX | LOCK_NB)) { $lock = $fp; break; }
    if ($fp) fclose($fp);
    clearstatcache(true, $lockPath);
    $mtime = @filemtime($lockPath);
    if ($attempt === 0 && $mtime !== false && (time() - $mtime) > 600) {
        @unlink($lockPath); // 古いロックファイルを外して新しい inode で取り直す
        continue;
    }
    break;
}
if (!$lock) {
    if ($viaToken) { header('Content-Type: text/plain; charset=UTF-8'); exit("already running\n"); }
    fm_flash('巡回は既に実行中です。', 'err');
    fm_redirect('index.php');
}
// ロック取得時刻を残す（次回の残骸判定用に mtime を更新する）
@ftruncate($lock, 0);
@fwrite($lock, date('Y-m-d H:i:s'));
@fflush($lock);

$summary = fm_collect_all();

if ($lock) { flock($lock, LOCK_UN); fclose($lock); }

if ($viaToken) {
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Muse Chooses Mail run " . date('Y-m-d H:i:s') . "\n";
    foreach ($summary as $name => $r) {
        echo $name . ': collected=' . $r['processed']
            . (isset($r['folders']) ? ' folders=' . $r['folders'] : '')
            . ($r['error'] ? ' error=' . $r['error'] : '') . "\n";
    }
    exit;
}

$totP = 0;
foreach ($summary as $r) { $totP += $r['processed']; }
if (fm_ajax()) fm_ajax_reply(true, "巡回しました。新着{$totP}件を「未判定」で収集しました。");
fm_flash("巡回（収集）が完了しました。新着{$totP}件を「未判定」で収集しました。判定は Muse の巡回で行われます。");
fm_redirect('index.php');
