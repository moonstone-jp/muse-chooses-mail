<?php
$fmSelf = 'accounts.php';
require __DIR__ . '/lib/partials/accounts_logic.php';
fm_layout_head('アカウント管理');
require __DIR__ . '/lib/partials/accounts_body.php';
fm_layout_foot();
