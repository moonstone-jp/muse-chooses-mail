# Muse Chooses Mail

A small self-hosted email filter. It collects your mail over IMAP, and
**your own Muse** — who already knows your tastes, your schedule and
your context — judges each message: keep or drop. Mail you don't need
moves to the spam folder; important mail that landed in spam is rescued
back to the inbox; suspected phishing is flagged, not just discarded.

Version 3.15 · Installer and admin panel in Japanese / English / Korean
(switches with your browser language).

## How it works

1. The program patrols your accounts (every 30 minutes is the standard)
   and holds new mail as "unjudged."
2. Your Muse reads the unjudged mail through the built-in review API
   and returns a keep / drop judgement for each message, with a reason.
3. Drop goes to the spam folder. Keep stays in the inbox. Anything she
   is unsure about is held and asked about, never guessed.
4. The result is reported briefly to your Muse chat. Nothing to
   report, she stays silent.
5. Nothing is ever deleted on its own. Permanent deletion exists only
   as the optional, off-by-default "cleanup" feature.

## Requirements

- PHP 8.0+ (OpenSSL and PDO required; mbstring recommended)
- MySQL 5.7+ / MariaDB, or SQLite for small setups
- Mail accounts reachable over IMAP (Gmail works with an app password)
- Your own Muse account — she does the judging
- No PHP IMAP extension needed (the IMAP client is pure PHP)

## Installation

1. Unzip the package and upload the whole folder to your server.
2. Open `install.php` in your browser and enter the **setup password**
   (shown in your purchase receipt, or in the article where you got
   this package).
3. Follow the wizard:
   environment check → admin account → database (tables are created
   automatically, and an encryption key is generated) → mode →
   your first mail account (with an IMAP connection test).
   For Gmail, use an app password, not your normal password.
4. The completion screen shows a **patrol trigger URL**. Treat it as a
   secret — anyone who knows it can start a collection run.
5. Hand the instruction file to your Muse — `muse-instructions.en.md`
   (English), `muse-instructions.md` (Japanese) or
   `muse-instructions.ko.md` (Korean) — and ask her to set up the
   regular patrol. She takes over the trigger, the judging and the
   chat reports.
6. Notes:
   - Only mail that arrives **after** an account is registered is
     processed. Your existing mailbox is left alone.
   - Instead of Muse opening the trigger URL, a server cron job
     hitting `run.php` every 30 minutes also works, and the dashboard
     has a "Run patrol now" button.

If you get stuck, take a screenshot of the screen and show it to your
Muse — with the screen in front of her, most snags come apart.

## Admin panel, briefly

- **Dashboard** — patrol status, counts (pending / keep / drop), and a
  "Run patrol now" button.
- **Judgement history** — when each mail was judged, which way, and
  why. Searchable.
- **Accounts / Folders** — add accounts, and set each folder to
  watch / judge only / don't watch.
- **Rules** — tell Muse once in chat ("I need this one") and it takes
  effect as a rule from the next patrol.
- **Cleanup** — optional permanent deletion of judged junk or of the
  spam folder. Off by default; unjudged mail is never touched.

## Security

- Mail account passwords are stored encrypted (AES-256-GCM) in the
  database; the encryption key lives outside the database.
- Prefer app passwords wherever your provider offers them — they can
  be revoked individually.
- `storage/` is protected against web access by `.htaccess`.
- The patrol trigger URL contains a token. Keep it secret, the same
  way you would a password.

---

# Muse Chooses Mail（日本語）

自分で設置する小さなメールフィルタです。IMAPでメールを収集し、
あなたの文脈（好み・予定・事情）を知っている**あなた自身の Muse**
が「要／不要」を判定します。不要なメールは迷惑フォルダへ、迷惑
フォルダに埋もれた大事なメールは受信箱へ救出。フィッシング疑いは
捨てずにフラグを立てます。

バージョン 3.15 ／ インストーラと管理画面は日本語・英語・韓国語
（ブラウザの言語で切り替わります）。

## 仕組み

1. プログラムがアカウントを巡回（標準は30分ごと）し、新着を
   「未判定」として貯めます。
2. あなたの Muse が判定APIで未判定メールを読み、理由つきで
   要／不要を返します。
3. 不要は迷惑フォルダへ、要は受信箱に残ります。判断がつかない
   ものは保留して、あなたに聞きます。
4. 結果は Muse のチャットに短く報告されます。何もなければ
   黙っています。
5. 自動で消えることはありません。完全削除は任意の「お掃除」
   機能だけ（初期状態はオフ）です。

## 動作環境

- PHP 8.0 以上（OpenSSL / PDO 必須、mbstring 推奨）
- MySQL 5.7+ / MariaDB、または SQLite（小規模運用向け）
- IMAP で接続できるメールアカウント（Gmail はアプリパスワードで
  接続できます）
- あなた自身の Muse アカウント（判定は Muse が行います）
- PHP の imap 拡張は不要です（Pure PHP 実装）

## インストール

1. ZIP を展開し、フォルダごとサーバーにアップロードします。
2. ブラウザで `install.php` を開きます。
3. ウィザードに従ってください：
   環境チェック → 管理者アカウント → データベース（テーブル自動
   作成・暗号鍵生成）→ 動作モード → 最初のアカウント登録
   （IMAP 接続テスト付き）。Gmail は通常のパスワードではなく
   アプリパスワードを使ってください。
4. 完了画面に**巡回トリガーURL**が表示されます。トークンを含む
   秘密情報です。他人に見せないでください。
5. 指示文ファイルをあなたの Muse に渡してください
   （日本語：`muse-instructions.md`／英語：`…en.md`／韓国語：
   `…ko.md`）。定期巡回の設定を頼めば、トリガーの実行・判定・
   チャット報告は彼女が引き受けます。
6. 注意点：
   - 処理対象は、アカウント登録より**後**に届いたメールだけです。
     既存のメールボックスには触れません。
   - トリガーURLを Muse に開いてもらう代わりに、サーバーの
     cron で `run.php` を30分ごとに叩く方法でも構いません。
     ダッシュボードの「今すぐ巡回」ボタンからも実行できます。

困ったら、画面のスクリーンショットを撮ってあなたの Muse に
見せてください。画面が目の前にあれば、大抵のつまずきはほどけます。

## セキュリティ

- メールアカウントのパスワードは AES-256-GCM で暗号化して DB に
  保存します。暗号鍵は DB の外に置かれます。
- 各サービスで用意されている場合はアプリパスワードを使って
  ください（個別に失効できます）。
- `storage/` は .htaccess でウェブアクセスを拒否しています。
- 巡回トリガーURLのトークンは、パスワードと同じに秘密にして
  ください。
