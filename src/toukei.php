<?php
/**
 * 患者数統計表（月間集計表）の様式。紙の 患者数統計表 ①〜⑨ と同じ番号・同じ列の並び。
 *
 * 画面（public/toukei.php）とCSV（public/export.php?type=toukei）は、ここの定義だけを使う。
 * 列の書き方は src/report.php の daily_table_columns() を参照。
 *
 * ②③④⑧⑨ は紙の様式（令和8年11月分）どおり。①⑤⑥⑦ は紙が届くまでの仮で、旧Excelの同じ番号のシートの列から作っている。
 * 紙に無い内訳（在宅サービス登録・介護保険／医療保険の内訳・透析）は「在宅①」「在宅②」に残す。
 */
require_once __DIR__ . '/report.php';
require_once __DIR__ . '/holiday.php';

/** 入院・外来・入+外・累計（紙の書き方）。 */
function tk_ngt(string $base, bool $cum = true): array
{
    $cols = [
        ['label' => '入院',  'code' => $base . '_nyuin'],
        ['label' => '外来',  'code' => $base . '_gairai'],
        ['label' => '入+外', 'code' => $base . '_total'],
    ];
    if ($cum) {
        $cols[] = ['label' => '累計', 'code' => $base . '_total', 'cum' => true];
    }
    return $cols;
}

/** 当日・累計。 */
function tk_tc(string $code, string $first = '当日'): array
{
    return [['label' => $first, 'code' => $code], ['label' => '累計', 'code' => $code, 'cum' => true]];
}

/** 1列だけ（見出しは上の段とまとめる）。 */
function tk_one(string $code, bool $cum = false): array
{
    return [['label' => '', 'code' => $code] + ($cum ? ['cum' => true] : [])];
}

/** いくつかの項目を足した値（その日の値 $v、または累計 $cum から）。どれも空なら空。 */
function tk_add(array $v, array $codes): ?float
{
    $t = null;
    foreach ($codes as $c) {
        if (($v[$c] ?? null) !== null) {
            $t = ($t ?? 0) + $v[$c];
        }
    }
    return $t;
}

/** 足し算の列の 当日・累計（例：介護の訪問看護＝30分以上＋30分未満）。$minus は引く項目。 */
function tk_sum_tc(array $codes, array $minus = [], string $first = '当日', bool $cum = true): array
{
    $f = function (array $v) use ($codes, $minus) {
        $t = tk_add($v, $codes);
        return $t === null ? null : $t - (float)(tk_add($v, $minus) ?? 0);
    };
    $cols = [['label' => $first, 'fn' => fn(array $day) => $f($day)]];
    if ($cum) {
        $cols[] = ['label' => '累計', 'fn' => fn(array $day, array $cum) => $f($cum), 'cumfn' => true];
    }
    return $cols;
}

/** 様式の一覧（キー => 見出し）。タブの並び。 */
function toukei_titles(): array
{
    return [
        '1' => '①', '2' => '②', '3' => '③', '4' => '④', '5' => '⑤', '6' => '⑥', '7' => '⑦', '8' => '⑧', '9' => '⑨',
        'zaitaku' => '在宅', 'eigyou' => '営業活動報告', 'z1' => '在宅登録・透析', 'getsuho' => '月報（外来数・営業活動）',
    ];
}

/** 紙が届いていない仮の様式（今は無し）。 */
function toukei_provisional(): array
{
    return [];
}

/** 様式の列の定義。月報（getsuho）は日別の表ではないので null。 */
function toukei_spec(string $sheet): ?array
{
    // 平均在院日数＝月初からその日までの、総括と同じ式（延患者数合計 ÷ ((新入院＋転入＋退院＋転出)÷2)。src/calc.php avg_days:all）
    // 入院率＝累計の入院数 ÷ 累計の患者数（％）。どちらも紙の様式と同じく「その日までの累計」で出す
    $heikin = fn(array $day, array $cum, string $from, string $date) => period_values($from, $date)['byoto_avg_days_all'] ?? null;
    $nyuinritsu = fn(array $day, array $cum) => report_ratio($cum['qq_nyuin'] ?? null, $cum['qq_kanja'] ?? null, 100);

    switch ($sheet) {
        case '1':
            // 紙の①。医療の患者数＝日報のドック・健診・訪問診療科を除いた数。外来総合計＝医療の総合計＋介護の総合計
            $iryou = ['gairai_ippan', 'iryou_houkan', 'iryou_houshin', 'iryou_hourehab_jin', 'dock_ninzu', 'kenshin_ninzu'];
            $kaigo = ['tsusho', 'kaigo_houkan_over30', 'kaigo_houkan_under30', 'kaigo_kyotaku',
                      'kaigo_houkai_over30', 'kaigo_houkai_under30', 'kaigo_hourehab'];
            return [
                ['group' => '医療', 'subs' => [
                    ['name' => '患者数',              'cols' => tk_tc('gairai_ippan')],
                    ['name' => '新患数',              'cols' => tk_tc('gairai_new_total')],
                    ['name' => '訪問看護（医療）',    'cols' => tk_tc('iryou_houkan')],
                    ['name' => '訪問診療（医療）',    'cols' => tk_tc('iryou_houshin')],
                    ['name' => '訪問リハ（医療）',    'cols' => tk_tc('iryou_hourehab_jin')],
                    ['name' => 'ドック',              'cols' => tk_tc('dock_ninzu')],
                    ['name' => '健診',                'cols' => tk_tc('kenshin_ninzu')],
                    ['name' => '総合計',              'cols' => [['label' => '', 'fn' => fn(array $d) => tk_add($d, $iryou)]]],
                    ['name' => '外来化学療法',        'cols' => tk_one('gairai_ganchemo')],
                ]],
                ['group' => '介護', 'subs' => [
                    ['name' => '通所リハビリ', 'cols' => tk_tc('tsusho')],
                    ['name' => '訪問看護',     'cols' => tk_sum_tc(['kaigo_houkan_over30', 'kaigo_houkan_under30'])],
                    ['name' => '居宅指導',     'cols' => tk_tc('kaigo_kyotaku')],
                    ['name' => '訪問介護',     'cols' => tk_sum_tc(['kaigo_houkai_over30', 'kaigo_houkai_under30'])],
                    ['name' => '訪問リハ',     'cols' => tk_tc('kaigo_hourehab')],
                    ['name' => '総合計',       'cols' => [['label' => '', 'fn' => fn(array $d) => tk_add($d, $kaigo)]]],
                ]],
                ['group' => '外来総合計', 'subs' => [
                    ['name' => '医療＋介護', 'cols' => tk_sum_tc(array_merge($iryou, $kaigo))],
                ]],
                ['group' => '総合計より通所を除いた数', 'subs' => [
                    ['name' => '本部へ報告する外来患者数', 'cols' => tk_sum_tc(array_merge($iryou, $kaigo), ['tsusho'])],
                ]],
                ['group' => '担当印', 'cols' => [['label' => '', 'fn' => fn() => null, 'blank' => true]]],
                ['group' => '検印',   'cols' => [['label' => '', 'fn' => fn() => null, 'blank' => true]]],
            ];
        case '2':
            return [
                ['group' => '在宅医療', 'subs' => [
                    ['name' => '介護', 'cols' => tk_tc('kaigo_shoukei')],
                    ['name' => '医療', 'cols' => tk_tc('iryou_shoukei')],
                ]],
                ['group' => '在宅登録', 'subs' => [
                    ['name' => '登録人数', 'cols' => [['label' => '当日', 'code' => 'zaitaku_ninzu']]],
                    ['name' => '新規人数', 'cols' => [['label' => '当日', 'code' => 'zaitaku_shinki']]],
                    ['name' => '登録件数', 'cols' => [['label' => '当日', 'code' => 'reg_total']]],
                    ['name' => '新規件数', 'cols' => [['label' => '当日', 'code' => 'reg_new_total']]],
                ]],
                ['group' => '入院', 'subs' => [
                    ['name' => '新入院', 'cols' => tk_tc('byoto_nyuin_all')],
                    ['name' => '新退院', 'cols' => tk_tc('byoto_taiin_all')],
                    ['name' => '現入院', 'cols' => tk_tc('byoto_zaiin_all', '当日計')],
                    ['name' => '平均在院日数', 'cols' => [['label' => '', 'fn' => $heikin, 'dec' => 1]]],
                ]],
                ['group' => '救急搬入', 'subs' => [
                    ['name' => '件数',   'cols' => tk_tc('qq_kensu')],
                    ['name' => '患者数', 'cols' => tk_tc('qq_kanja')],
                    ['name' => '入院数', 'cols' => tk_tc('qq_nyuin')],
                    ['name' => '入院率', 'cols' => [['label' => '', 'fn' => $nyuinritsu, 'dec' => 1]]],
                    ['name' => '断り件数', 'cols' => tk_one('qq_kotowari')],
                    ['name' => '自病院救急（再掲）', 'cols' => tk_one('qq_jibyoin')],
                    ['name' => '市町村・自院以外（再掲）', 'cols' => tk_one('qq_shichoson')],
                ]],
            ];
        case '3':
            return [
                ['group' => '人間ドック', 'subs' => [
                    ['name' => '人数', 'cols' => tk_tc('dock_ninzu')],
                    ['name' => '件数', 'cols' => tk_tc('dock_kensu')],
                ]],
                ['group' => '健康診断', 'subs' => [
                    ['name' => '人数', 'cols' => tk_tc('kenshin_ninzu')],
                    ['name' => '件数', 'cols' => tk_tc('kenshin_kensu')],
                ]],
                ['group' => '外来', 'subs' => [
                    ['name' => 'EGD',  'cols' => tk_ngt('egd')],
                    ['name' => 'CS',   'cols' => tk_ngt('cf')],
                    ['name' => 'ERCP', 'cols' => tk_ngt('ercp')],
                    ['name' => 'その他（BF等）', 'cols' => [
                        ['label' => '入院', 'code' => 'naishikyo_other_nyuin'],
                        ['label' => '外来', 'code' => 'naishikyo_other_gairai'],
                        ['label' => '検査名', 'code' => 'naishikyo_other_name', 'text' => true],
                    ]],
                ]],
            ];
        case '4':
            return [
                ['group' => '放射線科①', 'subs' => [
                    ['name' => 'CT',  'cols' => tk_ngt('ct')],
                    ['name' => 'MRI', 'cols' => tk_ngt('mri')],
                    ['name' => '一般単純撮影', 'cols' => tk_ngt('ippan')],
                    ['name' => '血管造影（頭部CAG・腎臓内科）', 'cols' => tk_ngt('cag')],
                    ['name' => '血管造影手術（頭部・腎臓内科PTA等）', 'cols' => tk_one('cag_ope')],
                    ['name' => 'マンモ', 'cols' => tk_ngt('mammo')],
                ]],
            ];
        case '5':
            return [
                ['group' => '放射線科②', 'subs' => [
                    ['name' => '胃透視',             'cols' => tk_ngt('itoushi')],
                    ['name' => 'その他透視・造影',   'cols' => tk_ngt('zouei')],
                ]],
                ['group' => '検査科①', 'subs' => [
                    ['name' => '癌新登録数', 'cols' => tk_tc('gan_touroku')],
                    ['name' => '心エコー',   'cols' => tk_ngt('shin_echo')],
                ]],
                ['group' => '検査室②', 'subs' => [
                    ['name' => '胸・腹部エコー', 'cols' => tk_ngt('fuku_echo')],
                    ['name' => '医師エコー',     'cols' => [
                        ['label' => '入院', 'code' => 'ishi_echo_nyuin'], ['label' => '外来', 'code' => 'ishi_echo_gairai']]],
                    ['name' => '検体検査',       'cols' => tk_ngt('kentai')],
                    ['name' => 'SAS',            'cols' => [['label' => '件数', 'code' => 'sas']]],
                ]],
            ];
        case '6':
            return [
                ['group' => '薬剤科', 'subs' => [
                    ['name' => '服薬指導', 'cols' => tk_tc('fukuyaku')],
                    ['name' => '調剤件数', 'cols' => [
                        ['label' => '入院', 'code' => 'chouzai_nyuin'],
                        ['label' => '累計', 'code' => 'chouzai_nyuin', 'cum' => true],
                        ['label' => '外来', 'code' => 'chouzai_gairai'],
                        ['label' => '累計', 'code' => 'chouzai_gairai', 'cum' => true],
                    ]],
                ]],
                ['group' => '栄養科（栄養指導）', 'subs' => [
                    ['name' => '①入院',     'cols' => [['label' => 'その他含まず', 'code' => 'eiyou_nyuin']]],
                    ['name' => '②外来',     'cols' => [['label' => 'その他含まず', 'code' => 'eiyou_gairai']]],
                    ['name' => '③',         'cols' => [['label' => '①+②', 'code' => 'eiyou_sum12']]],
                    ['name' => '④その他',   'cols' => [['label' => 'ドック等', 'code' => 'eiyou_other']]],
                    ['name' => '⑤本部報告', 'cols' => [['label' => '③+④', 'code' => 'eiyou_sum34']]],
                    ['name' => '累計',      'cols' => [['label' => '（③と⑤）', 'code' => 'eiyou_sum34', 'cum' => true]]],
                ]],
                ['group' => 'リハビリテーション単位数', 'subs' => [
                    ['name' => '理学療法', 'cols' => tk_ngt('pt')],
                    ['name' => '作業療法', 'cols' => tk_ngt('ot')],
                    ['name' => '言語療法', 'cols' => tk_ngt('st')],
                ]],
            ];
        case '7':
            // 紹介率＝(C＋D)÷(A−B)×100 を月初からその日までで（src/calc.php shoukairitsu と同じ式）。救急搬送＝救急搬入の患者数
            $shoukairitsu = fn(array $day, array $cum, string $from, string $date) => period_values($from, $date)['shoukairitsu'] ?? null;
            return [
                ['group' => '手術室', 'subs' => [
                    ['name' => '外科',   'cols' => tk_tc('ope_geka')],
                    ['name' => '整形',   'cols' => tk_tc('ope_seikei')],
                    ['name' => '脳外',   'cols' => tk_tc('ope_noge')],
                    ['name' => 'その他', 'cols' => tk_tc('ope_excel_other')],
                    ['name' => '合計',   'cols' => tk_tc('ope_total')],
                    ['name' => '全身麻酔', 'cols' => [['label' => '当日', 'code' => 'ope_zenma']]],
                ]],
                ['group' => '内視鏡手術', 'subs' => [
                    ['name' => '鏡視下手術', 'cols' => [['label' => '当日', 'code' => 'ope_kyoushika']]],
                    ['name' => '内視鏡術',   'cols' => [['label' => '当日', 'code' => 'ope_naishikyo']]],
                ]],
                ['group' => '紹介', 'subs' => [
                    ['name' => '初診',          'cols' => [['label' => '当日', 'code' => 'shoshin'], ['label' => '累計A', 'code' => 'shoshin', 'cum' => true]]],
                    ['name' => '外休深6歳未満', 'cols' => [['label' => '当日', 'code' => 'gaikyuushin6'], ['label' => '累計B', 'code' => 'gaikyuushin6', 'cum' => true]]],
                    ['name' => '紹介患者',      'cols' => [['label' => '当日', 'code' => 'shoukai'], ['label' => '累計C', 'code' => 'shoukai', 'cum' => true]]],
                    ['name' => '救急搬送',      'cols' => [['label' => '当日', 'code' => 'qq_kanja'], ['label' => '累計D', 'code' => 'qq_kanja', 'cum' => true]]],
                    ['name' => '紹介率',        'cols' => [['label' => '', 'fn' => $shoukairitsu, 'dec' => 1]]],
                ]],
            ];
        case '8':
            return [
                ['group' => '発熱外来患者数', 'cols' => tk_one('corona_hatsunetsu')],
                ['group' => '外来PCR検査依頼数', 'cols' => [
                    ['label' => '院内', 'code' => 'corona_pcr_gairai_in'], ['label' => '院外', 'code' => 'corona_pcr_gairai_out']]],
                ['group' => '入院PCR検査依頼数', 'cols' => [
                    ['label' => '院内', 'code' => 'corona_pcr_nyuin_in'], ['label' => '院外', 'code' => 'corona_pcr_nyuin_out']]],
                ['group' => '抗原検査依頼数', 'cols' => [
                    ['label' => '外来', 'code' => 'corona_kougen_gairai'], ['label' => '入院', 'code' => 'corona_kougen_nyuin']]],
                ['group' => '新規陽性患者', 'cols' => [['label' => '確定日', 'code' => 'corona_yousei_new']]],
                ['group' => '疑似症入院患者数', 'cols' => tk_one('corona_giji_nyuin')],
                ['group' => '陽性者入院数',     'cols' => tk_one('corona_yousei_nyuin')],
                ['group' => 'ECMO使用者',       'cols' => tk_one('corona_ecmo')],
                ['group' => '人工呼吸器使用者', 'cols' => tk_one('corona_ventilator')],
                ['group' => '陽性者新入院',     'cols' => tk_one('corona_yousei_shin_nyuin')],
                ['group' => '陽性者退院', 'cols' => [
                    ['label' => '軽快', 'code' => 'corona_taiin_keikai'],
                    ['label' => '転院', 'code' => 'corona_taiin_tenin'],
                    ['label' => '死亡', 'code' => 'corona_taiin_shibou'],
                ]],
            ];
        case '9':
            $ku = [];
            foreach ([1 => '区分1（0時-8時）', 2 => '区分2（8時-12時）', 3 => '区分3（12時-18時）', 4 => '区分4（18時-24時）'] as $n => $name) {
                $ku[] = ['name' => $name, 'cols' => [
                    ['label' => '当日', 'code' => "walkin{$n}"],
                    ['label' => '累計', 'code' => "walkin{$n}", 'cum' => true],
                    ['label' => 'うち入院', 'code' => "walkin{$n}_nyuin"],
                    ['label' => '累計', 'code' => "walkin{$n}_nyuin", 'cum' => true],
                ]];
            }
            $ku[] = ['name' => '合計',     'cols' => tk_one('walkin_total')];
            $ku[] = ['name' => '累計',     'cols' => tk_one('walkin_total', true)];
            $ku[] = ['name' => 'うち入院', 'cols' => tk_one('walkin_nyuin_total')];
            $ku[] = ['name' => '累計',     'cols' => tk_one('walkin_nyuin_total', true)];
            return [['group' => '時間外ウォークイン', 'subs' => $ku]];
        case 'zaitaku':
            // 紙の在宅（通所リハ・介護保険・医療保険・ドック健診の人数と件数）。下に曜日別の合計・平均（toukei_weekday_rows）
            return [
                ['group' => '通所リハ', 'cols' => tk_tc('tsusho')],
                ['group' => '介護保険', 'subs' => [
                    ['name' => '訪問看護', 'cols' => [
                        ['label' => '30分以上', 'code' => 'kaigo_houkan_over30'], ['label' => '未満', 'code' => 'kaigo_houkan_under30']]],
                    ['name' => '訪問介護', 'cols' => [
                        ['label' => '30分以上', 'code' => 'kaigo_houkai_over30'], ['label' => '未満', 'code' => 'kaigo_houkai_under30']]],
                    ['name' => '居宅指導', 'cols' => tk_one('kaigo_kyotaku')],
                    ['name' => '訪問栄養', 'cols' => tk_one('kaigo_houeiyou')],
                    ['name' => '訪問リハ', 'cols' => tk_one('kaigo_hourehab')],
                    ['name' => '訪問薬剤', 'cols' => tk_one('kaigo_houyaku')],
                    ['name' => '小計',     'cols' => tk_one('kaigo_shoukei')],
                    ['name' => '累計',     'cols' => tk_one('kaigo_shoukei', true)],
                ]],
                ['group' => '医療保険', 'subs' => [
                    ['name' => '訪問看護', 'cols' => tk_one('iryou_houkan')],
                    ['name' => '訪問診療', 'cols' => tk_one('iryou_houshin')],
                    ['name' => '往診',     'cols' => tk_one('iryou_oushin')],
                    ['name' => '訪問栄養', 'cols' => tk_one('iryou_houeiyou')],
                    ['name' => '訪問リハ', 'cols' => [
                        ['label' => '件数', 'code' => 'iryou_hourehab_jin'], ['label' => '単位', 'code' => 'iryou_hourehab_tani']]],
                    ['name' => '訪問薬剤', 'cols' => tk_one('iryou_houyaku')],
                    ['name' => '小計',     'cols' => tk_one('iryou_shoukei')],
                    ['name' => '累計',     'cols' => tk_one('iryou_shoukei', true)],
                ]],
                ['group' => '人数', 'cols' => [['label' => 'ドック', 'code' => 'dock_ninzu'], ['label' => '健診', 'code' => 'kenshin_ninzu']]],
                ['group' => '件数', 'cols' => [['label' => 'ドック', 'code' => 'dock_kensu'], ['label' => '健診', 'code' => 'kenshin_kensu']]],
            ];
        case 'eigyou':
            // 紙の営業活動報告。下に訪問先の種類ごとの合計と、健康講座の一覧（toukei_eigyou_extra）
            $grp = function (string $prefix, array $keys) {
                $cols = [];
                foreach ($keys as $k => $label) {
                    $cols[] = ['label' => $label, 'code' => $prefix . $k];
                }
                $codes = array_map(fn($k) => $prefix . $k, array_keys($keys));
                $cols[] = ['label' => '合計', 'fn' => fn(array $d) => tk_add($d, $codes) ?? 0];
                return $cols;
            };
            return [
                ['group' => 'MSW', 'subs' => [
                    ['name' => '訪問件数', 'cols' => $grp('msw_houmon_', ['byoin' => '病院', 'shinryo' => '診療所', 'nyusho' => '入所施設', 'kobetsu' => '個別'])],
                    ['name' => '相談件数', 'cols' => $grp('msw_soudan_', ['nyuin' => '入院', 'gairai' => '外来', 'other' => 'その他'])],
                ]],
                ['group' => '健診センター訪問件数', 'cols' => $grp('kenshin_houmon_', ['byoin' => '病院', 'shinryo' => '診療所', 'nyusho' => '入所施設',
                    'kigyo' => '企業', 'dantai' => '団体', 'kobetsu' => '個別'])],
                ['group' => '事務・医療連携・介護センター', 'cols' => $grp('soumu_houmon_', ['shoubou' => '消防署', 'byoin' => '病院', 'shinryo' => '診療所',
                    'nyusho' => '入所施設', 'kaigo' => '介護施設', 'kyotaku' => '居宅支援', 'kigyo' => '企業', 'dantai' => '団体', 'kobetsu' => '個別'])],
                ['group' => '健康講座', 'cols' => [
                    ['label' => '院内', 'code' => 'kouza_innai'],
                    ['label' => '院外', 'code' => 'kouza_ingai'],
                    ['label' => '人数', 'code' => 'kouza_ninzu'],
                    ['label' => '担当', 'code' => 'kouza_tantou', 'text' => true],
                ]],
            ];
        case 'z1':
            $svc = [];
            foreach ([
                'houkan_kaigo' => '訪問看護（介護）', 'houkan_iryou' => '訪問看護（医療）',
                'houshin_kaigo' => '訪問診療（介護）', 'houshin_iryou' => '訪問診療（医療）', 'houkai' => '訪問介護',
                'hourehab_kaigo' => '訪問リハ（介護）', 'hourehab_iryou' => '訪問リハ（医療）', 'houyaku' => '訪問薬剤',
            ] as $k => $name) {
                $svc[] = ['name' => $name, 'cols' => [
                    ['label' => '登録数', 'code' => "reg_{$k}"],
                    ['label' => '新規', 'code' => "reg_{$k}_new"],
                    ['label' => '抹消', 'code' => "reg_{$k}_del"],
                ]];
            }
            $svc[] = ['name' => '合計', 'cols' => [
                ['label' => '登録数', 'code' => 'reg_total'], ['label' => '新規', 'code' => 'reg_new_total']]];
            return [
                ['group' => '在宅登録', 'subs' => [['name' => '人数', 'cols' => [
                    ['label' => '登録人数', 'code' => 'zaitaku_ninzu'],
                    ['label' => '新規人数', 'code' => 'zaitaku_shinki'],
                    ['label' => '抹消人数', 'code' => 'zaitaku_masshou'],
                ]]]],
                ['group' => '在宅サービス登録件数', 'subs' => $svc],
                ['group' => '透析', 'subs' => [
                    ['name' => '登録', 'cols' => [
                        ['label' => '登録人数', 'code' => 'touseki_touroku'],
                        ['label' => '新規', 'code' => 'touseki_shinki'],
                        ['label' => '抹消', 'code' => 'touseki_masshou'],
                    ]],
                    ['name' => '件数', 'cols' => tk_ngt('touseki')],
                ]],
            ];
    }
    return null;
}

/** 「令和8年11月分」 */
function toukei_month_label(string $month): string
{
    return preg_replace('/\d+日$/u', '', wareki($month . '-01')) . '分';
}

/* ------------------------------------------------------------------ 在宅：曜日別の合計・平均 */

/** 在宅の曜日別集計の列（見出し => [小見出し => 項目コード]）。紙の在宅の下の表と同じ並び。 */
function toukei_weekday_cols(): array
{
    return [
        '通所リハ' => ['' => 'tsusho'],
        '介護保険' => [
            '訪問看護 30分以上' => 'kaigo_houkan_over30', '訪問看護 未満' => 'kaigo_houkan_under30',
            '訪問介護 30分以上' => 'kaigo_houkai_over30', '訪問介護 未満' => 'kaigo_houkai_under30',
            '居宅指導' => 'kaigo_kyotaku', '訪問栄養' => 'kaigo_houeiyou', '訪問リハ' => 'kaigo_hourehab',
            '訪問薬剤' => 'kaigo_houyaku', '総合計' => 'kaigo_shoukei',
        ],
        '医療保険' => [
            '訪問看護' => 'iryou_houkan', '訪問診療' => 'iryou_houshin', '往診' => 'iryou_oushin',
            '訪問栄養' => 'iryou_houeiyou', '訪問リハ' => 'iryou_hourehab_jin', '訪問薬剤' => 'iryou_houyaku',
            '総合計' => 'iryou_shoukei',
        ],
        'ドック・健診' => ['ドック' => 'dock_ninzu', '健診' => 'kenshin_ninzu'],
    ];
}

/**
 * 曜日の区分（月〜土・日祝）ごとの 日数・合計・平均。
 * @return array [区分 => ['days' => 日数, 'sum' => [コード => 合計]]]（'合計' の行も）
 */
function toukei_weekday_rows(string $from, string $to): array
{
    $codes = [];
    foreach (toukei_weekday_cols() as $subs) {
        $codes = array_merge($codes, array_values($subs));
    }
    $rows = [];
    foreach (['月', '火', '水', '木', '金', '土', '日祝', '合計'] as $g) {
        $rows[$g] = ['days' => 0, 'sum' => []];
    }
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
        $v = daily_values($d);
        foreach ([youbi_group($d), '合計'] as $g) {
            $rows[$g]['days']++;
            foreach ($codes as $c) {
                if (($v[$c] ?? null) !== null) {
                    $rows[$g]['sum'][$c] = ($rows[$g]['sum'][$c] ?? 0) + $v[$c];
                }
            }
        }
    }
    return $rows;
}

/** 在宅の表の下：合計の補足と、曜日別の合計・平均の表。 */
function render_toukei_weekday(string $from, string $to): void
{
    $tot = period_values($from, $to);
    $g   = fn(string $c) => (float)($tot[$c] ?? 0);
    echo '<p class="toukei-extra">訪問看護（介護）計 ' . num($g('kaigo_houkan_over30') + $g('kaigo_houkan_under30'))
       . '　訪問介護 計 ' . num($g('kaigo_houkai_over30') + $g('kaigo_houkai_under30'))
       . '　介護合計（通所リハ＋介護保険小計） ' . num($g('tsusho') + $g('kaigo_shoukei')) . '</p>';

    $cols = toukei_weekday_cols();
    $rows = toukei_weekday_rows($from, $to);
    echo '<h3 class="toukei-sub">曜日別の合計・平均</h3><div class="board-scroll"><table class="report daily weekday"><thead><tr>'
       . '<th rowspan="3">日数</th><th rowspan="3">曜日</th>';
    $r2 = $r3 = '';
    foreach ($cols as $group => $subs) {
        $single = count($subs) === 1 && array_key_first($subs) === '';   // 通所リハ：見出しを2段ぶんの高さに
        echo '<th colspan="' . (count($subs) * 2) . '"' . ($single ? ' rowspan="2"' : '') . '>' . h($group) . '</th>';
        foreach ($subs as $name => $code) {
            if (!$single) {
                $r2 .= '<th colspan="2">' . h($name) . '</th>';
            }
            $r3 .= '<th>合計</th><th>平均</th>';
        }
    }
    echo '</tr><tr>' . $r2 . '</tr><tr>' . $r3 . '</tr></thead><tbody>';
    foreach ($rows as $label => $r) {
        echo '<tr' . ($label === '合計' ? ' class="total-row"' : '') . '><td class="n">' . (int)$r['days'] . '</td><th>' . h($label) . '</th>';
        foreach ($cols as $subs) {
            foreach ($subs as $code) {
                $sum = $r['sum'][$code] ?? null;
                echo '<td class="n">' . num($sum) . '</td><td class="n">'
                   . ($sum === null || $r['days'] === 0 ? '' : num($sum / $r['days'], 1)) . '</td>';
            }
        }
        echo '</tr>';
    }
    echo '</tbody></table></div><p class="note">日祝＝日曜と祝日（振替休日を含む）。平均＝その曜日の合計 ÷ その曜日の日数。</p>';
}

/* ------------------------------------------------------------------ 営業活動報告：訪問先の種類ごとの合計・健康講座の一覧 */

function render_toukei_eigyou_extra(string $from, string $to): void
{
    $tot  = period_values($from, $to);
    $kind = ['shoubou' => '消防署', 'byoin' => '病院', 'shinryo' => '診療所', 'nyusho' => '入所施設', 'kaigo' => '介護施設',
             'kyotaku' => '居宅支援', 'kigyo' => '企業', 'dantai' => '団体', 'kobetsu' => '個別'];
    $head = $cells = '';
    $all  = 0;
    foreach ($kind as $k => $label) {
        $n = 0;
        foreach (['msw_houmon_', 'kenshin_houmon_', 'soumu_houmon_'] as $p) {
            $n += (float)($tot[$p . $k] ?? 0);
        }
        $all  += $n;
        $head .= '<th>' . h($label) . '</th>';
        $cells .= '<td class="n">' . num($n) . '</td>';
    }
    echo '<h3 class="toukei-sub">訪問件数（MSW・健診センター・事務・医療連携・介護センターの合計）</h3>'
       . '<table class="report daily"><thead><tr>' . $head . '<th>合計</th></tr></thead><tbody><tr>' . $cells
       . '<td class="n"><b>' . num($all) . '</b></td></tr></tbody></table>';

    echo '<h3 class="toukei-sub">健康講座</h3><table class="report daily"><thead><tr><th>日付</th><th>院内・院外</th><th>担当</th><th>テーマ</th><th>場所</th><th>人数</th></tr></thead><tbody>';
    $n = 0;
    $sum = 0;
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
        $v = daily_values($d);
        $t = daily_texts($d);
        if (empty($v['kouza_innai']) && empty($v['kouza_ingai']) && empty($v['kouza_ninzu']) && empty($t['kouza_tantou']) && empty($t['kouza_theme'])) {
            continue;
        }
        $n++;
        $sum += (float)($v['kouza_ninzu'] ?? 0);
        $where = trim((!empty($v['kouza_innai']) ? '院内' : '') . ' ' . (!empty($v['kouza_ingai']) ? '院外' : ''));
        echo '<tr><td>' . h(date('n月j日', strtotime($d))) . '</td><td>' . h($where) . '</td><td>' . h($t['kouza_tantou'] ?? '')
           . '</td><td>' . h($t['kouza_theme'] ?? '') . '</td><td>' . h($t['kouza_basho'] ?? '') . '</td><td class="n">' . num($v['kouza_ninzu'] ?? null) . '</td></tr>';
    }
    if ($n === 0) {
        echo '<tr><td colspan="6">この月の健康講座はありません。</td></tr>';
    }
    echo '<tr class="total-row"><th colspan="5">人数 計</th><td class="n">' . num($sum) . '</td></tr></tbody></table>'
       . '<p class="note">健康講座のテーマ・場所は、総務課の入力画面の「健康講座」で入れます。</p>';
}

/* ------------------------------------------------------------------ 平均在院日数統計（public/zaiin.php） */

/** 平均在院日数統計の様式。'floor'＝3階・4階・5階・合計、'type'＝回復期リハビリ病棟・急性期一般病棟・合計。 */
function zaiin_sets(string $kind): array
{
    return $kind === 'type'
        ? ['回復期リハビリ病棟（3階）' => ['3'], '急性期一般病棟（4階・5階）' => ['4', '5'], '合計' => ['3', '4', '5']]
        : ['3階' => ['3'], '4階' => ['4'], '5階' => ['5'], '合計' => ['3', '4', '5']];
}

/**
 * 病棟の組ごとの列。各日の平均在院日数＝その日の 延患者数合計 ÷ ((入院＋転入＋退院＋転出)÷2)、
 * 病床回転率＝当月の日数 ÷ 平均在院日数 × 100（src/calc.php avg_days・kaiten と同じ式）。合計の行は月の値から計算する。
 */
function zaiin_spec(string $kind): array
{
    $spec = [];
    foreach (zaiin_sets($kind) as $name => $wards) {
        $w   = fn(string $k) => array_map(fn($x) => "byoto{$x}_{$k}", $wards);
        $col = fn(string $label, string $k) => ['label' => $label, 'fn' => fn(array $d) => tk_add($d, $w($k))];
        $avg = function (array $d) use ($w) {
            $moves = 0.0;
            foreach (['nyuin', 'tennyu', 'taiin', 'tenshutsu'] as $k) {
                $moves += (float)(tk_add($d, $w($k)) ?? 0);
            }
            $t = tk_add($d, $w('zaiin_total'));
            return ($t === null || $moves <= 0) ? null : $t / ($moves / 2);
        };
        $spec[] = ['group' => $name, 'subs' => [
            ['name' => '増', 'cols' => [$col('入院', 'nyuin'), $col('転入', 'tennyu')]],
            ['name' => '減', 'cols' => [$col('退院', 'taiin'), $col('転出', 'tenshutsu')]],
            ['name' => '転出', 'cols' => [$col('在院日数', 'tenshutsu_zaiin')]],
            ['name' => '当日退院', 'cols' => [$col('在院日数', 'touhi')]],
            ['name' => '延患者数', 'cols' => [$col('', 'zaiin')]],
            ['name' => '延患者数', 'cols' => [$col('合計', 'zaiin_total')]],
            ['name' => '平均', 'cols' => [['label' => '在院日数', 'fn' => fn(array $d) => $avg($d), 'dec' => 1]]],
            ['name' => '病床', 'cols' => [['label' => '回転率', 'dec' => 1,
                'fn' => function (array $d, array $c, string $from, string $date) use ($avg) {
                    $a = $avg($d);
                    return $a === null || $a <= 0 ? null : period_month_days($from, $date) / $a * 100;
                }]]],
        ]];
    }
    return $spec;
}
