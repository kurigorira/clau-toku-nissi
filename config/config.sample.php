<?php
/**
 * 設定ファイルのひな形。
 *
 * このファイルを config/config.php にコピーして、環境に合わせて書き換える。
 * config/config.php は .gitignore に入れてあり、リポジトリには含めない
 * （DBのパスワードを含むため）。
 */

return [

    // ---- データベース接続 ------------------------------------------------
    // 本番は MySQL / MariaDB。root は使わず、このアプリ専用のユーザを作り、
    // nissi データベースに対する SELECT/INSERT/UPDATE/DELETE のみを付与する。
    //   CREATE USER 'nissi'@'localhost' IDENTIFIED BY '...';
    //   GRANT SELECT,INSERT,UPDATE,DELETE ON nissi.* TO 'nissi'@'localhost';
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=nissi;charset=utf8mb4',
        'user' => 'nissi',
        'pass' => '',
    ],

    // ---- 入力者の特定方法 ------------------------------------------------
    // 'emr'   電子カルテから引き継がれた職員IDを使う（本番）
    // 'local' 職員ID＋パスワードでこのシステムにログインする（予備・保守用）
    //
    // ※ emr_param は電子カルテがIDを渡してくるパラメータ名。
    //    職員食注文アプリと同じ staffId（大文字の I・下線なし）。電子カルテのボタンの引数と一字一句同じにする
    //    （引数の例 --app=http://10.20.103.125/nissi/public/index.php?staffId=$$INPCDN$$）。
    // ※ URLで平文のIDを受け取る方式は、他人のIDを名乗れてしまう。
    //    院内閉域網＋監査ログ（d_audit）で許容するか、emr_secret による
    //    検証を有効にするかは運用で決める。emr_secret が空文字なら検証しない。
    //    どちらの場合も、医事課・管理者の権限は画面でパスワードを確かめてから使える（elevate.php）。
    'auth' => [
        'mode'       => 'emr',
        'emr_param'  => 'staffId',
        'emr_secret' => '',
        // 無操作がこの分数続いたらセッションを切る（共用の電子カルテ端末で前の人のまま使われないように）。
        // 0 にすると切らない。電子カルテから開き直せばすぐ戻れる
        'idle_minutes' => 30,
    ],

    // ---- 病院日誌のPDF ----------------------------------------------------
    // サーバの Chrome か Edge でPDFを作る。空ならよくある場所を探す
    // （C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe、Edge の msedge.exe など）。
    // 見つからないときはここにパスを書く。例 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe'
    'pdf' => [
        'browser' => '',
    ],

    // ---- 職員マスタを電子カルテシステムから読む ------------------------------------
    // 職員画面の「電子カルテシステムから読み込む」が使う（src/staff_db.php）。dsn が空なら使わない。
    // 電子カルテシステム（NEWTONS2.0）の SQL Server。読み取り専用のユーザにする（SELECT しかしない）。
    // どのテーブルのどの列を読むかは、職員画面の「読む先の設定」で選ぶ（既定はユーザーマスタ Userm）。sql は空でよい。
    // sql に SELECT 文を書いた場合はそちらが優先（職員ID・氏名・部署名を emr_id・name・dept という別名で返す）。
    //   例 'SELECT SyokuinCd AS emr_id, SyokuinNm AS name, BusyoNm AS dept FROM dbo.massyokuin WHERE SsiCd = \'05012000\''
    'staff_db' => [
        'dsn'  => '',   // 例 'sqlsrv:Server=nagasakisrv11;Database=nagasakidb'
        'user' => '',
        'pass' => '',
        'sql'  => '',
    ],

    // ---- バックアップ ----------------------------------------------------
    // db/tools/backup.php が使う。復旧は db/tools/run_sql.php で流す。
    //
    // ※ バックアップには d_tokki の患者ID・氏名と、m_user のパスワードハッシュが入る。
    //   公開フォルダ（htdocs など）の中を指定すると backup.php は実行を拒否する。
    //   保存先のアクセス権も絞ること。
    'backup' => [
        'dir'     => 'C:/backup/nissi',   // まずここへ取る
        'copy_to' => '',                  // 院内の共有フォルダなど。例 //サーバ名/共有/backup/nissi
        'keep'    => 30,                  // 残す世代数
    ],

    // ---- 閲覧履歴 --------------------------------------------------------
    // 誰が・いつ・どの画面を見たか（管理者の「閲覧履歴」画面で見られる）。
    // この日数より古い行は自動で消す。院内規程に保存期間の定めがあればそれに合わせる。0 にすると消さない
    'access_log' => [
        'keep_days' => 1095,    // 3年
    ],

    // ---- その他 ----------------------------------------------------------
    'timezone' => 'Asia/Tokyo',

    // true にすると画面にエラー内容を出す。本番では必ず false。
    'debug' => false,
];
