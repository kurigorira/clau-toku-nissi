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

/** 様式の一覧（キー => 見出し）。タブの並び。 */
function toukei_titles(): array
{
    return [
        '1' => '①', '2' => '②', '3' => '③', '4' => '④', '5' => '⑤', '6' => '⑥', '7' => '⑦', '8' => '⑧', '9' => '⑨',
        'z1' => '在宅①', 'z2' => '在宅②', 'getsuho' => '月報（外来数・営業活動）',
    ];
}

/** 紙が届いていない仮の様式。 */
function toukei_provisional(): array
{
    return ['1', '5', '6', '7'];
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
            return [
                ['group' => '外来患者数',     'cols' => tk_tc('gairai_ippan')],
                ['group' => '新患',           'cols' => tk_tc('gairai_new_total')],
                ['group' => '人間ドック',     'cols' => tk_tc('dock_ninzu')],
                ['group' => '健康診断',       'cols' => tk_tc('kenshin_ninzu')],
                ['group' => '医科合計',       'cols' => tk_tc('gairai_total')],
                ['group' => '外来癌化学療法', 'cols' => tk_tc('gairai_ganchemo')],
                ['group' => '介護', 'subs' => [
                    ['name' => '訪問看護', 'cols' => tk_tc('nippo_kaigo_houkan')],
                    ['name' => '訪問介護', 'cols' => tk_tc('nippo_kaigo_houkai')],
                    ['name' => '介護合計', 'cols' => tk_tc('kaigo_nippo_total')],
                ]],
                ['group' => '医療介護合計',   'cols' => tk_tc('iryou_kaigo_total')],
                ['group' => '通所を除いた数', 'cols' => tk_tc('total_ex_tsusho')],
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
                    ['name' => '胃透視',     'cols' => tk_ngt('itoushi')],
                    ['name' => 'その他造影', 'cols' => tk_ngt('zouei')],
                ]],
                ['group' => '検査科', 'subs' => [
                    ['name' => '癌新登録数',     'cols' => tk_tc('gan_touroku')],
                    ['name' => '心エコー',       'cols' => tk_ngt('shin_echo')],
                    ['name' => '胸・腹部エコー', 'cols' => tk_ngt('fuku_echo')],
                    ['name' => '医師エコー',     'cols' => tk_ngt('ishi_echo')],
                    ['name' => '検体検査',       'cols' => tk_ngt('kentai')],
                    ['name' => 'SAS',            'cols' => tk_tc('sas')],
                ]],
            ];
        case '6':
            return [
                ['group' => '薬剤科', 'subs' => [
                    ['name' => '服薬指導',     'cols' => tk_tc('fukuyaku')],
                    ['name' => '調剤（入院）', 'cols' => tk_tc('chouzai_nyuin')],
                    ['name' => '調剤（外来）', 'cols' => tk_tc('chouzai_gairai')],
                ]],
                ['group' => '栄養指導', 'cols' => [
                    ['label' => '①入院',     'code' => 'eiyou_nyuin'],
                    ['label' => '②外来',     'code' => 'eiyou_gairai'],
                    ['label' => '③①+②',     'code' => 'eiyou_sum12'],
                    ['label' => '④その他',   'code' => 'eiyou_other'],
                    ['label' => '⑤本部報告', 'code' => 'eiyou_sum34'],
                    ['label' => '累計',      'code' => 'eiyou_sum34', 'cum' => true],
                ]],
                ['group' => 'リハビリテーション', 'subs' => [
                    ['name' => '理学療法', 'cols' => tk_ngt('pt')],
                    ['name' => '作業療法', 'cols' => tk_ngt('ot')],
                    ['name' => '言語療法', 'cols' => tk_ngt('st')],
                ]],
            ];
        case '7':
            return [
                ['group' => '手術', 'subs' => [
                    ['name' => '外科',   'cols' => tk_tc('ope_geka')],
                    ['name' => '整形',   'cols' => tk_tc('ope_seikei')],
                    ['name' => '脳外科', 'cols' => tk_tc('ope_noge')],
                    ['name' => 'その他', 'cols' => tk_tc('ope_excel_other')],
                    ['name' => '合計',   'cols' => tk_tc('ope_total')],
                    ['name' => '全身麻酔',   'cols' => tk_one('ope_zenma')],
                    ['name' => '鏡視下手術', 'cols' => tk_one('ope_kyoushika')],
                    ['name' => '内視鏡術',   'cols' => tk_one('ope_naishikyo')],
                ]],
                ['group' => '初診', 'subs' => [
                    ['name' => '初診',           'cols' => tk_tc('shoshin')],
                    ['name' => '外休深6歳未満',  'cols' => tk_tc('gaikyuushin6')],
                ]],
                ['group' => '紹介', 'subs' => [
                    ['name' => '紹介患者数', 'cols' => tk_tc('shoukai')],
                    ['name' => '紹介率',     'cols' => [['label' => '', 'code' => 'shoukairitsu', 'dec' => 1]]],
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
                ['group' => '在宅登録', 'cols' => [
                    ['label' => '登録人数', 'code' => 'zaitaku_ninzu'],
                    ['label' => '新規人数', 'code' => 'zaitaku_shinki'],
                    ['label' => '抹消人数', 'code' => 'zaitaku_masshou'],
                ]],
                ['group' => '在宅サービス登録件数', 'subs' => $svc],
            ];
        case 'z2':
            return [
                ['group' => '通所リハ', 'cols' => tk_tc('tsusho')],
                ['group' => '介護保険', 'cols' => [
                    ['label' => '訪看30分以上', 'code' => 'kaigo_houkan_over30'],
                    ['label' => '訪看30分以内', 'code' => 'kaigo_houkan_under30'],
                    ['label' => '訪介30分以上', 'code' => 'kaigo_houkai_over30'],
                    ['label' => '訪介30分以内', 'code' => 'kaigo_houkai_under30'],
                    ['label' => '居宅指導', 'code' => 'kaigo_kyotaku'],
                    ['label' => '訪問栄養', 'code' => 'kaigo_houeiyou'],
                    ['label' => '訪問リハ', 'code' => 'kaigo_hourehab'],
                    ['label' => '訪問薬剤', 'code' => 'kaigo_houyaku'],
                    ['label' => '小計', 'code' => 'kaigo_shoukei'],
                    ['label' => '累計', 'code' => 'kaigo_shoukei', 'cum' => true],
                ]],
                ['group' => '医療保険', 'cols' => [
                    ['label' => '訪問看護', 'code' => 'iryou_houkan'],
                    ['label' => '訪問診療', 'code' => 'iryou_houshin'],
                    ['label' => '往診', 'code' => 'iryou_oushin'],
                    ['label' => '訪問栄養', 'code' => 'iryou_houeiyou'],
                    ['label' => '訪リハ実人数', 'code' => 'iryou_hourehab_jin'],
                    ['label' => '訪リハ単位数', 'code' => 'iryou_hourehab_tani'],
                    ['label' => '訪問薬剤', 'code' => 'iryou_houyaku'],
                    ['label' => '小計', 'code' => 'iryou_shoukei'],
                    ['label' => '累計', 'code' => 'iryou_shoukei', 'cum' => true],
                ]],
                ['group' => '透析登録', 'cols' => [
                    ['label' => '登録人数', 'code' => 'touseki_touroku'],
                    ['label' => '新規', 'code' => 'touseki_shinki'],
                    ['label' => '抹消', 'code' => 'touseki_masshou'],
                ]],
                ['group' => '透析件数', 'cols' => tk_ngt('touseki')],
            ];
    }
    return null;
}

/** 「令和8年11月分」 */
function toukei_month_label(string $month): string
{
    return preg_replace('/\d+日$/u', '', wareki($month . '-01')) . '分';
}
