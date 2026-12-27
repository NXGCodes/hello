#!/usr/bin/env python3
"""Draws QR codes with Hello's generator and reads them back with OpenCV (needs python3-opencv)."""
import random, string, subprocess
from pathlib import Path
import cv2, numpy as np
src = (Path(__file__).resolve().parent.parent / "hello.php").read_text()
fn = src[src.index("function qr_matrix"):src.index("function qr_svg")]
code = fn + "foreach (json_decode(stream_get_contents(STDIN)) as $t) { $m = qr_matrix($t); echo ($m ? implode('/', array_map(function ($r) { return implode('', $r); }, $m)) : '-'), \"\\n\"; }"
random.seed(1)
texts = ["".join(random.choice(string.ascii_letters + string.digits + "/:.?-_") for _ in range(n)) for n in (1, 14, 15, 30, 40, 50, 62, 63, 80, 84, 100, 106, 120, 122, 140, 152, 170, 180, 200, 213)]
import json
out = subprocess.run(["php", "-r", code], input=json.dumps(texts), capture_output=True, text=True, check=True).stdout.split()
readers = [cv2.QRCodeDetector()] + ([cv2.QRCodeDetectorAruco()] if hasattr(cv2, "QRCodeDetectorAruco") else [])
bad = []
for t, grid in zip(texts, out):
    m = np.array([[int(c) for c in row] for row in grid.split("/")], np.uint8)
    # OpenCV misses a good code at some sizes, so try a few
    for scale in (8, 5, 11, 6):
        img = np.kron(np.pad(1 - m, 4, constant_values=1) * 255, np.ones((scale, scale), np.uint8)).astype(np.uint8)
        got = next((g for g in (d.detectAndDecode(img)[0] for d in readers) if g), "")
        if got:
            break
    version = (len(m) - 17) // 4
    if got != t:
        bad.append((len(t), version, got[:20]))
print(f"{len(texts) - len(bad)} of {len(texts)} codes read back correctly, versions 1 to {(len(out[-1].split('/')) - 17) // 4}")
if bad:
    print("failed (length, version, got):", bad)
raise SystemExit(1 if bad else 0)
