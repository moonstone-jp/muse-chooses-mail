<?php
// Muse Chooses Mail 収集・判定後処理（迷惑フォルダへの移動・救済）・お掃除
declare(strict_types=1);

require_once __DIR__ . '/imap.php';
require_once __DIR__ . '/parse.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/schema.php';

/** 有効なルールを優先度順に返す */
function fm_rules(): array {
    $st = fm_db()->query('SELECT * FROM rules WHERE enabled = 1 ORDER BY priority ASC, id ASC');
    return $st->fetchAll();
}

/** 1通をルール判定する。[verdict, rule_id|null, reason] を返す */
function fm_judge(array $rules, array $fields): array {
    foreach ($rules as $r) {
        $target = $fields[$r['field']] ?? '';
        $pat = $r['pattern'];
        $hit = false;
        switch ($r['match_type']) {
            case 'contains': $hit = $pat !== '' && mb_stripos($target, $pat) !== false; break;
            case 'equals':   $hit = mb_strtolower(trim($target)) === mb_strtolower(trim($pat)); break;
            case 'domain':
                $addr = fm_extract_addr($target);
                $dom = strtolower(substr(strrchr($addr, '@') ?: '', 1));
                $hit = $dom !== '' && $dom === strtolower(ltrim(trim($pat), '@'));
                break;
            case 'regex':
                $hit = @preg_match($pat, $target) === 1;
                break;
        }
        if ($hit) {
            return [$r['action'], (int)$r['id'], 'ルール#' . $r['id'] . '（' . $r['field'] . ' ' . $r['match_type'] . ': ' . $pat . '）'];
        }
    }
    return ['keep', null, 'デフォルト（要）'];
}

/** DBの VARCHAR 桁あふれ（MySQL strict の 22001）で処理が死なないよう切り詰める */
function fm_trunc(string $s, int $len): string {
    return mb_strlen($s) > $len ? mb_substr($s, 0, $len) : $s;
}

/** 文字コードが壊れたメールでも MySQL strict の 1366 で落ちないよう、不正なバイト列を取り除く */
function fm_clean_utf8(string $s): string {
    if ($s === '') return $s;
    $out = iconv('UTF-8', 'UTF-8//IGNORE', $s);
    return $out === false ? '' : $out;
}

/** 判定用に保存する本文。末尾のリンク先リストが本文の切り詰めで消えないよう、本文と分けて詰める */
function fm_body_for_store(string $bodyText): string {
    $s = fm_clean_utf8($bodyText);
    $mark = "\n\n【リンク先】\n";
    $pos = strrpos($s, $mark);
    if ($pos === false) {
        return fm_trunc($s, 4000);
    }
    return fm_trunc(substr($s, 0, $pos), 4000) . fm_trunc(substr($s, $pos), 3000);
}

/** 1回の巡回で1アカウントあたり処理する上限（大量バックログでの長時間占有を防ぐ） */
const FM_MAX_PER_RUN = 50;

/** Message-ID ヘッダを重複排除キー用に正規化する（<> を外し、前後空白を除く） */
function fm_normalize_message_id(string $h): string {
    $h = trim($h);
    if (preg_match('/<([^>]*)>/', $h, $m)) $h = trim($m[1]);
    return fm_trunc($h, 250);
}

/** 収集から除外するフォルダ名（末尾セグメント照合用・小文字）。設定 exclude_folders で追加可 */
function fm_default_excluded_segments(): array {
    return ['trash', 'deleted messages', 'deleted', 'ゴミ箱',
            'drafts', '下書き',
            'sent', 'sent messages', 'sent mail', '送信済み', '送信済', '送信箱'];
}

/**
 * フォルダを収集対象から外すか（v2.6）。
 * ゴミ箱・下書き・送信済みは「受信メールが振り分けや誤判定で入る場所ではない」ため除外する。
 * 迷惑メール系（Junk / Spam）は誤判定で本物が入ることがあるため除外しない（改修案 3.4.1）。
 */
function fm_folder_excluded(array $folder): bool {
    if (!empty($folder['noselect'])) return true;
    $flags = $folder['flags'] ?? [];
    foreach (['\\trash', '\\drafts', '\\sent'] as $f) {
        if (in_array($f, $flags, true)) return true;
    }
    $display = fm_folder_display((string)$folder['name']);
    $segments = [$display];
    $sep = $folder['separator'] ?? null;
    if ($sep !== null && $sep !== '') {
        $parts = explode($sep, $display);
        $segments[] = (string)end($parts);
    } else {
        foreach (['.', '/'] as $s) {
            $parts = explode($s, $display);
            $segments[] = (string)end($parts);
        }
    }
    $excluded = fm_default_excluded_segments();
    $extra = (string)(fm_setting('exclude_folders', '') ?? '');
    foreach (preg_split('/[,\n]/', $extra) ?: [] as $x) {
        $x = trim($x);
        if ($x !== '') $excluded[] = mb_strtolower($x);
    }
    foreach ($segments as $seg) {
        if (in_array(mb_strtolower(trim($seg)), $excluded, true)) return true;
    }
    return false;
}

function fm_folder_state_get(PDO $db, int $accountId, string $folder): ?array {
    $st = $db->prepare('SELECT * FROM folder_state WHERE account_id = ? AND folder = ?');
    $st->execute([$accountId, $folder]);
    $r = $st->fetch();
    return $r ?: null;
}

/** 表示名（UTF-8）が迷惑メール系フォルダか（末尾セグメントで判定、v2.7） */
function fm_is_junk_display(string $display): bool {
    $parts = preg_split('/[\.\/]/', $display) ?: [$display];
    $last = mb_strtolower(trim((string)end($parts)));
    return in_array($last, ['junk', 'spam', 'junk mail', 'spam mail', 'bulk mail', 'meiwaku', '迷惑メール', '迷惑'], true);
}

/**
 * 新規フォルダの既定方針（v2.7）。
 * INBOX は「監視する」、迷惑メール系は「判定だけ」、それ以外は「未確認（収集しない）」。
 * 既存インストールの既存フォルダは移行で 'watch' になるため、ここが効くのは新規分だけ。
 */
function fm_folder_default_policy(string $rawName): string {
    if ($rawName === 'INBOX') return 'watch';
    if (fm_is_junk_display(fm_folder_display($rawName))) return 'report';
    return 'undecided';
}

function fm_folder_state_save(PDO $db, int $accountId, string $folder, int $uidvalidity, int $lastUid, ?int $messages = null): void {
    $now = date('Y-m-d H:i:s');
    $policy = fm_folder_default_policy($folder);
    $msg = $messages ?? 0;
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $upd = 'uidvalidity = VALUES(uidvalidity), last_uid = VALUES(last_uid), last_run_at = VALUES(last_run_at)';
        if ($messages !== null) $upd .= ', messages = VALUES(messages)';
        $db->prepare("INSERT INTO folder_state (account_id, folder, uidvalidity, last_uid, last_run_at, policy, messages, first_messages) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE $upd")
            ->execute([$accountId, $folder, $uidvalidity, $lastUid, $now, $policy, $msg, $msg]);
    } else {
        $upd = 'uidvalidity = excluded.uidvalidity, last_uid = excluded.last_uid, last_run_at = excluded.last_run_at';
        if ($messages !== null) $upd .= ', messages = excluded.messages';
        $db->prepare("INSERT INTO folder_state (account_id, folder, uidvalidity, last_uid, last_run_at, policy, messages, first_messages) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(account_id, folder) DO UPDATE SET $upd")
            ->execute([$accountId, $folder, $uidvalidity, $lastUid, $now, $policy, $msg, $msg]);
    }
}

/** 1フォルダ分を収集する（v2.6）。結果サマリーを返す */
function fm_collect_folder(FmImap $imap, PDO $db, array $account, array $folder): array {
    $accountId = (int)$account['id'];
    $rawName = (string)$folder['name'];
    $display = fm_folder_display($rawName);
    $out = ['processed' => 0, 'dups' => 0, 'errors' => 0, 'note' => ''];
    // まず STATUS で新着の有無だけを軽く確認する（フォルダを開かない）
    $status = $imap->statusFolder($rawName);
    $uidvalidity = (int)$status['uidvalidity'];
    $maxUid = max(0, (int)$status['uidnext'] - 1);
    $msgCount = (int)$status['messages'];
    $state = fm_folder_state_get($db, $accountId, $rawName);
    if ($state === null) {
        // 初めて見るフォルダは「いま」から開始する（過去メールは遡らない）。
        // ただし INBOX だけは従来の accounts.last_uid を引き継ぐ（移行直後の取りこぼし防止）
        $start = ($rawName === 'INBOX') ? (int)$account['last_uid'] : $maxUid;
        fm_folder_state_save($db, $accountId, $rawName, $uidvalidity, $start, $msgCount);
        if ($start >= $maxUid) return $out;
        $state = ['uidvalidity' => $uidvalidity, 'last_uid' => $start];
    }
    if ($uidvalidity !== 0 && (int)$state['uidvalidity'] !== 0 && $uidvalidity !== (int)$state['uidvalidity']) {
        // UIDVALIDITY が変わった（フォルダ再作成等）: UID の対応が壊れているため現在点から再開する
        fm_folder_state_save($db, $accountId, $rawName, $uidvalidity, $maxUid, $msgCount);
        $out['note'] = "フォルダ {$display} の UIDVALIDITY 変更のため開始点をリセット";
        return $out;
    }
    $lastUid = (int)$state['last_uid'];
    if ($maxUid <= $lastUid) {
        fm_folder_state_save($db, $accountId, $rawName, $uidvalidity !== 0 ? $uidvalidity : (int)$state['uidvalidity'], $lastUid, $msgCount);
        return $out;
    }
    $ex = $imap->examineFolder($rawName);
    if ((int)$ex['uidvalidity'] !== 0) $uidvalidity = (int)$ex['uidvalidity'];
    $uids = $imap->searchNewUids($lastUid);
    if (count($uids) > FM_MAX_PER_RUN) {
        $uids = array_slice($uids, 0, FM_MAX_PER_RUN);
        $out['note'] = "フォルダ {$display} は上限" . FM_MAX_PER_RUN . '件で打ち切り（残りは次回巡回）';
    }
    $mailDir = FM_STORAGE . '/mails';
    if (!is_dir($mailDir)) @mkdir($mailDir, 0770, true);
    // 原文ファイル名: UID はフォルダごとに独立した連番のため、フォルダ名のハッシュを含めて衝突を避ける
    $folderHash = substr(sha1($rawName), 0, 8);
    foreach ($uids as $uid) {
        try {
            // まずヘッダだけを取り、Message-ID で収集済みか確認する（本文の二重取得を防ぐ）
            $headRaw = $imap->fetchHeaders($uid);
            [$hOnly] = fm_parse_headers($headRaw);
            $messageId = fm_normalize_message_id(fm_header_text($hOnly, 'message-id'));
            $dup = false;
            if ($messageId !== '') {
                $st = $db->prepare('SELECT id FROM pending_mails WHERE account_id = ? AND message_id = ? LIMIT 1');
                $st->execute([$accountId, $messageId]);
                $dup = (bool)$st->fetch();
            }
            if ($dup) {
                $out['dups']++;
            } else {
                $raw = $imap->fetchRaw($uid);
                [$headers, $bodyPart] = fm_parse_headers($raw);
                $info = [
                    'from' => fm_header_text($headers, 'from'),
                    'to' => fm_header_text($headers, 'to'),
                    'subject' => fm_header_text($headers, 'subject'),
                    'date' => fm_header_text($headers, 'date'),
                ];
                if ($info['subject'] === '') $info['subject'] = '（件名なし）';
                // ヘッダ先行取得で Message-ID が取れなかった場合は本文側から取り直す
                if ($messageId === '') $messageId = fm_normalize_message_id(fm_header_text($headers, 'message-id'));
                $bodyText = fm_body_text($raw, $bodyPart, $headers);
                $rel = 'mails/a' . $accountId . '_f' . $folderHash . '_u' . $uid . '.eml';
                if (@file_put_contents(FM_STORAGE . '/' . $rel, $raw) === false) {
                    throw new RuntimeException('原文ファイルの保存に失敗しました');
                }
                try {
                    $db->prepare('INSERT INTO pending_mails (account_id, uid, folder, current_folder, current_uid, message_id, from_addr, to_addr, subject, mail_date, body_excerpt, raw_path, status, collected_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$accountId, $uid, $display, $display, $uid, $messageId !== '' ? $messageId : null, fm_trunc(fm_clean_utf8($info['from']), 250), fm_trunc(fm_clean_utf8($info['to']), 250), fm_clean_utf8($info['subject']), fm_trunc($info['date'], 58), fm_body_for_store($bodyText), $rel, 'pending', date('Y-m-d H:i:s')]);
                } catch (Throwable $insErr) {
                    // 重複（再収集）などはスキップ扱いにする
                    if (strpos($insErr->getMessage(), 'UNIQUE') === false && strpos($insErr->getMessage(), 'Duplicate') === false && strpos($insErr->getMessage(), 'duplicate') === false) throw $insErr;
                }
                $out['processed']++;
            }
        } catch (Throwable $mailErr) {
            $out['errors']++;
            error_log('Muse Chooses Mail per-mail error (' . $rawName . ' uid ' . $uid . '): ' . $mailErr->getMessage());
        }
        if ($uid > $lastUid) $lastUid = $uid;
        // 開始点を1通ごとに保存する（途中で止まっても処理済み分は再処理しない）
        fm_folder_state_save($db, $accountId, $rawName, $uidvalidity, $lastUid);
    }
    fm_folder_state_save($db, $accountId, $rawName, $uidvalidity, $lastUid, $msgCount);
    return $out;
}

/** 1アカウント分を巡回する（v2.6: 全フォルダ対象）。結果サマリーを返す */
function fm_collect_account(array $account): array {
    $db = fm_db();
    $result = ['processed' => 0, 'kept' => 0, 'dropped' => 0, 'error' => null, 'folders' => 0, 'mail_errors' => 0, 'held' => 0];
    try {
        fm_ensure_pending_table($db);
        $imap = new FmImap($account['host'], (int)$account['port'], $account['encryption']);
        $imap->login($account['username'], fm_decrypt($account['password_enc']));
        try {
            $folders = $imap->listFolders();
        } catch (Throwable $listErr) {
            $folders = [];
        }
        if (!$folders) {
            // LIST が使えないサーバでは INBOX のみで従来どおり動く
            $folders = [['name' => 'INBOX', 'separator' => null, 'flags' => [], 'noselect' => false]];
        }
        $notes = [];
        $inboxLastUid = (int)$account['last_uid'];
        foreach ($folders as $folder) {
            if (fm_folder_excluded($folder)) continue;
            // v2.7: フォルダ方針（folder_state.policy）。ignore は触らない。
            // undecided は「収集だけ」する（判定・移動はしない）。判定側が
            // folder_policy を見て対象から外す。件数は folder_state に記録され、
            // 「メールが入り始めた」検出（new_folders）に使われる
            $stateRow = fm_folder_state_get($db, (int)$account['id'], (string)$folder['name']);
            $policy = (string)($stateRow['policy'] ?? fm_folder_default_policy((string)$folder['name']));
            if ($policy === 'ignore') continue;
            $result['folders']++;
            try {
                $r = fm_collect_folder($imap, $db, $account, $folder);
                $result['processed'] += $r['processed'];
                $result['mail_errors'] += $r['errors'];
                if ($r['note'] !== '') $notes[] = $r['note'];
                if ($folder['name'] === 'INBOX') {
                    $st = fm_folder_state_get($db, (int)$account['id'], 'INBOX');
                    if ($st) $inboxLastUid = (int)$st['last_uid'];
                }
            } catch (Throwable $folderErr) {
                // 1フォルダの失敗でアカウント全体を止めない
                $result['mail_errors']++;
                error_log('Muse Chooses Mail folder error (' . $account['name'] . ' / ' . $folder['name'] . '): ' . $folderErr->getMessage());
            }
        }
        $imap->logout();
        $result['kept'] = $result['processed']; // 互換: 「収集数」として扱う
        $status = "収集{$result['processed']}件（未判定）/ 走査{$result['folders']}フォルダ";
        if (!empty($result['mail_errors'])) $status .= " / 処理エラー{$result['mail_errors']}件（スキップ）";
        foreach ($notes as $n) $status .= ' / ' . $n;
        $db->prepare('UPDATE accounts SET last_uid = ?, last_run_at = ?, last_status = ? WHERE id = ?')
            ->execute([$inboxLastUid, date('Y-m-d H:i:s'), fm_trunc($status, 250), (int)$account['id']]);
    } catch (Throwable $e) {
        $result['error'] = $e->getMessage();
        try {
            $db->prepare('UPDATE accounts SET last_run_at = ?, last_status = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s'), fm_trunc('エラー: ' . $e->getMessage(), 250), (int)$account['id']]);
        } catch (Throwable $updErr) {
            error_log('Muse Chooses Mail status update failed: ' . $updErr->getMessage());
        }
    }
    return $result;
}

/** フォルダ（表示名）の方針を返す。folder_state はサーバ表記で持つため表示名で照合する（v2.7） */
function fm_folder_policy_for(PDO $db, int $accountId, string $displayFolder): string {
    $st = $db->prepare('SELECT folder, policy FROM folder_state WHERE account_id = ?');
    $st->execute([$accountId]);
    foreach ($st->fetchAll() as $r) {
        if (fm_folder_display((string)$r['folder']) === $displayFolder) return (string)$r['policy'];
    }
    return 'watch';
}

/** LIST 結果から表示名に一致するフォルダ（サーバ表記）を探す（v2.7） */
function fm_resolve_raw_folder(array $folders, string $display): ?string {
    foreach ($folders as $f) {
        if (fm_folder_display((string)$f['name']) === $display) return (string)$f['name'];
    }
    return null;
}

/** LIST 結果から迷惑メールフォルダ（サーバ表記）を探す。\Junk 属性を最優先する（v2.7） */
function fm_find_junk_folder(array $folders): ?string {
    foreach ($folders as $f) {
        if (!empty($f['noselect'])) continue;
        if (in_array('\\junk', $f['flags'] ?? [], true)) return (string)$f['name'];
    }
    foreach ($folders as $f) {
        if (!empty($f['noselect'])) continue;
        if (fm_is_junk_display(fm_folder_display((string)$f['name']))) return (string)$f['name'];
    }
    return null;
}

/**
 * 判定済みメールを IMAP 上で移動する（v2.7）。
 * $destSpec: 'junk' = そのアカウントの迷惑メールフォルダ / 'inbox' = INBOX（救済）/
 *            'back' = 収集元フォルダへ戻す（取り消し）
 * 成功・失敗とも pending_mails の current_folder / moved_to / move_error に記録する。
 * 注意: MOVE 非対応サーバでは COPY+\Deleted+EXPUNGE で代替する。EXPUNGE は
 * フォルダ内の他の \Deleted 済みメールも一緒に消す（一般的なメールソフトと同じ挙動）。
 */
function fm_move_pending_mail(array $pm, string $destSpec): array {
    $db = fm_db();
    $id = (int)$pm['id'];
    $st = $db->prepare('SELECT * FROM accounts WHERE id = ?');
    $st->execute([(int)$pm['account_id']]);
    $account = $st->fetch();
    if (!$account) return ['ok' => false, 'error' => 'account not found'];
    $current = (string)($pm['current_folder'] ?? '') ?: (string)$pm['folder'];
    $original = (string)$pm['folder'];
    if ($current !== $original && empty($pm['current_uid'])) {
        return ['ok' => false, 'error' => '現在位置のUIDが不明なため移動できません'];
    }
    try {
        $imap = new FmImap($account['host'], (int)$account['port'], $account['encryption']);
        $imap->login($account['username'], fm_decrypt($account['password_enc']));
        try {
            $folders = $imap->listFolders();
            if (!$folders) throw new FmImapException('フォルダ一覧を取得できませんでした');
            $srcRaw = fm_resolve_raw_folder($folders, $current);
            if ($srcRaw === null) throw new FmImapException('現在のフォルダが見つかりません: ' . $current);
            if ($destSpec === 'junk') {
                $dstRaw = fm_find_junk_folder($folders);
                if ($dstRaw === null) throw new FmImapException('迷惑メールフォルダが見つかりません');
                $destDisplay = fm_folder_display($dstRaw);
            } elseif ($destSpec === 'inbox') {
                $dstRaw = 'INBOX';
                $destDisplay = 'INBOX';
            } else { // back
                $dstRaw = fm_resolve_raw_folder($folders, $original);
                if ($dstRaw === null) throw new FmImapException('収集元フォルダが見つかりません: ' . $original);
                $destDisplay = $original;
            }
            if ($destDisplay === $current) {
                return ['ok' => true, 'moved' => false, 'to' => $destDisplay, 'note' => 'already there'];
            }
            $srcUid = (int)($pm['current_uid'] ?? $pm['uid']);
            $imap->selectFolder($srcRaw);
            $newUid = null;
            if (!$imap->uidMove($srcUid, $dstRaw)) {
                $newUid = $imap->uidCopyStoreDelete($srcUid, $dstRaw);
            }
            if ($newUid === null && !empty($pm['message_id'])) {
                // MOVE の場合、新しい UID は Message-ID で探す
                try {
                    $imap->selectFolder($dstRaw);
                    $found = $imap->searchByMessageId((string)$pm['message_id']);
                    if ($found) $newUid = (int)$found[0];
                } catch (Throwable $findErr) {
                    error_log('Muse Chooses Mail move: new uid lookup failed: ' . $findErr->getMessage());
                }
            }
        } finally {
            $imap->logout();
        }
        $db->prepare('UPDATE pending_mails SET current_folder = ?, current_uid = ?, moved_to = ?, moved_at = ?, move_error = NULL WHERE id = ?')
            ->execute([$destDisplay, $newUid, $destDisplay, date('Y-m-d H:i:s'), $id]);
        return ['ok' => true, 'moved' => true, 'to' => $destDisplay];
    } catch (Throwable $e) {
        try {
            $db->prepare('UPDATE pending_mails SET move_error = ? WHERE id = ?')
                ->execute([fm_trunc($e->getMessage(), 250), $id]);
        } catch (Throwable $updErr) {
            error_log('Muse Chooses Mail move error record failed: ' . $updErr->getMessage());
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** 全アカウント巡回（収集のみ。判定はしない） */
function fm_collect_all(): array {
    fm_ensure_pending_table(fm_db());
    $accounts = fm_db()->query('SELECT * FROM accounts WHERE enabled = 1 ORDER BY id ASC')->fetchAll();
    $summary = [];
    foreach ($accounts as $a) {
        try {
            $summary[$a['name']] = fm_collect_account($a);
        } catch (Throwable $e) {
            // 1アカウントの想定外エラーで残りの巡回まで止めない
            $summary[$a['name']] = ['processed' => 0, 'kept' => 0, 'dropped' => 0, 'error' => $e->getMessage()];
            error_log('Muse Chooses Mail collect failed for ' . $a['name'] . ': ' . $e->getMessage());
        }
    }
    fm_set_setting('last_run_at', date('Y-m-d H:i:s'));
    return $summary;
}

/* ================= v2.8: 迷惑メールのお掃除（完全削除） ================= */

/**
 * Muse Chooses Mail が「不要」と判定して迷惑メールフォルダへ移動したメールのうち、
 * 移動から $months か月を過ぎたものを完全削除する。
 * 対象は Muse Chooses Mail が分類・移動したものだけ（purged_at 未設定の drop 記録）。
 * 安全策: 削除直前に実物の Message-ID を記録と照合し、一致しないものは触らない。
 * 1回の上限 $limit 件。戻り値: ['purged'=>n, 'skipped'=>n, 'errors'=>[文字列...], 'accounts'=>[名前=>['purged'=>,'skipped'=>]]]
 */
function fm_cleanup_expired(int $months, int $limit = 500): array {
    $result = ['purged' => 0, 'skipped' => 0, 'errors' => [], 'accounts' => []];
    $months = max(1, min(24, $months));
    $cutoff = (new DateTime())->modify("-{$months} months")->format('Y-m-d H:i:s');
    $db = fm_db();
    $st = $db->prepare("SELECT * FROM pending_mails
        WHERE status = 'drop' AND moved_at IS NOT NULL AND moved_at <= ?
          AND purged_at IS NULL AND current_folder IS NOT NULL AND current_uid IS NOT NULL
        ORDER BY moved_at ASC LIMIT " . (int)$limit);
    $st->execute([$cutoff]);
    $rows = $st->fetchAll();
    if (!$rows) return $result;

    $byAccount = [];
    foreach ($rows as $r) $byAccount[(int)$r['account_id']][] = $r;

    $norm = static function (?string $mid): string {
        return strtolower(trim(trim((string)$mid), '<>'));
    };
    $markPurged = $db->prepare('UPDATE pending_mails SET purged_at = ? WHERE id = ?');

    foreach ($byAccount as $accountId => $items) {
        $stA = $db->prepare('SELECT * FROM accounts WHERE id = ?');
        $stA->execute([$accountId]);
        $account = $stA->fetch();
        if (!$account) continue;
        $name = (string)$account['name'];
        $result['accounts'][$name] = ['purged' => 0, 'skipped' => 0];
        try {
            $imap = new FmImap($account['host'], (int)$account['port'], $account['encryption']);
            $imap->login($account['username'], fm_decrypt($account['password_enc']));
            try {
                $folders = $imap->listFolders();
                if (!$folders) throw new FmImapException('フォルダ一覧を取得できませんでした');
                $selected = null;
                foreach ($items as $pm) {
                    $raw = fm_resolve_raw_folder($folders, (string)$pm['current_folder']);
                    if ($raw === null) { $result['skipped']++; $result['accounts'][$name]['skipped']++; continue; }
                    if ($selected !== $raw) { $imap->selectFolder($raw); $selected = $raw; }
                    $uid = (int)$pm['current_uid'];
                    try {
                        $headRaw = $imap->fetchHeaders($uid);
                    } catch (Throwable $fe) {
                        $result['skipped']++; $result['accounts'][$name]['skipped']++; continue;
                    }
                    [$headers] = fm_parse_headers($headRaw);
                    $actual = $norm($headers['message-id'] ?? null);
                    $expected = $norm($pm['message_id'] ?? null);
                    if ($expected === '' || $actual === '' || $actual !== $expected) {
                        // 記録と実物が一致しないものは絶対に消さない
                        $result['skipped']++; $result['accounts'][$name]['skipped']++; continue;
                    }
                    $imap->uidDeletePurge($uid);
                    $markPurged->execute([date('Y-m-d H:i:s'), (int)$pm['id']]);
                    $result['purged']++; $result['accounts'][$name]['purged']++;
                }
            } finally {
                $imap->logout();
            }
        } catch (Throwable $e) {
            $result['errors'][] = $name . ': ' . $e->getMessage();
        }
    }
    return $result;
}

/** お掃除・全体モード（v3.7）: 迷惑フォルダ内の古いメールを、判定記録の有無にかかわらず完全削除する */
function fm_cleanup_junk_all(int $months, int $limit = 500): array {
    $result = ['purged' => 0, 'skipped' => 0, 'errors' => [], 'accounts' => []];
    $months = max(1, min(24, $months));
    $imapDate = date('j-M-Y', (new DateTime())->modify("-{$months} months")->getTimestamp());
    $db = fm_db();
    $accounts = $db->query("SELECT * FROM accounts WHERE enabled = 1 AND action_mode = 'junk' ORDER BY id ASC")->fetchAll();
    $remaining = $limit;
    foreach ($accounts as $account) {
        if ($remaining <= 0) break;
        $name = (string)$account['name'];
        $result['accounts'][$name] = ['purged' => 0, 'skipped' => 0];
        try {
            $imap = new FmImap($account['host'], (int)$account['port'], $account['encryption']);
            $imap->login($account['username'], fm_decrypt($account['password_enc']));
            try {
                $folders = $imap->listFolders();
                $junk = $folders ? fm_find_junk_folder($folders) : null;
                if ($junk === null) continue;
                $imap->selectFolder($junk);
                $uids = array_slice($imap->searchBefore($imapDate), 0, $remaining);
                foreach ($uids as $uid) {
                    $imap->uidDeletePurge($uid);
                    $result['purged']++;
                    $result['accounts'][$name]['purged']++;
                    $remaining--;
                }
            } finally {
                $imap->logout();
            }
        } catch (Throwable $e) {
            $result['errors'][] = $name . ': ' . $e->getMessage();
        }
    }
    return $result;
}

/** 判定ログのお掃除（v3.7）: 期間を過ぎた判定済みログを削除する。未判定・迷惑メール削除が未済の移動済み不要の行は残す */
function fm_cleanup_logs(int $months, int $limit = 1000): int {
    $months = max(1, min(24, $months));
    $cutoff = (new DateTime())->modify("-{$months} months")->format('Y-m-d H:i:s');
    $db = fm_db();
    $st = $db->prepare("SELECT id, raw_path FROM pending_mails
        WHERE status IN ('keep', 'drop', 'forwarded')
          AND COALESCE(judged_at, collected_at) <= ?
          AND NOT (status = 'drop' AND moved_at IS NOT NULL AND purged_at IS NULL)
        ORDER BY id ASC LIMIT " . (int)$limit);
    $st->execute([$cutoff]);
    $rows = $st->fetchAll();
    if (!$rows) return 0;
    $del = $db->prepare('DELETE FROM pending_mails WHERE id = ?');
    $n = 0;
    foreach ($rows as $r) {
        if (!empty($r['raw_path'])) @unlink(FM_STORAGE . '/' . $r['raw_path']);
        $del->execute([(int)$r['id']]);
        $n++;
    }
    return $n;
}
