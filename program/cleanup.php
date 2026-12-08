<?php
// Muse Chooses Mail お掃除ランナー（v3.7）
// 使い方: cleanup.php?token=<秘密トークン>（外部トリガー / cron 用）
// ・迷惑メールのお掃除: 「分類した不要メールだけ」（アプリが判定・移動した分を Message-ID 照合のうえ削除）
//   または「迷惑フォルダ全体」（迷惑フォルダ内の古いメールを記録の有無にかかわらず削除）。
// ・判定ログのお掃除: 期間を過ぎた判定済みログを削除する。
// それぞれ管理画面（設定 > お掃除）で ON/OFF と保持月数を設定する。
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/collect.php';

if (!fm_installed()) { http_response_code(503); exit('not installed'); }

$saved = fm_setting('run_token', '');
if (!isset($_GET['token']) || $saved === '' || !hash_equals($saved, (string)$_GET['token'])) {
    http_response_code(403);
    exit('invalid token');
}

header('Content-Type: text/plain; charset=UTF-8');

// さくらの nginx は約60秒で 502 を返すため、1回の処理量を絞って
// 60秒以内に終わる形にする。残りは翌日以降の実行で少しずつ進む。
// ゲートウェイが切れてもサーバ側で最後まで走らせる。
ignore_user_abort(true);
set_time_limit(55);

$mailEnabled = fm_setting('cleanup_enabled', '0') === '1';
$logEnabled = fm_setting('log_cleanup_enabled', '0') === '1';
if (!$mailEnabled && !$logEnabled) {
    exit("Muse Chooses Mail cleanup " . date('Y-m-d H:i:s') . "\ndisabled\n");
}

// 多重実行の簡易ロック（run.php とは別ファイル）
$lockPath = FM_STORAGE . '/cleanup.lock';
$fp = @fopen($lockPath, 'c');
if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
    if ($fp) fclose($fp);
    // ロック中でも「いつから走っているか」が分かれば、詰まりか実行中か切り分けられる
    $started = @file_get_contents($lockPath);
    $age = ($started !== false && is_numeric(trim($started))) ? (time() - (int)trim($started)) : null;
    exit($age !== null ? "already running (started {$age}s ago)\n" : "already running\n");
}
// 取得できたら開始時刻を書き込んでおく（次回ロック中の経過表示用）
ftruncate($fp, 0);
fwrite($fp, (string)time());
fflush($fp);

if ($mailEnabled) {
    $months = (int)(fm_setting('cleanup_months', '1') ?? '1');
    if ($months < 1 || $months > 24) $months = 1;
    $scope = fm_setting('cleanup_scope', 'judged') === 'all' ? 'all' : 'judged';

    // 1回の処理量を100件に絞る（500件だと6アカウント分のIMAP往復で
    // 60秒を超え、502で結果が取れなくなる）。未処理分は翌日以降に回る。
    $result = fm_cleanup_expired($months, 100);
    if ($scope === 'all') {
        $all = fm_cleanup_junk_all($months, max(0, 100 - $result['purged']));
        $result['purged'] += $all['purged'];
        $result['skipped'] += $all['skipped'];
        $result['errors'] = array_merge($result['errors'], $all['errors']);
        foreach ($all['accounts'] as $nm => $r) {
            if (!isset($result['accounts'][$nm])) $result['accounts'][$nm] = $r;
            else { $result['accounts'][$nm]['purged'] += $r['purged']; $result['accounts'][$nm]['skipped'] += $r['skipped']; }
        }
    }
    fm_set_setting('last_cleanup_at', date('Y-m-d H:i:s'));

    echo "Muse Chooses Mail cleanup " . date('Y-m-d H:i:s') . " months={$months} scope={$scope}\n";
    foreach ($result['accounts'] as $name => $r) {
        echo $name . ': purged=' . $r['purged'] . ' skipped=' . $r['skipped'] . "\n";
    }
    echo 'total: purged=' . $result['purged'] . ' skipped=' . $result['skipped'] . "\n";
    foreach ($result['errors'] as $err) {
        echo 'error: ' . $err . "\n";
    }
}

if ($logEnabled) {
    $logMonths = (int)(fm_setting('log_cleanup_months', '1') ?? '1');
    if ($logMonths < 1 || $logMonths > 24) $logMonths = 1;
    $logPurged = fm_cleanup_logs($logMonths);
    fm_set_setting('last_log_cleanup_at', date('Y-m-d H:i:s'));
    echo 'logs: purged=' . $logPurged . "\n";
}

flock($fp, LOCK_UN);
fclose($fp);
