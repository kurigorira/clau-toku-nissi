<?php
/**
 * 稼働サーバがこのシステムの要件を満たしているかを確認する。
 *
 * このファイル自体は PHP 5.2 でも動くように書いてある
 * （型宣言・アロー関数・短縮配列を使っていない）。
 * サーバが古すぎる場合でも「古すぎる」と表示できるようにするため。
 *
 * 使い方:
 *   コマンドラインから  php tools/check_env.php
 *   ブラウザから        このファイルを公開領域に置いて開く（確認後は必ず削除すること）
 */

$isCli = (php_sapi_name() === 'cli');
$nl    = $isCli ? "\n" : "<br>\n";
if (!$isCli) { echo "<pre style='font-family:monospace'>"; }

$ng = 0;
$warn = 0;

/**
 * httpd.conf を探し、public/ を指す Alias が書かれているかを調べる。
 *   true  … Alias が見つかった（公開フォルダの中に置いていても塞がっている）
 *   null  … httpd.conf を読めず、判断できない
 */
function find_public_alias() {
    $candidates = array(
        'C:/Apache24/conf/httpd.conf',
        'C:/Program Files/Apache24/conf/httpd.conf',
        '/etc/apache2/apache2.conf',
        '/etc/httpd/conf/httpd.conf',
    );
    foreach ($candidates as $conf) {
        if (!is_readable($conf)) {
            continue;
        }
        $text = file_get_contents($conf);
        if ($text === false) {
            continue;
        }
        // 「Alias /なにか  "…/public"」の行があるか。コメント行は除く
        foreach (explode("\n", $text) as $l) {
            $l = trim($l);
            if ($l === '' || $l[0] === '#') {
                continue;
            }
            if (stripos($l, 'Alias') === 0 && preg_match('#public/?["\']?\s*$#i', $l)) {
                return true;
            }
        }
    }
    return null;
}

function line($status, $label, $detail) {
    global $nl, $ng, $warn;
    if ($status === 'NG')   { $ng++; }
    if ($status === '注意') { $warn++; }
    printf("  [%-4s] %-34s %s%s", $status, $label, $detail, $nl);
}

echo "病院日誌・医事統計表 入力システム　環境チェック" . $nl;
// 置いたファイルが最新かを確かめる。リポジトリの src/version.php と同じなら最新
$verFile = dirname(dirname(__FILE__)) . '/src/version.php';
if (is_readable($verFile)) { include_once $verFile; }
echo "版 " . (defined('APP_VERSION') ? APP_VERSION : '不明（src/version.php が無い＝2026-09-30より前の古いファイル）') . $nl;
echo str_repeat("=", 68) . $nl;

// ---- PHP本体 ----
echo $nl . "PHP" . $nl;
$v = PHP_VERSION;
if (version_compare($v, '7.4.0', '>=')) {
    line('OK', 'PHPバージョン', $v . '（要件 7.4 以上）');
} elseif (version_compare($v, '7.1.0', '>=')) {
    line('注意', 'PHPバージョン', $v . ' … 7.4未満です。アロー関数を使わない形に'
        . '書き換えれば動きます。開発者に連絡してください');
} else {
    line('NG', 'PHPバージョン', $v . ' … 古すぎます。7.4以上への更新が必要です');
}
line(PHP_INT_SIZE >= 8 ? 'OK' : '注意', '整数のビット数', (PHP_INT_SIZE * 8) . 'bit');

// ---- 拡張モジュール ----
echo $nl . "拡張モジュール" . $nl;
$need = array(
    'pdo'       => 'データベース接続に必須',
    'pdo_mysql' => 'MySQL/MariaDB接続に必須',
    'mbstring'  => '日本語の扱いに必須',
    'session'   => 'ログイン状態の保持に必須',
    'json'      => '内部処理で使用',
);
foreach ($need as $ext => $why) {
    line(extension_loaded($ext) ? 'OK' : 'NG', $ext, extension_loaded($ext) ? $why : '未導入 … ' . $why);
}
// 必須ではないが、あるとDBサーバを立てずにSQLiteで動かす選択肢が取れる
line(extension_loaded('pdo_sqlite') ? 'OK' : '注意', 'pdo_sqlite',
     extension_loaded('pdo_sqlite')
        ? 'あり（MySQLを立てない場合はSQLiteでも動かせる）'
        : 'なし（MySQL/MariaDBが必要）');
// 日報のExcel（.xlsx）を読み込むのに使う。無くても手で転記はできる
line(class_exists('ZipArchive') && extension_loaded('simplexml') ? 'OK' : '注意', 'zip / simplexml',
     class_exists('ZipArchive') && extension_loaded('simplexml')
        ? 'あり（日報のExcelを読み込める）'
        : 'なし … 日報のExcelを読み込めない。php.ini の extension=zip を有効にして Apache を再起動');

// ---- 設定 ----
echo $nl . "PHPの設定" . $nl;
$enc = ini_get('default_charset');
line(($enc === '' || strtolower($enc) === 'utf-8') ? 'OK' : '注意',
     'default_charset', $enc === '' ? '(未設定。UTF-8として扱われます)' : $enc);
$mbi = function_exists('mb_internal_encoding') ? mb_internal_encoding() : '-';
line((strtoupper($mbi) === 'UTF-8' || $mbi === '-') ? 'OK' : '注意', 'mb_internal_encoding', $mbi);
line(ini_get('display_errors') ? '注意' : 'OK', 'display_errors',
     ini_get('display_errors') ? 'オン … 本番ではオフを推奨（エラー内容が利用者に見えます）' : 'オフ');
$log = ini_get('log_errors');
line($log ? 'OK' : '注意', 'log_errors',
     $log ? 'オン（出力先: ' . (ini_get('error_log') ? ini_get('error_log') : 'サーバ既定') . '）'
          : 'オフ … 障害時に原因を追えないためオンを推奨');

// ---- データベース ----
echo $nl . "データベース" . $nl;
$confPath = dirname(dirname(__FILE__)) . '/config/config.php';
if (!is_file($confPath)) {
    line('注意', 'config/config.php', '未作成 … config.sample.php をコピーして作成してください');
} else {
    $conf = include $confPath;
    try {
        $pdo = new PDO($conf['db']['dsn'], $conf['db']['user'], $conf['db']['pass']);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        line('OK', 'DB接続', '成功');

        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sv     = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        line('OK', 'DBの種類とバージョン', $driver . ' ' . $sv);

        if ($driver === 'mysql') {
            // utf8mb4 が使えるか。使えないと絵文字や一部の漢字で問題が出る
            $row = $pdo->query("SHOW CHARACTER SET LIKE 'utf8mb4'")->fetch(PDO::FETCH_ASSOC);
            line($row ? 'OK' : 'NG', 'utf8mb4', $row ? '利用可能' : '未対応 … MySQL 5.5.3 以上が必要です');

            $r2 = $pdo->query("SELECT @@character_set_database AS c")->fetch(PDO::FETCH_ASSOC);
            $cs = $r2 ? $r2['c'] : '?';
            line($cs === 'utf8mb4' ? 'OK' : '注意', 'データベースの文字コード',
                 $cs . ($cs === 'utf8mb4' ? '' : ' … utf8mb4 を推奨（現行の nissi テーブルは sjis）'));
        }

        // テーブルが作られているか
        $tables = array('m_dept', 'm_item', 'd_daily_value', 'd_submission', 'd_audit');
        $missing = array();
        foreach ($tables as $t) {
            try { $pdo->query('SELECT 1 FROM ' . $t . ' LIMIT 1'); }
            catch (Exception $e) { $missing[] = $t; }
        }
        line(count($missing) === 0 ? 'OK' : '注意', 'テーブル',
             count($missing) === 0 ? '作成済み'
             : '未作成: ' . implode(', ', $missing) . ' … db/schema.sql を流してください');

        if (count($missing) === 0) {
            $c = $pdo->query('SELECT COUNT(*) FROM m_item')->fetchColumn();
            line($c > 0 ? 'OK' : '注意', '項目マスタ',
                 $c > 0 ? $c . '項目' : '空 … db/seed_master.sql を流してください');
        }

        // 閲覧履歴のテーブル（後から足したので、既存のサーバでは別に流す必要がある）
        $hasLog = true;
        try { $pdo->query('SELECT 1 FROM d_access_log LIMIT 1'); }
        catch (Exception $e) { $hasLog = false; }
        line($hasLog ? 'OK' : '注意', '閲覧履歴',
             $hasLog ? 'テーブルあり'
             : '未作成 … php db\\tools\\run_sql.php --user=root --pass=... db\\migrations\\002_access_log.sql');

        // 職員の電子カルテの部署名（後から足した列）
        $hasEmrDept = true;
        try { $pdo->query('SELECT emr_dept FROM m_user WHERE 1 = 0'); }
        catch (Exception $e) { $hasEmrDept = false; }
        line($hasEmrDept ? 'OK' : '注意', '職員の電子カルテ部署',
             $hasEmrDept ? '列あり'
             : '未作成 … php db\\tools\\run_sql.php --user=root --pass=... db\\migrations\\003_user_emr_dept.sql');

        // 月別の目標（事業計画の Excel の取り込み先。後から足したテーブル）
        $hasTm = true;
        try { $pdo->query('SELECT 1 FROM m_target_month LIMIT 1'); }
        catch (Exception $e) { $hasTm = false; }
        line($hasTm ? 'OK' : '注意', '月別の目標',
             $hasTm ? 'テーブルあり'
             : '未作成 … php db\\tools\\run_sql.php --user=root --pass=... db\\migrations\\004_target_month.sql');
    } catch (Exception $e) {
        line('NG', 'DB接続', '失敗: ' . $e->getMessage());
    }
}

// ---- バックアップ ----
// 「取れているつもりで止まっている」のがバックアップで最も多い壊れ方なので、
// 最後に取れた日付をここで見えるようにする。
// ---- 電子カルテからの起動 ----
// ログイン画面が出て電子カルテIDが引き継がれないときは、ほぼここ（mode が local のまま・パラメータ名の違い）
echo $nl . "電子カルテからの起動" . $nl;
$au = isset($conf) && isset($conf['auth']) ? $conf['auth'] : array();
$auMode  = isset($au['mode']) ? $au['mode'] : 'emr';
$auParam = isset($au['emr_param']) ? $au['emr_param'] : 'staffId';
if ($auMode === 'emr') {
    line('OK', '認証方式', "emr（電子カルテから ?{$auParam}=職員ID で開く）");
} else {
    line('注意', '認証方式', "{$auMode} … 電子カルテIDは使われず、ログイン画面が出ます。"
        . "config/config.php の auth.mode を 'emr' にしてください");
}
line('情報', 'パラメータ名', $auParam . ' … 電子カルテのボタンの引数（例 ?staffId=$$INPCDN$$）と一字一句同じに');

// ---- 病院日誌のPDF ----
// サーバの Chrome / Edge でPDFを作る（src/pdf.php）。見つからなければ「PDFでダウンロード」は案内を出すだけになる
echo $nl . "病院日誌のPDF" . $nl;
if (version_compare(PHP_VERSION, '7.4.0', '>=')) {
    $root = dirname(dirname(__FILE__));
    if (!function_exists('cfg')) {
        // check_env は src/db.php を読まないので、pdf_browser() が使う cfg() をここで用意する
        function cfg($key) { global $conf; return isset($conf) && is_array($conf) && isset($conf[$key]) ? $conf[$key] : null; }
    }
    require_once $root . '/src/pdf.php';
    $pb = pdf_browser();
    $pdfConf = isset($conf['pdf']['browser']) ? trim($conf['pdf']['browser']) : '';
    if ($pb !== null) {
        line('OK', 'PDFを作るブラウザ', $pb);
    } elseif ($pdfConf !== '') {
        line('注意', 'PDFを作るブラウザ', "config.php の pdf.browser に書いたパスがありません（{$pdfConf}）");
    } else {
        line('注意', 'PDFを作るブラウザ', 'Chrome も Edge も見つかりません。config.php の pdf.browser にパスを書く'
            . '（無くても「印刷用」から PDF に保存はできる）');
    }
    if (!function_exists('proc_open')) {
        line('注意', 'proc_open', '無効（php.ini の disable_functions）。PDFを作れません');
    } elseif ($pb !== null) {
        // 実際に小さなPDFを作ってみる。コマンドで動かすと、Apache（サービス）から動かすときとは
        // 使うアカウントが違うので、ここで OK でも画面で作れないことはある（README「病院日誌のPDF」）
        $tr = html_to_pdf('<!doctype html><meta charset="utf-8"><p>病院日誌 PDF の試し</p>');
        if ($tr['pdf'] !== null) {
            line('OK', 'PDFの試し作成', $tr['seconds'] . '秒で作れた');
        } else {
            line('注意', 'PDFの試し作成', $tr['error']);
        }
    }
}

// ---- 電子カルテシステムの職員テーブル ----
// 職員画面の「電子カルテシステムから読み込む」（src/staff_db.php）。テーブル名・列名を決めるために候補を出す（中身は出さない）
echo $nl . "電子カルテシステムの職員テーブル" . $nl;
if (version_compare(PHP_VERSION, '7.4.0', '>=')) {
    if (!function_exists('cfg')) {
        function cfg($key) { global $conf; return isset($conf) && is_array($conf) && isset($conf[$key]) ? $conf[$key] : null; }
    }
    require_once dirname(dirname(__FILE__)) . '/src/staff_db.php';
    $sdc = staff_db_conf();
    if ($sdc === null) {
        line('情報', '接続先（staff_db）', '未設定 … 使うときは config.php の staff_db に電子カルテシステムの接続先を書く');
    } else {
        try {
            $sdp = staff_db_connect($sdc);
            line('OK', '電子カルテシステムへの接続', '成功');
            // NEWTONS2.0 のユーザーマスタ（Userm）があれば先に出す
            $um = staff_db_table($sdp, 'Userm');
            if ($um !== null) {
                line('OK', 'ユーザーマスタ ' . $um['name'], count($um['columns']) . '列 … ' . implode(', ', array_slice(array_keys($um['columns']), 0, 30))
                    . (count($um['columns']) > 30 ? ' ほか' : ''));
            }
            $cand = staff_db_candidates($sdp);
            if (!$cand) {
                line('注意', '職員テーブルの候補', '名前に syoku・staff などを含むテーブルが見つかりません');
            }
            foreach ($cand as $c) {
                line('情報', '候補 ' . $c['table'], ($c['count'] === null ? '件数不明' : $c['count'] . '件') . ' … 列: '
                    . implode(', ', array_slice($c['columns'], 0, 25)) . (count($c['columns']) > 25 ? ' ほか' : ''));
            }
            if (trim((string)(isset($sdc['sql']) ? $sdc['sql'] : '')) === '') {
                line('情報', '職員を読む列', 'config.php の staff_db.sql は空 … 職員画面の「読む先の設定」でテーブル（Userm）と列を選ぶ');
            } else {
                $sdf = staff_db_fetch($sdc);
                if ($sdf['error'] !== null) {
                    line('NG', '職員を読む SELECT 文', $sdf['error']);
                } else {
                    $digits = 0; $depts = array();
                    foreach ($sdf['rows'] as $r) {
                        if (preg_match('/^\d+$/', trim(mb_convert_kana((string)$r[0], 'as', 'UTF-8')))) { $digits++; }
                        $depts[trim((string)$r[2])] = true;
                    }
                    line(count($sdf['rows']) > 0 && $digits > 0 ? 'OK' : '注意', '職員を読む SELECT 文',
                        count($sdf['rows']) . '件（IDが数字の人 ' . $digits . '件・部署名 ' . count($depts) . '種類）');
                }
            }
        } catch (Throwable $e) {
            line('NG', '電子カルテシステムへの接続', '失敗: ' . $e->getMessage());
        }
    }
}

echo $nl . "バックアップ" . $nl;
$bk = isset($conf) && isset($conf['backup']) ? $conf['backup'] : array();
$bkDir = isset($bk['dir']) ? $bk['dir'] : '';
if ($bkDir === '') {
    line('注意', 'バックアップ設定', '未設定 … config/config.php に backup.dir を書き、'
        . 'tools/backup.bat をタスクスケジューラに登録してください');
} elseif (!is_dir($bkDir)) {
    line('NG', 'バックアップ', '保存先がありません: ' . $bkDir);
} else {
    $files = glob(rtrim($bkDir, '/\\') . '/nissi_*.sql');
    if (!$files) {
        line('NG', 'バックアップ', '1つもありません（' . $bkDir . '）… 一度 '
            . 'php db/tools/backup.php を実行してください');
    } else {
        sort($files);
        $newest = $files[count($files) - 1];
        $age    = floor((time() - filemtime($newest)) / 86400);
        $detail = basename($newest) . '（' . date('Y-m-d H:i', filemtime($newest)) . '・'
                . count($files) . '世代）';
        if ($age >= 2) {
            line('NG', 'バックアップ', $detail . ' … ' . $age . '日前で止まっています');
        } else {
            line('OK', 'バックアップ', $detail);
        }
        // 末尾の目印が無いファイルは、途中で落ちた不完全なもの
        $tail = '';
        $fp = fopen($newest, 'rb');
        if ($fp) {
            fseek($fp, max(0, filesize($newest) - 200));
            $tail = fread($fp, 200);
            fclose($fp);
        }
        line(strpos($tail, 'ここまでで終わり') !== false ? 'OK' : 'NG', '最新ファイルの完全性',
             strpos($tail, 'ここまでで終わり') !== false
                ? '最後まで書けています'
                : '途中で切れています。復旧に使えません');
    }
}

// ---- ファイル配置 ----
echo $nl . "ファイル配置" . $nl;
$root = dirname(dirname(__FILE__));
line(is_dir($root . '/public') ? 'OK' : 'NG', 'public/ ディレクトリ',
     is_dir($root . '/public') ? 'あり（Webの公開先はここを指すこと）' : 'なし');

// アプリ全体が公開フォルダの中に置かれていないか。
// 中に置くと config/config.php（DB接続情報）や db/*.sql、db/*.sqlite が
// ブラウザから直接ダウンロードできてしまう。
$path = str_replace('\\', '/', realpath($root));
$inDocRoot = false;
foreach (array('/htdocs/', '/www/', '/public_html/', '/wwwroot/', '/webroot/') as $marker) {
    if (stripos($path . '/', $marker) !== false) {
        $inDocRoot = true;
        break;
    }
}
$docroot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '';
if (!$isCli && $docroot !== '') {
    $rs = realpath($root . '/src');
    $rd = realpath($docroot);
    if ($rs && $rd && strpos(str_replace('\\', '/', $rs), str_replace('\\', '/', $rd)) === 0) {
        $inDocRoot = true;
    }
}
if ($inDocRoot) {
    // 公開フォルダの中にあっても、Alias で public/ だけを公開していれば塞がっている。
    // httpd.conf を読めるなら実際に確認し、読めない場合だけ判断を保留する。
    $alias = find_public_alias();
    if ($alias === true) {
        line('OK', 'アプリの置き場所',
            '公開フォルダの中だが Alias で public/ だけを公開している（' . $path . '）');
    } else {
        line('注意', 'アプリの置き場所',
            '公開フォルダの中にあります（' . $path . '）');
        echo '         Alias で public/ だけを公開していないと、config/config.php・'
           . 'db/*.sql・db/*.sqlite が' . $nl;
        echo '         ブラウザから直接読めてしまいます（READMEの「Apacheの設定」参照）。' . $nl;
        echo '         設定済みかどうかは、ブラウザで /nissi/db/schema.sql を開いて' . $nl;
        echo '         403 か 404 になれば対処済みです。中身が見えたら未対処です。' . $nl;
    }
} else {
    line('OK', 'アプリの置き場所', '公開フォルダの外（' . $path . '）');
}

// 開発用SQLiteが残っていないか。本番に置くと丸ごとダウンロードされうる
if (is_file($root . '/db/dev.sqlite')) {
    line($inDocRoot ? 'NG' : '注意', 'db/dev.sqlite',
        '開発用のデータベース実体が残っています。本番サーバでは削除してください');
}

echo $nl . str_repeat("=", 68) . $nl;
if ($ng > 0) {
    echo "NG が {$ng} 件あります。解消しないと動きません。" . $nl;
} elseif ($warn > 0) {
    echo "NG はありません。注意 {$warn} 件を確認してください。" . $nl;
} else {
    echo "すべて問題ありません。" . $nl;
}
if (!$isCli) { echo "</pre>"; }
