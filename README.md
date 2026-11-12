# NobleStock

NobleStockは、PHPフレームワーク[Chandra](https://github.com/learnchi/chandra)で作成した在庫管理アプリケーションです。

店舗や倉庫の商品・在庫を管理し、バーコードを使って入出庫や店舗間の移動を記録できます。

## 機能

- 商品情報・商品画像・店舗別在庫の管理
- バーコードの生成・出力と、読み取りによる入出庫・店舗間移動
- 棚卸と実績・履歴の確認
- Excelによる商品・在庫・各種マスタの一括登録・出力
- ユーザー管理と画面ごとの権限設定

## インストールと環境設定


環境の準備からリポジトリ取得、データベースの設定、初回ログインまでの手順は、[Windowsでの導入手順](https://learnchi.github.io/noblestock/setup.html)をご覧ください。

## ドキュメント

- [Windowsでの導入手順](https://learnchi.github.io/noblestock/setup.html)

  XAMPPとComposerの準備から、初回ログインまでを案内します。
- [機能と使い方](https://learnchi.github.io/noblestock/guide.html)

  商品登録、バーコードによる入出庫・移動、権限設定などを紹介します。
- [テストガイド](https://learnchi.github.io/chandra/test.html)

  NobleStockを題材に、PHPUnitによるテストの書き方と実行方法を学びます。

## リリース履歴

変更内容は、[リリース一覧](https://github.com/learnchi/noblestock/releases)をご覧ください。

## 動作環境

- PHP 8.2以上
- MySQL / MariaDB
- Apache
- Composer

## ライセンス

MIT
