<?php
/**
 * 患者数統計表（月間集計表）。紙の 患者数統計表 ①〜⑨ と同じ番号・同じ列の並び（様式は src/toukei.php）。
 *
 * 縦＝日、横＝項目。累計は月初から。下に合計・平均。日々入力された値から作るので、転記は要らない。
 * ほかに 在宅（下に曜日別の合計・平均）・営業活動報告・在宅登録・透析・月報（外来数・営業活動）。
 * 印刷は A4 横。
 */
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/toukei.php';

$user = require_login();   // ログインした人なら誰でも見られる（CSV出力は医事課・管理者のみ）

// 既定は前日までの当月分。過去の月は1か月（src/report.php の month_period()）
[$month, $from, $to, $noData] = month_period($_GET['month'] ?? null);
$sheets = toukei_titles();
$sheet  = (string)($_GET['sheet'] ?? '2');
if (!isset($sheets[$sheet])) {
    $sheet = '2';
}

page_header('患者数統計表　' . $month, $user, false);
?>
<style>@media print { @page { size: A4 landscape; margin: 8mm; } .app-header, .app-footer, .noprint { display: none !important; } main { padding: 0; } }</style>
<form method="get" class="datebar noprint">
  <label>対象月 <input type="month" name="month" value="<?= h($month) ?>"></label>
  <input type="hidden" name="sheet" value="<?= h($sheet) ?>">
  <button type="submit">表示</button>
  <?php if (is_ijika($user) && $sheet !== 'getsuho'): ?><a href="export.php?type=toukei&amp;sheet=<?= h($sheet) ?>&amp;month=<?= h($month) ?>">CSV出力</a><?php endif; ?>
</form>
<?php if ($noData) { month_period_nodata($from); } ?>

<nav class="tabs noprint">
  <?php foreach ($sheets as $k => $label): ?>
    <a href="?month=<?= h($month) ?>&amp;sheet=<?= h($k) ?>"
       class="<?= $k === $sheet ? 'active' : '' ?>"><?= h($label) ?></a>
  <?php endforeach; ?>
</nav>

<div class="toukei-title">
  <span class="toukei-month"><?= h(toukei_month_label($month)) ?></span>
  <h1><?= ctype_digit($sheet) ? '患　者　数　統　計　表　' . h($sheets[$sheet]) : h($sheets[$sheet]) ?></h1>
  <span class="toukei-period noprint"><?= h(month_period_label($from, $to)) ?></span>
</div>
<?php if (in_array($sheet, toukei_provisional(), true)): ?>
  <p class="note noprint">この様式は、紙の様式が届くまでの仮です（旧Excelの同じ番号のシートの列から作っています）。</p>
<?php endif; ?>

<?php
if ($sheet === 'getsuho') {
    // ① は日別ではなく月報。保険種別ごとの延患者数と営業活動報告
    $v    = period_values($from, $to);
    $g    = fn(string $c) => $v[$c] ?? null;
    $iryou = [
        ['一般外来',                 'gairai_ippan'],
        ['（うち新患）',             'gairai_new_total'],
        ['訪問看護（医療保険適応分）','iryou_houkan'],
        ['人間ドック',               'dock_ninzu'],
        ['健康診断',                 'kenshin_ninzu'],
    ];
    $kaigo = [
        ['通所リハ',   'tsusho'],
        ['訪問看護',   'houkan_kaigo_disp'],
        ['訪問介護',   'houkai_total'],
    ];
    $v['houkan_kaigo_disp'] = ($g('kaigo_houkan_over30') ?? 0) + ($g('kaigo_houkan_under30') ?? 0);
    $eigyou = [
        ['病院訪問',   'renkei_byoin'],
        ['その他訪問', 'renkei_other'],
        ['健康講座',   'renkei_kouza'],
        ['相談件数',   'renkei_soudan'],
    ];
    ?>
    <h2>１．外来数の報告</h2>
    <table class="report">
      <tr><th>保険種別</th><th>外来種別</th><th>のべ患者数</th></tr>
      <?php $first = true; foreach ($iryou as [$lab, $c]): ?>
        <tr><?php if ($first): ?><th rowspan="<?= count($iryou) ?>">医療</th><?php $first = false; endif; ?>
          <th><?= h($lab) ?></th><td class="n"><?= num($v[$c] ?? null) ?></td></tr>
      <?php endforeach; ?>
      <?php $first = true; foreach ($kaigo as [$lab, $c]): ?>
        <tr><?php if ($first): ?><th rowspan="<?= count($kaigo) + 1 ?>">介護</th><?php $first = false; endif; ?>
          <th><?= h($lab) ?></th><td class="n"><?= num($v[$c] ?? null) ?></td></tr>
      <?php endforeach; ?>
      <tr><th>介護合計</th><td class="n"><?= num($g('kaigo_shoukei')) ?></td></tr>
    </table>

    <h2>４．営業活動報告</h2>
    <table class="report narrow">
      <tr><th>項目</th><th>当月</th></tr>
      <?php foreach ($eigyou as [$lab, $c]): ?>
        <tr><th><?= h($lab) ?></th><td class="n"><?= num($v[$c] ?? null) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <p class="note">
      現行Excelの「マーケティング件数／消防署訪問数／病院訪問数」は、病院日誌の医療連携欄と
      項目が一致していません。当面は日誌側の4項目を表示しています（要確認）。
    </p>
    <?php
} else {
    if ($sheet === '7') {
        echo '<p class="toukei-formula">紹介率 ＝（C＋D）÷（A−B）× 100（月初からの累計）</p>';
    }
    render_daily_table($from, $to, toukei_spec($sheet), 0, $sheet !== 'eigyou');   // 営業活動報告の紙は合計の行だけ
    if ($sheet === 'zaitaku') {
        render_toukei_weekday($from, $to);
    }
    if ($sheet === 'eigyou') {
        render_toukei_eigyou_extra($from, $to);
    }
    if ($sheet === '2') {
        echo '<p class="note">平均在院日数は月初からその日までの値（総括と同じ式：延患者数合計 ÷ （（新入院＋転入＋退院＋転出）÷ 2））。入院率＝累計の入院数 ÷ 累計の患者数。'
           . '登録人数・登録件数は残高なので、合計の行は月の最後の値です。</p>';
    }
    if ($sheet === 'z1') {
        echo '<p class="note">登録数・登録人数は残高（ストック）のため、合計の行は月の最後の値を表示します。</p>';
    }
}
page_footer();
