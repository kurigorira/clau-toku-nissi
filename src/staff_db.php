<?php
/**
 * 職員マスタを電子カルテシステム（NEWTONS2.0 の SQL Server）から直接読む。
 *
 * 接続先は config.php の staff_db に書く。どのテーブルのどの列を読むかは、職員画面の「読む先の設定」で選んで
 * m_config（staff_db:table・staff_db:id_col …）に保存する（2026-12〜。既定のテーブルは NEWTONS2.0 のユーザーマスタ Userm）。
 * config.php の staff_db.sql に SELECT 文を書いた場合は、そちらが優先（今までどおり）。
 * 読んだ結果は電子カルテの職員一覧（syokuinID.csv）と同じ形にして、職員画面の同じ確認画面へ回す
 * （部署名の対応表を確かめてから登録する。public/admin_user.php の csv_emr_start()）。
 *
 * このファイルは他のファイルを読まない（tools/check_env.php からも使うため。cfg() は呼ぶ側が用意する。
 * 画面の設定は db_all() があるとき＝アプリの中からだけ読む）。
 */

/** 設定（dsn が空なら null＝使わない）。 */
function staff_db_conf(): ?array
{
    $c = cfg('staff_db');
    if (!is_array($c) || trim((string)($c['dsn'] ?? '')) === '') {
        return null;
    }
    return $c;
}

/** 接続する。SQL Server は待ち時間を短くする（つながらないとき画面が長く止まらないように）。 */
function staff_db_connect(array $c): PDO
{
    $dsn = trim((string)$c['dsn']);
    if (stripos($dsn, 'sqlsrv:') === 0 && stripos($dsn, 'LoginTimeout') === false) {
        $dsn .= ';LoginTimeout=5';
    }
    return new PDO($dsn, $c['user'] ?? null, $c['pass'] ?? null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/**
 * 設定の SELECT 文で職員を読む。列は emr_id・name・dept（大文字小文字は問わない）。
 *
 * @return array ['rows' => [[ID, 氏名, 部署名（そのまま）], ...], 'error' => 文|null]
 */
function staff_db_fetch(?array $c = null): array
{
    $c = $c ?? staff_db_conf();
    if ($c === null) {
        return ['rows' => [], 'error' => 'config.php の staff_db（電子カルテシステムの接続先）が設定されていません。'];
    }
    $sql = trim((string)($c['sql'] ?? ''));
    $params = [];
    try {
        $pdo = staff_db_connect($c);
        if ($sql === '') {
            // 職員画面の「読む先の設定」から SELECT 文を組み立てる
            $set = staff_db_settings();
            if ($set['id_col'] === '' || $set['name_col'] === '' || $set['dept_col'] === '') {
                return ['rows' => [], 'error' => '電子カルテシステムのどの列を読むかが決まっていません。'
                    . '職員画面の「読む先の設定」で、テーブル（' . $set['table'] . '）の職員ID・氏名・部署の列を選んで保存してください。'];
            }
            $b = staff_db_build_select($pdo, $set);
            if ($b['error'] !== null) {
                return ['rows' => [], 'error' => $b['error']];
            }
            [$sql, $params] = [$b['sql'], $b['params']];
        } elseif (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql)) {
            return ['rows' => [], 'error' => 'staff_db.sql は SELECT 文だけ書けます。'];
        }
        $rows = [];
        $st = $pdo->prepare($sql);
        $st->execute($params);
        foreach ($st as $r) {
            $r = array_change_key_case($r, CASE_LOWER);
            if (!array_key_exists('emr_id', $r) || !array_key_exists('name', $r) || !array_key_exists('dept', $r)) {
                return ['rows' => [], 'error' => 'staff_db.sql の結果に emr_id・name・dept の列がありません'
                    . '（SELECT 職員ID AS emr_id, 氏名 AS name, 部署名 AS dept … のように別名を付けてください）。'];
            }
            $rows[] = [$r['emr_id'], $r['name'], $r['dept']];
        }
        return ['rows' => $rows, 'error' => null];
    } catch (Throwable $e) {
        error_log('電子カルテシステムの職員の読み込みに失敗: ' . $e->getMessage());
        return ['rows' => [], 'error' => '電子カルテシステムから読めませんでした：' . $e->getMessage()];
    }
}

/**
 * 職員画面の確認画面へ回す形（users_read_emr_csv() と同じ）にする。src/users.php の users_emr_row() を使う。
 *
 * @return array ['issued' => '電子カルテシステム …', 'rows' => [[番号, ID, 氏名, 部署名], ...], 'error' => 文|null]
 */
function staff_db_read(): array
{
    $f = staff_db_fetch();
    $issued = '電子カルテシステムから読み込み ' . date('Y-m-d H:i');
    if ($f['error'] !== null) {
        return ['issued' => $issued, 'rows' => [], 'error' => $f['error']];
    }
    $rows = [];
    $n = 0;
    foreach ($f['rows'] as [$id, $name, $dept]) {
        $n++;
        $row = users_emr_row($id, $name, $dept);
        if ($row !== null) {
            $rows[] = array_merge([$n], $row);
        }
    }
    if (!$rows) {
        return ['issued' => $issued, 'rows' => [], 'error' => '電子カルテシステムから職員の行が1件も読めませんでした（emr_id が数字の行がありません）。'];
    }
    return ['issued' => $issued, 'rows' => $rows, 'error' => null];
}

/**
 * 職員テーブルの候補（名前に syoku・shoku・staff など）と列の一覧。中身（氏名など）は読まない。
 *
 * @return array [['table' => 名前, 'columns' => [列名...], 'count' => 件数|null], ...]
 */
function staff_db_candidates(PDO $pdo): array
{
    $words  = ['syoku', 'shoku', 'staff', 'user', 'tanto', 'tantou', 'emp', 'isi', 'ishi', 'kango', 'riyo'];
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $tables = [];
    if ($driver === 'sqlite') {
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'view') ORDER BY name") as $r) {
            $tables[$r['name']] = [];
        }
        foreach (array_keys($tables) as $t) {
            foreach ($pdo->query('PRAGMA table_info(' . $pdo->quote($t) . ')') as $c) {
                $tables[$t][] = $c['name'];
            }
        }
    } else {
        foreach ($pdo->query('SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t, COLUMN_NAME AS c FROM INFORMATION_SCHEMA.COLUMNS
                               ORDER BY TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION') as $r) {
            $tables[$r['s'] . '.' . $r['t']][] = $r['c'];
        }
    }
    $out = [];
    foreach ($tables as $t => $cols) {
        $name = strtolower(substr((string)strrchr('.' . $t, '.'), 1));
        foreach ($words as $w) {
            if (strpos($name, $w) !== false) {
                $out[] = ['table' => $t, 'columns' => $cols, 'count' => null];
                break;
            }
        }
        if (count($out) >= 30) {
            break;
        }
    }
    foreach ($out as $i => $o) {
        $q = $driver === 'sqlite' ? '"' . str_replace('"', '""', $o['table']) . '"'
                                  : implode('.', array_map(fn($p) => '[' . str_replace(']', ']]', $p) . ']', explode('.', $o['table'], 2)));
        try {
            $out[$i]['count'] = (int)$pdo->query("SELECT COUNT(*) FROM {$q}")->fetchColumn();
        } catch (Throwable $e) {
            // 権限が無いテーブルなどは件数なし
        }
    }
    return $out;
}

/* ------------------------------------------------------------------ 読む先の設定（職員画面で選ぶ） */

/** 読む先の設定の項目。 */
function staff_db_setting_keys(): array
{
    return ['table', 'id_col', 'name_col', 'dept_col', 'retire_col', 'flag_col', 'flag_pos', 'flag_val', 'filter_col', 'filter_val', 'dn_table', 'dn_code', 'dn_name', 'dn_fcol', 'dn_fval'];
}

/**
 * Userm（NEWTONS2.0 のユーザーマスタ定義）の既定の列。テーブルが Userm でまだ何も選んでいないときに最初から選んでおく。
 * Tantocd＝ｺｰﾄﾞ、Tantonam＝漢字名称、Busyo＝部署ｺｰﾄﾞ、Yobi の5桁目＝1 が退職者。
 */
function staff_db_userm_defaults(): array
{
    return ['id_col' => 'Tantocd', 'name_col' => 'Tantonam', 'dept_col' => 'Busyo', 'flag_col' => 'Yobi', 'flag_pos' => '5', 'flag_val' => '1'];
}

/** 画面で選んだ読む先（m_config の staff_db:*）。テーブルの既定は Userm（NEWTONS2.0 のユーザーマスタ）。 */
function staff_db_settings(): array
{
    $set = array_fill_keys(staff_db_setting_keys(), '');
    $set['table'] = 'Userm';
    if (function_exists('db_all')) {
        foreach (db_all("SELECT config_key, config_value FROM m_config WHERE config_key LIKE 'staff_db:%'") as $r) {
            $k = substr($r['config_key'], 9);
            if (array_key_exists($k, $set)) {
                $set[$k] = trim((string)$r['config_value']);
            }
        }
    }
    if ($set['table'] === '') {
        $set['table'] = 'Userm';
    }
    return $set;
}

/** 読む先を保存する（m_config）。 */
function staff_db_settings_save(array $set): void
{
    foreach (staff_db_setting_keys() as $k) {
        db_exec('DELETE FROM m_config WHERE config_key = ?', ['staff_db:' . $k]);
        db_exec("INSERT INTO m_config (config_key, valid_from, config_value, note) VALUES (?, '2000-01-01', ?, ?)",
            ['staff_db:' . $k, (string)($set[$k] ?? ''), '職員を読む電子カルテシステムのテーブル・列（職員画面の「読む先の設定」）']);
    }
}

/**
 * テーブルを名前で探す（大文字小文字・スキーマ名は問わない。Userm → dbo.Userm）。見つからなければ null。
 * @return array|null ['name' => 'dbo.Userm', 'columns' => [列名 => 型]]
 */
function staff_db_table(PDO $pdo, string $want): ?array
{
    $want = strtolower(trim($want));
    $want = substr((string)strrchr('.' . $want, '.'), 1);     // dbo.Userm → userm
    if ($want === '') {
        return null;
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'view')") as $r) {
            if (strtolower($r['name']) === $want) {
                $cols = [];
                foreach ($pdo->query('PRAGMA table_info(' . $pdo->quote($r['name']) . ')') as $c) {
                    $cols[$c['name']] = strtolower((string)$c['type']);
                }
                return ['name' => $r['name'], 'columns' => $cols];
            }
        }
        return null;
    }
    $st = $pdo->prepare('SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE LOWER(TABLE_NAME) = ? ORDER BY TABLE_SCHEMA, ORDINAL_POSITION');
    $st->execute([$want]);
    $name = null;
    $cols = [];
    foreach ($st as $r) {
        $full = $r['s'] . '.' . $r['t'];
        if ($name !== null && $full !== $name) {
            break;                                   // 同じ名前が別のスキーマにもあれば、最初のもの
        }
        $name = $full;
        $cols[$r['c']] = strtolower((string)$r['d']);
    }
    return $name === null ? null : ['name' => $name, 'columns' => $cols];
}

/** 表名・列名を SQL に書ける形にする（SQL Server は [ ]、SQLite は " "）。名前は staff_db_table() で確かめたものだけを渡す。 */
function staff_db_ident(PDO $pdo, string $name, bool $isTable = false): string
{
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $parts  = $isTable && !$sqlite ? explode('.', $name, 2) : [$name];
    return implode('.', array_map(fn($p) => $sqlite ? '"' . str_replace('"', '""', $p) . '"' : '[' . str_replace(']', ']]', $p) . ']', $parts));
}

/**
 * 読む先の設定から SELECT 文を組み立てる。表・列は実際にあるものだけ（画面から任意の SQL は書けない）。
 *   退職日の列 … 空・0・今日より後の人だけ
 *   退職者の印 … 列の n 文字目が値の人を除く（Userm は Yobi の5文字目＝1）
 *   絞り込み   … 列＝値の人だけ
 *   部署名を引く表 … 部署コードを名前にする（コードの列・名称の列・絞り込み）。見つからないコードはコードのまま
 * 結果の列は emr_id・name・dept（名前）・dept_code（元の値）。
 *
 * @param bool $withRetired true なら退職者も含める（見本で「除いた人数」を数えるため）
 * @return array ['sql' => 文, 'params' => [...], 'table' => 'dbo.Userm', 'error' => 文|null]
 */
function staff_db_build_select(PDO $pdo, array $set, bool $withRetired = false): array
{
    $set += array_fill_keys(staff_db_setting_keys(), '');
    $fail = fn(string $msg, string $t = '') => ['sql' => '', 'params' => [], 'table' => $t, 'error' => $msg];
    $t = staff_db_table($pdo, $set['table']);
    if ($t === null) {
        return $fail("電子カルテシステムにテーブル「{$set['table']}」が見つかりません。");
    }
    foreach (['id_col' => '職員ID', 'name_col' => '氏名', 'dept_col' => '部署', 'retire_col' => '退職日', 'flag_col' => '退職者の印', 'filter_col' => '絞り込み'] as $k => $label) {
        if ($set[$k] !== '' && !array_key_exists($set[$k], $t['columns'])) {
            return $fail("{$label}の列「{$set[$k]}」が {$t['name']} にありません。", $t['name']);
        }
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $u = fn(string $c) => 'u.' . staff_db_ident($pdo, $c);
    $params = [];

    // 部署名を引く表（相関サブクエリ。名前が2つ以上あっても職員の行は増えない）
    $dept = $u($set['dept_col']);
    if ($set['dn_table'] !== '') {
        $d = staff_db_table($pdo, $set['dn_table']);
        if ($d === null) {
            return $fail("部署名を引く表「{$set['dn_table']}」が見つかりません。", $t['name']);
        }
        foreach (['dn_code' => 'コード', 'dn_name' => '名称', 'dn_fcol' => '絞り込み'] as $k => $label) {
            if ($set[$k] !== '' && !array_key_exists($set[$k], $d['columns'])) {
                return $fail("部署名を引く表の{$label}の列「{$set[$k]}」が {$d['name']} にありません。", $t['name']);
            }
        }
        if ($set['dn_code'] === '' || $set['dn_name'] === '') {
            return $fail('部署名を引く表の、コードの列と名称の列を選んでください。', $t['name']);
        }
        $n  = fn(string $c) => 'n.' . staff_db_ident($pdo, $c);
        $sub = 'SELECT MAX(RTRIM(' . $n($set['dn_name']) . ')) FROM ' . staff_db_ident($pdo, $d['name'], true) . ' n'
             . ' WHERE RTRIM(' . $n($set['dn_code']) . ') = RTRIM(' . $u($set['dept_col']) . ')';
        if ($set['dn_fcol'] !== '') {
            $sub .= ' AND ' . $n($set['dn_fcol']) . ' = ?';
            $params[] = $set['dn_fval'];
        }
        $dept = 'COALESCE((' . $sub . '), ' . $u($set['dept_col']) . ')';
    }
    $sql = 'SELECT ' . $u($set['id_col']) . ' AS emr_id, ' . $u($set['name_col']) . ' AS name, ' . $dept . ' AS dept, '
         . $u($set['dept_col']) . ' AS dept_code FROM ' . staff_db_ident($pdo, $t['name'], true) . ' u';

    $where = [];
    if ($set['filter_col'] !== '') {
        $where[]  = $u($set['filter_col']) . ' = ?';
        $params[] = $set['filter_val'];
    }
    if (!$withRetired && $set['retire_col'] !== '') {
        $r = $u($set['retire_col']);
        if (preg_match('/date|time/', $t['columns'][$set['retire_col']])) {
            $where[]  = "({$r} IS NULL OR {$r} > ?)";              // 日付の型
            $params[] = date('Y-m-d');
        } else {
            // 文字の型（20261231・2026/12/31 など）。空・0だけの値は退職していない人
            $x = "REPLACE(REPLACE({$r}, '/', ''), '-', '')";
            $where[]  = "({$r} IS NULL OR {$x} IN ('', '0', '00000000') OR {$x} > ?)";
            $params[] = date('Ymd');
        }
    }
    if (!$withRetired && $set['flag_col'] !== '' && $set['flag_val'] !== '') {
        $pos = max(1, min(100, (int)$set['flag_pos']));
        $f   = $u($set['flag_col']);
        $where[]  = "({$f} IS NULL OR " . ($sqlite ? 'substr' : 'SUBSTRING') . "({$f}, {$pos}, 1) <> ?)";
        $params[] = $set['flag_val'];
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    return ['sql' => $sql, 'params' => $params, 'table' => $t['name'], 'error' => null];
}

/**
 * 見本（先頭 $n 行）と人数。職員画面で列を選ぶときに使う（管理者の画面だけ）。
 * @return array ['rows' => [[ID, 氏名, 部署名, 部署コード], ...], 'count' => 読める人数, 'retired' => 退職者として除いた人数,
 *                'ids' => 読める人のID（全員）, 'error' => 文|null]
 */
function staff_db_sample(PDO $pdo, array $set, int $n = 5): array
{
    $none = ['rows' => [], 'count' => 0, 'retired' => 0, 'ids' => []];
    $b = staff_db_build_select($pdo, $set);
    if ($b['error'] !== null) {
        return $none + ['error' => $b['error']];
    }
    try {
        $st = $pdo->prepare($b['sql']);
        $st->execute($b['params']);
        $out = $none;
        foreach ($st as $r) {
            $r = array_change_key_case($r, CASE_LOWER);
            if ($out['count'] < $n) {
                $out['rows'][] = [$r['emr_id'], $r['name'], $r['dept'], $r['dept_code']];
            }
            $out['ids'][] = trim((string)$r['emr_id']);
            $out['count']++;
        }
        $all = staff_db_build_select($pdo, $set, true);
        $st  = $pdo->prepare('SELECT COUNT(*) FROM (' . $all['sql'] . ') x');
        $st->execute($all['params']);
        $out['retired'] = max(0, (int)$st->fetchColumn() - $out['count']);
        return $out + ['error' => null];
    } catch (Throwable $e) {
        return $none + ['error' => '読めませんでした：' . $e->getMessage()];
    }
}
