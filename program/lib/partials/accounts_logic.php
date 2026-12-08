<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../crypto.php';
require_once __DIR__ . '/../imap.php';

if (!fm_installed()) fm_redirect('install.php');
fm_require_login();
$db = fm_db();

// 削除 / 有効・無効
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    fm_csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if ($_POST['action'] === 'delete') {
        $db->prepare('DELETE FROM accounts WHERE id = ?')->execute([$id]);
        fm_flash(fm_t('アカウントを削除しました。'));
    } elseif ($_POST['action'] === 'toggle') {
        $db->prepare('UPDATE accounts SET enabled = 1 - enabled WHERE id = ?')->execute([$id]);
        fm_flash(fm_t('有効／無効を切り替えました。'));
    }
    if (fm_ajax()) {
        $fl = $_SESSION['flash'] ?? [];
        $last = $fl ? end($fl) : ['msg' => fm_t('更新しました。'), 'type' => 'ok'];
        unset($_SESSION['flash']);
        fm_ajax_reply(($last['type'] ?? 'ok') !== 'err', (string)$last['msg']);
    }
    fm_redirect($fmSelf ?? 'accounts.php');
}

// 編集対象
$edit = null;
if (isset($_GET['edit'])) {
    $st = $db->prepare('SELECT * FROM accounts WHERE id = ?');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch() ?: null;
}

// 接続テストで入力されたパスワードを、サーバー側セッションに一時保持するための署名。
// パスワード自体はHTMLに書き戻さない。接続先（サーバー/ポート/暗号化/ユーザー名/対象ID）
// が一致する場合だけ再利用するので、別アカウントの入力に流用されることはない。
$fmPassSig = static function (array $f): string {
    return hash('sha256', implode('|', [
        trim((string)($f['host'] ?? '')),
        (string)(int)($f['port'] ?? 993),
        (string)($f['encryption'] ?? 'ssl'),
        trim((string)($f['username'] ?? '')),
        (string)(int)($f['id'] ?? 0),
    ]));
};

// Gmail 簡易フォームの正規化: 種別で Gmail が選ばれたら接続設定を固定値にし、
// アカウント欄（gmail_user）をユーザー名として使う。
$fmNormalize = static function (array $f): array {
    if (($f['acct_type'] ?? '') === 'gmail') {
        $f['host'] = 'imap.gmail.com';
        $f['port'] = 993;
        $f['encryption'] = 'ssl';
        $f['username'] = trim((string)($f['gmail_user'] ?? ''));
        if (isset($f['password'])) $f['password'] = preg_replace('/[ \t\r\n\x{3000}]+/u', '', (string)$f['password']);
    }
    return $f;
};

// 接続テスト（フォーム値でそのまま試す）
$testResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['mode'] ?? '') === 'test') {
    fm_csrf_check();
    $_POST = $fmNormalize($_POST);
    $pass = (string)($_POST['password'] ?? '');
    if ($pass !== '') {
        // テスト結果によらず保持する（サーバー欄だけ直して再テストするケースでも消えないように）
        $_SESSION['fm_pending_pass'] = ['sig' => $fmPassSig($_POST), 'pass' => $pass];
    } else {
        // 空欄でテスト: 編集中アカウントの保存済みパスワード → セッション保持分の順で補う
        $pid = (int)($_POST['id'] ?? 0);
        if ($pid > 0) {
            $st = $db->prepare('SELECT password_enc FROM accounts WHERE id = ?');
            $st->execute([$pid]);
            $enc = $st->fetchColumn();
            if ($enc) $pass = fm_decrypt($enc);
        }
        if ($pass === '' && isset($_SESSION['fm_pending_pass']) && hash_equals($_SESSION['fm_pending_pass']['sig'], $fmPassSig($_POST))) {
            $pass = (string)$_SESSION['fm_pending_pass']['pass'];
        }
    }
    [$ok, $msg] = fm_imap_test(trim($_POST['host'] ?? ''), (int)($_POST['port'] ?? 993), $_POST['encryption'] ?? 'ssl', trim($_POST['username'] ?? ''), $pass);
    if (fm_ajax()) fm_ajax_reply($ok, fm_t('接続テスト') . ': ' . $msg, ['reload' => false]);
    $testResult = [$ok, $msg];
    $edit = array_merge($edit ?? [], $_POST);
    unset($edit['password']);
}

// 保存
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['mode'] ?? '') === 'save') {
    fm_csrf_check();
    $_POST = $fmNormalize($_POST);
    $data = [
        'name' => trim($_POST['name'] ?? ''),
        'host' => trim($_POST['host'] ?? ''),
        'port' => (int)($_POST['port'] ?? 993),
        'encryption' => in_array($_POST['encryption'] ?? '', ['ssl', 'starttls', 'none'], true) ? $_POST['encryption'] : 'ssl',
        'username' => trim($_POST['username'] ?? ''),
        'enabled' => isset($_POST['enabled']) ? 1 : 0,
    ];
    $id = (int)($_POST['id'] ?? 0);
    if ($data['name'] === '' || $data['host'] === '' || $data['username'] === '') {
        if (fm_ajax()) fm_ajax_reply(false, fm_t('名前・IMAPサーバー・ユーザー名は必須です。'));
        fm_flash(fm_t('名前・IMAPサーバー・ユーザー名は必須です。'), 'err');
    } elseif ($id > 0) {
        $sql = 'UPDATE accounts SET name=?, host=?, port=?, encryption=?, username=?, enabled=?';
        $args = [$data['name'], $data['host'], $data['port'], $data['encryption'], $data['username'], $data['enabled']];
        if (($_POST['password'] ?? '') !== '') {
            $sql .= ', password_enc=?';
            $args[] = fm_encrypt($_POST['password']);
            unset($_SESSION['fm_pending_pass']);
        }
        $sql .= ' WHERE id=?';
        $args[] = $id;
        $db->prepare($sql)->execute($args);
        if (fm_ajax()) fm_ajax_reply(true, fm_t('更新しました。'));
        fm_flash(fm_t('アカウントを更新しました。'));
        fm_redirect($fmSelf ?? 'accounts.php');
    } else {
        $newPass = (string)($_POST['password'] ?? '');
        if ($newPass === '' && isset($_SESSION['fm_pending_pass'])
            && hash_equals($_SESSION['fm_pending_pass']['sig'], $fmPassSig($data + ['id' => 0]))) {
            // 接続テストで保持したパスワードを使う（再入力不要・入力ミスの混入防止）
            $newPass = (string)$_SESSION['fm_pending_pass']['pass'];
        }
        if ($newPass === '') {
            if (fm_ajax()) fm_ajax_reply(false, fm_t('新規登録にはパスワードが必要です。'));
            fm_flash(fm_t('新規登録にはパスワードが必要です。'), 'err');
        } else {
            unset($_SESSION['fm_pending_pass']);
            $startUid = fm_imap_max_uid($data['host'], $data['port'], $data['encryption'], $data['username'], $newPass);
            $acctMode = (string)(fm_setting('default_action_mode', 'junk') ?? 'junk');
            if (!in_array($acctMode, ['junk', 'report'], true)) $acctMode = 'junk';
            $db->prepare('INSERT INTO accounts (name, host, port, encryption, username, password_enc, enabled, last_uid, action_mode, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$data['name'], $data['host'], $data['port'], $data['encryption'], $data['username'], fm_encrypt($newPass), $data['enabled'], $startUid ?? 0, $acctMode, date('Y-m-d H:i:s')]);
            if ($startUid === null) {
                fm_flash(fm_t('アカウントを登録しました。ただしIMAPに接続できなかったため開始点を取得できていません。初回巡回で既存メールが対象になる可能性があります。'), 'err');
            } else {
                fm_flash(fm_t('アカウントを登録しました。登録時点の既存メール（最新UID %d まで）は処理済みとし、新着だけを対象にします。', $startUid));
            }
            if (fm_ajax()) {
                $fl = $_SESSION['flash'] ?? [];
                $last = $fl ? end($fl) : ['msg' => fm_t('登録しました。'), 'type' => 'ok'];
                unset($_SESSION['flash']);
                fm_ajax_reply(true, (string)$last['msg']);
            }
            fm_redirect($fmSelf ?? 'accounts.php');
        }
    }
    $edit = array_merge($edit ?? [], $_POST, ['id' => $id ?: null]);
    unset($edit['password']);
}

$accounts = $db->query('SELECT * FROM accounts ORDER BY id ASC')->fetchAll();
