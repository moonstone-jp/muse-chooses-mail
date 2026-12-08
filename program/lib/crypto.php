<?php
// Muse Chooses Mail 暗号化ユーティリティ（AES-256-GCM、可逆暗号化）
declare(strict_types=1);

function fm_key_path(): string {
    $cfg = fm_config();
    $p = $cfg['key_path'] ?? (FM_STORAGE . '/key.bin');
    if ($p !== '' && $p[0] !== '/' && !preg_match('/^[A-Za-z]:\\\\/', $p)) {
        $p = FM_BASE . '/' . $p;
    }
    return $p;
}

function fm_key(): string {
    static $key = null;
    if ($key === null) {
        $raw = @file_get_contents(fm_key_path());
        if ($raw === false || strlen($raw) < 32) {
            throw new RuntimeException('暗号鍵が読み込めません: ' . fm_key_path());
        }
        $key = substr($raw, 0, 32);
    }
    return $key;
}

/** 暗号化して base64(iv|tag|cipher) で返す */
function fm_encrypt(string $plain): string {
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', fm_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false) throw new RuntimeException('暗号化に失敗しました');
    return base64_encode($iv . $tag . $cipher);
}

function fm_decrypt(string $stored): string {
    $bin = base64_decode($stored, true);
    if ($bin === false || strlen($bin) < 29) throw new RuntimeException('暗号データが不正です');
    $iv = substr($bin, 0, 12);
    $tag = substr($bin, 12, 16);
    $cipher = substr($bin, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', fm_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($plain === false) throw new RuntimeException('復号に失敗しました');
    return $plain;
}

/** 暗号鍵ファイルを生成する。置けたパスを返す */
function fm_generate_key_file(string $appDir): string {
    $key = random_bytes(32);
    // まず Web ルートの外（アプリディレクトリの1つ上）を試す
    $outside = dirname($appDir) . '/filtremail_key_' . bin2hex(random_bytes(4)) . '.bin';
    if (@file_put_contents($outside, $key) !== false) {
        @chmod($outside, 0600);
        return $outside;
    }
    $inside = $appDir . '/storage/key.bin';
    if (@file_put_contents($inside, $key) === false) {
        throw new RuntimeException('暗号鍵ファイルを作成できませんでした');
    }
    @chmod($inside, 0600);
    return $inside;
}
