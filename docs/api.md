# API 仕様

画面（Vue）とサーバ（Laravel）の約束事（タスク C2）。中身は C2 の担当が決める。層の分け方は [architecture.md](architecture.md)。

## 例の JSON の置き場所
- 出力の例は `src/resources/api-examples/<リソース>/<名前>.json` に置き、ここからリンクする（画面のモックとバックのテストが同じファイルを読むため）。
- JSON の形を変えるときは、このファイル・例の JSON・Resource・テストを同じ PR で直す。
