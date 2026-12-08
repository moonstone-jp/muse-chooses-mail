<?php
// Muse Chooses Mail 判定API（Muse が未判定メールを読み、要/不要の判定を返すための窓口）
// 認証: 巡回トークン（run.php と同じ）またはログイン済みセッション
//   GET  review.php?token=...&action=list&limit=100   未判定一覧（JSON。各メールにフィルタの rule ヒント付き。v2.6で収集元 folder を追加）
//   GET  review.php?token=...&action=counts          件数サマリー（JSON）
//   GET  review.php?token=...&action=rules           有効なフィルタ一覧（JSON）
//   POST review.php?token=...  {"decisions":[{"id":1,"verdict":"keep","reason":"..."}, ...]}
//        keep = 要 / drop = 不要
//   POST review.php?token=...  {"action":"add_rule","field":"from","match_type":"domain","pattern":"example.com","verdict":"drop"}
//        訂正フィードバックをフィルタに登録する（優先度10 = UI登録より優先）
//   POST review.php?token=...  {"action":"remove_rule","rule_id":1}
//        登録済みフィルタを1件削除する（削除したルールの概要を返す）
//   判定（decisions）はアカウントの action_mode で分岐する:
//        junk = 不要を迷惑フォルダへ移動し、迷惑フォルダ内の要は INBOX へ救済
//        report  = 判定の記録だけ（何も動かさない）
//        移動するのはフォルダ方針が watch のフォルダだけ（report 方針のフォルダは動かさない）
//   GET  review.php?token=...&action=folders         全アカウントの動作モードとフォルダ方針の一覧（JSON）
//   GET  review.php?token=...&action=new_folders     方針未確認でメールが入り始めたフォルダ（JSON。利用者へ確認するため）
//   POST review.php?token=...  {"action":"set_folder_policy","account_id":1,"folder":"INBOX.Work","policy":"watch"}
//        フォルダ方針を記録する（policy: watch/report/ignore/undecided。folder はサーバ表記でも表示名でも可）
//   POST review.php?token=...  {"action":"set_action_mode","account_id":1,"mode":"junk"}
//        アカウントの動作モードを変更する（mode: junk/report）
//   POST review.php?token=...  {"action":"move_junk","ids":[1,2]}
//        不要（drop）メールを迷惑フォルダへ移動する（判定時の自動移動の再試行・明示実行用）
//   POST review.php?token=...  {"action":"move_back","ids":[1,2]}
//        移動済みメールを収集元フォルダへ戻す（取り消し）
//   POST review.php?token=...  {"action":"move_inbox","ids":[1,2]}
//        判定済みメールを迷惑フォルダから INBOX へ後付け救済する（判定の訂正用）
//        救済できたら状態も keep に直す（drop のままだと分類お掃除の削除対象に残るため）
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/collect.php';

header('Content-Type: application/json; charset=UTF-8');

if (!fm_installed()) { http_response_code(403); echo json_encode(['error' => 'not installed']); exit; }

$token = (string)fm_setting('run_token', '');
$given = (string)($_GET['token'] ?? ($_POST['token'] ?? ''));
$authed = ($token !== '' && hash_equals($token, $given)) || fm_is_logged_in();
if (!$authed) { http_response_code(403); echo json_encode(['error' => 'forbidden']); exit; }

fm_ensure_pending_table(fm_db());
$db = fm_db();
$action = (string)($_GET['action'] ?? '');

function fm_pending_counts(PDO $db): array {
    $out = ['pending' => 0, 'keep' => 0, 'drop' => 0];
    foreach ($db->query('SELECT status, COUNT(*) AS c FROM pending_mails GROUP BY status') as $r) {
        $key = $r['status'] === 'forwarded' ? 'keep' : $r['status']; // 旧・転送済は要に合算
        if (array_key_exists($key, $out)) $out[$key] = (int)$r['c'];
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'counts') {
    echo json_encode(['counts' => fm_pending_counts($db)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'rules') {
    $rules = [];
    foreach (fm_rules() as $r) {
        $rules[] = [
            'id' => (int)$r['id'],
            'field' => $r['field'],
            'match_type' => $r['match_type'],
            'pattern' => $r['pattern'],
            'verdict' => $r['action'],
            'priority' => (int)$r['priority'],
        ];
    }
    echo json_encode(['rules' => $rules], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($action === 'folders' || $action === 'new_folders')) {
    $accounts = [];
    foreach ($db->query('SELECT id, name, action_mode FROM accounts ORDER BY id ASC') as $a) {
        $accounts[(int)$a['id']] = ['id' => (int)$a['id'], 'name' => $a['name'], 'action_mode' => $a['action_mode'] ?? 'junk', 'folders' => []];
    }
    $rows = $db->query('SELECT * FROM folder_state ORDER BY account_id ASC, folder ASC')->fetchAll();
    foreach ($rows as $r) {
        $aid = (int)$r['account_id'];
        if (!isset($accounts[$aid])) continue;
        $isNew = ($r['policy'] === 'undecided') && ((int)$r['messages'] > (int)($r['first_messages'] ?? 0));
        if ($action === 'new_folders' && !$isNew) continue;
        $accounts[$aid]['folders'][] = [
            'folder' => $r['folder'],
            'display' => fm_folder_display((string)$r['folder']),
            'policy' => $r['policy'],
            'messages' => (int)$r['messages'],
            'first_messages' => $r['first_messages'] === null ? null : (int)$r['first_messages'],
            'last_run_at' => $r['last_run_at'],
            'is_new' => $isNew,
        ];
    }
    $out = array_values(array_filter($accounts, fn($a) => $action === 'folders' || $a['folders']));
    echo json_encode(['accounts' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'list') {
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
    $st = $db->prepare("SELECT p.*, a.name AS account_name, a.action_mode FROM pending_mails p JOIN accounts a ON a.id = p.account_id WHERE p.status = 'pending' ORDER BY p.id ASC LIMIT $limit");
    $st->execute();
    $rules = fm_rules();
    $items = [];
    foreach ($st->fetchAll() as $r) {
        // フィルタ（過去の訂正の蓄積）に一致する場合はヒントとして添える
        $hint = null;
        if ($rules) {
            [$rv, $ruleId, $rreason] = fm_judge($rules, [
                'from' => (string)$r['from_addr'],
                'to' => (string)$r['to_addr'],
                'subject' => (string)$r['subject'],
                'body' => (string)$r['body_excerpt'],
            ]);
            if ($ruleId !== null) $hint = ['verdict' => $rv, 'rule_id' => $ruleId, 'reason' => $rreason];
        }
        $items[] = [
            'id' => (int)$r['id'],
            'account' => $r['account_name'],
            'account_mode' => $r['action_mode'] ?? 'junk',
            'folder' => $r['folder'] ?? 'INBOX',
            'folder_policy' => fm_folder_policy_for($db, (int)$r['account_id'], (string)($r['folder'] ?? 'INBOX')),
            'current_folder' => $r['current_folder'] ?? ($r['folder'] ?? 'INBOX'),
            'from' => $r['from_addr'],
            'to' => $r['to_addr'],
            'subject' => $r['subject'],
            'date' => $r['mail_date'],
            'body' => $r['body_excerpt'],
            'collected_at' => $r['collected_at'],
            'rule' => $hint,
        ];
    }
    echo json_encode(['pending' => $items, 'counts' => fm_pending_counts($db)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) $payload = $_POST;

    if (($payload['action'] ?? '') === 'add_rule') {
        $field = (string)($payload['field'] ?? '');
        $matchType = (string)($payload['match_type'] ?? '');
        $pattern = trim((string)($payload['pattern'] ?? ''));
        $verdict = (string)($payload['verdict'] ?? '');
        if (!in_array($field, ['from', 'to', 'subject', 'body'], true)
            || !in_array($matchType, ['contains', 'equals', 'domain', 'regex'], true)
            || $pattern === '' || !in_array($verdict, ['keep', 'drop'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'invalid rule']);
            exit;
        }
        // 同一ルールの重複登録は避ける
        $st = $db->prepare('SELECT id FROM rules WHERE field = ? AND match_type = ? AND pattern = ? AND action = ? AND enabled = 1');
        $st->execute([$field, $matchType, $pattern, $verdict]);
        $existing = $st->fetch();
        if ($existing) {
            echo json_encode(['ok' => true, 'rule_id' => (int)$existing['id'], 'duplicate' => true], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $db->prepare('INSERT INTO rules (field, match_type, pattern, action, priority, enabled, created_at) VALUES (?,?,?,?,10,1,?)')
            ->execute([$field, $matchType, $pattern, $verdict, date('Y-m-d H:i:s')]);
        echo json_encode(['ok' => true, 'rule_id' => (int)$db->lastInsertId()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($payload['action'] ?? '') === 'remove_rule') {
        $ruleId = (int)($payload['rule_id'] ?? 0);
        if ($ruleId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'invalid rule_id']);
            exit;
        }
        $st = $db->prepare('SELECT * FROM rules WHERE id = ?');
        $st->execute([$ruleId]);
        $rule = $st->fetch();
        if (!$rule) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'rule not found']);
            exit;
        }
        $db->prepare('DELETE FROM rules WHERE id = ?')->execute([$ruleId]);
        echo json_encode([
            'ok' => true,
            'rule_id' => $ruleId,
            'deleted' => true,
            'rule' => [
                'field' => $rule['field'],
                'match_type' => $rule['match_type'],
                'pattern' => $rule['pattern'],
                'verdict' => $rule['action'],
                'priority' => (int)$rule['priority'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($payload['action'] ?? '') === 'set_folder_policy') {
        $accountId = (int)($payload['account_id'] ?? 0);
        $folderIn = (string)($payload['folder'] ?? '');
        $policy = (string)($payload['policy'] ?? '');
        if ($accountId <= 0 || $folderIn === '' || !in_array($policy, ['watch', 'report', 'ignore', 'undecided'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'invalid folder policy']);
            exit;
        }
        $st = $db->prepare('SELECT folder FROM folder_state WHERE account_id = ?');
        $st->execute([$accountId]);
        $raw = null;
        foreach ($st->fetchAll() as $r) {
            if ($r['folder'] === $folderIn || fm_folder_display((string)$r['folder']) === $folderIn) { $raw = (string)$r['folder']; break; }
        }
        if ($raw === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'folder not found']);
            exit;
        }
        $db->prepare('UPDATE folder_state SET policy = ? WHERE account_id = ? AND folder = ?')
            ->execute([$policy, $accountId, $raw]);
        echo json_encode(['ok' => true, 'account_id' => $accountId, 'folder' => $raw, 'policy' => $policy], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($payload['action'] ?? '') === 'set_action_mode') {
        $accountId = (int)($payload['account_id'] ?? 0);
        $mode = (string)($payload['mode'] ?? '');
        if ($accountId <= 0 || !in_array($mode, ['junk', 'report'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'invalid mode']);
            exit;
        }
        $st = $db->prepare('SELECT id FROM accounts WHERE id = ?');
        $st->execute([$accountId]);
        if (!$st->fetch()) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'account not found']);
            exit;
        }
        $db->prepare('UPDATE accounts SET action_mode = ? WHERE id = ?')->execute([$mode, $accountId]);
        echo json_encode(['ok' => true, 'account_id' => $accountId, 'action_mode' => $mode], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($payload['action'] ?? '') === 'move_junk' || ($payload['action'] ?? '') === 'move_back' || ($payload['action'] ?? '') === 'move_inbox') {
        $act = (string)$payload['action'];
        $toJunk = ($act === 'move_junk');
        $ids = $payload['ids'] ?? (isset($payload['id']) ? [$payload['id']] : []);
        if (!is_array($ids) || !$ids) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ids required']);
            exit;
        }
        $results = [];
        foreach ($ids as $rawId) {
            $id = (int)$rawId;
            $st = $db->prepare('SELECT * FROM pending_mails WHERE id = ?');
            $st->execute([$id]);
            $pm = $st->fetch();
            if (!$pm) { $results[] = ['id' => $id, 'ok' => false, 'error' => 'not found']; continue; }
            if ($toJunk && $pm['status'] !== 'drop') {
                $results[] = ['id' => $id, 'ok' => false, 'error' => 'not drop: ' . $pm['status']];
                continue;
            }
            if ($act !== 'move_inbox') {
                $mv = fm_move_pending_mail($pm, $toJunk ? 'junk' : 'back');
                $results[] = ['id' => $id] + $mv;
                continue;
            }
            // move_inbox（後付け救済）: 判定の訂正で、迷惑フォルダにあるメールを受信箱へ移す。
            // 判定時の救済と同じ条件（junk モード＋方針 watch）でのみ動かす。
            $curFolder = (string)($pm['current_folder'] ?? '') ?: (string)$pm['folder'];
            $ast = $db->prepare('SELECT action_mode FROM accounts WHERE id = ?');
            $ast->execute([(int)$pm['account_id']]);
            $mode = (string)($ast->fetchColumn() ?: 'junk');
            if ($mode !== 'junk') {
                $results[] = ['id' => $id, 'ok' => false, 'error' => 'account mode is not junk: ' . $mode];
                continue;
            }
            if (fm_folder_policy_for($db, (int)$pm['account_id'], $curFolder) !== 'watch') {
                $results[] = ['id' => $id, 'ok' => false, 'error' => 'folder policy is not watch: ' . $curFolder];
                continue;
            }
            // 救済できたら状態を keep に直す。drop のままだと「分類した不要メール」の
            // お掃除（fm_cleanup_expired）が受信箱のメールを削除対象にしてしまうため。
            $flipKeep = function () use ($db, $pm, $id): void {
                if (($pm['status'] ?? '') === 'keep') return;
                $reason = fm_trunc(trim((string)($pm['judge_reason'] ?? '') . '／後付け救済（本人の訂正で受信箱へ）'), 250);
                $db->prepare("UPDATE pending_mails SET status = 'keep', judge_reason = ?, judged_at = ? WHERE id = ?")
                    ->execute([$reason, date('Y-m-d H:i:s'), $id]);
            };
            if ($curFolder === 'INBOX') {
                // 迷惑移動が失敗して受信箱に残っていた分など。移す必要はないので状態だけ直す。
                $flipKeep();
                $results[] = ['id' => $id, 'ok' => true, 'moved' => false, 'to' => 'INBOX', 'note' => 'already there', 'status' => 'keep', 'rescued' => false];
                continue;
            }
            if (!fm_is_junk_display($curFolder)) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => 'not in junk folder: ' . $curFolder];
                continue;
            }
            $mv = fm_move_pending_mail($pm, 'inbox');
            if (!empty($mv['ok'])) $flipKeep();
            $results[] = ['id' => $id] + $mv + ['status' => !empty($mv['ok']) ? 'keep' : (string)$pm['status'], 'rescued' => !empty($mv['moved'])];
        }
        echo json_encode(['results' => $results, 'counts' => fm_pending_counts($db)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $decisions = $payload['decisions'] ?? [];
    if (!is_array($decisions)) { http_response_code(400); echo json_encode(['error' => 'decisions required']); exit; }
    $results = [];
    foreach ($decisions as $d) {
        $id = (int)($d['id'] ?? 0);
        $verdict = (string)($d['verdict'] ?? '');
        $reason = fm_trunc((string)($d['reason'] ?? ''), 250);
        if ($id <= 0 || !in_array($verdict, ['keep', 'drop'], true)) {
            $results[] = ['id' => $id, 'ok' => false, 'error' => 'invalid decision'];
            continue;
        }
        $st = $db->prepare('SELECT * FROM pending_mails WHERE id = ?');
        $st->execute([$id]);
        $pm = $st->fetch();
        if (!$pm) { $results[] = ['id' => $id, 'ok' => false, 'error' => 'not found']; continue; }
        if ($pm['status'] !== 'pending' && $pm['status'] !== 'keep') {
            $results[] = ['id' => $id, 'ok' => false, 'error' => 'already judged: ' . $pm['status']];
            continue;
        }
        // v2.7: 方針未確認フォルダのメールは判定しない（収集だけが許可された状態）
        if (fm_folder_policy_for($db, (int)$pm['account_id'], (string)($pm['current_folder'] ?? $pm['folder'])) === 'undecided') {
            $results[] = ['id' => $id, 'ok' => false, 'error' => 'folder policy undecided'];
            continue;
        }
        // v2.7: アカウントの動作モードで判定後のアクションが変わる
        $ast = $db->prepare('SELECT action_mode FROM accounts WHERE id = ?');
        $ast->execute([(int)$pm['account_id']]);
        $mode = (string)($ast->fetchColumn() ?: 'junk');
        $curFolder = (string)($pm['current_folder'] ?? '') ?: (string)$pm['folder'];
        if ($verdict === 'drop') {
            $db->prepare("UPDATE pending_mails SET status = 'drop', judge_reason = ?, judged_at = ? WHERE id = ?")
                ->execute([$reason, date('Y-m-d H:i:s'), $id]);
            $res = ['id' => $id, 'ok' => true, 'status' => 'drop'];
            if ($mode === 'junk' && !fm_is_junk_display($curFolder)
                && fm_folder_policy_for($db, (int)$pm['account_id'], $curFolder) === 'watch') {
                $pm['status'] = 'drop';
                $mv = fm_move_pending_mail($pm, 'junk');
                $res['moved'] = !empty($mv['moved']);
                if (!$mv['ok']) $res['move_error'] = $mv['error'] ?? 'move failed';
                elseif (!empty($mv['to'])) $res['moved_to'] = $mv['to'];
            }
            $results[] = $res;
        } else {
            $db->prepare("UPDATE pending_mails SET status = 'keep', judge_reason = ?, judged_at = ? WHERE id = ?")
                ->execute([$reason, date('Y-m-d H:i:s'), $id]);
            $pm['status'] = 'keep';
            if ($mode === 'junk' && fm_is_junk_display($curFolder)
                && fm_folder_policy_for($db, (int)$pm['account_id'], $curFolder) === 'watch') {
                // 迷惑フォルダに紛れ込んでいた「要」は INBOX へ救済する
                $mv = fm_move_pending_mail($pm, 'inbox');
                $res = ['id' => $id, 'ok' => true, 'status' => 'keep', 'rescued' => !empty($mv['moved'])];
                if (!$mv['ok']) $res['move_error'] = $mv['error'] ?? 'move failed';
                $results[] = $res;
            } else {
                $results[] = ['id' => $id, 'ok' => true, 'status' => 'keep'];
            }
        }
    }
    echo json_encode(['results' => $results, 'counts' => fm_pending_counts($db)], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'unknown action']);
