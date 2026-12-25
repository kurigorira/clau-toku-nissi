#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
マニュアル「入力のしかた（図解）」の画面写真に、赤枠と丸数字を描く（開発機用。院内サーバでは使わない）。
  python3 tools/manual_annotate.py <tools/manual_shots.js の出力フォルダ> public/assets/manual
必要: Pillow ＋ 日本語フォント（IPAゴシック）。
"""
import json, os, sys
from PIL import Image, ImageDraw, ImageFont

src, dst = sys.argv[1], sys.argv[2]
boxes = json.load(open(os.path.join(src, 'boxes.json'), encoding='utf-8'))
font = ImageFont.truetype('/usr/share/fonts/opentype/ipafont-gothic/ipag.ttf', 22)
RED = (204, 0, 0)

for name in ('board', 'entry'):
    shot = Image.open(os.path.join(src, name + '.png')).convert('RGB')
    # 丸数字が画面の端で切れたり、文字に重なったりしないよう、左と上に余白を付ける
    M = 34
    im = Image.new('RGB', (shot.width + M, shot.height + M), (243, 244, 246))
    im.paste(shot, (M, M))
    d = ImageDraw.Draw(im)
    for key, (x, y, w, h) in boxes[name].items():
        x, y = x + M, y + M
        pad = 4
        d.rounded_rectangle([x - pad, y - pad, x + w + pad, y + h + pad], radius=6, outline=RED, width=4)
        num = key.rstrip('b')
        # 丸数字（枠の左上）
        cx, cy, r = x - pad - 16, y - pad - 4, 15
        d.ellipse([cx - r, cy - r, cx + r, cy + r], fill=RED)
        tw = d.textlength(num, font=font)
        d.text((cx - tw / 2, cy - 12), num, fill=(255, 255, 255), font=font)
    im.save(os.path.join(dst, name + '.png'), optimize=True)
    print(os.path.join(dst, name + '.png'))
