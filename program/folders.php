<?php
// Muse Chooses Mail フォルダ方針の管理（v2.7〜）
// 実体は lib/partials/folders_logic.php / folders_body.php（設定＞監視アカウントのサブタブと共用）
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

$fmFoldersRedirect = 'folders.php';
require __DIR__ . '/lib/partials/folders_logic.php';

fm_layout_head('フォルダ方針');
?>
<h1>フォルダ方針</h1>
<?php require __DIR__ . '/lib/partials/folders_body.php'; ?>
<?php fm_layout_foot(); ?>
