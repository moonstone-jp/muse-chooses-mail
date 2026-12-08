<?php $fmSelf = $fmSelf ?? 'accounts.php'; $fmQ = str_contains($fmSelf, '?') ? '&' : '?'; ?>
<h1><?= h(fm_t('アカウント管理')) ?></h1>

<div class="card">
  <h2><?= $edit && !empty($edit['id']) ? h(fm_t('アカウントを編集')) : h(fm_t('アカウントを追加')) ?></h2>
  <?php if ($testResult): ?>
    <div class="flash <?= $testResult[0] ? 'ok' : 'err' ?>"><?= h(fm_t('接続テスト')) ?>: <?= h($testResult[1]) ?></div>
  <?php endif; ?>
  <form method="post" class="fm-ajax" data-reload="table">
    <?= fm_csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="cols">
      <div class="row"><label><?= h(fm_t('表示名')) ?></label><input type="text" name="name" value="<?= h($edit['name'] ?? '') ?>" placeholder="<?= h(fm_t('例: さくらインターネット')) ?>" required></div>
    </div>
    <?php
      if (!empty($edit['acct_type'])) $fmType = $edit['acct_type'] === 'gmail' ? 'gmail' : 'imap';
      elseif (!empty($edit['host'])) $fmType = $edit['host'] === 'imap.gmail.com' ? 'gmail' : 'imap';
      else $fmType = 'gmail';
      $fmGmailUser = $edit['gmail_user'] ?? ($fmType === 'gmail' ? ($edit['username'] ?? '') : '');
    ?>
    <div class="row"><label><?= h(fm_t('アカウントの種別')) ?></label>
      <label style="display:inline;font-weight:400;color:var(--ink);margin-right:16px"><input type="radio" name="acct_type" value="gmail" <?= $fmType === 'gmail' ? 'checked' : '' ?> style="width:auto"> Gmail</label>
      <label style="display:inline;font-weight:400;color:var(--ink)"><input type="radio" name="acct_type" value="imap" <?= $fmType === 'imap' ? 'checked' : '' ?> style="width:auto"> <?= h(fm_t('その他IMAP')) ?></label>
    </div>
    <div id="fm-gmail-fields">
      <div class="row"><label><?= h(fm_t('Gmailアカウント')) ?></label><input type="text" name="gmail_user" value="<?= h($fmGmailUser) ?>" placeholder="<?= h(fm_t('例: your.name（@gmail.com は不要）')) ?>"></div>
      <div class="notice-warn"><?= fm_t('⚠ Gmail の<strong>いつものパスワードでは接続できません</strong>。パスワード欄には<strong>アプリパスワード（16桁）</strong>を入れてください。（<a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">アプリパスワードはこちらで作れます</a>／作るには2段階認証プロセスの有効化が必要です。<a href="https://mail.google.com/mail/u/0/#settings/forwardingandpop" target="_blank" rel="noopener">Gmail設定</a>でIMAPの有効化も必要です）') ?></div>
    </div>
    <div id="fm-imap-fields">
      <div class="cols">
        <div class="row"><label><?= h(fm_t('IMAPサーバー')) ?></label><input type="text" name="host" value="<?= h($edit['host'] ?? '') ?>" placeholder="例: mail.example.jp"><div class="hint"><?= h(fm_t('お使いのメールソフトの「受信サーバ」設定で確認できます。')) ?></div></div>
        <div class="row"><label><?= h(fm_t('ポート')) ?></label><input type="number" name="port" value="<?= (int)($edit['port'] ?? 993) ?>"></div>
      </div>
      <div class="cols">
        <div class="row"><label><?= h(fm_t('暗号化方式')) ?></label>
          <select name="encryption">
            <?php foreach (['ssl' => fm_t('SSL/TLS（993など）'), 'starttls' => fm_t('STARTTLS（143など）'), 'none' => fm_t('なし（非推奨）')] as $v => $label): ?>
              <option value="<?= $v ?>" <?= (($edit['encryption'] ?? 'ssl') === $v) ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="row"><label><?= h(fm_t('ユーザー名')) ?></label><input type="text" name="username" value="<?= h($edit['username'] ?? '') ?>"><div class="hint"><?= h(fm_t('メールアドレス全体の場合と、@より前だけの場合があります。')) ?></div></div>
      </div>
    </div>
    <script>
    var FM_PW = <?= json_encode(['app' => fm_t('アプリパスワード'), 'pw' => fm_t('パスワード'), 'appPh' => fm_t('アプリパスワード（16文字）'), 'hint' => fm_t('通常は、メールソフトで使っているパスワードと同じです。')], JSON_UNESCAPED_UNICODE) ?>;
    (function () {
      function apply() {
        var g = document.querySelector('input[name="acct_type"][value="gmail"]').checked;
        var gf = document.getElementById('fm-gmail-fields');
        var imf = document.getElementById('fm-imap-fields');
        gf.style.display = g ? '' : 'none';
        imf.style.display = g ? 'none' : '';
        gf.querySelectorAll('input,select').forEach(function (el) { el.disabled = !g; });
        imf.querySelectorAll('input,select').forEach(function (el) { el.disabled = g; });
        var pw = document.querySelector('input[name="password"]');
        if (pw) pw.placeholder = g ? FM_PW.appPh : '';
        var pwh = document.getElementById('fm-pw-hint');
        if (pwh) pwh.textContent = g ? '' : FM_PW.hint;
        var pww = document.getElementById('fm-pw-word');
        if (pww) pww.textContent = g ? FM_PW.app : FM_PW.pw;
      }
      document.querySelectorAll('input[name="acct_type"]').forEach(function (r) { r.addEventListener('change', apply); });
      apply();
    })();
    </script>
    <div class="cols">
      <div class="row"><label><span id="fm-pw-word"><?= h(fm_t('パスワード')) ?></span><?= $edit && !empty($edit['id']) ? h(fm_t('（変更しない場合は空欄）')) : '' ?></label>
        <input type="password" name="password" autocomplete="new-password">
        <div class="hint" id="fm-pw-hint"></div>
        <?php $fmHeld = isset($_SESSION['fm_pending_pass']) && hash_equals($_SESSION['fm_pending_pass']['sig'], $fmPassSig($edit ?? [])); ?>
        <?php if ($fmHeld): ?><div class="hint" style="color:var(--ok,#1a7f37);font-weight:600">✓ <?= h(fm_t('テストしたパスワードを保持中です。そのまま保存できます。')) ?></div><?php endif; ?>
        </div>
    </div>
    <div class="row"><label style="display:inline;font-weight:400;color:var(--ink)"><input type="checkbox" name="enabled" value="1" <?= (!isset($edit['enabled']) || $edit['enabled']) ? 'checked' : '' ?> style="width:auto"> <?= h(fm_t('有効にする')) ?></label></div>
    <div class="actions" style="align-items:center">
      <button class="btn" type="submit" name="mode" value="save"><?= h(fm_t('保存する')) ?></button>
      <button class="btn sub" type="submit" name="mode" value="test"><?= h(fm_t('接続テスト')) ?></button>
      <span class="save-status small"></span>
      <?php if ($edit && !empty($edit['id'])): ?><a class="btn sub" href="<?= h($fmSelf) ?>"><?= h(fm_t('新規追加に戻る')) ?></a><?php endif; ?>
    </div>
  </form>
</div>

<div class="card">
  <h2><?= h(fm_t('登録済みアカウント')) ?></h2>
  <?php if (!$accounts): ?><p class="mut"><?= h(fm_t('まだ登録がありません。')) ?></p><?php else: ?>
  <table>
    <tr><th scope="col"><?= h(fm_t('名前')) ?></th><th scope="col"><?= h(fm_t('サーバー')) ?></th><th scope="col"><?= h(fm_t('ユーザー名')) ?></th><th scope="col"><?= h(fm_t('状態')) ?></th><th scope="col"><?= h(fm_t('巡回状況')) ?></th><th scope="col"><?= h(fm_t('操作')) ?></th></tr>
    <?php foreach ($accounts as $a): ?>
    <tr>
      <td><?= h($a['name']) ?></td>
      <td class="small"><?= h($a['host']) ?>:<?= (int)$a['port'] ?>（<?= h($a['encryption']) ?>）</td>
      <td class="small"><?= h($a['username']) ?></td>
      <td><?= $a['enabled'] ? '<span class="badge keep">' . h(fm_t('有効')) . '</span>' : '<span class="badge off">' . h(fm_t('無効')) . '</span>' ?></td>
      <td class="small"><?= !empty($a['last_run_at']) ? h($a['last_run_at']) . '<br>' . h($a['last_status'] ?? '') : h(fm_t('未巡回')) ?></td>
      <td><div class="actions">
        <a class="btn sub sm" href="<?= h($fmSelf . $fmQ . 'edit=') ?><?= (int)$a['id'] ?>"><?= h(fm_t('編集')) ?></a>
        <form method="post" class="fm-ajax" data-reload="table" style="display:inline"><?= fm_csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="btn sub sm" name="action" value="toggle"><?= h(fm_t('有効/無効')) ?></button></form>
        <form method="post" class="fm-ajax" data-remove-row="1" style="display:inline" onsubmit="return confirm('<?= h(fm_t('このアカウントを削除しますか？')) ?>')"><?= fm_csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="btn danger sm" name="action" value="delete"><?= h(fm_t('削除')) ?></button></form>
      </div></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>