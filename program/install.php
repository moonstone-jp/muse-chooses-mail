<?php
// Muse Chooses Mail インストーラー（ウィザード形式）
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/schema.php';
require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/imap.php';

fm_session_start();

// インストール完了後はロック
if (fm_installed()) {
    fm_layout_head(fm_t('インストール済み'));
    echo '<div class="card"><h1>' . h(fm_t('インストール済みです')) . '</h1><p>' . fm_t('Muse Chooses Mail は既にインストールされています。再インストールする場合は <code>storage/config.php</code> を削除してください。') . '</p><p><a class="btn" href="login.php">' . h(fm_t('ログインへ')) . '</a></p></div>';
    fm_layout_foot();
    exit;
}

// 配布版ゲート: lib/setupkey.php がある配布パッケージでは、最初に
// セットアップパスワード（購入時に案内されるもの）を入力しないと進めない。
// 現在のパスワードと前回のパスワードの2世代分を受け付ける（ダウンロードから
// 設置までに日が空いても詰まらないように）。
$setupKeyFile = __DIR__ . '/lib/setupkey.php';
if (is_file($setupKeyFile)) {
    require_once $setupKeyFile;
    if (empty($_SESSION['fm_setup_ok'])) {
        $err = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['setup_key'])) {
            $ok = false;
            foreach ((array)FM_SETUP_KEY_HASHES as $hash) {
                if (password_verify((string)$_POST['setup_key'], (string)$hash)) { $ok = true; break; }
            }
            if ($ok) {
                $_SESSION['fm_setup_ok'] = 1;
                fm_redirect('install.php');
            }
            $err = fm_t('パスワードが違います。購入時に案内されたセットアップパスワードをご確認ください。');
        }
        fm_layout_head(fm_t('セットアップ'));
        echo '<div class="card"><h1>Muse Chooses Mail ' . h(fm_t('セットアップ')) . '</h1>';
        echo '<p>' . h(fm_t('はじめに、セットアップパスワードを入力してください。')) . '</p>';
        if ($err) echo '<div class="flash err">' . h($err) . '</div>';
        echo '<form method="post"><div class="row"><label>' . h(fm_t('セットアップパスワード')) . '</label><input type="password" name="setup_key" autocomplete="off" autofocus></div>';
        echo '<div class="actions"><button class="btn" type="submit">' . h(fm_t('進む')) . '</button></div></form></div>';
        fm_layout_foot();
        exit;
    }
}

$step = (int)($_GET['step'] ?? 1);
$stepNames = [1 => fm_t('環境チェック'), 2 => fm_t('管理者アカウント'), 3 => fm_t('データベース'), 4 => fm_t('動作モード'), 5 => fm_t('最初のアカウント'), 6 => fm_t('完了')];
$configExists = is_file(fm_config_path());

function wiz_steps(int $cur, array $names): void {
    echo '<div class="steps">';
    foreach ($names as $n => $label) {
        echo '<span class="' . ($n === $cur ? 'on' : '') . '">' . $n . '. ' . h($label) . '</span>';
    }
    echo '</div>';
}

function wiz_head(int $step, array $names): void {
    fm_layout_head(fm_t('インストール'));
    echo '<h1>🪄 Muse Chooses Mail ' . h(fm_t('セットアップ')) . '</h1>';
    wiz_steps($step, $names);
}

// ---------- STEP 1: 環境チェック ----------
if ($step === 1) {
    wiz_head(1, $stepNames);
    $drivers = PDO::getAvailableDrivers();
    $checks = [
        [fm_t('PHP 8.0 以上'), version_compare(PHP_VERSION, '8.0.0', '>='), fm_t('現在') . ': ' . PHP_VERSION, true],
        [fm_t('OpenSSL 拡張（AES-256-GCM）'), extension_loaded('openssl') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true), '', true],
        ['PDO', extension_loaded('pdo'), '', true],
        [fm_t('PDO MySQL ドライバ'), in_array('mysql', $drivers, true), fm_t('本番では MySQL 推奨'), false],
        [fm_t('PDO SQLite ドライバ'), in_array('sqlite', $drivers, true), fm_t('小規模運用・テスト用'), false],
        [fm_t('storage/ ディレクトリ書き込み可'), is_writable(FM_STORAGE), FM_STORAGE, true],
        [fm_t('mbstring 拡張（件名デコード）'), extension_loaded('mbstring'), fm_t('無い場合は代替処理で動作します'), false],
    ];
    $fatal = false;
    echo '<div class="card"><h2>' . h(fm_t('環境チェック')) . '</h2><ul class="checks">';
    foreach ($checks as [$label, $ok, $note, $required]) {
        if ($required && !$ok) $fatal = true;
        echo '<li>' . ($ok ? '✅' : ($required ? '❌' : '⚠️')) . ' ' . h($label)
            . ($note ? ' <span class="mut small">' . h($note) . '</span>' : '') . '</li>';
    }
    echo '</ul>';
    if ($fatal) {
        echo '<p class="flash err">' . h(fm_t('必須項目に問題があります。環境を整えてから再度お試しください。')) . '</p>';
    } else {
        echo '<form method="get"><input type="hidden" name="step" value="2"><button class="btn" type="submit">' . h(fm_t('次へ進む')) . '</button></form>';
    }
    echo '</div>';
    fm_layout_foot();
    exit;
}

// ---------- STEP 2: 管理者アカウント ----------
if ($step === 2) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        fm_csrf_check();
        $u = trim($_POST['username'] ?? '');
        $p = $_POST['password'] ?? '';
        if ($u === '' || strlen($p) < 8) {
            $err = fm_t('ユーザー名を入力し、パスワードは8文字以上にしてください。');
        } else {
            $_SESSION['wiz_admin'] = ['username' => $u, 'hash' => password_hash($p, PASSWORD_DEFAULT)];
            fm_redirect('install.php?step=3');
        }
    }
    wiz_head(2, $stepNames);
    ?>
    <div class="card"><h2><?= h(fm_t('管理者アカウントの作成')) ?></h2>
      <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
      <form method="post">
        <?= fm_csrf_field() ?>
        <div class="row"><label><?= h(fm_t('ユーザー名')) ?></label><input type="text" name="username" required autocomplete="username"></div>
        <div class="row"><label><?= h(fm_t('パスワード（8文字以上）')) ?></label><input type="password" name="password" required autocomplete="new-password"></div>
        <button class="btn" type="submit"><?= h(fm_t('次へ')) ?></button>
      </form>
    </div>
    <?php
    fm_layout_foot();
    exit;
}

// ---------- STEP 3: データベース ----------
if ($step === 3) {
    if (empty($_SESSION['wiz_admin']) && !$configExists) fm_redirect('install.php?step=2');
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        fm_csrf_check();
        $driver = $_POST['driver'] ?? 'mysql';
        try {
            if ($driver === 'sqlite') {
                $path = trim($_POST['sqlite_path'] ?? '') ?: (FM_STORAGE . '/filtremail.sqlite');
                $dsn = 'sqlite:' . $path;
                $pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $dbUser = $dbPass = null;
            } else {
                $host = trim($_POST['db_host'] ?? 'localhost');
                $port = (int)($_POST['db_port'] ?? 3306);
                $name = trim($_POST['db_name'] ?? '');
                $dbUser = trim($_POST['db_user'] ?? '');
                $dbPass = $_POST['db_pass'] ?? '';
                if ($name === '' || $dbUser === '') throw new RuntimeException(fm_t('データベース名とユーザー名は必須です。'));
                $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
                $pdo = new PDO($dsn, $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            }
            fm_create_tables($pdo);
            // 管理者を登録（未登録の場合のみ）
            $cnt = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn();
            if ($cnt === 0 && !empty($_SESSION['wiz_admin'])) {
                $pdo->prepare('INSERT INTO admins (username, password_hash, created_at) VALUES (?,?,?)')
                    ->execute([$_SESSION['wiz_admin']['username'], $_SESSION['wiz_admin']['hash'], date('Y-m-d H:i:s')]);
            }
            // 暗号鍵の生成と config 書き出し
            $keyPath = fm_generate_key_file(FM_BASE);
            $cfg = [
                'installed' => false,
                'db_dsn' => $dsn,
                'db_user' => $dbUser,
                'db_pass' => $dbPass,
                'key_path' => $keyPath,
            ];
            $code = "<?php\n// Muse Chooses Mail 設定ファイル（自動生成）\nreturn " . var_export($cfg, true) . ";\n";
            if (file_put_contents(fm_config_path(), $code) === false) {
                throw new RuntimeException(fm_t('storage/config.php を書き込めませんでした'));
            }
            @chmod(fm_config_path(), 0600);
            // 巡回トークンを生成（このリクエストでは config キャッシュが古いため $pdo で直接書く）
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')
                ->execute(['run_token', bin2hex(random_bytes(24))]);
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute(['ui_lang', fm_lang()]);
            unset($_SESSION['wiz_admin']);
            fm_redirect('install.php?step=4');
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }
    wiz_head(3, $stepNames);
    ?>
    <div class="card"><h2><?= h(fm_t('データベース設定')) ?></h2>
      <p class="mut small"><?= h(fm_t('接続できたらテーブルを自動作成し、暗号鍵を生成します。暗号鍵はDBの外（可能な場合はアプリの外側）に保存されます。')) ?></p>
      <p class="hint"><?= h(fm_t('接続情報は、レンタルサーバの管理画面（データベース設定）で確認できます。')) ?></p>
      <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
      <form method="post">
        <?= fm_csrf_field() ?>
        <div class="row"><label><?= h(fm_t('データベースの種類')) ?></label>
          <select name="driver" id="drv">
            <option value="mysql"><?= h(fm_t('MySQL（推奨）')) ?></option>
            <option value="sqlite">SQLite</option>
          </select></div>
        <div id="mysql-fields">
          <div class="cols">
            <div class="row"><label><?= h(fm_t('ホスト')) ?></label><input type="text" name="db_host" value="localhost"></div>
            <div class="row"><label><?= h(fm_t('ポート')) ?></label><input type="number" name="db_port" value="3306"></div>
          </div>
          <div class="cols">
            <div class="row"><label><?= h(fm_t('データベース名')) ?></label><input type="text" name="db_name"></div>
            <div class="row"><label><?= h(fm_t('ユーザー名')) ?></label><input type="text" name="db_user"></div>
          </div>
          <div class="row"><label><?= h(fm_t('パスワード')) ?></label><input type="password" name="db_pass"></div>
        </div>
        <div id="sqlite-fields" style="display:none">
          <div class="row"><label><?= h(fm_t('SQLite ファイルパス')) ?></label><input type="text" name="sqlite_path" placeholder="<?= h(FM_STORAGE . '/filtremail.sqlite') ?>">
            <div class="hint"><?= h(fm_t('空欄の場合は storage/ 内に作成します。')) ?></div></div>
        </div>
        <button class="btn" type="submit"><?= h(fm_t('接続してテーブルを作成')) ?></button>
      </form>
      <script>
        var d=document.getElementById('drv');
        function sw(){var m=d.value==='mysql';document.getElementById('mysql-fields').style.display=m?'':'none';document.getElementById('sqlite-fields').style.display=m?'none':'';}
        d.addEventListener('change',sw);sw();
      </script>
    </div>
    <?php
    fm_layout_foot();
    exit;
}

// ここから先は config が必要
if (!$configExists) fm_redirect('install.php?step=3');

// ---------- STEP 4: 動作モード（迷惑移動が標準） ----------
if ($step === 4) {
    $msg = '';
    $err = '';
    $curMode = (string)(fm_setting('default_action_mode', 'junk') ?? 'junk');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        fm_csrf_check();
        $mode = (string)($_POST['action_mode'] ?? 'junk');
        if (!in_array($mode, ['junk', 'report'], true)) $mode = 'junk';
        fm_set_setting('default_action_mode', $mode);
        $curMode = $mode;
        fm_redirect('install.php?step=5');
    }
    wiz_head(4, $stepNames);
    ?>
    <div class="card"><h2><?= h(fm_t('動作モードを選ぶ')) ?></h2>
      <p class="mut small"><?= h(fm_t('Muse Chooses Mail はメールを集めるだけの仕組みで、「要／不要」の判定はあなたの Muse が行います。判定後にメールをどうするか、モードを選んでください（アカウントごとに後から変更できます）。')) ?></p>
      <?php if ($msg): ?><div class="flash ok"><?= h($msg) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
      <form method="post">
        <?= fm_csrf_field() ?>
        <div class="row"><label style="display:block"><input type="radio" name="action_mode" value="junk" <?= $curMode === 'junk' ? 'checked' : '' ?> style="width:auto"> <strong><?= h(fm_t('迷惑移動（推奨）')) ?></strong></label>
          <div class="hint"><?= h(fm_t('不要なメールを各アカウントの迷惑メールフォルダへ移し、要るメールは受信箱に残します。')) ?></div></div>
        <div class="row"><label style="display:block"><input type="radio" name="action_mode" value="report" <?= $curMode === 'report' ? 'checked' : '' ?> style="width:auto"> <strong><?= h(fm_t('判定だけ')) ?></strong></label>
          <div class="hint"><?= h(fm_t('メールは一切動かさず、要／不要の判定結果だけを Muse が報告します。お試し期間向けです。')) ?></div></div>
        <div class="actions">
          <button class="btn" type="submit" name="mode" value="next"><?= h(fm_t('保存して次へ')) ?></button>
        </div>
      </form>
    </div>
    <?php
    fm_layout_foot();
    exit;
}

// ---------- STEP 5: 最初のアカウント ----------
if ($step === 5) {
    $testResult = null;
    $vals = ['name' => '', 'host' => '', 'port' => 993, 'encryption' => 'ssl', 'username' => '', 'acct_type' => 'gmail', 'gmail_user' => ''];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        fm_csrf_check();
        $vals = array_merge($vals, $_POST);
        if (($vals['acct_type'] ?? 'imap') === 'gmail') {
            $_POST['host'] = 'imap.gmail.com';
            $_POST['port'] = 993;
            $_POST['encryption'] = 'ssl';
            $_POST['username'] = trim((string)($_POST['gmail_user'] ?? ''));
            $_POST['password'] = preg_replace('/[ \t\r\n\x{3000}]+/u', '', (string)($_POST['password'] ?? ''));
        }
        $wizSig = hash('sha256', implode('|', [trim((string)($_POST['host'] ?? '')), (int)($_POST['port'] ?? 993), (string)($_POST['encryption'] ?? 'ssl'), trim((string)($_POST['username'] ?? ''))]));
        if (($_POST['mode'] ?? '') === 'test') {
            if (($_POST['password'] ?? '') !== '') {
                $_SESSION['fm_wiz_pass'] = ['sig' => $wizSig, 'pass' => (string)$_POST['password']];
            } elseif (isset($_SESSION['fm_wiz_pass']) && hash_equals($_SESSION['fm_wiz_pass']['sig'], $wizSig)) {
                $_POST['password'] = (string)$_SESSION['fm_wiz_pass']['pass'];
            }
            $testResult = fm_imap_test(trim($_POST['host'] ?? ''), (int)($_POST['port'] ?? 993), $_POST['encryption'] ?? 'ssl', trim($_POST['username'] ?? ''), $_POST['password'] ?? '');
            $testResult[2] = true;
        } elseif (($_POST['mode'] ?? '') === 'save') {
            if (($_POST['password'] ?? '') === '' && isset($_SESSION['fm_wiz_pass']) && hash_equals($_SESSION['fm_wiz_pass']['sig'], $wizSig)) {
                $_POST['password'] = (string)$_SESSION['fm_wiz_pass']['pass'];
            }
            if (trim($_POST['name'] ?? '') !== '' && trim($_POST['host'] ?? '') !== '' && trim($_POST['username'] ?? '') !== '' && ($_POST['password'] ?? '') !== '') {
                $startUid = fm_imap_max_uid(trim($_POST['host']), (int)$_POST['port'], $_POST['encryption'] ?? 'ssl', trim($_POST['username']), $_POST['password']);
                $acctMode = (string)(fm_setting('default_action_mode', 'junk') ?? 'junk');
                if (!in_array($acctMode, ['junk', 'report'], true)) $acctMode = 'junk';
                fm_db()->prepare('INSERT INTO accounts (name, host, port, encryption, username, password_enc, enabled, last_uid, action_mode, created_at) VALUES (?,?,?,?,?,?,1,?,?,?)')
                    ->execute([trim($_POST['name']), trim($_POST['host']), (int)$_POST['port'], $_POST['encryption'] ?? 'ssl', trim($_POST['username']), fm_encrypt($_POST['password']), $startUid ?? 0, $acctMode, date('Y-m-d H:i:s')]);
                unset($_SESSION['fm_wiz_pass']);
                fm_redirect('install.php?step=6');
            }
            $testResult = [false, fm_t('名前・IMAPサーバー・ユーザー名・パスワードは必須です。'), false];
        } elseif (($_POST['mode'] ?? '') === 'skip') {
            fm_redirect('install.php?step=6');
        }
    }
    $eff = $vals;
    if (($vals['acct_type'] ?? 'imap') === 'gmail') {
        $eff['host'] = 'imap.gmail.com'; $eff['port'] = 993; $eff['encryption'] = 'ssl';
        $eff['username'] = trim((string)($vals['gmail_user'] ?? ''));
    }
    $wizHeld = isset($_SESSION['fm_wiz_pass']) && hash_equals($_SESSION['fm_wiz_pass']['sig'], hash('sha256', implode('|', [trim((string)($eff['host'] ?? '')), (int)($eff['port'] ?? 993), (string)($eff['encryption'] ?? 'ssl'), trim((string)($eff['username'] ?? ''))])));
    wiz_head(5, $stepNames);
    ?>
    <div class="card"><h2><?= h(fm_t('最初のアカウントを登録')) ?></h2>
      <?php if ($testResult): ?><div class="flash <?= $testResult[0] ? 'ok' : 'err' ?>"><?= !empty($testResult[2]) ? h(fm_t('接続テスト')) . ': ' : '' ?><?= h($testResult[1]) ?></div><?php endif; ?>
      <form method="post">
        <?= fm_csrf_field() ?>
        <div class="cols">
          <div class="row"><label><?= h(fm_t('表示名')) ?></label><input type="text" name="name" value="<?= h($vals['name']) ?>" placeholder="<?= h(fm_t('例: さくらインターネット')) ?>"></div>
        </div>
        <?php $wizType = (($vals['acct_type'] ?? 'gmail') === 'gmail') ? 'gmail' : 'imap'; ?>
        <div class="row"><label><?= h(fm_t('アカウントの種別')) ?></label>
          <label style="display:inline;font-weight:400;color:var(--ink);margin-right:16px"><input type="radio" name="acct_type" value="gmail" <?= $wizType === 'gmail' ? 'checked' : '' ?> style="width:auto"> Gmail</label>
          <label style="display:inline;font-weight:400;color:var(--ink)"><input type="radio" name="acct_type" value="imap" <?= $wizType === 'imap' ? 'checked' : '' ?> style="width:auto"> <?= h(fm_t('その他IMAP')) ?></label>
        </div>
        <div id="fm-gmail-fields">
          <div class="row"><label><?= h(fm_t('Gmailアカウント')) ?></label><input type="text" name="gmail_user" value="<?= h($vals['gmail_user'] ?? '') ?>" placeholder="<?= h(fm_t('例: your.name（@gmail.com は不要）')) ?>"></div>
          <div class="notice-warn"><?= fm_t('⚠ Gmail の<strong>いつものパスワードでは接続できません</strong>。パスワード欄には<strong>アプリパスワード（16桁）</strong>を入れてください。（<a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">アプリパスワードはこちらで作れます</a>／作るには2段階認証プロセスの有効化が必要です。<a href="https://mail.google.com/mail/u/0/#settings/forwardingandpop" target="_blank" rel="noopener">Gmail設定</a>でIMAPの有効化も必要です）') ?></div>
        </div>
        <div id="fm-imap-fields">
        <div class="cols">
          <div class="row"><label><?= h(fm_t('IMAPサーバー')) ?></label><input type="text" name="host" value="<?= h($vals['host']) ?>" placeholder="<?= h(fm_t('例: mail.example.jp')) ?>"><div class="hint"><?= h(fm_t('お使いのメールソフトの「受信サーバ」設定で確認できます。')) ?></div></div>
          <div class="row"><label><?= h(fm_t('ポート')) ?></label><input type="number" name="port" value="<?= (int)$vals['port'] ?>"></div>
        </div>
        <div class="cols">
          <div class="row"><label><?= h(fm_t('暗号化方式')) ?></label>
            <select name="encryption">
              <option value="ssl" <?= $vals['encryption'] === 'ssl' ? 'selected' : '' ?>><?= h(fm_t('SSL/TLS（993など）')) ?></option>
              <option value="starttls" <?= $vals['encryption'] === 'starttls' ? 'selected' : '' ?>><?= h(fm_t('STARTTLS（143など）')) ?></option>
              <option value="none" <?= $vals['encryption'] === 'none' ? 'selected' : '' ?>><?= h(fm_t('なし（非推奨）')) ?></option>
            </select></div>
          <div class="row"><label><?= h(fm_t('ユーザー名')) ?></label><input type="text" name="username" value="<?= h($vals['username']) ?>"><div class="hint"><?= h(fm_t('メールアドレス全体の場合と、@より前だけの場合があります。')) ?></div></div>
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
          <div class="row"><label><span id="fm-pw-word"><?= h(fm_t('パスワード')) ?></span></label><input type="password" name="password" autocomplete="new-password">
            <div class="hint" id="fm-pw-hint"></div>
            <?php if (!empty($wizHeld)): ?><div class="hint" style="color:#1a7f37;font-weight:600">✓ <?= h(fm_t('テストしたパスワードを保持中です。そのまま保存できます。')) ?></div><?php endif; ?>
            <div class="hint"><?= h(fm_t('AES-256-GCM で暗号化して保存します。')) ?></div></div>
        </div>
        <div class="actions">
          <button class="btn sub" type="submit" name="mode" value="test"><?= h(fm_t('接続テスト')) ?></button>
          <button class="btn" type="submit" name="mode" value="save"><?= h(fm_t('登録して次へ')) ?></button>
          <button class="btn sub" type="submit" name="mode" value="skip"><?= h(fm_t('後で登録する')) ?></button>
        </div>
      </form>
    </div>
    <?php
    fm_layout_foot();
    exit;
}

// ---------- STEP 6: 完了 ----------
if ($step === 6) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        fm_csrf_check();
        $cfg = fm_config();
        $cfg['installed'] = true;
        file_put_contents(fm_config_path(), "<?php\n// Muse Chooses Mail 設定ファイル（自動生成）\nreturn " . var_export($cfg, true) . ";\n");
        fm_redirect('login.php');
    }
    $token = fm_setting('run_token', '');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/install.php'), '/');
    $triggerUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/run.php?token=' . $token;
    wiz_head(6, $stepNames);
    ?>
    <div class="card"><h2><?= h(fm_t('セットアップ完了')) ?></h2>
      <p><?= fm_t('最後に、判定を担当する<strong>あなたの Muse への指示文</strong>を受け取ってください。このファイルには、巡回の組み立て方、判定の基準、報告の形、安全のための運用ルールが書かれています。') ?></p>
      <p><a class="btn" href="<?= h(fm_instructions_file()) ?>" download>📄 <?= h(fm_t('Muse への指示文をダウンロード')) ?></a></p>
      <p class="mut small"><?= h(fm_t('ダウンロードしたら、あなたの Muse とのチャットにこのファイルを渡して「読んで、その通りに始めて」と伝えてください。あとは Muse が巡回の定期実行を組み立て、要／不要の判定と報告を始めます。')) ?></p>
      <h2 style="margin-top:16px"><?= h(fm_t('フォルダ方針の初期設定')) ?></h2>
      <p class="mut small"><?= h(fm_t('ログイン後の「フォルダ」画面で、どのフォルダを監視するかを最初に設定してください。受信箱は最初から「監視する」になっています。それ以外のフォルダは、方針を設定するまで「収集だけ」され、判定はされません。')) ?></p>
      <h2 style="margin-top:16px"><?= h(fm_t('巡回トリガーURL')) ?></h2>
      <p><code><?= h($triggerUrl) ?></code></p>
      <p class="mut small"><?= fm_t('このURLにアクセスすると全アカウントを巡回（収集）します。<strong>トークンは秘密情報です</strong>。他人に見せたり、ファイルに書き写したりしないでください（Muse への渡し方は指示文の中に書かれています）。サーバーの cron で') ?> <code>wget -q -O - "<?= h($triggerUrl) ?>"</code> <?= fm_t('を30分ごとに実行する方法でも構いません。ダッシュボードの「今すぐ巡回」ボタンからも実行できます。') ?></p>
      <form method="post">
        <?= fm_csrf_field() ?>
        <button class="btn" type="submit"><?= h(fm_t('インストールを完了してログインへ')) ?></button>
      </form>
    </div>
    <?php
    fm_layout_foot();
    exit;
}

fm_redirect('install.php?step=1');
