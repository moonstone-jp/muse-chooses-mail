<?php
// Muse Chooses Mail 共通ブートストラップ
declare(strict_types=1);

define('FM_BASE', dirname(__DIR__));
define('FM_STORAGE', FM_BASE . '/storage');
const FM_VERSION = '3.15.0';
require_once __DIR__ . '/i18n.php';

function fm_config_path(): string {
    return FM_STORAGE . '/config.php';
}

function fm_installed(): bool {
    if (!is_file(fm_config_path())) return false;
    $cfg = fm_config();
    return !empty($cfg['installed']);
}

function fm_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $cfg = is_file(fm_config_path()) ? (require fm_config_path()) : [];
    }
    return $cfg;
}

function fm_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $cfg = fm_config();
        $pdo = new PDO($cfg['db_dsn'], $cfg['db_user'] ?? null, $cfg['db_pass'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function fm_driver(): string {
    return fm_db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function fm_setting(string $key, ?string $default = null): ?string {
    $st = fm_db()->prepare('SELECT v FROM settings WHERE k = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : $v;
}

function fm_set_setting(string $key, string $value): void {
    if (fm_driver() === 'mysql') {
        $sql = 'INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)';
    } else {
        $sql = 'INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v';
    }
    fm_db()->prepare($sql)->execute([$key, $value]);
}

function fm_session_start(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $https,
    ]);
    session_name('FILTREMAIL');
    session_start();
}

function fm_is_logged_in(): bool {
    fm_session_start();
    return !empty($_SESSION['admin_id']);
}

function fm_require_login(): void {
    if (!fm_is_logged_in()) {
        header('Location: login.php');
        exit;
    }
}

function fm_csrf_token(): string {
    fm_session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function fm_csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . h(fm_csrf_token()) . '">';
}

function fm_csrf_check(): void {
    fm_session_start();
    $t = $_POST['_csrf'] ?? '';
    if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        http_response_code(400);
        exit(fm_t('CSRFトークンが不正です。'));
    }
}

function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

function fm_redirect(string $to): void {
    header('Location: ' . $to);
    exit;
}

/** 非同期更新リクエストかどうか（v2.9: 管理画面の更新は原則すべて非同期） */
function fm_ajax(): bool {
    return ($_POST['ajax'] ?? '') === '1';
}

/** 非同期更新への JSON 応答（画面遷移せず、結果をボタンの横に表示する） */
function fm_ajax_reply(bool $ok, string $msg, array $extra = []): void {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => $ok, 'msg' => $msg] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

function fm_flash(string $msg, string $type = 'ok'): void {
    fm_session_start();
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}

function fm_flashes(): array {
    fm_session_start();
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function fm_layout_head(string $title): void {
    $cssVer = @filemtime(__DIR__ . '/../assets/style.css') ?: '1';
    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="' . fm_lang() . '">' . "\n";
    echo '<head>' . "\n";
    echo '  <meta charset="UTF-8">' . "\n";
    echo '  <meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '  <title>' . h($title) . ' | Muse Chooses Mail</title>' . "\n";
    echo '  <link rel="stylesheet" href="assets/style.css?v=' . $cssVer . '">' . "\n";
    echo '</head>' . "\n";
    echo '<body>' . "\n";
    echo '<header class="topbar">' . "\n";
    echo '  <div class="topbar-in">' . "\n";
    echo '    <a class="brand" href="index.php"><img class="brand-icon" src="assets/mouse-cheese.webp" alt=""> Muse Chooses Mail</a>' . "\n";
    if (fm_is_logged_in()) {
        echo '    <nav>' . "\n";
        echo '      <a href="index.php">' . h(fm_t('ダッシュボード')) . '</a>' . "\n";
        echo '      <a href="settings.php">' . h(fm_t('設定')) . '</a>' . "\n";
        echo '      <a href="logout.php">' . h(fm_t('ログアウト')) . '</a>' . "\n";
        echo '    </nav>' . "\n";
    }
    echo '  </div>' . "\n";
    echo '</header>' . "\n";
    echo '<main class="wrap">' . "\n";
    foreach (fm_flashes() as $f) {
        echo '<div class="flash ' . h($f['type']) . '">' . h($f['msg']) . '</div>' . "\n";
    }
}

function fm_layout_foot(): void {
    echo '</main>' . "\n";
    echo '<footer class="foot">✦ Muse Chooses Mail v' . FM_VERSION . ' ✦' . fm_lang_links() . '</footer>' . "\n";
    // v2.9: 管理画面の更新はすべて非同期（画面遷移しない）。form.fm-ajax を横取りして
    // JSON で結果を受け取り、.save-status に表示する。data-reload="CSSセレクタ" で
    // 指定要素の中身を最新HTMLと差し替え、data-remove-row で対象行/ブロックを消す。
    $fmJs = ['updating' => fm_t('更新中…'), 'updated' => fm_t('更新しました。'), 'failed' => fm_t('更新できませんでした。'), 'failedNet' => fm_t('更新できませんでした（通信エラー）。')];
    echo '<script>window.FM_I18N = ' . json_encode($fmJs, JSON_UNESCAPED_UNICODE) . ';</script>' . "\n";
    echo <<<'JS'
<script>
document.addEventListener('submit', function(ev){
  var form = ev.target.closest ? ev.target.closest('form.fm-ajax') : null;
  if (!form || ev.defaultPrevented) return;
  ev.preventDefault();
  var status = form.querySelector('.save-status');
  var fd;
  try { fd = new FormData(form, ev.submitter || undefined); }
  catch (e) { fd = new FormData(form); if (ev.submitter && ev.submitter.name) fd.append(ev.submitter.name, ev.submitter.value); }
  fd.append('ajax', '1');
  if (status) status.textContent = window.FM_I18N.updating;
  fetch(form.getAttribute('action') || location.pathname, {method: 'POST', body: fd, credentials: 'same-origin'})
    .then(function(r){ return r.json(); })
    .then(function(j){
      if (status) status.textContent = j.ok ? ('✓ ' + (j.msg || window.FM_I18N.updated)) : ('⚠ ' + (j.msg || window.FM_I18N.failed));
      if (!j.ok) return;
      if (form.dataset.removeRow) {
        var block = form.closest('[data-mail-block]') || form.closest('tr');
        if (block) block.remove();
      }
      if (form.dataset.reload && j.reload !== false) {
        fetch(location.href, {credentials: 'same-origin'}).then(function(r){ return r.text(); }).then(function(html){
          var doc = new DOMParser().parseFromString(html, 'text/html');
          var cur = document.querySelectorAll(form.dataset.reload);
          var fresh = doc.querySelectorAll(form.dataset.reload);
          cur.forEach(function(el, i){ if (fresh[i]) el.innerHTML = fresh[i].innerHTML; });
        }).catch(function(){});
      }
    })
    .catch(function(){ if (status) status.textContent = '⚠ ' + window.FM_I18N.failedNet; });
});
// カードの見出し（h2）クリックで畳む／開く（v2.10）。h2 の無いカード
// （ダッシュボードの件数カード等）は対象外で、常に開いたまま。
document.querySelectorAll('.card').forEach(function(card){
  var h2 = card.querySelector(':scope > h2');
  if (!h2) return;
  card.classList.add('collapsible');
  h2.addEventListener('click', function(){ card.classList.toggle('collapsed'); });
});
</script>
JS;
    echo '</body></html>';
}
