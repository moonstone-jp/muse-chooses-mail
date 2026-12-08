<?php
// Muse Chooses Mail メール解析（ヘッダ解析・本文テキスト抽出の簡易版）
declare(strict_types=1);

function fm_decode_mime(string $s): string {
    if (function_exists('mb_decode_mimeheader')) {
        $d = mb_decode_mimeheader($s);
        if ($d !== '') return $d;
    }
    if (function_exists('iconv_mime_decode')) {
        $d = iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($d !== false) return $d;
    }
    return $s;
}

/** 生メールを [headers連想配列(小文字キー), 本文開始位置] に分ける */
function fm_parse_headers(string $raw): array {
    $pos = strpos($raw, "\r\n\r\n");
    $sep = 4;
    if ($pos === false) { $pos = strpos($raw, "\n\n"); $sep = 2; }
    if ($pos === false) {
        // 空行区切りが無い応答への対応（v2.7）: ヘッダのみ取得（HEADER.FIELDS）では
        // サーバによって末尾の空行が付かず、区切りが存在しないことがある。
        // 先頭がヘッダ行らしい場合は全体をヘッダとして解釈する（本文は空）
        if (preg_match('/^[A-Za-z0-9-]+:/', $raw)) {
            $pos = strlen($raw);
            $sep = 0;
        } else {
            return [[], $raw];
        }
    }
    $head = substr($raw, 0, $pos);
    $body = substr($raw, $pos + $sep);
    // フォールディング（継続行）を展開
    $head = preg_replace("/\r?\n[ \t]+/", ' ', $head);
    $headers = [];
    foreach (preg_split("/\r?\n/", $head) as $line) {
        $c = strpos($line, ':');
        if ($c === false) continue;
        $k = strtolower(trim(substr($line, 0, $c)));
        $v = trim(substr($line, $c + 1));
        $headers[$k] = isset($headers[$k]) ? $headers[$k] . ', ' . $v : $v;
    }
    return [$headers, $body];
}

function fm_header_text(array $headers, string $name): string {
    return isset($headers[$name]) ? fm_decode_mime($headers[$name]) : '';
}

/** アドレスヘッダからメールアドレスだけを取り出す */
function fm_extract_addr(string $headerValue): string {
    if (preg_match('/<([^>]+)>/', $headerValue, $m)) return trim($m[1]);
    if (preg_match('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', $headerValue, $m)) return $m[0];
    return trim($headerValue);
}

/** 転送エンコーディング（base64 / quoted-printable）を戻す */
function fm_decode_transfer(string $text, string $cte): string {
    if ($cte === 'base64') {
        $d = base64_decode(preg_replace('/\s+/', '', $text), true);
        if ($d !== false) return $d;
    } elseif ($cte === 'quoted-printable') {
        return quoted_printable_decode($text);
    }
    return $text;
}

/** ハイパーテキストからリンク先アドレス（href の値）を取り出す。http/https のみ、重複を除いて最大10件 */
function fm_extract_link_urls(string $html): array {
    if (!preg_match_all('/href\s*=\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s>]+))/i', $html, $mm, PREG_SET_ORDER)) {
        return [];
    }
    $urls = [];
    foreach ($mm as $m) {
        $u = '';
        foreach ([1, 2, 3] as $g) {
            if (isset($m[$g]) && $m[$g] !== '') { $u = $m[$g]; break; }
        }
        $u = trim(html_entity_decode($u, ENT_QUOTES, 'UTF-8'));
        if (!preg_match('#^https?://#i', $u)) continue;
        $u = mb_substr($u, 0, 250);
        if (!in_array($u, $urls, true)) $urls[] = $u;
        if (count($urls) >= 10) break;
    }
    return $urls;
}

/** ルール判定用に本文テキストをざっくり抽出する（最初の text/plain 相当＋リンク先アドレス） */
function fm_body_text(string $raw, string $bodyPart, array $headers): string {
    $text = $bodyPart;
    $cte = strtolower($headers['content-transfer-encoding'] ?? '');
    $ctypeRaw = $headers['content-type'] ?? 'text/plain';
    $ctype = strtolower($ctypeRaw);
    $html = null;
    if (strpos($ctype, 'multipart/') === 0 && preg_match('/boundary="?([^";]+)"?/', $ctypeRaw, $m)) {
        // text/plain の最初のパートを本文にし、text/html の最初のパートはリンク先の抽出に使う
        $parts = explode('--' . $m[1], $bodyPart);
        $plainFound = false;
        foreach ($parts as $p) {
            if (trim($p) === '') continue;
            [$ph, $pb] = fm_parse_headers(ltrim($p, "\r\n"));
            $pct = strtolower($ph['content-type'] ?? 'text/plain');
            if (!$plainFound && (stripos($p, 'text/plain') !== false || strpos($p, 'Content-Type') === false)) {
                if (stripos($pct, 'text/plain') !== false || !isset($ph['content-type'])) {
                    $text = $pb;
                    $cte = strtolower($ph['content-transfer-encoding'] ?? '');
                    $plainFound = true;
                }
            }
            if ($html === null && stripos($pct, 'text/html') !== false) {
                $html = fm_decode_transfer($pb, strtolower($ph['content-transfer-encoding'] ?? ''));
            }
        }
    }
    $text = fm_decode_transfer($text, $cte);
    $links = [];
    if ($html !== null) {
        $links = fm_extract_link_urls($html);
    }
    if (stripos($ctype, 'text/html') !== false) {
        $links = array_merge($links, fm_extract_link_urls($text));
        $text = strip_tags($text);
    }
    // 入れ子のパートなど、デコード前の原文に素で書かれたリンクも拾う
    $links = array_values(array_unique(array_merge($links, fm_extract_link_urls($bodyPart))));
    if (count($links) > 10) $links = array_slice($links, 0, 10);
    // 判定用に最大 50KB まで
    $out = substr($text, 0, 51200);
    if ($links !== []) {
        // リンク先アドレスは本文の末尾に一覧で付ける（判定で飛び先が見えるように）
        $out .= "\n\n【リンク先】\n" . implode("\n", $links);
    }
    return $out;
}
