"""Potong satu rekaman VO utuh menjadi 9 baris dan paskan ke adegan.

python3 scripts/cut_vo.py rekaman.mp3 public/audio/vo "0-3.1,3.4-8.05,..."   (detik awal-akhir tiap baris, urut src/vo.json)
Baris yang lebih panjang dari jatahnya dipadatkan dulu di jeda, baru dipercepat (maks. 1,12x) tanpa mengubah nada.
"""
import json, pathlib, subprocess, sys, tempfile, wave
import numpy as np

ROOT = pathlib.Path(__file__).resolve().parent.parent
SR = 48000
src, out, spans = sys.argv[1], pathlib.Path(sys.argv[2]), [tuple(map(float, s.split("-"))) for s in sys.argv[3].split(",")]
lines = json.loads((ROOT / "src/vo.json").read_text())["lines"]
assert len(spans) == len(lines)
out.mkdir(parents=True, exist_ok=True)

def decode(p, *af):
    r = subprocess.run(["ffmpeg", "-v", "error", "-i", str(p), *af, "-ac", "1", "-ar", str(SR), "-f", "f32le", "-"], capture_output=True, check=True).stdout
    return np.frombuffer(r, "<f4").astype(np.float64)
def save(p, x):
    with wave.open(str(p), "wb") as w:
        w.setnchannels(1); w.setsampwidth(2); w.setframerate(SR); w.writeframes((np.clip(x, -1, 1) * 32767).astype("<i2").tobytes())
def fade(x, n=480):
    x = x.copy(); r = np.linspace(0, 1, n); x[:n] *= r; x[-n:] *= r[::-1]; return x
def quiet(x):
    e = np.sqrt(np.convolve(x ** 2, np.ones(960) / 960, "same")); return e < 0.012
def trim(x, pad=1400):
    k = np.where(~quiet(x))[0]; return x[max(0, k[0] - pad):k[-1] + pad]
def tighten(x, keep):  # jeda dalam kalimat dipendekkan ke `keep` detik
    q = quiet(x); parts, i, k = [], 0, int(keep * SR)
    while i < len(x):
        j = i
        while j < len(x) and q[j] == q[i]: j += 1
        if q[i] and j - i > k and i and j < len(x): parts += [x[i:i + k // 2], x[j - k // 2:j]]
        else: parts.append(x[i:j])
        i = j
    y = parts[0]
    for p in parts[1:]: y = np.concatenate([y, p])
    return y

full = decode(src, "-af", "highpass=f=75")
full *= 0.8 / np.abs(full).max()
for l, (a, b) in zip(lines, spans):
    x = trim(full[int(a * SR):int(b * SR)]); room = l["max"] / 30; d0 = len(x) / SR
    for keep in (0.24, 0.17, 0.12):
        if len(x) / SR > room: x = tighten(x, keep)
    k = min(1.12, len(x) / SR / room)
    if k > 1.005:
        with tempfile.NamedTemporaryFile(suffix=".wav") as t: save(t.name, x); x = decode(t.name, "-af", f"atempo={k:.4f}")
    save(out / f"{l['id']}.wav", fade(x))
    print(f"{l['id']:14s} asli {d0:.2f}s -> {len(x)/SR:.2f}s  jatah {room:.2f}s  {'x%.2f' % max(1, k)} {'LEBIH' if len(x)/SR > room + .03 else ''}")
