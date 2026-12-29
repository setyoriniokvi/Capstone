import { ThreeCanvas } from "@remotion/three";
import React, { useEffect, useMemo, useState } from "react";
import { Easing, Img, cancelRender, continueRender, delayRender, interpolate, staticFile, useCurrentFrame } from "remotion";
import * as THREE from "three";
import geo from "./sicapsi.json";
import { C, EASE_IO, FONT } from "./theme";
import { Bg, Burst, Cursor, Giant, clamp01, lerp, pop, ramp } from "./kit";

/**
 * Pembuka & penutup Sicapsi.
 *
 * Satu ide: 16 minggu = 16 irisan yang menyatu menjadi simbol Sicapsi. Kamera masuk lewat lubang
 * cincin ke cerita, dan di akhir keluar lagi lewat lubang yang sama. Bentuk logo tidak pernah
 * didistorsi — hanya digeser, diputar di ruang 3D, dan diskalakan seragam.
 * Satu ketukan musik = 15 frame; EVENT di bawah adalah satu-satunya tempat waktu ditulis.
 */
const PAPER = "#F3F6F1";
const INK = "#10261B";

const IN = { firstLand: 6, landStep: 1.6, fused: 30, flat: 38, moveEnd: 48, word: 44, tagline: 52, zoom: 71, end: 90 };
const OUT = { title: 3, zoom: 59, zoomEnd: 82, word: 76, pill: 86, type: 91, cursor: 100, click: 120 };

type P = { x: number; y: number; s: number };
const { mark, holeC, center, letters, slices } = geo;

/* -------------------------------------------------------- simbol 3D (16 irisan) */

const DEPTH = 96;
const FOV = 26;
const CAM_Z = 540 / Math.tan(((FOV / 2) * Math.PI) / 180);

// Dinding samping memakai warna tepi logo yang sama (UV dari x,y), jadi ketebalannya ikut bergradasi.
const uv = (v: number[], i: number) => new THREE.Vector2(v[i * 3] / mark.w, 1 + v[i * 3 + 1] / mark.h);
const UVGen = {
  generateTopUV: (_g: unknown, v: number[], a: number, b: number, c: number) => [uv(v, a), uv(v, b), uv(v, c)],
  generateSideWallUV: (_g: unknown, v: number[], a: number, b: number, c: number, d: number) => [uv(v, a), uv(v, b), uv(v, c), uv(v, d)],
};

const PIECES = slices.map((polys) => {
  const pts = polys.flat();
  const mx = pts.reduce((t, p) => t + p[0], 0) / pts.length;
  const my = pts.reduce((t, p) => t + p[1], 0) / pts.length;
  return { polys, mx, my };
});

const useMarkTexture = () => {
  const [tex, setTex] = useState<THREE.Texture | null>(null);
  const [h] = useState(() => delayRender("Memuat tekstur simbol"));
  useEffect(() => {
    new THREE.TextureLoader()
      .loadAsync(staticFile("sicapsi/mark-tex.png"))
      .then((t) => {
        t.colorSpace = THREE.SRGBColorSpace;
        t.anisotropy = 8;
        setTex(t);
      })
      .catch(cancelRender);
  }, []);
  // lepas penahan hanya setelah kanvas dengan tekstur benar-benar terpasang
  useEffect(() => {
    if (tex) continueRender(h);
  }, [tex, h]);
  return tex;
};

const Mark3D: React.FC<{ f: number; at: P; tex: THREE.Texture }> = ({ f, at, tex }) => {
  const geos = useMemo(
    () =>
      PIECES.map(({ polys, mx, my }) => {
        const shapes = polys.map((q) => new THREE.Shape(q.map(([x, y]) => new THREE.Vector2(x, -y))));
        const g = new THREE.ExtrudeGeometry(shapes, { depth: DEPTH, bevelEnabled: false, UVGenerator: UVGen as unknown as THREE.UVGenerator });
        g.translate(-mx, my, -DEPTH);
        return g;
      }),
    [],
  );
  const turn = 1 - ramp(f, 0, IN.flat - 1, Easing.bezier(0.5, 0, 0.2, 1));
  const rx = -0.62 * turn;
  const ry = 0.95 * turn;
  // hentakan kecil saat irisan ke-16 mengunci
  const hit = Math.sin(clamp01((f - IN.fused) / 8) * Math.PI) * 0.035;
  return (
    <>
      <ambientLight intensity={1.5} />
      <directionalLight position={[-600, 900, 1400]} intensity={2.4} />
      <group position={[at.x + center.x * at.s - 960, 540 - (at.y + center.y * at.s), 0]} scale={at.s * (1 + hit)} rotation={[rx, ry, 0]}>
        {PIECES.map(({ mx, my }, i) => {
          const land = IN.firstLand + i * IN.landStep;
          const p = ramp(f, land - 30, land, Easing.bezier(0.3, 0, 0.12, 1));
          const q = 1 - p;
          const dx = mx - center.x;
          const dy = center.y - my;
          const d = Math.hypot(dx, dy) || 1;
          // tiap irisan punya arah, kedalaman, dan putaran sendiri; lintasannya melengkung
          const far = 900 + ((i * 317) % 500);
          const swirl = Math.sin(p * Math.PI) * 160 * (i % 2 ? 1 : -1);
          const lit = 0.8 + 0.2 * Math.cos(rx + q * 1.1) * Math.cos(ry);
          return (
            <mesh
              key={i}
              geometry={geos[i]}
              position={[dx + (dx / d) * far * q - (dy / d) * swirl, dy + (dy / d) * far * q + (dx / d) * swirl, q * (i % 3 === 0 ? 1500 : -1300 + ((i * 271) % 700))]}
              rotation={[q * (1.2 + (i % 4) * 0.5), q * (i % 2 ? 2.2 : -1.8), q * (((i * 5) % 7) - 3) * 0.4]}
            >
              <meshBasicMaterial attach="material-0" map={tex} color={new THREE.Color(lit, lit, lit)} />
              <meshLambertMaterial attach="material-1" map={tex} color="#8fa39a" />
            </mesh>
          );
        })}
      </group>
    </>
  );
};

/* ------------------------------------------------------------ logo datar */

const MarkFlat: React.FC<{ at: P }> = ({ at }) => (
  <Img src={staticFile("sicapsi/mark.png")} style={{ position: "absolute", left: at.x, top: at.y, width: mark.w * at.s, height: mark.h * at.s, maxWidth: "none" }} />
);

/** Huruf logo resmi, naik satu per satu dari balik garis dasarnya. */
const Wordmark: React.FC<{ f: number; at: P; start: number }> = ({ f, at, start }) => (
  <>
    {letters.map((l, i) => {
      const p = ramp(f, start + i * 1.2, start + i * 1.2 + 13);
      if (p <= 0) return null;
      return (
        <div key={i} style={{ position: "absolute", left: at.x + l.x * at.s, top: at.y + l.y * at.s, width: l.w * at.s, height: l.h * at.s, overflow: "hidden" }}>
          <Img src={staticFile(`sicapsi/l${i}.png`)} style={{ position: "absolute", left: 0, top: 0, width: "100%", height: "100%", transform: `translateY(${(1 - p) * 104}%)` }} />
        </div>
      );
    })}
  </>
);

/** Kamera yang mendorong tepat ke lubang cincin: skala z mengelilingi pusat lubang, sambil membawanya ke tengah layar. */
const throughHole = (at: P, z: number, c: number) => {
  const hx = at.x + holeC.x * at.s;
  const hy = at.y + holeC.y * at.s;
  return { transformOrigin: `${hx}px ${hy}px`, transform: `translate(${(960 - hx) * c}px, ${(540 - hy) * c}px) scale(${z})` } as React.CSSProperties;
};

/* ============================================================== S1 pembuka */

const BIG: P = { x: 960 - center.x * 0.86, y: 520 - center.y * 0.86, s: 0.86 };
const LOCK: P = { x: 372, y: 316, s: 0.343 };

export const S1: React.FC = () => {
  const f = useCurrentFrame();
  const tex = useMarkTexture();
  const mv = ramp(f, IN.flat - 3, IN.moveEnd, EASE_IO);
  const at: P = { x: lerp(BIG.x, LOCK.x, mv), y: lerp(BIG.y, LOCK.y, mv), s: lerp(BIG.s, LOCK.s, mv) };
  const landed = Math.min(16, Math.max(0, Math.floor((f - IN.firstLand) / IN.landStep) + 1));

  // angka 16 berpindah dari dalam cincin menjadi kata pertama tagline
  const tx = LOCK.x + letters[0].x * LOCK.s;
  const ty = LOCK.y + 306;
  const carry = ramp(f, IN.flat - 3, IN.tagline, EASE_IO);
  const numS = lerp(1, 56 / 210, ramp(carry, 0, 0.42, (t) => t));
  // titik tengah angka: dari pusat lubang, keluar lewat celah cincin, lalu ke tempatnya di tagline
  const q0 = { x: at.x + holeC.x * at.s, y: at.y + holeC.y * at.s };
  const q1 = { x: at.x + 690 * at.s, y: at.y + 690 * at.s };
  const q2 = { x: tx + (252 * 56) / 210 / 2, y: ty + 28 };
  const along = (a: number, b: number, c: number) => (1 - carry) * (1 - carry) * a + 2 * (1 - carry) * carry * b + carry * carry * c;
  const numX = along(q0.x, q1.x, q2.x) - 126 * numS;
  const numY = along(q0.y, q1.y, q2.y) - 105 * numS;

  const back = 1 - 0.035 * Math.sin(clamp01((f - IN.zoom + 4) / 8) * Math.PI);
  const zt = clamp01((f - IN.zoom) / (IN.end - 1 - IN.zoom));
  const z = back * Math.exp(Math.log(30) * Math.pow(zt, 1.7));
  const cam = throughHole(LOCK, z, ramp(f, IN.zoom, IN.end - 6, EASE_IO));

  return (
    <div style={{ position: "absolute", inset: 0, overflow: "hidden", fontFamily: FONT }}>
      <Bg color={PAPER} glow="#DDEBE2" gx={1500} gy={260} />
      {/* angka latar adegan Admin sudah menunggu di balik lubang */}
      <div style={{ position: "absolute", inset: 0, opacity: ramp(f, IN.zoom + 5, IN.end - 3, (t) => t) }}>
        <Giant f={0} text="01" x={1080} y={560} color="rgba(0,132,61,0.07)" size={700} />
      </div>

      <div style={{ position: "absolute", inset: 0, ...(f >= IN.zoom - 4 ? cam : {}) }}>
        {f < IN.flat ? (
          <div style={{ position: "absolute", inset: 0, filter: `drop-shadow(0 ${38 * (1 - f / IN.flat)}px 34px rgba(0,70,35,${0.26 * (1 - f / IN.flat)}))` }}>
            {tex && <ThreeCanvas width={1920} height={1080} flat camera={{ fov: FOV, position: [0, 0, CAM_Z], near: 50, far: 9000 }} gl={{ antialias: true, alpha: true }}>
              <Mark3D f={f} at={at} tex={tex} />
            </ThreeCanvas>}
          </div>
        ) : (
          <MarkFlat at={at} />
        )}
        <Wordmark f={f} at={LOCK} start={IN.word} />

        <div style={{ position: "absolute", left: numX, top: numY, transform: `scale(${numS})`, transformOrigin: "0 0", fontSize: 210, lineHeight: 1, fontWeight: 700, letterSpacing: "-0.04em", color: INK, fontVariantNumeric: "tabular-nums", opacity: ramp(f, 3, 7, (t) => t) }}>
          {String(Math.max(1, landed)).padStart(2, "0")}
        </div>
        <div style={{ position: "absolute", left: tx + 84, top: ty, display: "flex", gap: 14, fontSize: 56, lineHeight: 1, fontWeight: 700, letterSpacing: "-0.03em" }}>
          {[
            ["minggu.", INK],
            ["Satu", C.brand],
            ["alur.", C.brand],
          ].map(([t, color], i) => {
            const p = ramp(f, IN.tagline - 5 + i * 3, IN.tagline + 8 + i * 3);
            return (
              <span key={t} style={{ display: "inline-block", overflow: "hidden", paddingBottom: 14, marginBottom: -14 }}>
                <span style={{ display: "inline-block", color, transform: `translateY(${(1 - p) * 130}%)` }}>{t}</span>
              </span>
            );
          })}
        </div>
      </div>
    </div>
  );
};

/* =============================================================== S8 kredit */

const TEAM = [
  { name: "Rizki", img: "team/rizky_cut.png", w: 771, h: 1188, cx: 548, top: 496, hh: 584, disc: C.brand, dd: 350, dy: 100, at: 8, rot: -3 },
  { name: "Via", img: "team/via_cut.png", w: 798, h: 1264, cx: 960, top: 436, hh: 650, disc: C.accent, dd: 400, dy: 135, at: 3, rot: 0 },
  { name: "Jay", img: "team/jay_cut.png", w: 1135, h: 1801, cx: 1372, top: 500, hh: 590, disc: "#CFF3E2", dd: 360, dy: 122, at: 13, rot: 3 },
];

const Credits: React.FC<{ f: number }> = ({ f }) => {
  const top = ramp(f, 1, 14);
  const sway = (ph: number) => Math.sin(f / 18 + ph) * 6;
  return (
    <div style={{ position: "absolute", inset: 0, textAlign: "center" }}>
      <Bg color={C.stage} glow={C.stageLift} gx={960} gy={620} />
      <div style={{ position: "absolute", left: 0, right: 0, top: 330, opacity: ramp(f, 0, 20) * 0.9, transform: `translateX(${f * -0.35}px)`, fontSize: 300, lineHeight: 0.92, fontWeight: 800, letterSpacing: "-0.05em", color: "transparent", WebkitTextStroke: "2px rgba(255,255,255,0.16)", whiteSpace: "nowrap" }}>
        <div>DU BIST</div>
        <div style={{ transform: "translateX(120px)" }}>GUT GENUG</div>
      </div>

      <div style={{ position: "absolute", left: 0, right: 0, top: 58, display: "flex", justifyContent: "center", alignItems: "center", opacity: top, transform: `translateY(${(1 - top) * -24}px)` }}>
        <Img src={staticFile("sicapsi/logo-white.png")} style={{ height: 92 }} />
      </div>

      <div style={{ position: "absolute", top: 204, width: "100%", fontSize: 32, fontWeight: 500, color: C.softWhite, opacity: ramp(f, OUT.title, OUT.title + 12) }}>Dibuat oleh</div>
      <div style={{ position: "absolute", top: 252, width: "100%", fontSize: 108, fontWeight: 800, letterSpacing: "-0.04em", color: C.white, lineHeight: 1.05 }}>
        {"Du Bist Gut Genug".split("").map((ch, i) => {
          const p = ramp(f, OUT.title + i * 0.8, OUT.title + i * 0.8 + 13);
          return (
            <span key={i} style={{ display: "inline-block", whiteSpace: "pre", transform: `translateY(${(1 - p) * 70}px)`, opacity: clamp01(p * 2) }}>
              {ch}
            </span>
          );
        })}
      </div>

      {TEAM.map((p, i) => {
        const dIn = pop(f, p.at - 3, 15);
        const fIn = pop(f, p.at, 19);
        const nIn = pop(f, p.at + 12, 13);
        const w = (p.hh * p.w) / p.h;
        const bob = sway(i * 2);
        return (
          <React.Fragment key={p.name}>
            <div style={{ position: "absolute", left: p.cx - p.dd / 2, top: p.top + p.dy - p.dd / 2 + bob * 0.5, width: p.dd, height: p.dd, borderRadius: "50%", background: p.disc, transform: `scale(${dIn})`, boxShadow: "0 30px 80px rgba(0,0,0,0.35)", opacity: clamp01(dIn * 2) }} />
            <Img
              src={staticFile(p.img)}
              style={{ position: "absolute", left: p.cx - w / 2, top: p.top, width: w, height: p.hh, transform: `translateY(${(1 - clamp01(fIn)) * 700 + bob}px) rotate(${p.rot * (1 - clamp01(fIn) * 0.5)}deg) scale(${0.9 + 0.1 * fIn})`, transformOrigin: "50% 100%", opacity: clamp01(fIn * 3), filter: "drop-shadow(0 20px 36px rgba(0,0,0,0.45))" }}
            />
            <div style={{ position: "absolute", left: p.cx - 110, top: 958, width: 220, transform: `translateY(${(1 - clamp01(nIn)) * 60}px) scale(${nIn})`, opacity: clamp01(nIn * 2) }}>
              <span style={{ display: "inline-block", padding: "10px 30px", borderRadius: 999, background: C.white, color: C.ink, fontSize: 36, fontWeight: 800, letterSpacing: "-0.01em", boxShadow: "0 14px 34px rgba(0,0,0,0.35)" }}>{p.name}</span>
            </div>
          </React.Fragment>
        );
      })}
    </div>
  );
};

/* ================================================================= S8 CTA */

const URL = "sicapsi.com";
const END: P = { x: 960 - (geo.logo.w * 0.3) / 2, y: 176, s: 0.3 };
const PILL = { x: 480, y: 566, w: 960, h: 148 };
const BTN = { w: 262, h: 108, m: 20 };
const CLICK = { x: PILL.x + PILL.w - BTN.m - BTN.w / 2, y: PILL.y + PILL.h / 2 };
const HOLE = "M-60000,-60000H60000V60000H-60000Z M" + geo.hole.map(([x, y]) => `${x},${y}`).join("L") + "Z";

const Cta: React.FC<{ f: number }> = ({ f }) => {
  const inP = ramp(f, OUT.pill, OUT.pill + 14);
  const typed = URL.slice(0, Math.max(0, Math.floor((f - OUT.type) * 0.75)));
  const caret = f < OUT.click && Math.floor(f / 8) % 2 === 0;
  const press = interpolate(f, [OUT.click - 2, OUT.click, OUT.click + 5], [0, 1, 0], { extrapolateLeft: "clamp", extrapolateRight: "clamp" });
  const flood = ramp(f, OUT.click + 1, OUT.click + 13, EASE_IO);
  const foot = ramp(f, OUT.pill + 6, OUT.pill + 20);
  if (inP <= 0) return null;
  const pw = lerp(PILL.h, PILL.w, inP); // bilah melebar dari tengah
  const url: React.CSSProperties = { fontSize: 78, fontWeight: 700, letterSpacing: "-0.035em", lineHeight: 1 };
  return (
    <>
      <div style={{ position: "absolute", left: PILL.x + (PILL.w - pw) / 2, top: PILL.y, width: pw, height: PILL.h, borderRadius: PILL.h / 2, background: C.white, opacity: clamp01(inP * 6), border: `3px solid ${C.brand}`, boxSizing: "border-box", overflow: "hidden", transform: `scale(${1 - press * 0.018})` }}>
        <div style={{ position: "absolute", left: 56, top: 0, height: "100%", display: "flex", alignItems: "center", color: INK, ...url }}>
          {typed}
          <span style={{ width: 5, height: 74, marginLeft: 6, background: C.brand, opacity: caret ? 1 : 0 }} />
        </div>
        <div style={{ position: "absolute", right: BTN.m - 3, top: BTN.m - 3, width: BTN.w, height: BTN.h, borderRadius: BTN.h / 2, background: press > 0 ? C.deep : C.brand, color: C.white, display: "flex", alignItems: "center", justifyContent: "center", opacity: ramp(inP, 0.55, 0.9, (t) => t), fontSize: 40, fontWeight: 700, letterSpacing: "-0.015em" }}>Kunjungi</div>
        {/* klik: hijau tombol memenuhi seluruh bilah, alamatnya tinggal sendiri */}
        <div style={{ position: "absolute", inset: -3, background: C.brand, clipPath: `circle(${flood * 960}px at ${CLICK.x - PILL.x}px ${PILL.h / 2}px)`, display: "flex", alignItems: "center", justifyContent: "center", gap: 28, color: C.white, ...url }}>
          {URL}
          <svg width={62} height={62} viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth={2.6} strokeLinecap="round" strokeLinejoin="round" style={{ transform: `translateX(${(1 - ramp(f, OUT.click + 5, OUT.click + 18)) * -46}px)`, opacity: ramp(f, OUT.click + 5, OUT.click + 10, (t) => t) }}>
            <path d="M4 12h15M13 5.5 19.5 12 13 18.5" />
          </svg>
        </div>
      </div>
      <Burst f={f} at={OUT.click} x={CLICK.x} y={CLICK.y} color={C.brand} max={240} />
      <Cursor f={f} way={[{ f: OUT.cursor, x: 1640, y: 960 }, { f: OUT.click - 3, x: CLICK.x + 20, y: CLICK.y + 12 }, { f: OUT.click + 8, x: CLICK.x + 20, y: CLICK.y + 12 }, { f: OUT.click + 22, x: CLICK.x + 190, y: CLICK.y + 150 }]} pressAt={OUT.click} opacity={1 - ramp(f, OUT.click + 14, OUT.click + 22, (t) => t)} />

      <div style={{ position: "absolute", left: 0, right: 0, top: 846, display: "flex", justifyContent: "center", alignItems: "center", gap: 44, opacity: foot, transform: `translateY(${(1 - foot) * 18}px)` }}>
        <Img src={staticFile("brand/telu-horizontal.png")} style={{ height: 70 }} />
        <Img src={staticFile("brand/fri-horizontal.png")} style={{ height: 70 }} />
      </div>
    </>
  );
};

export const S8: React.FC = () => {
  const f = useCurrentFrame();
  const zt = clamp01((f - OUT.zoom) / (OUT.zoomEnd - OUT.zoom));
  const e = Easing.bezier(0.45, 0.05, 0.15, 1)(zt);
  const z = Math.exp(Math.log(24) * (1 - e));
  const cam = throughHole(END, z, 1 - e);
  const hx = END.x + holeC.x * END.s;
  const hy = END.y + holeC.y * END.s;
  // kredit diam sampai lubang lebih kecil dari layar, lalu mengecil bersamanya (tepinya tidak pernah terlihat)
  const cs = Math.min(z * 0.25, (1084 - (540 + (hy - 540) * e)) / 540);
  return (
    <div style={{ position: "absolute", inset: 0, overflow: "hidden", fontFamily: FONT, background: PAPER }}>
      {zt < 1 && (
        <div style={{ position: "absolute", inset: 0, transform: `translate(${(hx - 960) * e}px, ${(hy - 540) * e}px) scale(${cs})` }}>
          <Credits f={f} />
        </div>
      )}
      <div style={{ position: "absolute", inset: 0, background: PAPER, opacity: ramp(f, OUT.zoom + 9, OUT.zoom + 17, (t) => t) }} />
      {f >= OUT.zoom && (
        <div style={{ position: "absolute", inset: 0, ...cam }}>
          <svg width={1920} height={1080} style={{ position: "absolute", inset: 0, overflow: "visible" }}>
            <path d={HOLE} fillRule="evenodd" fill={PAPER} transform={`translate(${END.x} ${END.y}) scale(${END.s})`} />
          </svg>
          <MarkFlat at={END} />
        </div>
      )}
      <Wordmark f={f} at={END} start={OUT.word} />
      <Cta f={f} />
    </div>
  );
};

