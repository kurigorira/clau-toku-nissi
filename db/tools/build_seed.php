<?php
/**
 * db/master/*.csv から db/seed_master.sql と docs/項目マスタ対応表.md を生成する。
 *
 * マスタをCSVで持つ理由：
 *   医事課がExcelで開いてレビュー・修正できるようにするため。
 *   SQLを直接編集させると、レビューできる人が限られてしまう。
 *
 * 使い方:  php db/tools/build_seed.php
 */

$root      = dirname(__DIR__, 2);
$masterDir = $root . '/db/master';
$outSql    = $root . '/db/seed_master.sql';
$outDoc    = $root . '/docs/項目マスタ対応表.md';

/** CSVを連想配列の配列として読む。1行目をヘッダとして扱う。 */
function read_csv(string $path): array
{
    $fp = fopen($path, 'r');
    if ($fp === false) {
        fwrite(STDERR, "読めません: $path\n");
        exit(1);
    }
    $head = fgetcsv($fp);
    // Excelで保存するとBOMが付くことがあるので先頭列名から除去する
    if ($head && isset($head[0])) {
        $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]);
    }
    $rows = [];
    $line = 1;
    while (($r = fgetcsv($fp)) !== false) {
        $line++;
        if (count($r) === 1 && trim((string)$r[0]) === '') {
            continue; // 空行は読み飛ばす
        }
        if (count($r) !== count($head)) {
            fwrite(STDERR, basename($path) . " {$line}行目: 列数が " . count($r)
                . " です（ヘッダは " . count($head) . " 列）。カンマを含む値は \"\" で囲ってください\n");
            exit(1);
        }
        $rows[] = array_combine($head, $r);
    }
    fclose($fp);
    return $rows;
}

/** SQLリテラル。値が空文字なら NULL にするかどうかを $nullable で切り替える。 */
function q($v, bool $nullable = false): string
{
    $v = trim((string)$v);
    if ($v === '') {
        return $nullable ? 'NULL' : "''";
    }
    return "'" . str_replace("'", "''", $v) . "'";
}

/** 数値リテラル。空なら NULL。 */
function n($v, $default = 'NULL'): string
{
    $v = trim((string)$v);
    return $v === '' ? $default : (string)(0 + $v);
}

$depts  = read_csv("$masterDir/depts.csv");
$items  = read_csv("$masterDir/items.csv");
$config = read_csv("$masterDir/config.csv");
// 消した部署・まとめた部署にいた職員の行き先（無ければ空）
$moves  = is_file("$masterDir/dept_moves.csv") ? read_csv("$masterDir/dept_moves.csv") : [];
// 当直などから分けて新しく作った部署（分ける前の日の提出状況を写す。無ければ空）
$splits = is_file("$masterDir/dept_splits.csv") ? read_csv("$masterDir/dept_splits.csv") : [];
// 入力の項目を合算にしたとき、それまでの入力値を移す先（無ければ空）
$valMoves = is_file("$masterDir/values_moved.csv") ? read_csv("$masterDir/values_moved.csv") : [];
// 合算だった項目を入力の項目にしたとき、それより前の日の値を元の項目の合計で入れておく（過去の統計を変えないため）
$valFills = is_file("$masterDir/values_filled.csv") ? read_csv("$masterDir/values_filled.csv") : [];
// 削除した項目（入力済みの値・目標値も消す。無ければ空）
$removed = is_file("$masterDir/items_removed.csv") ? read_csv("$masterDir/items_removed.csv") : [];

// ---- 整合性チェック（不正なマスタで帳票が狂うのを防ぐ） -------------------
$errors   = [];
$deptSet  = array_flip(array_column($depts, 'dept_id'));
$itemSet  = array_flip(array_column($items, 'item_code'));

$codes = array_column($items, 'item_code');
foreach (array_count_values($codes) as $code => $cnt) {
    if ($cnt > 1) {
        $errors[] = "item_code が重複: {$code}（{$cnt}回）";
    }
}

foreach ($items as $it) {
    $code = $it['item_code'];
    if (!isset($deptSet[$it['dept_id']])) {
        $errors[] = "{$code}: dept_id '{$it['dept_id']}' が depts.csv にありません";
    }
    if (!in_array($it['calc_type'], ['input', 'sum', 'func'], true)) {
        $errors[] = "{$code}: calc_type '{$it['calc_type']}' は input/sum/func のいずれかです";
    }
    if ($it['calc_type'] === 'sum') {
        if (trim($it['calc_source']) === '') {
            $errors[] = "{$code}: calc_type=sum なのに calc_source が空です";
        }
        foreach (explode(',', $it['calc_source']) as $src) {
            $src = trim($src);
            if ($src !== '' && !isset($itemSet[$src])) {
                $errors[] = "{$code}: calc_source の '{$src}' が未定義です";
            }
        }
    }
    if ($it['calc_type'] === 'func') {
        if (trim($it['calc_source']) === '') {
            $errors[] = "{$code}: calc_type=func なのに calc_source（関数名）が空です";
        }
        // ratio:A/B は A と B が実在する項目であること
        if (strpos($it['calc_source'], 'ratio:') === 0) {
            foreach (explode('/', substr($it['calc_source'], 6)) as $src) {
                $src = trim($src);
                if (!isset($itemSet[$src])) {
                    $errors[] = "{$code}: ratio の '{$src}' が未定義です";
                }
            }
        }
        // diff:A-B-C も同様
        if (strpos($it['calc_source'], 'diff:') === 0) {
            foreach (explode('-', substr($it['calc_source'], 5)) as $src) {
                $src = trim($src);
                if (!isset($itemSet[$src])) {
                    $errors[] = "{$code}: diff の '{$src}' が未定義です";
                }
            }
        }
    }
    if ($it['calc_type'] !== 'input' && trim((string)$it['required']) === '1') {
        $errors[] = "{$code}: 導出項目に required=1 は付けられません（入力欄が無いため必ず欠測になる）";
    }
}

foreach ($moves as $mv) {
    if (isset($deptSet[$mv['from']])) {
        $errors[] = "dept_moves.csv: '{$mv['from']}' はまだ depts.csv にあります（消した部署だけを書く）";
    }
    if (!isset($deptSet[$mv['to']])) {
        $errors[] = "dept_moves.csv: 行き先 '{$mv['to']}' が depts.csv にありません";
    }
}
foreach ($splits as $sp) {
    if (!isset($deptSet[$sp['from']]) || !isset($deptSet[$sp['to']])) {
        $errors[] = "dept_splits.csv: '{$sp['from']}' → '{$sp['to']}' のどちらかが depts.csv にありません";
    }
}
foreach ($valMoves as $vm) {
    if (!isset($itemSet[$vm['to']])) {
        $errors[] = "values_moved.csv: 移す先 '{$vm['to']}' が items.csv にありません";
    }
    foreach ($items as $it) {
        if ($it['item_code'] === $vm['from'] && $it['calc_type'] === 'input') {
            $errors[] = "values_moved.csv: '{$vm['from']}' はまだ入力の項目です（合算・計算にした項目だけを書く）";
        }
    }
}
$itemByCode = array_column($items, null, 'item_code');
foreach ($valFills as $vf) {
    if (($itemByCode[$vf['to']]['calc_type'] ?? '') !== 'input') {
        $errors[] = "values_filled.csv: '{$vf['to']}' は入力の項目ではありません";
    }
    foreach (explode('+', str_replace('-', '+', $vf['from'])) as $fc) {
        if (!isset($itemByCode[trim($fc)])) {
            $errors[] = "values_filled.csv: 元の項目 '{$fc}' が items.csv にありません";
        }
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$vf['before'])) {
        $errors[] = "values_filled.csv: before は YYYY-MM-DD で書く（{$vf['to']}）";
    }
}
foreach ($removed as $rm) {
    if (isset($itemSet[$rm['item_code']])) {
        $errors[] = "items_removed.csv: '{$rm['item_code']}' はまだ items.csv にあります（消した項目だけを書く）";
    }
}

if ($errors) {
    fwrite(STDERR, "マスタに問題があります:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

// ---- seed_master.sql の生成 ----------------------------------------------
$sql   = [];
$sql[] = '-- 自動生成ファイル。直接編集しないこと。';
$sql[] = '-- db/master/*.csv を編集し、php db/tools/build_seed.php で再生成する。';
$sql[] = '-- 生成日時: ' . date('Y-m-d H:i:s');
$sql[] = '';
$sql[] = 'DELETE FROM m_item;';
// 電子カルテの部署名との対応表（emr_dept:…）と部署ごとの役割（emr_role:…）は職員画面で決めて保存するので、
// 流し直しても消さない
$sql[] = "DELETE FROM m_config WHERE config_key NOT LIKE 'emr_dept:%' AND config_key NOT LIKE 'emr_role:%';";
$sql[] = 'DELETE FROM m_dept;';
$sql[] = '';

foreach ($depts as $d) {
    $sql[] = 'INSERT INTO m_dept (dept_id,dept_name,sort_no,deadline_time,entry_days,is_active) VALUES ('
        . q($d['dept_id']) . ',' . q($d['dept_name']) . ',' . n($d['sort_no'], '0') . ','
        . q($d['deadline_time']) . ',' . q($d['entry_days']) . ',' . n($d['is_active'], '1') . ');';
}
$sql[] = '';

foreach ($items as $i) {
    $sql[] = 'INSERT INTO m_item (item_code,item_name,dept_id,group_code,group_name,calc_type,calc_source,'
        . 'value_type,agg_type,unit,sort_no,required,min_value,max_value,valid_from,valid_to,legacy_column,excel_ref,note) VALUES ('
        . q($i['item_code']) . ',' . q($i['item_name']) . ',' . q($i['dept_id']) . ','
        . q($i['group_code']) . ',' . q($i['group_name']) . ',' . q($i['calc_type']) . ','
        . q($i['calc_source'], true) . ',' . q($i['value_type']) . ',' . q($i['agg_type']) . ',' . q($i['unit']) . ','
        . n($i['sort_no'], '0') . ',' . n($i['required'], '0') . ','
        . n($i['min_value']) . ',' . n($i['max_value']) . ","
        . "'2000-01-01',NULL,"
        . q($i['legacy_column'], true) . ',' . q($i['excel_ref'], true) . ',' . q($i['note']) . ');';
}
$sql[] = '';

foreach ($config as $c) {
    $sql[] = 'INSERT INTO m_config (config_key,valid_from,config_value,note) VALUES ('
        . q($c['config_key']) . ',' . q($c['valid_from']) . ',' . q($c['config_value']) . ',' . q($c['note']) . ');';
}

// ---- 消した部署・まとめた部署の職員を付け替える ---------------------------
// 職員の「入力する画面」（m_user.dept_id）と、電子カルテの部署の対応表（m_config の emr_dept:…）。
// 最後に、どの部署にも当たらないものは「その他（閲覧のみ）」へ（安全網）。
$sql[] = '';
$sql[] = '-- 消した部署・まとめた部署にいた職員の付け替え（db/master/dept_moves.csv）';
foreach ($moves as $mv) {
    $sql[] = 'UPDATE m_user SET dept_id = ' . q($mv['to']) . ' WHERE dept_id = ' . q($mv['from']) . ';';
    $sql[] = "UPDATE m_config SET config_value = " . q($mv['to'])
        . " WHERE config_key LIKE 'emr_dept:%' AND config_value = " . q($mv['from']) . ';';
}
$sql[] = "UPDATE m_user SET dept_id = 'sonota' WHERE dept_id NOT IN (SELECT dept_id FROM m_dept);";
$sql[] = "UPDATE m_config SET config_value = 'sonota' WHERE config_key LIKE 'emr_dept:%' AND config_value NOT IN (SELECT dept_id FROM m_dept);";
if ($moves) {
    $sql[] = '-- 消した部署の提出記録';
    $sql[] = 'DELETE FROM d_submission WHERE dept_id IN ('
           . implode(',', array_map('q', array_column($moves, 'from'))) . ');';
}
// 2026-11：管理者は総務課・医事課・事務部の中の数名だけ（一人ずつ付ける）。
// 部署ごとの役割に「管理者」が残っていると、職員の取り込みでその部署の全員が管理者になるので「決めない」にする
$sql[] = '';
$sql[] = '-- 部署ごとの役割の「管理者」を「決めない」に（管理者は職員画面で一人ずつ）';
$sql[] = "UPDATE m_config SET config_value = 'keep' WHERE config_key LIKE 'emr_role:%' AND config_value = 'admin';";
if ($splits) {
    // 新しい部署には過去の提出記録が無く、入力状況ボードで過去の日が「途中」になる。分けた元の部署の提出済・確定を写す。
    // 新しい部署に提出記録が1件も無いとき（最初に流したとき）だけ写すので、何度流しても同じ
    $sql[] = '';
    $sql[] = '-- 分けて作った部署へ、分ける前の日の提出状況を写す（db/master/dept_splits.csv）';
    foreach ($splits as $sp) {
        $sql[] = 'INSERT INTO d_submission (hizuke, dept_id, status, submitted_by, submitted_at, confirmed_by, confirmed_at)'
            . ' SELECT s.hizuke, ' . q($sp['to']) . ', s.status, s.submitted_by, s.submitted_at, s.confirmed_by, s.confirmed_at'
            . ' FROM d_submission s WHERE s.dept_id = ' . q($sp['from']) . " AND s.status IN ('submitted', 'confirmed')"
            . ' AND NOT EXISTS (SELECT 1 FROM (SELECT dept_id FROM d_submission WHERE dept_id = ' . q($sp['to']) . ') t);';
    }
}
if ($valMoves) {
    // 合算にした項目に残っている入力値は、合算の計算を邪魔する（入力値が優先される）ので移行用の項目へ移す。何度流しても同じ
    $sql[] = '';
    $sql[] = '-- 合算にした項目の、それまでの入力値を移す（db/master/values_moved.csv）';
    foreach ($valMoves as $vm) {
        $sql[] = 'UPDATE d_daily_value SET item_code = ' . q($vm['to']) . ' WHERE item_code = ' . q($vm['from']) . ';';
    }
}
if ($valFills) {
    // before より前の日で、まだ値の無い日だけ入れる（入力済みの値は変えない）。何度流しても同じ
    $sql[] = '';
    $sql[] = '-- 合算だった項目を入力にしたので、それより前の日の値を元の項目の合計で入れる（db/master/values_filled.csv）';
    foreach ($valFills as $vf) {
        // from は「A+B」（合計）か「A+B-C-D」（A＋B から C・D を引く。A・B のどれかがある日だけ）
        $parts = explode('-', $vf['from']);
        $plus  = implode(',', array_map(fn($c) => q(trim($c)), explode('+', array_shift($parts))));
        $minus = implode(',', array_map(fn($c) => q(trim($c)), $parts));
        $from  = $plus . ($minus === '' ? '' : ',' . $minus);
        $value = $minus === '' ? 'v.value_num' : "CASE WHEN v.item_code IN ({$minus}) THEN -v.value_num ELSE v.value_num END";
        $have  = $minus === '' ? '' : " HAVING SUM(CASE WHEN v.item_code IN ({$plus}) THEN 1 ELSE 0 END) > 0";
        $sql[] = 'INSERT INTO d_daily_value (hizuke, item_code, value_num, created_by, created_at, updated_by, updated_at)'
            . ' SELECT v.hizuke, ' . q($vf['to']) . ", SUM({$value}), 'migration', CURRENT_TIMESTAMP, 'migration', CURRENT_TIMESTAMP"
            . " FROM d_daily_value v WHERE v.item_code IN ({$from}) AND v.value_num IS NOT NULL AND v.hizuke < " . q($vf['before'])
            . ' AND v.hizuke NOT IN (SELECT t.hizuke FROM (SELECT hizuke FROM d_daily_value WHERE item_code = ' . q($vf['to']) . ') t)'
            . ' GROUP BY v.hizuke' . $have . ';';
    }
}
if ($removed) {
    // 変更履歴（d_audit）は「誰がいつ何を直したか」の記録なので残す
    $in = implode(',', array_map('q', array_column($removed, 'item_code')));
    $sql[] = '';
    $sql[] = '-- 削除した項目の入力済みの値・目標値（db/master/items_removed.csv）';
    $sql[] = "DELETE FROM d_daily_value WHERE item_code IN ({$in});";
    $sql[] = "DELETE FROM m_target WHERE item_code IN ({$in});";
}

file_put_contents($outSql, implode("\n", $sql) . "\n");

// ---- 対応表ドキュメントの生成 ---------------------------------------------
$doc   = [];
$doc[] = '# 項目マスタ対応表';
$doc[] = '';
$doc[] = '自動生成ファイル。`db/master/items.csv` を編集し `php db/tools/build_seed.php` で再生成する。';
$doc[] = '';
$doc[] = '- **旧列名** … 現行 `nissi` テーブルの列名。空欄は病院日誌に無かった項目';
$doc[] = '- **Excel** … 現行の医事統計表ブックでの位置（シート!列）。空欄はExcelに無かった項目';
$doc[] = '- **区分** … `入力` は現場が手入力する項目。`合算`・`計算` はシステムが自動算出し、入力欄を作らない項目';
$doc[] = '';

$totals = array_count_values(array_column($items, 'calc_type'));
$doc[] = sprintf('全 %d 項目（入力 %d / 合算 %d / 計算 %d）',
    count($items), $totals['input'] ?? 0, $totals['sum'] ?? 0, $totals['func'] ?? 0);
$doc[] = '';

$label = ['input' => '入力', 'sum' => '合算', 'func' => '計算'];
foreach ($depts as $d) {
    $mine = array_values(array_filter($items, fn($i) => $i['dept_id'] === $d['dept_id']));
    if (!$mine) {
        continue;
    }
    usort($mine, fn($a, $b) => (int)$a['sort_no'] <=> (int)$b['sort_no']);
    $doc[] = '## ' . $d['dept_name'] . '（' . $d['dept_id'] . '）　' . count($mine) . '項目';
    $doc[] = '';
    $doc[] = '| 項目コード | 項目名 | 区分 | 単位 | 必須 | 旧列名 | Excel | 算出元・備考 |';
    $doc[] = '|---|---|---|---|---|---|---|---|';
    foreach ($mine as $i) {
        $src = $i['calc_type'] === 'input' ? '' : $i['calc_source'];
        $memo = trim($src . ($src && $i['note'] ? ' / ' : '') . $i['note']);
        $doc[] = '| `' . $i['item_code'] . '` | ' . $i['item_name'] . ' | ' . $label[$i['calc_type']]
            . ' | ' . $i['unit'] . ' | ' . ($i['required'] === '1' ? '○' : '')
            . ' | ' . ($i['legacy_column'] ? '`' . $i['legacy_column'] . '`' : '')
            . ' | ' . $i['excel_ref'] . ' | ' . str_replace('|', '\\|', $memo) . ' |';
    }
    $doc[] = '';
}

file_put_contents($outDoc, implode("\n", $doc) . "\n");

printf("生成しました\n  %s  (%d部署 / %d項目 / 設定%d件)\n  %s\n",
    $outSql, count($depts), count($items), count($config), $outDoc);
