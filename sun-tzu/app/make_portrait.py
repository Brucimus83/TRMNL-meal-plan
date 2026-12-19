#!/usr/bin/env python3
"""Turn the colour portrait into a crisp 1-bit image for the e-ink panel."""
import sys

from PIL import Image, ImageEnhance, ImageOps

src, dst, height = sys.argv[1], sys.argv[2], int(sys.argv[3]) if len(sys.argv) > 3 else 400

img = Image.open(src).convert("L")
img = ImageOps.autocontrast(img, cutoff=1)
# Push the pale paper background to pure white so it doesn't dither into grey noise.
img = img.point(lambda v: 255 if v > 205 else int(v * 0.92))
img = ImageEnhance.Contrast(img).enhance(1.25)
w = round(img.width * height / img.height)
img = img.resize((w, height), Image.LANCZOS)
img.convert("1", dither=Image.Dither.FLOYDSTEINBERG).save(dst, optimize=True)
print(f"{dst}: {w}x{height}")
