# Bolder FyndMyTrip wordmark from the existing artwork (same letter shapes):
# grow every stroke evenly, keep navy / pink by nearest original colour.
import sys
from PIL import Image, ImageFilter, ImageChops
import numpy as np
src = Image.open(sys.argv[1]).convert('RGBA')
grow = float(sys.argv[2]) if len(sys.argv) > 2 else 5
S = 4
big = src.resize((src.width * S, src.height * S), Image.LANCZOS)
pad = int(grow * S * 2) + 8
canvas = Image.new('RGBA', (big.width + 2 * pad, big.height + 2 * pad), (0, 0, 0, 0)); canvas.paste(big, (pad, pad))
a = canvas.getchannel('A')
mask = a.point(lambda v: 255 if v > 110 else 0)
# MaxFilter size limits: apply repeatedly
r = int(grow * S)
fat = mask
while r > 0:
    step = min(r, 12)
    fat = fat.filter(ImageFilter.MaxFilter(2 * step + 1)); r -= step
fat = fat.filter(ImageFilter.GaussianBlur(S * 0.9)).point(lambda v: max(0, min(255, (v - 128) * 3 + 128)))
# colour: pink where the nearest inked column-band is pink
arr = np.array(canvas).astype(int); m = np.array(mask) > 0
pinkish = (arr[..., 0] > arr[..., 2] + 60) & m
navy = (arr[..., 2] > arr[..., 0] + 30) & m
# smear each colour class by the same growth, pink wins where only pink reaches
def grow_mask(b):
    im = Image.fromarray((b * 255).astype('uint8')); r = int(grow * S) + 2
    while r > 0:
        st = min(r, 12); im = im.filter(ImageFilter.MaxFilter(2 * st + 1)); r -= st
    return np.array(im) > 0
P = grow_mask(pinkish); N = grow_mask(navy)
col_navy = np.median(arr[navy][:, :3], axis=0) if navy.any() else np.array([30, 27, 107])
col_pink = np.median(arr[pinkish][:, :3], axis=0) if pinkish.any() else np.array([255, 36, 84])
out = np.zeros(arr.shape, dtype='uint8')
use_pink = P & ~N | (P & N & pinkish)
out[..., :3] = np.where(use_pink[..., None], col_pink, col_navy)
out[..., 3] = np.array(fat)
im = Image.fromarray(out, 'RGBA')
im = im.crop(im.getbbox())
w = int(im.width / S); h = int(im.height / S)
im.resize((w, h), Image.LANCZOS).save(sys.argv[3])
print(sys.argv[3], w, h, col_navy, col_pink)
