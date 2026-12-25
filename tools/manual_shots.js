// マニュアル「入力のしかた（図解）」の画面写真を撮る（開発機用。院内サーバでは使わない）。
// 開発サーバ（php -S 127.0.0.1:8099 -t public）を立ててから:
//   node tools/manual_shots.js <出力フォルダ> [日付 2026-12-06]
// 画面写真（board.png・entry.png）と、赤枠を付ける場所の座標（boxes.json）を書く。赤枠は tools/manual_annotate.py で描く。
// 必要: playwright（開発機に入っているもの）。写真に写るのは開発用のテストデータだけ。
const { chromium } = require('playwright');
const fs = require('fs');
(async () => {
  const out = process.argv[2], day = process.argv[3] || '2026-12-06';
  const U = 'http://127.0.0.1:8099';
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1180, height: 760 } });
  await p.goto(U + '/login.php');
  await p.fill('input[name=user_id]', 'tou01'); await p.fill('input[name=password]', 'test1234');
  await p.click('button[type=submit]');
  const box = async (sel) => { const e = await p.$(sel); const r = await e.boundingBox(); return [r.x, r.y, r.width, r.height]; };
  const boxes = {};
  // ① 入力状況
  await p.goto(`${U}/index.php?to=${day}`);
  boxes.board = {
    1: await box('.app-nav a[href="index.php"]'),
    2: await box('form.datebar'),
    3: await box('.pending-list a[href*="dept=kyukyu"]'),
    '3b': await box(`.board tbody tr:nth-child(3) td:last-child`),
  };
  const hb = Math.ceil(Math.max(...Object.values(boxes.board).map(r => r[1] + r[3]))) + 40;   // 赤枠の下まで写す
  await p.screenshot({ path: out + '/board.png', fullPage: true, clip: { x: 0, y: 0, width: 1180, height: hb } });
  // ② 入力画面（救急）
  await p.goto(`${U}/entry.php?dept=kyukyu&hizuke=${day}`);
  boxes.entry = {
    4: await box('form.datebar'),
    5: await box('form.entry-form fieldset'),
    6: await box('form.entry-form p.actions'),
  };
  const he = Math.ceil(Math.max(...Object.values(boxes.entry).map(r => r[1] + r[3]))) + 30;
  await p.screenshot({ path: out + '/entry.png', fullPage: true, clip: { x: 0, y: 0, width: 1180, height: he } });
  fs.writeFileSync(out + '/boxes.json', JSON.stringify(boxes));
  await b.close();
})();
