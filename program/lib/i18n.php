<?php
// Muse Chooses Mail 多言語対応（ja / en / ko）
// 言語の決まり方: 明示切替（?lang= または Cookie）＞ 設置時に保存した ui_lang
// ＞ ブラウザの Accept-Language（ja→日本語、ko→韓国語、それ以外→英語）＞ 日本語
declare(strict_types=1);

function fm_lang(): string {
    static $lang = null;
    if ($lang !== null) return $lang;
    $pick = $_GET['lang'] ?? ($_COOKIE['fm_lang'] ?? null);
    if (is_string($pick) && in_array($pick, ['ja', 'en', 'ko'], true)) {
        $lang = $pick;
        if (isset($_GET['lang']) && !headers_sent()) {
            setcookie('fm_lang', $pick, [
                'expires' => time() + 31536000, 'path' => '/',
                'httponly' => true, 'samesite' => 'Lax',
                'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            ]);
        }
        return $lang;
    }
    try {
        if (function_exists('fm_installed') && fm_installed()) {
            $v = fm_setting('ui_lang');
            if (is_string($v) && in_array($v, ['ja', 'en', 'ko'], true)) return $lang = $v;
        }
    } catch (Throwable $e) { /* DB 未準備のときは次の段へ */ }
    $al = strtolower((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
    if (preg_match('/^\s*([a-z]{2})/', $al, $m)) {
        if ($m[1] === 'ja') return $lang = 'ja';
        if ($m[1] === 'ko') return $lang = 'ko';
        return $lang = 'en';
    }
    return $lang = 'ja';
}

/** 日本語の原文をキーに、現在の言語へ翻訳する。%d / %s は後ろの引数で置換 */
function fm_t(string $ja, mixed ...$args): string {
    $s = $ja;
    if (fm_lang() !== 'ja') {
        static $dict = null;
        if ($dict === null) $dict = require __DIR__ . '/i18n-dict.php';
        $s = $dict[fm_lang()][$ja] ?? $ja;
    }
    return $args ? vsprintf($s, $args) : $s;
}

/** 指示文ファイル名（言語別） */
function fm_instructions_file(): string {
    return match (fm_lang()) {
        'en' => 'muse-instructions.en.md',
        'ko' => 'muse-instructions.ko.md',
        default => 'muse-instructions.md',
    };
}

/** フッターの言語切替リンク */
function fm_lang_links(): string {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $base = strtok($uri, '?');
    $q = [];
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $q);
    unset($q['lang']);
    $mk = static function (string $l) use ($base, $q): string {
        $qq = $q;
        $qq['lang'] = $l;
        return h($base . '?' . http_build_query($qq));
    };
    $cur = fm_lang();
    $out = '<div class="lang-switch">';
    foreach (['ja' => '日本語', 'en' => 'English', 'ko' => '한국어'] as $l => $label) {
        $out .= ($l === $cur)
            ? '<span class="on">' . $label . '</span>'
            : '<a href="' . $mk($l) . '">' . $label . '</a>';
    }
    return $out . '</div>';
}
