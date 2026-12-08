<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/collect.php';

if (!fm_installed()) fm_redirect('install.php');
fm_require_login();
$db = fm_db();

// 「ついで実行」: 前回巡回から30分以上経っていれば案内バナーを出す
$lastRun = fm_setting('last_run_at');
$stale = $lastRun === null || (time() - strtotime($lastRun)) >= 1800;

$accounts = $db->query('SELECT * FROM accounts ORDER BY id ASC')->fetchAll();
fm_ensure_pending_table($db);
$counts = $db->query("SELECT
    (SELECT COUNT(*) FROM pending_mails WHERE status = 'pending') AS pending,
    (SELECT COUNT(*) FROM pending_mails WHERE status = 'keep') AS keep_wait,
    (SELECT COUNT(*) FROM pending_mails WHERE status = 'forwarded') AS forwarded,
    (SELECT COUNT(*) FROM pending_mails WHERE status = 'drop') AS dropped")->fetch();
$recent = $db->query("SELECT p.*, a.name AS account_name FROM pending_mails p JOIN accounts a ON a.id = p.account_id WHERE p.status != 'pending' ORDER BY p.judged_at DESC, p.id DESC LIMIT 5")->fetchAll();

fm_layout_head(fm_t('ダッシュボード'));
?>
<h1><?= h(fm_t('ダッシュボード')) ?></h1>

<?php if ($stale): ?>
<div class="card" style="border-color:var(--violet2)">
  <strong><?= h(fm_t('前回の巡回から30分以上経っています。')) ?></strong>
  <span class="mut small"><?= h(fm_t('最終巡回')) ?>: <?= h($lastRun ?? fm_t('未実行')) ?></span>
  <form method="post" action="run.php" class="fm-ajax" data-reload="main" style="margin-top:10px">
    <?= fm_csrf_field() ?>
    <button class="btn" type="submit"><?= h(fm_t('今すぐ巡回する')) ?></button>
    <span class="save-status small"></span>
  </form>
</div>
<?php endif; ?>

<div class="card">
  <div class="stat trio">
    <div><span><?= h(fm_t('未判定')) ?></span><span class="num"><?= (int)$counts['pending'] ?></span></div>
    <div><span><?= h(fm_t('要')) ?></span><span class="num"><?= (int)$counts['keep_wait'] + (int)$counts['forwarded'] ?></span></div>
    <div><span><?= h(fm_t('不要')) ?></span><span class="num"><?= (int)$counts['dropped'] ?></span></div>
  </div>
  <form method="post" action="run.php" class="fm-ajax" data-reload="main" style="margin-top:14px">
    <?= fm_csrf_field() ?>
    <button class="btn" type="submit" style="width:100%"><?= h(fm_t('今すぐ巡回')) ?></button>
    <span class="save-status small"></span>
  </form>
</div>

<div class="card">
  <h2><?= h(fm_t('最近の判定')) ?></h2>
  <?php if (!$recent): ?>
    <p class="mut"><?= h(fm_t('まだ判定済みのメールがありません。')) ?></p>
  <?php else: ?>
    <?php foreach ($recent as $l): ?>
    <?php $isKeep = ($l['status'] === 'keep' || $l['status'] === 'forwarded'); ?>
    <div class="mrow<?= $isKeep ? '' : ' drop' ?>"><span class="badge <?= $isKeep ? 'keep' : 'drop' ?>"><?= $isKeep ? h(fm_t('要')) : h(fm_t('不要')) ?></span><span class="subj"><?= h($l['subject'] ?: fm_t('（件名なし）')) ?></span><span class="small mut"><?= h($l['account_name']) ?></span></div>
    <?php endforeach; ?>
  <p style="margin-top:10px"><a href="logs.php"><?= h(fm_t('履歴を見る')) ?> →</a></p>
  <?php endif; ?>
</div>

<div class="card">
  <h2><?= h(fm_t('アカウント')) ?></h2>
  <?php if (!$accounts): ?>
    <p class="mut"><?= h(fm_t('まだ登録がありません。')) ?><a href="accounts.php"><?= h(fm_t('追加する')) ?></a></p>
  <?php else: ?>
    <?php foreach ($accounts as $a): ?>
    <div class="srow"><span class="dot<?= $a['enabled'] ? ' on' : '' ?>"></span><span><?= h($a['name']) ?></span><span class="small mut" style="margin-left:auto"><?= h($a['last_run_at'] ?? '—') ?></span></div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php fm_layout_foot(); ?>
