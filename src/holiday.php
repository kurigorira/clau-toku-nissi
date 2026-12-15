<?php
/**
 * 日本の祝日（国民の祝日・振替休日・国民の休日）。患者数統計表「在宅」の曜日別集計（日祝）に使う。
 *
 * 外部のカレンダーは使わず、祝日法の決まりから計算する（春分・秋分は 1980〜2099 年に使える近似式）。
 * 祝日法が変わったとき（新しい祝日・日付の移動）はここを直す。
 */

/** その年の祝日（'Y-m-d' => 名前）。 */
function jp_holidays(int $y): array
{
    static $cache = [];
    if (isset($cache[$y])) {
        return $cache[$y];
    }
    // 第n月曜日
    $nthMonday = function (int $m, int $n) use ($y): string {
        $first = (int)date('N', mktime(0, 0, 0, $m, 1, $y));          // 1=月
        $day   = 1 + ((8 - $first) % 7) + 7 * ($n - 1);
        return sprintf('%04d-%02d-%02d', $y, $m, $day);
    };
    $shunbun = (int)floor(20.8431 + 0.242194 * ($y - 1980) - floor(($y - 1980) / 4));
    $shubun  = (int)floor(23.2488 + 0.242194 * ($y - 1980) - floor(($y - 1980) / 4));
    $h = [
        sprintf('%04d-01-01', $y) => '元日',
        $nthMonday(1, 2)          => '成人の日',
        sprintf('%04d-02-11', $y) => '建国記念の日',
        sprintf('%04d-02-23', $y) => '天皇誕生日',
        sprintf('%04d-03-%02d', $y, $shunbun) => '春分の日',
        sprintf('%04d-04-29', $y) => '昭和の日',
        sprintf('%04d-05-03', $y) => '憲法記念日',
        sprintf('%04d-05-04', $y) => 'みどりの日',
        sprintf('%04d-05-05', $y) => 'こどもの日',
        $nthMonday(7, 3)          => '海の日',
        sprintf('%04d-08-11', $y) => '山の日',
        $nthMonday(9, 3)          => '敬老の日',
        sprintf('%04d-09-%02d', $y, $shubun) => '秋分の日',
        $nthMonday(10, 2)         => 'スポーツの日',
        sprintf('%04d-11-03', $y) => '文化の日',
        sprintf('%04d-11-23', $y) => '勤労感謝の日',
    ];
    ksort($h);
    // 国民の休日：前後が祝日にはさまれた平日（9月の敬老の日と秋分の日の間など）
    foreach (array_keys($h) as $d) {
        $next = date('Y-m-d', strtotime("$d +1 day"));
        $after = date('Y-m-d', strtotime("$d +2 day"));
        if (!isset($h[$next]) && isset($h[$after]) && date('w', strtotime($next)) !== '0') {
            $h[$next] = '国民の休日';
        }
    }
    // 振替休日：祝日が日曜なら、その後の最初の祝日でない日
    foreach (array_keys($h) as $d) {
        if (date('w', strtotime($d)) === '0') {
            $s = date('Y-m-d', strtotime("$d +1 day"));
            while (isset($h[$s])) {
                $s = date('Y-m-d', strtotime("$s +1 day"));
            }
            $h[$s] = '振替休日';
        }
    }
    ksort($h);
    return $cache[$y] = $h;
}

/** 祝日か（振替休日・国民の休日を含む）。 */
function is_jp_holiday(string $date): bool
{
    return isset(jp_holidays((int)substr($date, 0, 4))[$date]);
}

/** 曜日の区分。月〜土はその曜日、日曜と祝日は「日祝」。 */
function youbi_group(string $date): string
{
    $w = youbi($date);
    return ($w === '日' || is_jp_holiday($date)) ? '日祝' : $w;
}
