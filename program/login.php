<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

if (!fm_installed()) fm_redirect('install.php');
if (fm_is_logged_in()) fm_redirect('index.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    fm_csrf_check();
    $u = trim($_POST['username'] ?? '');
    $p = $_POST['password'] ?? '';
    $st = fm_db()->prepare('SELECT * FROM admins WHERE username = ?');
    $st->execute([$u]);
    $admin = $st->fetch();
    if ($admin && password_verify($p, $admin['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['admin_name'] = $admin['username'];
        fm_redirect('index.php');
    }
    $error = fm_t('ユーザー名またはパスワードが違います。');
}
fm_session_start();
?>
<!DOCTYPE html>
<html lang="<?= h(fm_lang()) ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h(fm_t('ログイン')) ?> | Muse Chooses Mail</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body class="login-simple">
<main class="login-main">
  <div class="login-box">
    <img class="login-mark" src="assets/mouse-cheese.webp" alt="">
    <h1 class="login-wordmark">Muse Chooses Mail</h1>
    <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
    <form method="post">
      <?= fm_csrf_field() ?>
      <div class="row"><label><?= h(fm_t('ユーザー名')) ?></label><input type="text" name="username" required autocomplete="username"></div>
      <div class="row"><label><?= h(fm_t('パスワード')) ?></label><input type="password" name="password" required autocomplete="current-password"></div>
      <button class="btn login-btn" type="submit"><?= h(fm_t('ログイン')) ?></button>
    </form>
    <p class="login-version">Muse Chooses Mail v<?= FM_VERSION ?></p>
  </div>
</main>
<?= fm_lang_links() ?>
</body>
</html>
