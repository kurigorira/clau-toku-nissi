<?php
/**
 * 帳票の共通描画。
 *
 * 患者数統計表は「縦=日付、横=項目」のクロス表がシートを変えて繰り返される。
 * 表ごとにHTMLを書くと項目追加のたびに直す箇所が増えるので、
 * 列の仕様（spec）を配列で渡して1つの関数で描く形にする。
 */

require_once __DIR__ . '/calc.php';
require_once __DIR__ . '/view.php';

/**
 * 日別クロス表の列を、見出しの段ごとにたどれる形（1列ずつの並び）にする。
 *
 * $spec のグループは次のどちらか。
 *   ['group' => 'CT', 'cols' => [列, 列, ...]]                         … 見出し2段（グループ／列）
 *   ['group' => '入院', 'subs' => [['name' => '新入院', 'cols' => [...]], ...]]  … 見出し3段（グループ／小見出し／列）
 * 列は次の形。
 *   ['label' => '当日', 'code' => 'qq_kensu']                 その日の値
 *   ['label' => '累計', 'code' => 'qq_kensu', 'cum' => true]  月初からの累計
 *   ['label' => '',     'fn' => fn($day, $cum, $from, $date) => …, 'dec' => 1]  その日の値・月初からの累計・期間から計算（平均在院日数・入院率）
 *   ['label' => '検査名', 'code' => '…', 'text' => true]      文字の項目
 *   'cumfn' => true（fn で累計を出す列。合計行は空）、'blank' => true（担当印などの空欄の列）
 * label が空の列は、見出しを上の段とまとめる（紙の様式で「平均在院日数」が2段ぶんの高さになっているのと同じ）。
 */
function daily_table_columns(array $spec): array
{
    $out = [];
    foreach ($spec as $g) {
        if (isset($g['subs'])) {
            foreach ($g['subs'] as $sub) {
                foreach ($sub['cols'] as $c) {
                    $out[] = $c + ['path' => [$g['group'], $sub['name'], $c['label']]];
                }
            }
        } else {
            foreach ($g['cols'] as $c) {
                $out[] = $c + ['path' => [$g['group'], $c['label']]];
            }
        }
    }
    return $out;
}

/**
 * 日別クロス表の中身（画面とCSVで同じものを使う）。
 *
 * @return array ['cols' => 列[], 'dates' => 日付[], 'rows' => [日付 => 値[]], 'total' => 値[], 'avg' => 値[]]
 *               値は数値・文字・null。合計行：累計の列は空。平均行：合算できる数値の列だけ（合計÷日数）
 */
function daily_table_data(string $from, string $to, array $spec): array
{
    $cols  = daily_table_columns($spec);
    $items = all_items($to);
    $hasText = false;
    foreach ($cols as $c) {
        $hasText = $hasText || !empty($c['text']);
    }

    // 累計は毎日 period_values を呼ぶと重いので、日次値を足しながら作る
    $rows = [];
    $run  = [];
    $dates = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
        $dates[] = $d;
        $day = daily_values($d);
        foreach ($day as $code => $v) {
            if ($v !== null) {
                $run[$code] = ($run[$code] ?? 0) + $v;
            }
        }
        $texts = $hasText ? daily_texts($d) : [];
        $row = [];
        foreach ($cols as $c) {
            if (isset($c['fn'])) {
                $row[] = ($c['fn'])($day, $run, $from, $d);
            } elseif (!empty($c['text'])) {
                $row[] = $texts[$c['code']] ?? null;
            } elseif (!empty($c['cum'])) {
                $row[] = $run[$c['code']] ?? null;
            } else {
                $row[] = $day[$c['code']] ?? null;
            }
        }
        $rows[$d] = $row;
    }

    $tot  = period_values($from, $to);
    $days = period_days($from, $to);
    $total = $avg = [];
    foreach ($cols as $c) {
        $stock = isset($c['code']) && ($items[$c['code']]['agg_type'] ?? 'sum') === 'last';
        if (!empty($c['cumfn']) || !empty($c['blank'])) {
            $total[] = null;                       // 累計を計算する列・空欄の列（担当印など）
            $avg[]   = null;
        } elseif (isset($c['fn'])) {
            // 月の合計から計算（平均在院日数・入院率は月末の累計の値と同じ。足し算の列は月の合計）
            $t = ($c['fn'])($tot, $tot, $from, $to);
            $total[] = $t;
            $avg[]   = ($t === null || isset($c['dec'])) ? null : $t / $days;   // 率・日数（dec のある列）は平均しない
        } elseif (!empty($c['text']) || !empty($c['cum'])) {
            $total[] = null;
            $avg[]   = null;
        } else {
            $t = $tot[$c['code']] ?? null;
            $total[] = $t;                         // 登録人数などの残高は、月の最後の値
            $avg[]   = ($t === null || $stock) ? null : $t / $days;
        }
    }
    return ['cols' => $cols, 'dates' => $dates, 'rows' => $rows, 'total' => $total, 'avg' => $avg];
}

/** 割り算（分母が0・空なら空）。入院率は百分率で。 */
function report_ratio(?float $a, ?float $b, float $scale = 1.0): ?float
{
    return ($a === null || $b === null || $b == 0) ? null : $a / $b * $scale;
}

/**
 * 日別クロス表を描く（縦＝日、横＝項目。下に合計・平均）。見出しは $spec に小見出しがあれば3段、無ければ2段。
 *
 * @param int  $dec    小数の桁数（列に dec があればそちらを使う）
 * @param bool $avgRow 平均の行を出すか（平均在院日数統計の紙には無い）
 */
function render_daily_table(string $from, string $to, array $spec, int $dec = 0, bool $avgRow = true): void
{
    $data   = daily_table_data($from, $to, $spec);
    $levels = 2;
    foreach ($spec as $g) {
        if (isset($g['subs'])) {
            $levels = 3;
        }
    }
    $fmt = function ($v, array $c, bool $isAvg = false) use ($dec) {
        if ($v === null) {
            return '';
        }
        if (!empty($c['text'])) {
            return h((string)$v);
        }
        return num($v, $isAvg ? max(1, $c['dec'] ?? $dec) : ($c['dec'] ?? $dec));
    };

    // 見出し。label が空の列（とその小見出し）は上の段とまとめる。長い見出しは紙と同じく「（」の前で改行する
    $hd = fn(string $s) => str_replace('（', '<br>（', h($s));
    $r1 = $r2 = $r3 = '';
    foreach ($spec as $g) {
        if (isset($g['subs'])) {
            $n = 0;
            foreach ($g['subs'] as $sub) {
                $n += count($sub['cols']);
                $single = count($sub['cols']) === 1 && $sub['cols'][0]['label'] === '';
                $r2 .= '<th colspan="' . count($sub['cols']) . '"' . ($single ? ' rowspan="2"' : '') . '>' . $hd($sub['name']) . '</th>';
                if (!$single) {
                    foreach ($sub['cols'] as $c) {
                        $r3 .= '<th>' . $hd($c['label']) . '</th>';
                    }
                }
            }
            $r1 .= '<th colspan="' . $n . '">' . $hd($g['group']) . '</th>';
        } else {
            $single = count($g['cols']) === 1 && $g['cols'][0]['label'] === '';
            $r1 .= '<th colspan="' . count($g['cols']) . '"' . ($single ? ' rowspan="' . $levels . '"' : '') . '>' . $hd($g['group']) . '</th>';
            if (!$single) {
                foreach ($g['cols'] as $c) {
                    $r2 .= '<th' . ($levels === 3 ? ' rowspan="2"' : '') . '>' . $hd($c['label']) . '</th>';
                }
            }
        }
    }
    ?>
    <div class="board-scroll">
    <table class="report daily">
      <thead>
        <tr><th rowspan="<?= $levels ?>">日</th><th rowspan="<?= $levels ?>">曜</th><?= $r1 ?></tr>
        <tr><?= $r2 ?></tr>
        <?php if ($levels === 3): ?><tr><?= $r3 ?></tr><?php endif; ?>
      </thead>
      <tbody>
      <?php foreach ($data['rows'] as $d => $row): ?>
        <tr class="<?= in_array(youbi($d), ['土','日'], true) ? 'weekend' : '' ?>">
          <td class="n"><?= (int)substr($d, 8, 2) ?></td>
          <td><?= h(youbi($d)) ?></td>
          <?php foreach ($data['cols'] as $i => $c): ?>
            <td class="<?= empty($c['text']) ? 'n' : 't' ?>"><?= $fmt($row[$i], $c) ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr class="total-row">
          <th colspan="2">合計</th>
          <?php foreach ($data['cols'] as $i => $c): ?><td class="n"><?= $fmt($data['total'][$i], $c) ?></td><?php endforeach; ?>
        </tr>
        <?php if ($avgRow): ?>
        <tr>
          <th colspan="2">平均</th>
          <?php foreach ($data['cols'] as $i => $c): ?><td class="n"><?= $fmt($data['avg'][$i], $c, true) ?></td><?php endforeach; ?>
        </tr>
        <?php endif; ?>
      </tfoot>
    </table>
    </div>
    <?php
}

/** 対象月の妥当性を確認して YYYY-MM を返す。 */
function valid_month(?string $s): string
{
    return month_period($s)[0];
}

/**
 * 月ごとの画面（総括・平均在院日数・患者数統計表・病院報告）とCSVの集計期間。
 * 既定は「前日までの当月分」（今日が1日なら前月の1か月分）。
 * 今月を選んだら1日〜前日、過去の月は1日〜末日。月計・1日平均・稼働率などはこの期間の日数で計算する。
 * どの画面も同じ期間になるよう1か所にまとめる。
 *
 * @return array [対象月 'Y-m', 開始日, 終了日, まだ集計できる日が無いか]
 */
function month_period(?string $month, ?string $today = null): array
{
    $yesterday = date('Y-m-d', strtotime(($today ?? date('Y-m-d')) . ' -1 day'));
    if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        $month = substr($yesterday, 0, 7);
    }
    $from = $month . '-01';
    $to   = min(date('Y-m-t', strtotime($from)), $yesterday);
    if ($to < $from) {
        return [$month, $from, $from, true];   // 先の月・今日が1日の当月
    }
    return [$month, $from, $to, false];
}

/** 画面に出す集計期間の文。月の途中なら「（前日まで）」を付ける。 */
function month_period_label(string $from, string $to): string
{
    $partial = $to < date('Y-m-t', strtotime($from));
    return '集計期間　' . date('Y年n月j日', strtotime($from)) . '〜' . date('n月j日', strtotime($to))
        . '（' . period_days($from, $to) . '日間' . ($partial ? '・前日まで' : '') . '）';
}

/**
 * 「何月何日〜何月何日」で指定した集計期間（総括）。
 *
 * 終了日が前日より先なら前日に詰める（まだ入力が揃わない日を集計しないため）。
 *
 * @return array [開始日, 終了日, 案内の文|null, エラーか]
 */
function range_period(?string $from, ?string $to, ?string $today = null): array
{
    $yesterday = date('Y-m-d', strtotime(($today ?? date('Y-m-d')) . ' -1 day'));
    $from = valid_date($from);
    $to   = valid_date($to);
    if ($from === null || $to === null) {
        return [$from ?? $yesterday, $to ?? $yesterday, '開始日と終了日を正しく入れてください。', true];
    }
    $msg = null;
    if ($to > $yesterday) {
        $to  = $yesterday;
        $msg = '終了日は前日（' . date('Y年n月j日', strtotime($yesterday)) . '）までにしました。';
    }
    if ($from > $to) {
        return [$from, $to, '開始日が終了日より後になっています（集計できるのは前日まで）。', true];
    }
    if (period_days($from, $to) > 366) {
        return [$from, $to, '期間は1年（366日）以内にしてください。', true];
    }
    return [$from, $to, $msg, false];
}

/**
 * 総括の集計期間。from・to があれば期間指定、無ければ対象月（month_period）。画面とCSVで同じものを使う。
 *
 * @return array month, from, to, noData（まだ集計できる日が無い）, range（期間指定か）, message, error
 */
function soukatsu_period(array $get): array
{
    if (isset($get['from']) || isset($get['to'])) {
        [$from, $to, $msg, $err] = range_period($get['from'] ?? null, $get['to'] ?? null);
        return ['month' => substr($from, 0, 7), 'from' => $from, 'to' => $to, 'noData' => false,
                'range' => true, 'message' => $msg, 'error' => $err];
    }
    [$month, $from, $to, $noData] = month_period($get['month'] ?? null);
    return ['month' => $month, 'from' => $from, 'to' => $to, 'noData' => $noData,
            'range' => false, 'message' => null, 'error' => false];
}

/** 集計期間の「2026年10月5日〜10月20日」。年をまたぐときは終わりにも年を付ける。 */
function period_range_text(string $from, string $to): string
{
    return date('Y年n月j日', strtotime($from)) . '〜'
        . date(substr($from, 0, 4) === substr($to, 0, 4) ? 'n月j日' : 'Y年n月j日', strtotime($to));
}

/** まだ集計できる日が無い月を選んだときの案内を出して終える。 */
function month_period_nodata(string $from): void
{
    flash(date('Y年n月j日', strtotime($from)) . ' からの集計はまだできません（前日までの分を集計します）。', 'warn');
    page_footer();
    exit;
}

/**
 * 各種業務量の項目（総括の表・順位グラフと、月別のグラフ gyomu_month.php で共通）。
 * 区分 => [[表示名, 項目コード], ...]
 */
function gyomu_blocks(): array
{
    return [
        '入院' => [
            ['延患者数',   'byoto_zaiin_all'],
            ['新入院',     'byoto_nyuin_all'],
            ['退院',       'byoto_taiin_all'],
        ],
        '外来' => [
            ['一般外来',   'gairai_ippan'],
            ['訪問看護',   'iryou_houkan'],
            ['訪問診療',   'iryou_houshin'],
            ['訪問リハ',   'iryou_hourehab_jin'],
            ['ドック',     'dock_ninzu'],
            ['健診',       'kenshin_ninzu'],
            ['外来合計',   'gairai_soukatsu_total'],   // 上の6行の合計（事業計画の外来の合計と同じ）
        ],
        '介護' => [
            ['通所リハ',   'tsusho'],
            ['訪問看護',   'kaigo_houkan_total'],
            ['居宅指導',   'kaigo_kyotaku'],
            ['訪問リハ',   'kaigo_hourehab'],
            ['訪問介護',   'houkai_total'],
            ['介護合計',   'kaigo_soukatsu_total'],    // 上の5行の合計。通所リハを含む（事業計画の介護「合計」と同じ）
        ],
        '検査' => [
            ['心エコー',     'shin_echo_total'],
            ['腹部エコー',   'fuku_echo_total'],
            ['検体検査',     'kentai_total'],
        ],
        '画像' => [
            ['CT',           'ct_total'],
            ['MRI',          'mri_total'],
            ['一般単純',     'ippan_total'],
            ['胃透視',       'itoushi_total'],
            ['マンモ',       'mammo_total'],
            ['血管造影',     'cag_total'],
        ],
        '内視鏡' => [
            ['胃カメラ',        'egd_total'],
            ['大腸ﾌｧｲﾊﾞｰ',     'cf_total'],
        ],
        'リハビリ' => [
            ['理学療法',   'pt_total'],
            ['作業療法',   'ot_total'],
            ['言語療法',   'st_total'],
        ],
        'その他' => [
            ['手術',       'ope_total'],
            ['服薬指導',   'fukuyaku'],
            ['栄養指導',   'eiyou_sum12'],
            ['入院透析',   'touseki_nyuin'],
            ['外来透析',   'touseki_gairai'],
            ['救急搬入',   'qq_kanja'],
            ['紹介患者',   'shoukai'],
        ],
        ];
}
