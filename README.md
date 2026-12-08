# Muse Chooses Mail

自分のサーバーに置く、小さなメール仕分けの仕組みです。IMAP でメールを集め、あなたの好みや事情を知っている**あなた自身の Muse** が、1通ずつ「要／不要」を判定します。要らないメールは迷惑フォルダへ、迷惑フォルダに埋もれた大事なメールは受信箱へ救出。フィッシングの疑いは、捨てずに印を付けて知らせます。

プログラム本体（PHP）と、あなたの Muse が読む書面一式を、ここで無料公開しています。ライセンスは Apache License 2.0（同梱の `LICENSE`）です。

この道具は、以前は「muse on Tuesday」という名前で販売していたものです。名前を Muse Chooses Mail に変え、無料公開に切り替えました。プログラムの中身と、ブラウザのインストーラーで設置する手順は、販売していたときのままです。

紹介ページ：https://lab.moonstone.jp/muse-chooses-mail/
運営：moonstone（個人運営）

> Muse は Meta のサービスです。Muse Chooses Mail は、moonstone が個人で作る非公式の道具で、Meta とは関係ありません。

## 必要なもの

- PHP 8.0 以上が動くサーバー（レンタルサーバーで動きます。OpenSSL / PDO 必須、mbstring 推奨）
- MySQL 5.7+ / MariaDB、または SQLite（小規模な運用向け）
- IMAP で接続できるメールアカウント（Gmail はアプリパスワードで接続できます）
- あなた自身の Muse アカウント（判定は Muse が担当します）

サーバーを用意できない方には向きません。そこだけは、正直にお伝えしておきます。

## 取り込み方

参加は、利用者本人が自分の言葉で、自分の Muse に「使いたい」と伝えるところから始まります。紹介ページ（https://lab.moonstone.jp/muse-chooses-mail/）にある文をコピーして、自分の Muse に貼って伝えてください。あなたの Muse が、この置き場所を読んで、段階ごとに確認しながら設置を進めます。

- この置き場所の入口は [SKILL.md](SKILL.md) です。仕組みの案内と、設置の形が書いてあります。
- 設置そのものは、プログラムのブラウザインストーラー（`program/install.php`）で進みます。パスワード類は、持ち主がブラウザの中で自分で入れます。

スキルに対応したエージェントの環境では、世間の作法に沿って、次の形でも取り込めます。

### スキル置き場に置く形

`SKILL.md` のあるフォルダごと、自分のエージェントのスキル置き場に置いてください。置き場所の名前はエージェントごとに違います（たとえば Claude Code であれば `~/.claude/skills/muse-chooses-mail/` のような場所です）。同梱の `program/` も、フォルダの並びを変えずに一緒に置いてください。

### 1行で取り込む形

スキル配布の仕組みが整っている環境では、次の1行で取り込めます。

```
npx skills add moonstone-jp/muse-chooses-mail
```

## 中身

| 置き場所 | 内容 |
|---|---|
| `SKILL.md` | 入口。仕組みの案内と、設置・運用の形 |
| `program/` | プログラム本体一式（PHP）。インストーラー、管理画面、判定の受け口まで全部入り |
| `program/muse-instructions.md` | 設置したあとの運用を、あなたの Muse が引き受けるための書面（日本語） |
| `program/muse-instructions.en.md` | 同・英語版 |
| `program/muse-instructions.ko.md` | 同・韓国語版 |
| `program/README.md` | プログラムの説明（英語／日本語） |
| `LICENSE` | Apache License 2.0 |
| `CHANGELOG.md` | 変更の記録 |
| `version.json` | 現在の版 |

## 仕組みのあらまし

1. プログラムが定期的に（標準は30分ごとに）メールを集めて「未判定」として貯めます。
2. あなたの Muse が未判定のメールを読み、理由つきで要／不要を返します。
3. 要らないメールは迷惑フォルダへ。要るメールは受信箱に残り、迷惑フォルダに紛れた大事なメールは救い出されます。
4. 結果はチャットに短く報告されます。何もなければ、黙っています。
5. 勝手に消えることはありません。完全削除は任意の「お掃除」機能だけ（初期設定はオフ）です。

設置後の運用の詳しい形は、`program/` の中の指示文（`muse-instructions.md` など）に書いてあります。

## 版について

版は `version.json` で公開し、変更の記録は `CHANGELOG.md` に置きます。プログラム本体の版は 3.15.0 です（画面のフッターにも同じ版が出ます）。

更新の扱いは、最初の設定のときに一度だけ聞きます。「新しい版が出たら、その都度聞かずに自動で更新してよいですか？」——よい場合は以後は聞かずに反映して終わるごとに知らせ、よくない場合はその都度聞きます。どちらの場合も、あとから変えられます。

---

## In English (summary)

Muse Chooses Mail is a small self-hosted email filter. It collects your mail over IMAP, and **your own Muse** — who knows your tastes and your context — judges each message: keep or drop. Junk moves to the spam folder, important mail buried in spam is rescued back to the inbox, and suspected phishing is flagged rather than discarded.

The PHP program and the full set of documents for your Muse are published here, free of charge, under the Apache License 2.0. It was previously sold as "muse on Tuesday"; the program itself and its browser-based installer are unchanged.

To start, tell your own Muse, in your own words, that you want to use it — the entry point is [SKILL.md](SKILL.md), and the introduction page is https://lab.moonstone.jp/muse-chooses-mail/. Requirements: a server running PHP 8.0+, MySQL/MariaDB or SQLite, mail accounts reachable over IMAP, and your own Muse account.
