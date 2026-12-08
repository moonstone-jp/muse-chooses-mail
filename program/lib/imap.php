<?php
// Muse Chooses Mail Pure PHP IMAPクライアント（imap拡張不要）
// 対応: ssl / starttls / none, LOGIN, EXAMINE, UID SEARCH, UID FETCH (BODY.PEEK[])
// v2.6: LIST / STATUS / 任意フォルダの EXAMINE / ヘッダ先行 FETCH を追加（全フォルダ収集）
declare(strict_types=1);

class FmImapException extends RuntimeException {}

class FmImap {
    /** @var resource */
    private $sock;
    private int $seq = 0;

    public function __construct(string $host, int $port, string $encryption, int $timeout = 30) {
        $transport = ($encryption === 'ssl') ? 'ssl' : 'tcp';
        $remote = $transport . '://' . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $errno = 0; $errstr = '';
        $this->sock = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($this->sock === false) {
            throw new FmImapException("接続できませんでした: $errstr ($errno)");
        }
        stream_set_timeout($this->sock, $timeout);
        $greet = $this->readLine();
        if (strpos($greet, '* OK') !== 0) {
            throw new FmImapException('IMAPサーバーの応答が不正です: ' . trim($greet));
        }
        if ($encryption === 'starttls') {
            $this->command('STARTTLS');
            if (!stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new FmImapException('STARTTLS の開始に失敗しました');
            }
        }
    }

    private function readLine(): string {
        $line = fgets($this->sock);
        if ($line === false) {
            $meta = stream_get_meta_data($this->sock);
            if (!empty($meta['timed_out'])) throw new FmImapException('サーバーの応答がタイムアウトしました');
            throw new FmImapException('サーバーから切断されました');
        }
        return $line;
    }

    /** タグ付きコマンドを送り、完了応答まで読み切って応答行を返す */
    private function command(string $cmd): array {
        $tag = 'A' . (++$this->seq);
        fwrite($this->sock, $tag . ' ' . $cmd . "\r\n");
        $lines = [];
        while (true) {
            $line = $this->readLine();
            $lines[] = $line;
            if (strpos($line, $tag . ' OK') === 0) break;
            if (strpos($line, $tag . ' NO') === 0 || strpos($line, $tag . ' BAD') === 0) {
                // LOGIN コマンドにはパスワードが含まれるため、エラー表示では必ず伏せる
                $shown = preg_match('/^\s*LOGIN\b/i', $cmd) ? 'LOGIN ***' : $cmd;
                throw new FmImapException('コマンドが拒否されました (' . $shown . '): ' . trim($line));
            }
        }
        return $lines;
    }

    private static function quote(string $s): string {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    public function login(string $user, string $pass): void {
        $this->command('LOGIN ' . self::quote($user) . ' ' . self::quote($pass));
    }

    public function examineInbox(): void {
        $this->command('EXAMINE ' . self::quote('INBOX'));
    }

    /** IMAPのクォート文字列のエスケープ（\" と \\）を戻す */
    private static function unquote(string $s): string {
        return (string)preg_replace('/\\\\(.)/s', '$1', $s);
    }

    /**
     * フォルダ一覧を返す（v2.6: 全フォルダ収集）。
     * 各要素: ['name' => フォルダ名（サーバ表記＝modified UTF-7 のまま。コマンドにはこのまま使う）,
     *          'separator' => 区切り文字|null, 'flags' => 属性（小文字）, 'noselect' => bool]
     */
    public function listFolders(): array {
        $lines = $this->command('LIST "" "*"');
        $folders = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (!preg_match('/^\* LIST \((.*?)\)\s+(?:"((?:[^"\\\\]|\\\\.)*)"|NIL)\s+(.+)$/i', $line, $m)) continue;
            $flags = [];
            foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $f) {
                if ($f !== '') $flags[] = strtolower($f);
            }
            $sep = (($m[2] ?? '') !== '') ? self::unquote($m[2]) : null;
            $nameRaw = trim($m[3]);
            if (strlen($nameRaw) >= 2 && $nameRaw[0] === '"') {
                $name = self::unquote(substr($nameRaw, 1, -1));
            } else {
                $name = $nameRaw;
            }
            if ($name === '') continue;
            $folders[] = [
                'name' => $name,
                'separator' => $sep,
                'flags' => $flags,
                'noselect' => in_array('\\noselect', $flags, true),
            ];
        }
        return $folders;
    }

    /** 任意フォルダを EXAMINE し、[uidvalidity, exists] を返す（v2.6） */
    public function examineFolder(string $folder): array {
        $lines = $this->command('EXAMINE ' . self::quote($folder));
        $info = ['uidvalidity' => 0, 'exists' => 0];
        foreach ($lines as $line) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $line, $mm)) $info['uidvalidity'] = (int)$mm[1];
            if (preg_match('/^\* (\d+) EXISTS/i', trim($line), $mm)) $info['exists'] = (int)$mm[1];
        }
        return $info;
    }

    /** タグ付きコマンドを送り、成否と応答行を返す（例外を投げない版。v2.7: MOVE の可否判定用） */
    private function commandRaw(string $cmd): array {
        $tag = 'A' . (++$this->seq);
        fwrite($this->sock, $tag . ' ' . $cmd . "\r\n");
        $lines = [];
        while (true) {
            $line = $this->readLine();
            $lines[] = $line;
            if (strpos($line, $tag . ' OK') === 0) return [true, $lines];
            if (strpos($line, $tag . ' NO') === 0 || strpos($line, $tag . ' BAD') === 0) return [false, $lines];
        }
    }

    /** 任意フォルダを書き込み可能で開く（v2.7: 移動用） */
    public function selectFolder(string $folder): void {
        $this->command('SELECT ' . self::quote($folder));
    }

    /** UID MOVE を試す。サーバが対応していて成功したら true（v2.7） */
    public function uidMove(int $uid, string $destFolder): bool {
        [$ok] = $this->commandRaw('UID MOVE ' . $uid . ' ' . self::quote($destFolder));
        return $ok;
    }

    /**
     * MOVE 非対応サーバ向け: COPY → \Deleted → EXPUNGE で移動する（v2.7）。
     * 戻り値: 移動先での新しい UID（COPYUID が取れた場合）または null。
     * 失敗時は例外。
     */
    public function uidCopyStoreDelete(int $uid, string $destFolder): ?int {
        [$ok, $lines] = $this->commandRaw('UID COPY ' . $uid . ' ' . self::quote($destFolder));
        if (!$ok) throw new FmImapException('COPY が拒否されました: ' . trim((string)end($lines)));
        $newUid = null;
        foreach ($lines as $line) {
            if (preg_match('/\[COPYUID\s+\d+\s+\d+\s+(\d+)\]/i', $line, $m)) $newUid = (int)$m[1];
        }
        $this->command('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Deleted)');
        $this->command('EXPUNGE');
        return $newUid;
    }

    /** 1通だけを完全削除する（v2.8: お掃除用）。UID EXPUNGE が使えればその UID だけを消す */
    public function uidDeletePurge(int $uid): void {
        $this->command('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Deleted)');
        [$ok] = $this->commandRaw('UID EXPUNGE ' . $uid);
        if (!$ok) $this->command('EXPUNGE'); // UIDPLUS 非対応サーバでは通常の EXPUNGE（他の \Deleted も対象になる）
    }

    /** Message-ID で UID を探す（移動後の新しい UID 特定用、v2.7） */
    public function searchByMessageId(string $messageId): array {
        $mid = str_replace(['"', '\\', "\r", "\n"], '', $messageId);
        if ($mid === '') return [];
        $lines = $this->command('UID SEARCH HEADER MESSAGE-ID ' . self::quote($mid));
        $uids = [];
        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH(.*)$/', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $n) {
                    if ($n !== '' && ctype_digit($n)) $uids[] = (int)$n;
                }
            }
        }
        return $uids;
    }

    /** フォルダの STATUS（開かずに件数・次のUID・UIDVALIDITYだけ聞く軽い確認、v2.6） */
    public function statusFolder(string $folder): array {
        $lines = $this->command('STATUS ' . self::quote($folder) . ' (MESSAGES UIDNEXT UIDVALIDITY)');
        $info = ['messages' => 0, 'uidnext' => 0, 'uidvalidity' => 0];
        foreach ($lines as $line) {
            $line = trim($line);
            if (strpos($line, '* STATUS') !== 0) continue;
            if (!preg_match('/\(([^()]*)\)\s*$/', $line, $m)) continue;
            foreach (preg_match_all('/(MESSAGES|UIDNEXT|UIDVALIDITY)\s+(\d+)/i', $m[1], $mm, PREG_SET_ORDER) ? $mm : [] as $kv) {
                $info[strtolower($kv[1])] = (int)$kv[2];
            }
        }
        return $info;
    }

    /** lastUid より大きい UID の一覧を返す */
    public function searchNewUids(int $lastUid): array {
        $from = $lastUid + 1;
        $lines = $this->command("UID SEARCH UID {$from}:*");
        $uids = [];
        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH(.*)$/', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $n) {
                    if ($n !== '' && ctype_digit($n) && (int)$n > $lastUid) $uids[] = (int)$n;
                }
            }
        }
        sort($uids);
        return $uids;
    }

    /** 受信箱の最大 UID を返す（空なら 0） */
    public function maxUid(): int {
        $lines = $this->command('UID SEARCH ALL');
        $max = 0;
        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH(.*)$/', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $n) {
                    if ($n !== '' && ctype_digit($n)) $max = max($max, (int)$n);
                }
            }
        }
        return $max;
    }

    /** INTERNALDATE が指定日（IMAP日付形式）より前の UID 一覧を返す（お掃除・全体モード用） */
    public function searchBefore(string $imapDate): array {
        $lines = $this->command('UID SEARCH BEFORE ' . self::quote($imapDate));
        $uids = [];
        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH(.*)$/', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $n) {
                    if ($n !== '' && ctype_digit($n)) $uids[] = (int)$n;
                }
            }
        }
        sort($uids);
        return $uids;
    }

    /** メッセージ全文（RFC822）を取得する。既読フラグは付けない */
    public function fetchRaw(int $uid): string {
        return $this->fetchLiteral("UID FETCH {$uid} (BODY.PEEK[])");
    }

    /** ヘッダだけを取得する（v2.6: Message-ID で重複排除するため、本文より先に取る） */
    public function fetchHeaders(int $uid): string {
        return $this->fetchLiteral("UID FETCH {$uid} (BODY.PEEK[HEADER.FIELDS (MESSAGE-ID FROM TO SUBJECT DATE)])");
    }

    /** UID FETCH を送り、応答の最初のリテラル（{n} バイトブロック）の中身を返す */
    private function fetchLiteral(string $fetchCmd): string {
        $tag = 'A' . (++$this->seq);
        fwrite($this->sock, $tag . ' ' . $fetchCmd . "\r\n");
        $raw = '';
        $literal = null;
        while (true) {
            $line = $this->readLine();
            if ($literal === null && preg_match('/\{(\d+)\}\s*$/', rtrim($line), $m)) {
                $literal = (int)$m[1];
                $buf = '';
                while (strlen($buf) < $literal) {
                    $chunk = fread($this->sock, $literal - strlen($buf));
                    if ($chunk === false || $chunk === '') {
                        $meta = stream_get_meta_data($this->sock);
                        if (!empty($meta['timed_out'])) throw new FmImapException('メッセージの読み取りがタイムアウトしました');
                        throw new FmImapException('メッセージの読み取りに失敗しました');
                    }
                    $buf .= $chunk;
                }
                $raw = $buf;
                continue;
            }
            if (strpos($line, $tag . ' OK') === 0) break;
            if (strpos($line, $tag . ' NO') === 0 || strpos($line, $tag . ' BAD') === 0) {
                throw new FmImapException('FETCH が拒否されました: ' . trim($line));
            }
        }
        return $raw;
    }

    public function logout(): void {
        try { $this->command('LOGOUT'); } catch (Throwable $e) { /* 切断時は無視 */ }
        if (is_resource($this->sock)) fclose($this->sock);
    }
}

/** 受信箱の最大 UID を取得する（失敗時は null）。登録時点の既存メールを初回巡回で全件処理しないための開始点取得用 */
function fm_imap_max_uid(string $host, int $port, string $encryption, string $user, string $pass): ?int {
    try {
        $imap = new FmImap($host, $port, $encryption, 20);
        $imap->login($user, $pass);
        $imap->examineInbox();
        $max = $imap->maxUid();
        $imap->logout();
        return $max;
    } catch (Throwable $e) {
        return null;
    }
}

/** IMAP 接続テスト（ログインできれば true とメッセージを返す） */
function fm_imap_test(string $host, int $port, string $encryption, string $user, string $pass): array {
    try {
        $imap = new FmImap($host, $port, $encryption, 20);
        $imap->login($user, $pass);
        $imap->examineInbox();
        $imap->logout();
        return [true, fm_t('接続できました（ログイン成功）')];
    } catch (Throwable $e) {
        $m = $e->getMessage();
        if ($host === 'imap.gmail.com' && preg_match('/AUTHENTICATIONFAILED|Empty username/i', $m)) {
            $m .= fm_t('（Gmail は通常のパスワードでは接続できません。アプリパスワード（16桁）が必要です）');
        }
        return [false, $m];
    }
}

/** IMAP の modified UTF-7 フォルダ名を表示・照合用の UTF-8 に直す（v2.6） */
function fm_folder_display(string $name): string {
    if ($name === 'INBOX') return 'INBOX';
    if (function_exists('mb_convert_encoding')) {
        $d = @mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
        if ($d !== false && $d !== '') return $d;
    }
    return $name;
}
