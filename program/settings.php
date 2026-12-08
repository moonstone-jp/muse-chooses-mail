<?php
// 設定（v3.5: タブ構成）: お掃除 / 監視アカウント / フィルタ / 判定ログ / 巡回トリガー
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

if (!fm_installed()) fm_redirect('install.php');
fm_require_login();
$db = fm_db();

$TABS = ['accounts' => fm_t('監視アカウント'), 'rules' => fm_t('フィルタ'), 'logs' => fm_t('判定ログ'), 'trigger' => fm_t('巡回トリガー'), 'cleanup' => fm_t('お掃除')];
$tab = (string)($_GET['tab'] ?? '');
if (!isset($TABS[$tab])) $tab = 'accounts';
$sub = (string)($_GET['sub'] ?? 'accounts');
if ($sub !== 'folders') $sub = 'accounts';

// タブ内ページのロジックを先に実行する（POST処理・リダイレクトのため）
if ($tab === 'accounts' && $sub === 'folders') {
    $fmFoldersRedirect = 'settings.php?tab=accounts&sub=folders';
    require __DIR__ . '/lib/partials/folders_logic.php';
} elseif ($tab === 'accounts' || $tab === 'rules' || $tab === 'logs') {
    $fmSelf = 'settings.php?tab=' . $tab;
    $fmEmbedTab = $tab;
    require __DIR__ . '/lib/partials/' . $tab . '_logic.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'cleanup_settings') {
    fm_csrf_check();
    fm_set_setting('cleanup_enabled', (($_POST['cleanup_enabled'] ?? '0') === '1') ? '1' : '0');
    $cm = (int)($_POST['cleanup_months'] ?? 1);
    if (!in_array($cm, [1, 2, 3, 6, 12], true)) $cm = 1;
    fm_set_setting('cleanup_months', (string)$cm);
    fm_set_setting('cleanup_scope', ($_POST['cleanup_scope'] ?? 'judged') === 'all' ? 'all' : 'judged');
    if (fm_ajax()) fm_ajax_reply(true, fm_t('更新しました。'));
    fm_flash(fm_t('お掃除設定を保存しました。'));
    fm_redirect('settings.php?tab=cleanup');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'log_cleanup_settings') {
    fm_csrf_check();
    fm_set_setting('log_cleanup_enabled', (($_POST['log_cleanup_enabled'] ?? '0') === '1') ? '1' : '0');
    $lm = (int)($_POST['log_cleanup_months'] ?? 1);
    if (!in_array($lm, [1, 2, 3, 6, 12], true)) $lm = 1;
    fm_set_setting('log_cleanup_months', (string)$lm);
    if (fm_ajax()) fm_ajax_reply(true, fm_t('更新しました。'));
    fm_flash(fm_t('判定ログのお掃除設定を保存しました。'));
    fm_redirect('settings.php?tab=cleanup');
}
$cleanupEnabled = fm_setting('cleanup_enabled', '0') === '1';
$cleanupMonths = (int)(fm_setting('cleanup_months', '1') ?? '1');
$cleanupScope = fm_setting('cleanup_scope', 'judged') === 'all' ? 'all' : 'judged';
$logCleanupEnabled = fm_setting('log_cleanup_enabled', '0') === '1';
$logCleanupMonths = (int)(fm_setting('log_cleanup_months', '1') ?? '1');
$token = fm_setting('run_token', '');
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['REQUEST_URI'] ?? '/settings.php'), '/');
$triggerUrl = $base . '/run.php?token=' . $token;

fm_layout_head(fm_t('設定'));
?>
<h1><?= h(fm_t('設定')) ?></h1>
<nav class="tabs">
<?php foreach ($TABS as $k => $label): ?>
  <a href="settings.php?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= h($label) ?></a>
<?php endforeach; ?>
</nav>

<?php if ($tab === 'cleanup'): ?>
<div class="card">
  <form method="post" class="fm-ajax" id="cleanup-form">
    <?= fm_csrf_field() ?>
    <input type="hidden" name="act" value="cleanup_settings">
    <input type="hidden" name="cleanup_enabled" id="cleanup-enabled" value="<?= $cleanupEnabled ? '1' : '0' ?>">
    <div class="srow"><span><?= h(fm_t('迷惑メールのお掃除')) ?></span><span class="switch<?= $cleanupEnabled ? ' on' : '' ?>" id="cleanup-switch" role="switch" aria-checked="<?= $cleanupEnabled ? 'true' : 'false' ?>"></span><span class="save-status small"></span></div>
    <p class="mut small" style="margin:4px 0 8px"><?= h(fm_t('期間を過ぎた迷惑メールを完全削除します。')) ?></p>
    <div class="seg" style="margin-bottom:6px">
      <?php foreach ([1, 2, 3, 6, 12] as $m): ?>
      <label><input type="radio" name="cleanup_months" value="<?= $m ?>" <?= $cleanupMonths === $m ? 'checked' : '' ?>><?= fm_t('%dヶ月', $m) ?></label>
      <?php endforeach; ?>
    </div>
    <div class="seg" style="margin-bottom:6px">
      <label><input type="radio" name="cleanup_scope" value="judged" <?= $cleanupScope === 'judged' ? 'checked' : '' ?>><?= h(fm_t('分類した不要メールだけ')) ?></label>
      <label><input type="radio" name="cleanup_scope" value="all" <?= $cleanupScope === 'all' ? 'checked' : '' ?>><?= h(fm_t('迷惑フォルダ全体')) ?></label>
    </div>
    <p class="mut small" style="margin:0"><?= h(fm_t('「迷惑フォルダ全体」は、サーバのフィルタが迷惑フォルダに入れたメールも含みます。')) ?> ／ <?= h(fm_t('最終お掃除')) ?>: <?= h(fm_setting('last_cleanup_at') ?? fm_t('未実行')) ?></p>
  </form>
</div>
<div class="card">
  <form method="post" class="fm-ajax" id="log-cleanup-form">
    <?= fm_csrf_field() ?>
    <input type="hidden" name="act" value="log_cleanup_settings">
    <input type="hidden" name="log_cleanup_enabled" id="log-cleanup-enabled" value="<?= $logCleanupEnabled ? '1' : '0' ?>">
    <div class="srow"><span><?= h(fm_t('判定ログのお掃除')) ?></span><span class="switch<?= $logCleanupEnabled ? ' on' : '' ?>" id="log-cleanup-switch" role="switch" aria-checked="<?= $logCleanupEnabled ? 'true' : 'false' ?>"></span><span class="save-status small"></span></div>
    <p class="mut small" style="margin:4px 0 8px"><?= h(fm_t('期間を過ぎた判定済みのログを削除します。未判定と、迷惑メールの削除が済んでいない記録は残します。')) ?></p>
    <div class="seg" style="margin-bottom:6px">
      <?php foreach ([1, 2, 3, 6, 12] as $m): ?>
      <label><input type="radio" name="log_cleanup_months" value="<?= $m ?>" <?= $logCleanupMonths === $m ? 'checked' : '' ?>><?= fm_t('%dヶ月', $m) ?></label>
      <?php endforeach; ?>
    </div>
    <p class="mut small" style="margin:0"><?= h(fm_t('より前を削除')) ?> ／ <?= h(fm_t('最終お掃除')) ?>: <?= h(fm_setting('last_log_cleanup_at') ?? fm_t('未実行')) ?></p>
  </form>
</div>
<script>
(function(){
  function bind(formId, switchId, hiddenId, radioNames){
    var form = document.getElementById(formId);
    var sw = document.getElementById(switchId);
    var hidden = document.getElementById(hiddenId);
    if (!form || !sw || !hidden) return;
    sw.addEventListener('click', function(){
      var on = sw.classList.toggle('on');
      sw.setAttribute('aria-checked', on ? 'true' : 'false');
      hidden.value = on ? '1' : '0';
      form.requestSubmit();
    });
    radioNames.forEach(function(n){
      form.querySelectorAll('input[name="' + n + '"]').forEach(function(r){
        r.addEventListener('change', function(){ form.requestSubmit(); });
      });
    });
  }
  bind('cleanup-form', 'cleanup-switch', 'cleanup-enabled', ['cleanup_months', 'cleanup_scope']);
  bind('log-cleanup-form', 'log-cleanup-switch', 'log-cleanup-enabled', ['log_cleanup_months']);
})();
</script>
<?php elseif ($tab === 'accounts'): ?>
<nav class="subtabs">
  <a href="settings.php?tab=accounts" class="<?= $sub === 'accounts' ? 'on' : '' ?>"><?= h(fm_t('アカウント')) ?></a>
  <a href="settings.php?tab=accounts&amp;sub=folders" class="<?= $sub === 'folders' ? 'on' : '' ?>"><?= h(fm_t('フォルダ方針')) ?></a>
</nav>
<?php if ($sub === 'folders'): ?>
<?php require __DIR__ . '/lib/partials/folders_body.php'; ?>
<?php else: ?>
<?php require __DIR__ . '/lib/partials/accounts_body.php'; ?>
<?php endif; ?>
<?php elseif ($tab === 'rules'): ?>
<?php require __DIR__ . '/lib/partials/rules_body.php'; ?>
<?php elseif ($tab === 'logs'): ?>
<?php require __DIR__ . '/lib/partials/logs_body.php'; ?>
<?php elseif ($tab === 'trigger'): ?>
<div class="card">
  <div class="srow"><span><?= h(fm_t('最終巡回')) ?></span><span class="mut small" style="margin-left:auto"><?= h(fm_setting('last_run_at') ?? fm_t('未実行')) ?></span></div>
  <p class="small mut" style="margin:10px 0 4px"><?= h(fm_t('巡回トリガーURL（アクセスするたびに全アカウントを1回巡回します。実行中のアクセスは二重に走りません）')) ?></p>
  <p style="margin:0"><code><?= h($triggerUrl) ?></code></p>
  <p class="small mut" style="margin:8px 0 0"><?= h(fm_t('このURLをあなたの Muse に渡すか、サーバの cron に30分ごとに登録してください。末尾のトークンは秘密情報です。他人に教えたり、公開したりしないでください。')) ?></p>
  <p style="margin:12px 0 0"><a class="btn sub" href="<?= h(fm_instructions_file()) ?>" download>📄 <?= h(fm_t('Muse への指示文をダウンロード')) ?></a></p>
</div>
<?php endif; ?>
<?php fm_layout_foot(); ?>
