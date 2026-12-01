#!/usr/bin/env python3
"""Build MedScribe's logo and favicon set from docs/brand/ (run from the app root).

  python3 tools/make_logo.py

Sources (committed):
  docs/brand/medscribe-logo-source.png  the logo artwork, 1254x1254 on white (no alpha)
  docs/brand/favicon.svg                simplified mark for 32/48 px and browsers that take SVG
  docs/brand/favicon-16.svg             simpler still, for 16 px

Output: web/assets/brand/* and web/favicon.ico. Needs Pillow, numpy and ImageMagick (`convert`, SVG rendering).

The white background is removed by a flood fill from the border (and from one point inside the ring), blocked
by the dark strokes and by a hand-drawn polygon around the front page: the page is white too and its right
edge has no outline, so a flood fill alone would empty it. The polygon fits this artwork only; redraw it if the
artwork changes. Background pixels become transparent by colour-to-alpha against white, which keeps the soft
blue shadow under the stack ("logo" files); the "mark" files drop the shadow (for coloured backgrounds).
"""
import os, subprocess, tempfile
from collections import deque
import numpy as np
from PIL import Image, ImageDraw, ImageFilter

SRC = 'docs/brand/medscribe-logo-source.png'
OUT = 'web/assets/brand'
DARK = 200          # min(R,G,B) below this blocks the flood fill
GROW = 5            # dilation of the dark strokes (closes hairline gaps)
SEEDS = [(1087, 501)]   # background inside the ring, right of the page
PAGE = [(372, 118), (812, 126), (852, 192), (920, 262), (1000, 312), (1046, 356), (1052, 420), (1048, 890),
        (1036, 936), (1004, 958), (900, 975), (330, 1005), (335, 600)]


def cut(src):
    im = np.asarray(src.convert('RGB')).astype(np.float64)
    h, w, _ = im.shape
    mn = im.min(axis=2)
    poly = Image.new('L', (w, h), 0)
    ImageDraw.Draw(poly).polygon(PAGE, fill=255)
    protect = np.asarray(poly) > 0
    dark = Image.fromarray(((mn < DARK) * 255).astype(np.uint8)).filter(ImageFilter.MaxFilter(GROW))
    barrier = (np.asarray(dark) > 0) | protect
    bg = np.zeros((h, w), bool)
    q = deque()

    def push(y, x):
        if not barrier[y, x] and not bg[y, x]:
            bg[y, x] = True
            q.append((y, x))
    for x in range(w):
        push(0, x); push(h - 1, x)
    for y in range(h):
        push(y, 0); push(y, w - 1)
    for x, y in SEEDS:
        push(y, x)
    while q:
        y, x = q.popleft()
        for ny, nx in ((y + 1, x), (y - 1, x), (y, x + 1), (y, x - 1)):
            if 0 <= ny < h and 0 <= nx < w:
                push(ny, nx)
    # the antialiased rim the dilation held back
    near = np.asarray(Image.fromarray((bg * 255).astype(np.uint8)).filter(ImageFilter.MaxFilter(GROW + 2))) > 0
    bg = (bg | (near & (mn >= DARK))) & ~protect
    a = (255 - mn) / 255.0
    safe = np.where(a > 0, a, 1)[..., None]
    col = np.clip((im - 255 * (1 - a)[..., None]) / safe, 0, 255)

    def build(shadow):
        out = np.zeros((h, w, 4))
        out[..., :3] = np.where(bg[..., None], col, im)
        alpha = np.where(a * 255 < 6, 0, a * 255) if shadow else 0
        out[..., 3] = np.where(bg, alpha, 255)
        return Image.fromarray(out.round().astype(np.uint8), 'RGBA')
    return build(True), build(False)


def square(img, pad=0.02):
    box = img.getchannel('A').point(lambda v: 255 if v > 8 else 0).getbbox()
    img = img.crop(box)
    side = int(max(img.size) * (1 + 2 * pad))
    sq = Image.new('RGBA', (side, side), (0, 0, 0, 0))
    sq.paste(img, ((side - img.width) // 2, (side - img.height) // 2))
    return sq


def svg(path, size):
    with tempfile.NamedTemporaryFile(suffix='.png', delete=False) as f:
        tmp = f.name
    subprocess.run(['convert', '-background', 'none', '-density', str(max(1200, size * 40)), path,
                    '-resize', f'{size}x{size}', tmp], check=True)
    img = Image.open(tmp).convert('RGBA')
    img.load()
    os.unlink(tmp)
    return img


def main():
    os.makedirs(OUT, exist_ok=True)
    logo, mark = cut(Image.open(SRC))
    logo, mark = square(logo), square(mark)
    for s in (1024, 512, 256, 128):
        logo.resize((s, s), Image.LANCZOS).save(f'{OUT}/medscribe-logo-{s}.png', optimize=True)
    for s in (256, 128, 64):
        mark.resize((s, s), Image.LANCZOS).save(f'{OUT}/medscribe-mark-{s}.png', optimize=True)
    # app icons: the artwork on white with a margin (iOS fills transparency with black)
    for name, s in (('apple-touch-icon.png', 180), ('icon-192.png', 192), ('icon-512.png', 512)):
        tile = Image.new('RGBA', (s, s), (255, 255, 255, 255))
        inner = int(s * 0.86)
        tile.alpha_composite(logo.resize((inner, inner), Image.LANCZOS), ((s - inner) // 2, (s - inner) // 2))
        tile.convert('RGB').save(f'{OUT}/{name}', optimize=True)
    fav = {16: svg('docs/brand/favicon-16.svg', 16), 32: svg('docs/brand/favicon.svg', 32),
           48: svg('docs/brand/favicon.svg', 48)}
    fav[16].save(f'{OUT}/favicon-16.png')
    fav[32].save(f'{OUT}/favicon-32.png')
    subprocess.run(['cp', 'docs/brand/favicon.svg', f'{OUT}/favicon.svg'], check=True)
    fav[48].save('web/favicon.ico', sizes=[(16, 16), (32, 32), (48, 48)],
                 append_images=[fav[16], fav[32]])
    print('written:', ', '.join(sorted(os.listdir(OUT))), '+ web/favicon.ico')


if __name__ == '__main__':
    main()
