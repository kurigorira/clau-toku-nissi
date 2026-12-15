<?php
/**
 * 平均在院日数統計。紙（現行Excelの「H」シート）と同じ2つの様式：
 *   病棟別   … 3階・4階・5階・合計
 *   病棟種別 … 回復期リハビリ病棟（3階）・急性期一般病棟（4階・5階）・合計
 * 病棟ごとに 増（入院・転入）・減（退院・転出）・転出在院日数・当日退院在院日数・延患者数・延患者数合計・
 * 平均在院日数・病床回転率 を日別に並べ、下に月の合計（様式は src/toukei.php の zaiin_spec()）。印刷は A4 横。
 */
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/toukei.php';

$user = require_login();   // ログインした人なら誰でも見られる（2026-11〜）

// 既定は前日までの当月分。過去の月は1か月（src/report.php の month_period()）
[$month, $from, $to, $noData] = month_period($_GET['month'] ?? null);
$kinds = ['floor' => '病棟別（3階・4階・5階）', 'type' => '病棟種別（回復期リハビリ・急性期一般）'];
$kind  = (string)($_GET['kind'] ?? 'floor');
if (!isset($kinds[$kind])) {
    $kind = 'floor';
}

page_header('平均在院日数統計　' . $month, $user, false);
?>
<style>@media print { @page { size: A4 landscape; margin: 8mm; } .app-header, .app-footer, .noprint { display: none !important; } main { padding: 0; } .report.daily, .report.daily thead th { font-size: 6.5px; } .report.daily th, .report.daily td { padding: 0 1px; } .toukei-title + .note { font-size: 8px; } }</style>
<form method="get" class="datebar noprint">
  <label>対象月 <input type="month" name="month" value="<?= h($month) ?>"></label>
  <input type="hidden" name="kind" value="<?= h($kind) ?>">
  <button type="submit">表示</button>
</form>
<?php if ($noData) { month_period_nodata($from); } ?>

<nav class="tabs noprint">
  <?php foreach ($kinds as $k => $label): ?>
    <a href="?month=<?= h($month) ?>&amp;kind=<?= h($k) ?>" class="<?= $k === $kind ? 'active' : '' ?>"><?= h($label) ?></a>
  <?php endforeach; ?>
</nav>

<div class="toukei-title">
  <span class="toukei-month"><?= h(date('Y年 n月 j日', strtotime($to))) ?></span>
  <h1>平均在院日数統計</h1>
  <span class="toukei-period noprint"><?= h(month_period_label($from, $to)) ?></span>
</div>
<p class="note">
  ※ 当日退院在院日数＝当日入院し、その日のうちに退院した患者（実日数1日入院）<br>
  ※ 転入・転出は新規のみをカウントし、同一患者による再転入・再転出はカウントしない<br>
  ※ 延患者数合計＝延患者数＋転出在院日数＋当日退院在院日数。平均在院日数＝延患者数合計 ÷（（入院＋転入＋退院＋転出）÷ 2）。
  病床回転率＝当月の日数 ÷ 平均在院日数 × 100。計算できない日は空欄。違う日は病棟の入力画面で直せます
</p>
<?php render_daily_table($from, $to, zaiin_spec($kind), 0, false); ?>
<?php page_footer();
