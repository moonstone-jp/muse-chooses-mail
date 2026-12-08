<?php
// Muse Chooses Mail DBスキーマ作成（MySQL / SQLite 両対応）
declare(strict_types=1);

function fm_create_tables(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $id = 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    } else {
        $id = 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $engine = '';
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS admins (
        id $id,
        username VARCHAR(100) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        created_at VARCHAR(30) NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        k VARCHAR(100) PRIMARY KEY,
        v TEXT
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS accounts (
        id $id,
        name VARCHAR(100) NOT NULL,
        host VARCHAR(255) NOT NULL,
        port INT NOT NULL DEFAULT 993,
        encryption VARCHAR(10) NOT NULL DEFAULT 'ssl',
        username VARCHAR(255) NOT NULL,
        password_enc TEXT NOT NULL,
        action_mode VARCHAR(10) NOT NULL DEFAULT 'junk',
        enabled INT NOT NULL DEFAULT 1,
        last_uid INT NOT NULL DEFAULT 0,
        last_run_at VARCHAR(30) NULL,
        last_status VARCHAR(255) NULL,
        created_at VARCHAR(30) NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rules (
        id $id,
        field VARCHAR(10) NOT NULL,
        match_type VARCHAR(10) NOT NULL,
        pattern TEXT NOT NULL,
        action VARCHAR(10) NOT NULL,
        priority INT NOT NULL DEFAULT 100,
        enabled INT NOT NULL DEFAULT 1,
        created_at VARCHAR(30) NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mail_logs (
        id $id,
        account_id INT NOT NULL,
        uid INT NOT NULL,
        from_addr VARCHAR(255) NULL,
        to_addr VARCHAR(255) NULL,
        subject TEXT NULL,
        mail_date VARCHAR(60) NULL,
        verdict VARCHAR(10) NOT NULL,
        rule_id INT NULL,
        reason VARCHAR(255) NULL,
        processed_at VARCHAR(30) NOT NULL
    )$engine");
    // v2: 巡回は「未判定」で貯めるだけにし、判定（要/不要）は Muse が行う
    if ($driver === 'mysql') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pending_mails (
            id $id,
            account_id INT NOT NULL,
            uid INT NOT NULL,
            folder VARCHAR(255) NOT NULL DEFAULT 'INBOX',
            message_id VARCHAR(255) NULL,
            from_addr VARCHAR(255) NULL,
            to_addr VARCHAR(255) NULL,
            subject TEXT NULL,
            mail_date VARCHAR(60) NULL,
            body_excerpt TEXT NULL,
            raw_path VARCHAR(255) NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            judge_reason VARCHAR(255) NULL,
            current_folder VARCHAR(255) NULL,
            moved_to VARCHAR(255) NULL,
            moved_at VARCHAR(30) NULL,
            move_error VARCHAR(255) NULL,
            purged_at VARCHAR(30) NULL,
            collected_at VARCHAR(30) NOT NULL,
            judged_at VARCHAR(30) NULL,
            UNIQUE KEY uq_pending_account_folder_uid (account_id, folder, uid),
            KEY idx_pending_message_id (message_id)
        )$engine");
    }
    // v2.6: フォルダごとの収集開始点（UID はフォルダごとに独立した連番のため）
    // v2.7: policy（watch/report/ignore/undecided）と件数の記録を追加
    $pdo->exec("CREATE TABLE IF NOT EXISTS folder_state (
        account_id INT NOT NULL,
        folder VARCHAR(255) NOT NULL,
        uidvalidity BIGINT NOT NULL DEFAULT 0,
        last_uid INT NOT NULL DEFAULT 0,
        last_run_at VARCHAR(30) NULL,
        policy VARCHAR(12) NOT NULL DEFAULT 'undecided',
        messages INT NOT NULL DEFAULT 0,
        first_messages INT NULL,
        PRIMARY KEY (account_id, folder)
    )$engine");
}

/**
 * v2.6 への移行（既存インストール向け、冪等）。
 * pending_mails に folder / message_id 列を足し、一意キーを
 * (account_id, uid) から (account_id, folder, uid) へ付け替える。
 */
function fm_migrate_v26(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    try {
        if ($driver === 'mysql') {
            $hasCol = function (string $col) use ($pdo): bool {
                $st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pending_mails' AND COLUMN_NAME = ?");
                $st->execute([$col]);
                return (int)$st->fetchColumn() > 0;
            };
            if (!$hasCol('folder')) $pdo->exec("ALTER TABLE pending_mails ADD COLUMN folder VARCHAR(255) NOT NULL DEFAULT 'INBOX'");
            if (!$hasCol('message_id')) $pdo->exec("ALTER TABLE pending_mails ADD COLUMN message_id VARCHAR(255) NULL");
            $hasIdx = function (string $name) use ($pdo): bool {
                $st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pending_mails' AND INDEX_NAME = ?");
                $st->execute([$name]);
                return (int)$st->fetchColumn() > 0;
            };
            if (!$hasIdx('idx_pending_message_id')) $pdo->exec("ALTER TABLE pending_mails ADD INDEX idx_pending_message_id (message_id)");
            if ($hasIdx('uq_pending_account_uid')) $pdo->exec("ALTER TABLE pending_mails DROP INDEX uq_pending_account_uid");
            if (!$hasIdx('uq_pending_account_folder_uid')) $pdo->exec("ALTER TABLE pending_mails ADD UNIQUE KEY uq_pending_account_folder_uid (account_id, folder, uid)");
        } else {
            $cols = [];
            foreach ($pdo->query('PRAGMA table_info(pending_mails)') as $r) $cols[] = $r['name'];
            if (!in_array('folder', $cols, true)) $pdo->exec("ALTER TABLE pending_mails ADD COLUMN folder VARCHAR(255) NOT NULL DEFAULT 'INBOX'");
            if (!in_array('message_id', $cols, true)) $pdo->exec("ALTER TABLE pending_mails ADD COLUMN message_id VARCHAR(255) NULL");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pending_message_id ON pending_mails (message_id)");
            $pdo->exec("DROP INDEX IF EXISTS uq_pending_account_uid");
            $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_pending_account_folder_uid ON pending_mails (account_id, folder, uid)");
        }
    } catch (Throwable $e) {
        error_log('Muse Chooses Mail v2.6 migration failed: ' . $e->getMessage());
    }
}

/**
 * v2.7 への移行（既存インストール向け、冪等）。
 * - accounts.action_mode（junk=迷惑フォルダ移動 / report=判定だけ）
 * - folder_state.policy / messages / first_messages（フォルダ方針と新規フォルダ検出）
 * - pending_mails.current_folder / moved_to / moved_at / move_error（移動の追跡）
 * 既存の folder_state 行は policy='watch' にする（v2.6 までの「全フォルダ収集＋判定」の
 * 動作をそのまま維持するため）。新しいフォルダは 'undecided' で登録され、利用者の
 * 確認が取れるまで収集しない。
 */
function fm_migrate_v27(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $addCol = function (string $table, string $col, string $ddl) use ($pdo, $driver): bool {
        if ($driver === 'mysql') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $st->execute([$table, $col]);
            if ((int)$st->fetchColumn() === 0) { $pdo->exec("ALTER TABLE $table ADD COLUMN $ddl"); return true; }
            return false;
        }
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info($table)") as $r) $cols[] = $r['name'];
        if ($cols && !in_array($col, $cols, true)) { $pdo->exec("ALTER TABLE $table ADD COLUMN $ddl"); return true; }
        return false;
    };
    try {
        $addCol('accounts', 'action_mode', "action_mode VARCHAR(10) NOT NULL DEFAULT 'junk'");
        $policyJustAdded = $addCol('folder_state', 'policy', "policy VARCHAR(12) NOT NULL DEFAULT 'undecided'");
        $addCol('folder_state', 'messages', "messages INT NOT NULL DEFAULT 0");
        $addCol('folder_state', 'first_messages', "first_messages INT NULL");
        $addCol('pending_mails', 'current_folder', "current_folder VARCHAR(255) NULL");
        $addCol('pending_mails', 'current_uid', "current_uid INT NULL");
        $addCol('pending_mails', 'moved_to', "moved_to VARCHAR(255) NULL");
        $addCol('pending_mails', 'moved_at', "moved_at VARCHAR(30) NULL");
        $addCol('pending_mails', 'move_error', "move_error VARCHAR(255) NULL");
        $addCol('pending_mails', 'purged_at', "purged_at VARCHAR(30) NULL");
        // 既存フォルダは従来動作（監視する）を維持する。ただしこれは policy 列を
        // 今回初めて足したときだけ。以後の実行で undecided を潰してはいけない
        if ($policyJustAdded) {
            $pdo->exec("UPDATE folder_state SET policy = 'watch' WHERE policy = 'undecided'");
        }
        // 移動前は「現在フォルダ＝収集元フォルダ」「現在UID＝収集時UID」。
        // uid/folder は収集時の身元として不変に保ち、現在位置は current_* で追う
        $pdo->exec("UPDATE pending_mails SET current_folder = folder WHERE current_folder IS NULL");
        $pdo->exec("UPDATE pending_mails SET current_uid = uid WHERE current_uid IS NULL");
    } catch (Throwable $e) {
        error_log('Muse Chooses Mail v2.7 migration failed: ' . $e->getMessage());
    }
}

/** v3.8: 転送機能の廃止に伴い、forward モードのアカウントを junk に寄せる（冪等） */
function fm_migrate_v38(PDO $pdo): void {
    try {
        $pdo->exec("UPDATE accounts SET action_mode = 'junk' WHERE action_mode = 'forward'");
    } catch (Throwable $e) {
        error_log('Muse Chooses Mail v3.8 migration failed: ' . $e->getMessage());
    }
}

/** v3.8.1: 転送機能の名残のカラムと設定キーを DB から落とす（冪等・存在チェック付き） */
function fm_migrate_v39(PDO $pdo): void {
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $drops = [
            'accounts' => ['forward_to', 'subject_tag'],
            'pending_mails' => ['forward_error', 'forwarded_at'],
        ];
        foreach ($drops as $table => $cols) {
            $existing = [];
            if ($driver === 'mysql') {
                $st = $pdo->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $st->execute([$table]);
                $existing = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
            } else {
                foreach ($pdo->query("PRAGMA table_info($table)") as $r) $existing[] = (string)$r['name'];
            }
            foreach ($cols as $col) {
                if (in_array($col, $existing, true)) {
                    $pdo->exec("ALTER TABLE $table DROP COLUMN $col");
                }
            }
        }
        $pdo->exec("DELETE FROM settings WHERE k IN ('forward_enabled','default_forward_to','sender_email','smtp_account_id','smtp_host','smtp_port','smtp_secure')");
    } catch (Throwable $e) {
        error_log('Muse Chooses Mail v3.8.1 migration failed: ' . $e->getMessage());
    }
}

/** 既存インストール向け: pending_mails が無ければ作る（SQLite は UNIQUE KEY 構文が違うので分岐） */
function fm_ensure_pending_table(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        fm_create_tables($pdo);
        fm_migrate_v26($pdo);
        fm_migrate_v27($pdo);
        fm_migrate_v38($pdo);
        fm_migrate_v39($pdo);
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS pending_mails (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        account_id INT NOT NULL,
        uid INT NOT NULL,
        from_addr VARCHAR(255) NULL,
        to_addr VARCHAR(255) NULL,
        subject TEXT NULL,
        mail_date VARCHAR(60) NULL,
        body_excerpt TEXT NULL,
        raw_path VARCHAR(255) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        judge_reason VARCHAR(255) NULL,
        collected_at VARCHAR(30) NOT NULL,
        judged_at VARCHAR(30) NULL
    )");
    // 旧 (account_id, uid) ユニークは作らない。v2.6 で (account_id, folder, uid) に
    // 移行済みで、ここで旧索引を作り直すとフォルダ違いの同 UID が実在するDBで
    // プロセス起動のたびに例外になる（v2.7 のスモークテストで検出）
    // MySQL 側の mail_logs 等も含め、他テーブルは fm_create_tables が IF NOT EXISTS で担保
    fm_create_tables($pdo);
    fm_migrate_v26($pdo);
    fm_migrate_v27($pdo);
    fm_migrate_v38($pdo);
    fm_migrate_v39($pdo);
}
