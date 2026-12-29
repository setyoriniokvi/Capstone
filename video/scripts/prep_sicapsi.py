"""Siapkan aset animasi dari logo resmi Sicapsi (capstone-app/resources/brand).

Keluaran:
  public/sicapsi/mark.png      simbol, dipotong pas
  public/sicapsi/mark-tex.png  warna simbol yang dilebarkan ke luar tepi (tekstur 3D tanpa pinggiran)
  public/sicapsi/l{0..6}.png   huruf S-i-c-a-p-s-i satu per satu
  public/sicapsi/logo-white.png
  src/sicapsi.json             16 irisan simbol (1 irisan = 1 minggu), kontur lubang, posisi huruf
Semua koordinat memakai piksel logo asli relatif ke pojok kiri-atas simbol.
Butuh: opencv-python-headless numpy pillow shapely
"""
import json, math, pathlib
import cv2, numpy as np
from PIL import Image
from shapely.geometry import Polygon, MultiPolygon

ROOT = pathlib.Path(__file__).resolve().parent.parent
SRC = ROOT.parent / "capstone-app/resources/brand"
OUT = ROOT / "public/sicapsi"
OUT.mkdir(parents=True, exist_ok=True)

logo = np.array(Image.open(SRC / "sicapsi-logo.png").convert("RGBA"))
A = (logo[..., 3] > 127).astype(np.uint8)
n, lab, st, _ = cv2.connectedComponentsWithStats(A)
parts = sorted([(i, *st[i][:5]) for i in range(1, n) if st[i][4] > 400], key=lambda p: p[1])
mark = max(parts, key=lambda p: p[5] if p[1] < 1400 else 0)
_, mx, my, mw, mh, _ = mark
M = 6
mx, my, mw, mh = mx - M, my - M, mw + 2 * M, mh + 2 * M
crop = logo[my:my + mh, mx:mx + mw].copy()
Image.fromarray(crop).save(OUT / "mark.png")

# huruf: gabungkan komponen yang tumpang-tindih secara horizontal (titik i + batang i)
groups = []
for i, x, y, w, h, a in [p for p in parts if p[0] != mark[0]]:
    for g in groups:
        if x < g[2] and x + w > g[0]:
            g[0], g[1], g[2], g[3] = min(g[0], x), min(g[1], y), max(g[2], x + w), max(g[3], y + h)
            break
    else:
        groups.append([x, y, x + w, y + h])
letters = []
for k, (x0, y0, x1, y1) in enumerate(groups):
    x0, y0, x1, y1 = [int(v) for v in (x0 - 4, y0 - 4, x1 + 4, y1 + 4)]
    x1 = min(x1, logo.shape[1])
    Image.fromarray(logo[y0:y1, x0:x1]).save(OUT / f"l{k}.png")
    letters.append(dict(x=x0 - mx, y=y0 - my, w=x1 - x0, h=y1 - y0))

# tekstur tanpa alfa: isi luar bentuk dengan warna tepi terdekat
solid = crop[..., 3] > 250
_, idx = cv2.distanceTransformWithLabels((~solid).astype(np.uint8), cv2.DIST_L2, 5, labelType=cv2.DIST_LABEL_PIXEL)
lut = np.zeros((idx.max() + 1, 3), np.uint8); lut[idx[solid]] = crop[..., :3][solid]
Image.fromarray(lut[idx]).save(OUT / "mark-tex.png")

# kontur simbol → 16 irisan
up = cv2.GaussianBlur(crop[..., 3], (0, 0), 1.0)
cs, _ = cv2.findContours((up > 127).astype(np.uint8), cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_NONE)
c = max(cs, key=cv2.contourArea)[:, 0, :].astype(np.float32)
pad = 9; ext = np.vstack([c[-pad:], c, c[:pad]])
ker = np.exp(-np.linspace(-2, 2, 2 * pad + 1) ** 2); ker /= ker.sum()
sm = np.stack([np.convolve(ext[:, i], ker, "valid") for i in (0, 1)], 1)
ring = Polygon(sm + 0.5).simplify(0.35).buffer(0)
(cx, cy), (d1, d2), ang = cv2.fitEllipse(np.array(cv2.convexHull(c.astype(np.int32))))
th = math.radians(ang); R = 3000
def ray(phi):  # sudut di ruang elips yang "dibulatkan" → arah di gambar
    u, v = d1 / 2 * math.cos(phi), d2 / 2 * math.sin(phi)
    x, y = u * math.cos(th) - v * math.sin(th), u * math.sin(th) + v * math.cos(th)
    l = math.hypot(x, y); return cx + x / l * R, cy + y / l * R
def phi_of(dx, dy):
    u, v = dx * math.cos(th) + dy * math.sin(th), -dx * math.sin(th) + dy * math.cos(th)
    return math.atan2(v / (d2 / 2), u / (d1 / 2))
p0 = phi_of(1, 1)  # celah cincin di kanan-bawah
def sweep(sign):
    out = []
    for k in range(16):
        a, b = p0 + sign * 2 * math.pi * k / 16, p0 + sign * 2 * math.pi * (k + 1) / 16
        w = Polygon([(cx, cy), ray(a), ray((a + b) / 2), ray(b)]).buffer(0)
        g = ring.intersection(w)
        gs = [q for q in (g.geoms if isinstance(g, MultiPolygon) or hasattr(g, "geoms") else [g]) if isinstance(q, Polygon) and q.area > 30]
        out.append([[[round(x, 1), round(y, 1)] for x, y in q.exterior.coords[:-1]] for q in gs])
    return out
S = sweep(1)
if np.mean([p[0] for q in S[1] for p in q]) < cx: pass
# urutan: dari ujung bawah celah, menyapu kiri → atas → ujung kanan (searah jarum jam)
if np.mean([p[1] for q in S[1] for p in q]) < cy: S = sweep(-1)

# lubang: selubung cembung dikurangi simbol, ambil bagian yang memuat pusat; celah ditutup garis lurus
open_ = ring.convex_hull.difference(ring.buffer(26).buffer(-26))
hole = max((g for g in getattr(open_, "geoms", [open_])), key=lambda g: g.area)
far = hole.representative_point() if not hasattr(hole, "centroid") else hole.centroid
q = cv2.distanceTransform((cv2.fillPoly(np.zeros((mh, mw), np.uint8), [np.array(hole.exterior.coords, np.int32)], 1)), cv2.DIST_L2, 5)
hy, hx = np.unravel_index(np.argmax(q), q.shape)
data = dict(mark=dict(w=mw, h=mh), logo=dict(w=letters[-1]["x"] + letters[-1]["w"], h=mh), letters=letters, slices=S,
            hole=[[round(x, 1), round(y, 1)] for x, y in hole.simplify(0.8).exterior.coords[:-1]],
            holeC=dict(x=int(hx), y=int(hy), r=float(round(q.max(), 1))), center=dict(x=round(cx, 1), y=round(cy, 1)))
(ROOT / "src/sicapsi.json").write_text(json.dumps(data, default=lambda v: v.item()))
w = Image.open(SRC / "sicapsi-logo-white.png"); w.crop(w.getbbox()).resize([v // 3 for v in w.crop(w.getbbox()).size], Image.LANCZOS).save(OUT / "logo-white.png")
print({k: data[k] for k in ("mark", "logo", "holeC", "center")}, len(letters), [len(s) for s in S], [round(sum(Polygon(q).area for q in s)) for s in S], round(ring.area))
