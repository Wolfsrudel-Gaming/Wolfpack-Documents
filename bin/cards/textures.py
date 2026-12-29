"""Erzeugt alle Bildflächen der Ausweiskarten (public/assets/img/card): Linienstich-Hintergründe, Hologrammfolien,
Kunststoff- und Einbandoberfläche; dazu die Höhenfelder für Marke, Leder und Chip, die render3d.py mit Blender rendert.
Alles rechnerisch gezeichnet, kein Fremdmaterial.
Aufruf: python3 bin/cards/textures.py [namensteil]   (braucht numpy, scipy, pillow)"""
import math, os, sys
from multiprocessing import Pool
import numpy as np
from PIL import Image, ImageDraw
from scipy.ndimage import distance_transform_edt as edt, gaussian_filter as blur, zoom
from scipy.spatial import cKDTree

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'public', 'assets', 'img', 'card')
TAU = 2 * math.pi


def hexc(h):
    return np.array([int(h[i:i + 2], 16) for i in (1, 3, 5)], float) / 255


def ss(a, b, x):
    t = np.clip((x - a) / (b - a), 0, 1)
    return t * t * (3 - 2 * t)


def grid(w, h, px):
    x = (np.arange(int(round(w * px))) + .5) / px
    y = (np.arange(int(round(h * px))) + .5) / px
    return np.meshgrid(x, y)


def noise(shape, cell, seed, octaves=4, ax=1.0):
    """Weiches Rauschen −1…1; cell = Zellgröße in Pixeln, ax streckt in x."""
    rng = np.random.default_rng(seed)
    out, amp, tot = np.zeros(shape), 1.0, 0.0
    for _ in range(octaves):
        cy, cx = max(1.5, cell), max(1.5, cell * ax)
        g = rng.uniform(-1, 1, (int(shape[0] / cy) + 4, int(shape[1] / cx) + 4))
        z = zoom(g, (cy, cx), order=3)[:shape[0], :shape[1]] if cell > 2 else rng.uniform(-1, 1, shape)
        out += amp * z
        tot += amp
        amp *= .5
        cell /= 2
    return out / tot


def lines(phi, width, px):
    """Linien an den ganzzahligen Stellen von phi, Breite in mm (Zahl oder Feld), kantengeglättet."""
    gy, gx = np.gradient(phi)
    g = np.maximum(np.hypot(gx, gy), 1e-6)
    d = np.abs((phi + .5) % 1 - .5) / g
    return np.clip(width * px / 2 - d + .5, 0, 1) * np.clip(1.3 - g * 1.6, 0, 1)


def down(a, f):
    h, w = a.shape[0] // f * f, a.shape[1] // f * f
    return a[:h, :w].reshape(h // f, f, w // f, f, -1).mean((1, 3))


def save(name, rgb, alpha=None, q=80, aq=60, width=0):
    """WebP schreiben. aq: Güte der Deckkraft (Rauschen darin kostet viel Platz), width: auf diese Breite verkleinern."""
    a = np.clip(rgb, 0, 1)
    if alpha is not None:
        a = np.dstack([a, np.clip(alpha, 0, 1)])
    p = os.path.join(OUT, name + '.webp')
    im = Image.fromarray((a * 255 + .5).astype('uint8'))
    if width:
        im = im.resize((width, round(im.height * width / im.width)), Image.LANCZOS)
    im.save(p, quality=q, method=6, alpha_quality=aq)
    print(f'{name:18s} {im.width}×{im.height}  {os.path.getsize(p) // 1024} KB', flush=True)


def mix(bg, col, a):
    return bg * (1 - a[..., None]) + col * a[..., None]


def polymask(shape, px, polys, ox=0, oy=0):
    im = Image.new('L', (shape[1], shape[0]), 0)
    d = ImageDraw.Draw(im)
    for p in polys:
        d.polygon([((x + ox) * px, (y + oy) * px) for x, y in p], fill=255)
    return np.asarray(im, float) / 255


def rosette(X, Y, cx, cy, r, n, k, amp, px, w=.045, twist=0.0):
    """Klassische Guillochen-Rosette: zwei gegenläufig gewellte Ringscharen."""
    dx, dy = X - cx, Y - cy
    R, T = np.hypot(dx, dy), np.arctan2(dy, dx)
    out = np.zeros_like(R)
    for s in (1, -1):
        phi = (R / r + amp * np.sin(k * T + s * twist * R) * np.sin(np.clip(R / r, 0, 1) * math.pi) * s) * n
        out = np.maximum(out, lines(phi, w, px))
    return out * (R < r) * ss(0, .06, R / r)


def lattice(X, Y, w, h, px, seed, n=58, lw=.036):
    """Zwei sich kreuzende, wandernde Wellenscharen (Sicherheitsuntergrund)."""
    rng = np.random.default_rng(seed)
    out = []
    for s in (0, 1):
        p = rng.uniform(0, TAU, 5)
        f = h * (.10 * np.sin(X * TAU / (w * .62) + p[0]) + .05 * np.sin(X * TAU / (w * .27) + p[1] + s)
                 + .022 * np.sin(X * TAU / (w * .11) + p[2]))
        k = 1 + .55 * np.sin(X * TAU / (w * .8) + p[3] + s * 2.2)
        out.append(lines((Y - h / 2 + (1 if s else -1) * f) / h * n / k, lw, px))
    return out


# ---------------------------------------------------------------- Landschaften im Linienstich

def palm(d, x, y, s, px, rng, lean=0.0):
    """Palme: geringelter Stamm und gefiederte Wedel."""
    top = None
    for i in range(60):
        t = i / 59
        cx, cy = x + lean * s * 5 * t * t, y - 17 * s * t
        r = (.42 - .2 * t) * s * (1.12 if i % 3 == 0 else .94)
        d.ellipse([(cx - r) * px, (cy - r * .7) * px, (cx + r) * px, (cy + r * .7) * px], fill=235)
        top = (cx, cy)
    for a in np.linspace(-200, 20, 13) + rng.uniform(-7, 7, 13):
        L, a = s * rng.uniform(5.2, 6.8), math.radians(a)
        pts = [(top[0] + math.cos(a) * L * t, top[1] + math.sin(a) * L * t + 4.2 * s * t * t * (1.05 - .4 * abs(math.sin(a)))) for t in np.linspace(0, 1, 26)]
        d.line([(p * px, q * px) for p, q in pts], fill=240, width=max(1, int(.13 * s * px)))
        for i in range(2, 26):
            (x0, y0), (x1, y1) = pts[i - 1], pts[i]
            ang, l = math.atan2(y1 - y0, x1 - x0), 1.5 * s * math.sin(math.pi * (i / 26) ** .7) + .15
            for sd in (.75, -.75):
                d.line([(x1 * px, y1 * px), ((x1 + math.cos(ang + sd) * l) * px, (y1 + math.sin(ang + sd) * l + .25 * s) * px)], fill=225, width=max(1, int(.055 * s * px)))


def scene(X, Y, w, h, px, seed, motif, base):
    """Tonwerte (0–1) der Landschaft als Linienstich, hinten nach vorn übereinander."""
    rng = np.random.default_rng(seed)
    ink = np.zeros_like(X)
    sun = (w * .66, base - h * .30)
    dx, dy = X - sun[0], Y - sun[1]
    R, T = np.hypot(dx, dy), np.arctan2(dy, dx)
    disc = R < h * .15
    rays = lines(T / TAU * 150, .05 * (1 - np.clip(R / (h * 1.1), 0, .8)), px) * ss(h * .16, h * .19, R) * (.75 - .5 * np.clip(R / (h * 1.2), 0, 1)) * np.where(np.floor(T / TAU * 30) % 2 == 0, 1, .45)
    ink = np.maximum(ink, rays * (Y < base))
    ink = np.where(disc & (Y < base), lines(Y * 2.6, .05 + .12 * np.clip((Y - sun[1] + h * .15) / (h * .3), 0, 1), px) * .9, ink)
    # Wolkenbänder
    cl = noise(X.shape, 7 * px, seed + 5, 4, 3.2) + .35 * np.sin(Y * .7)
    cm = ss(.22, .5, cl) * (Y < base - h * .12) * (R > h * .17)
    ink = np.where(cm > .02, np.maximum(ink * (1 - cm), lines(Y * 3.1 + 1.5 * cl, .035 + .05 * cm, px) * cm * .8), ink)

    def ridge(b, a, rough, sd):
        n1 = np.interp(X[0], np.linspace(0, w, 14), np.random.default_rng(sd).uniform(0, 1, 14))
        n2 = noise((1, X.shape[1]), 0, 0, 1)[0] * 0
        for k, f in ((19, .3), (41, .14), (90, .07), (190, .03)):
            n2 += f * np.interp(X[0], np.linspace(0, w, k), np.random.default_rng(sd + k).uniform(-1, 1, k))
        return b - a * (n1 * .8 + rough * n2 + .2)

    def mountains(b, a, rough, sd, dens, lw, dark, op):
        nonlocal ink
        top = ridge(b, a, rough, sd)[None, :]
        m = (Y > top) & (Y < base + .3)
        dep = (Y - top)
        ht = (1 - np.abs(noise(X.shape, 11 * px, sd + 9, 4, .5))) * 5.2 + noise(X.shape, 2.6 * px, sd + 7, 2, .5) * .35  # Felsgrate, senkrecht gezogen
        gx = np.gradient(blur(ht, px * .22), axis=1) * px
        shade = np.clip(.42 + gx * .55, 0, 1) * (1 - .45 * ss(a * .3, a * 1.4, dep))
        ln = lines((Y * 1.0 + ht * .42 - X * .12) * dens, lw * (.15 + 1.9 * shade * dark), px)
        cross = lines((X * .75 + Y * .55 + ht * .4) * dens, lw * 1.1 * ss(.55, .9, shade), px)
        edge = np.clip(1 - np.abs(dep) / .07, 0, 1)
        ink = np.where(m, np.maximum(np.maximum(ln, cross * .8), edge) * op, np.maximum(ink, edge * op))

    if motif == 'mesa':
        for b, a, sd, op, dens in ((.60, .10, 3, .5, 3.4), (.74, .20, 8, .85, 2.9)):
            r2 = np.random.default_rng(seed + sd)
            top = np.full(X.shape[1], h * b)
            for _ in range(5):
                c, ww, hh = r2.uniform(0, w), r2.uniform(6, 15), h * a * r2.uniform(.6, 1.4)
                top = np.minimum(top, h * b - hh * np.clip((ww - np.abs(X[0] - c)) / 1.6, 0, 1) + np.interp(X[0], np.linspace(0, w, 160), r2.uniform(-.2, .2, 160)))
            m, dep = (Y > top) & (Y < base + .3), Y - top
            st = noise(X.shape, 1.6 * px, seed + sd, 4, .35)
            tone = np.clip(.45 + .5 * np.sin(X * 1.1 + st * 3) * ss(6, 1, dep) + .25 * st, 0, 1)
            ln = np.maximum(lines((X + st * .6) * 2.6, .02 + .15 * tone, px) * ss(9, 5, dep), lines((Y + st * .5) * dens, .03 + .06 * tone, px))
            edge = np.clip(1 - np.abs(dep) / .08, 0, 1)
            ink = np.where(m, np.maximum(ln, edge) * op, np.maximum(ink, edge * op))
    else:
        mountains(h * .62, h * .34, .5, seed + 21, 3.4, .055, .9, .55)
        mountains(h * .74, h * .22, .6, seed + 33, 3.0, .07, 1.15, .9)
    if motif in ('city', 'road'):
        x, i = (w * .02 if motif == 'city' else w * .40), 0
        cty = np.zeros_like(X)
        occ = np.zeros_like(X, bool)
        for layer, (hmin, hmax, op, y0) in enumerate(((7, 17, .55, base), (4, 11, .95, base))):
            x = (0 if motif == 'city' else w * .42) + layer * 1.3
            while x < w * 1.01:
                bw, bh = rng.uniform(2, 4.4), rng.uniform(hmin, hmax) * (h / 54) * (1.35 if rng.random() > .86 else 1) * (.55 + .45 * math.sin(min(1, max(0, (x / w - (.0 if motif == 'city' else .38)) * 1.5)) * math.pi))
                sd = bw * .28
                t = y0 - bh
                f = (X >= x) & (X < x + bw - sd) & (Y > t) & (Y <= y0)
                s2 = (X >= x + bw - sd) & (X < x + bw) & (Y > t + (X - x - bw + sd) * .35) & (Y <= y0)
                style = rng.integers(0, 3)
                win = [lines((Y - t) * 2.5, .11, px), lines((X - x) * 3.2, .11, px), np.maximum(lines((Y - t) * 2.2, .10, px), lines((X - x) * 2.6, .08, px))][style]
                side = lines((X + Y * .2) * 5.4, .10, px)
                edge = np.clip(1 - np.minimum(np.minimum(np.abs(X - x), np.abs(X - x - bw + sd)), np.abs(Y - t)) / .06, 0, 1)
                cty = np.where(f, np.maximum(win * .75, edge) * op, np.where(s2, np.maximum(side, .28) * op, cty))
                occ |= f | s2
                if rng.random() > .7:
                    an = (np.abs(X - x - bw * .36) < .05) & (Y > t - bh * .22) & (Y < t)
                    cty, occ = np.where(an, op, cty), occ | an
                x += bw + rng.uniform(-.2, .5)
        ink = np.where(occ, cty, ink)
    # Vordergrund: Meer, Wüste oder Wiese
    fg = Y > base
    dp = np.clip((Y - base) / (h - base + .01), 0, 1)
    if motif in ('coast', 'city'):
        wv = noise(X.shape, 2.2 * px, seed + 71, 4, 5)
        sea = lines((np.sqrt(dp) * 9 + wv * (.25 + .5 * dp)) * 2, .05 + .06 * dp + .05 * wv, px) * (.55 + .45 * np.clip(wv * 2 + .6, 0, 1))
        glint = np.exp(-((X - sun[0]) / (2 + 9 * dp)) ** 2)
        ink = np.where(fg, sea * (1 - .75 * glint) * .85, ink)
    else:
        gr = noise(X.shape, 4 * px, seed + 72, 4, 3)
        ink = np.where(fg, lines((dp ** .8 * 10 + gr * 1.1), .05 + .07 * np.clip(gr + .4, 0, 1), px) * .75, ink)
    if motif == 'road':
        cx = w * .56 + 13 * np.sin(dp * 3.0) * (1 - dp) - 16 * dp
        hw = .35 + 10 * dp ** 1.35
        rd = fg & (np.abs(X - cx) < hw)
        mark = (np.abs(X - cx) < hw * .035 + .03) & (np.sin(np.log(dp + .04) * 16) > 0)
        ink = np.where(rd, np.where(mark, 0, .16 + .3 * lines((dp ** .6) * 60, .04, px)), ink)
        ink = np.where(fg & (np.abs(np.abs(X - cx) - hw) < .07 + .12 * dp), .95, ink)
    im = Image.new('L', (X.shape[1], X.shape[0]), 0)
    d = ImageDraw.Draw(im)
    if motif == 'coast':  # Leuchtturm auf der Klippe
        lx = w * .155
        d.polygon([(p * px, q * px) for p, q in [(0, base - h * .06), (lx - 4, base - h * .10), (lx + 5, base - h * .085), (lx + 9, base + h * .02), (lx + 13, base + h * .09), (0, base + h * .12)]], fill=120)
        for i in range(7):
            y1, y0 = base - h * .09 - i * h * .045, base - h * .09 - (i + 1) * h * .045
            r1, r0 = 1.9 - i * .13, 1.9 - (i + 1) * .13
            d.polygon([(p * px, q * px) for p, q in [(lx - r1, y1), (lx + r1, y1), (lx + r0, y0), (lx - r0, y0)]], fill=225 if i % 2 == 0 else 40)
        t = base - h * .09 - 7 * h * .045
        d.rectangle([(lx - 1.4) * px, (t - .3) * px, (lx + 1.4) * px, t * px], fill=240)
        d.rectangle([(lx - .8) * px, (t - 2) * px, (lx + .8) * px, (t - .3) * px], outline=240, width=int(.15 * px))
        d.polygon([((lx - 1.1) * px, (t - 2) * px), ((lx + 1.1) * px, (t - 2) * px), (lx * px, (t - 3.2) * px)], fill=240)
    if motif == 'mesa':  # Josua-Bäume und Kakteen
        for cx, s in ((w * .93, 1.15), (w * .30, .7), (w * .05, .9)):
            y = base + h * .06 * s
            for a, l in ((-90, 8), (-128, 4.6), (-52, 5), (-104, 6.2)):
                a = math.radians(a)
                ex, ey = cx + math.cos(a) * l * s, y - 3 * s + math.sin(a) * l * s * .8
                d.line([(cx * px, y * px), (cx * px, (y - 3 * s) * px), (ex * px, ey * px)], fill=235, width=int(.55 * s * px))
                for b in range(0, 360, 18):
                    b = math.radians(b)
                    d.line([(ex * px, ey * px), ((ex + math.cos(b) * 1.5 * s) * px, (ey + math.sin(b) * 1.5 * s) * px)], fill=225, width=int(.1 * s * px))
    else:
        for fx, fy, s, ln in {'road': ((.93, .20, 1.25, -.2), (.865, .14, .9, .25)), 'city': ((.035, .16, 1.0, .3), (.955, .2, 1.15, -.25)), 'coast': ((.94, .19, 1.3, -.35), (.87, .12, .95, .2))}[motif]:
            palm(d, w * fx, min(h, base + h * fy), s * h / 54, px, rng, ln)
    fgm = np.asarray(im, float) / 255
    return np.where(fgm > .02, np.maximum(fgm * .92, 0), ink)


# Name: Motiv, Papier hell/dunkel, Druckfarben links/Mitte/rechts
SCENES = {
    'gov_fuehrerschein': ('road', '#fdf8ea', '#cfe0f0', '#d98b2b', '#2f74b8', '#1a4a8c', 11),
    'eu_fuehrerschein': ('road', '#fef8f5', '#efcfdb', '#cb8d4c', '#b95474', '#7b4c90', 17),
    'gov_ausweis': ('city', '#f8fbf3', '#cfe6e0', '#2f9a86', '#1b6f7c', '#c98a3a', 23),
    'gov_aufenthalt': ('coast', '#fafbee', '#d2e6c6', '#3f9150', '#2c7a5c', '#c39a2e', 31),
    'gov_lizenz': ('coast', '#fbfaf2', '#d3e3e4', '#c0923a', '#3d8296', '#1f5f86', 47),
    'gov_behinderung': ('city', '#f6fafe', '#c9dcf0', '#4aa39d', '#2f73bd', '#1d4f96', 59),
    'pd_waffenkarte': ('mesa', '#fcf8ea', '#ead7a6', '#b5702a', '#9a7420', '#6d3f1e', 61),
    'dienst': ('city', '#fbfcfd', '#dde4ec', '#8b98a8', '#6f7f93', '#a08a52', 73),
    'pass': ('road', '#fbf8ec', '#d6e6ec', '#c17f3b', '#3b7fa6', '#24598a', 83),
}


def card_scene(name):
    motif, p1, p2, c1, c2, c3, seed = SCENES[name]
    w, h = (125, 88) if name == 'pass' else (85.6, 54)
    f, px = (13, 13) if name == 'pass' else (17, 17)
    px = f * 2
    X, Y = grid(w, h, px)
    t = np.clip(X / w * .75 + Y / h * .25, 0, 1)[..., None]
    bg = hexc(p1) * (1 - t) + hexc(p2) * t
    glow = np.exp(-(((X - w * .55) / (w * .42)) ** 2 + ((Y - h * .42) / (h * .5)) ** 2))[..., None]
    bg = bg ** 1.35  # satter Papierton
    bg = bg * (1 - .42 * glow) + .42 * glow
    u = np.clip(X / w, 0, 1)[..., None]
    ink = np.where(u < .5, hexc(c1) * (1 - 2 * u) + hexc(c2) * 2 * u, hexc(c2) * (2 - 2 * u) + hexc(c3) * (2 * u - 1))  # Irisdruck
    ink2 = ink[:, ::-1]
    base = h * (.80 if name != 'pass' else .60)
    sc = scene(X, Y, w, h, px, seed, motif, base)
    # unter dem Datenblock ruhiger, am Rand kräftiger
    calm = 1 - .55 * np.exp(-(((X - w * .52) / (w * .27)) ** 4 + ((Y - h * .52) / (h * .42)) ** 4))
    a, b = lattice(X, Y, w, h, px, seed)
    out = mix(bg, ink2, a * .34)
    out = mix(out, ink, b * .32)
    out = mix(out, ink * .74, sc * .86 * calm)
    rx, ry, rr = (w * .775, h * .50, h * .25) if name != 'pass' else (w * .70, h * .36, h * .29)
    ro = rosette(X, Y, rx, ry, rr, 26, 24, .055, px, .045) * ss(rr * .42, rr * .5, np.hypot(X - rx, Y - ry))
    ro2 = rosette(X, Y, rx, ry, rr * .44, 11, 16, .09, px, .045)
    out = mix(out, hexc(c2) * .8, np.maximum(ro, ro2) * .36)
    # Papierfasern
    if name == 'pass':
        rng = np.random.default_rng(4)
        im = Image.new('RGBA', (X.shape[1], X.shape[0]), (0, 0, 0, 0))
        d = ImageDraw.Draw(im)
        for _ in range(230):
            x, y, an = rng.uniform(0, w), rng.uniform(0, h), rng.uniform(0, TAU)
            col = [(190, 60, 60), (60, 90, 180), (60, 140, 90)][rng.integers(0, 3)]
            pts = []
            for i in range(9):
                pts.append((x * px, y * px))
                an += rng.uniform(-.4, .4)
                x, y = x + math.cos(an) * .28, y + math.sin(an) * .28
            d.line(pts, fill=(*col, 120), width=2)
        fa = np.asarray(im, float) / 255
        out = out * (1 - fa[..., 3:]) + fa[..., :3] * fa[..., 3:]
    out = down(out, 2)
    out += np.random.default_rng(1).normal(0, .006, out.shape[:2])[..., None]
    save('bg_' + name, out, q=70)


def neutral(name):
    """Freistehende Sicherheitslinien (dunkel oder hell) für einfarbige Karten; hochkant passend gedreht nutzbar."""
    w, h, px = 85.6, 54, 34
    X, Y = grid(w, h, px)
    a, b = lattice(X, Y, w, h, px, 5 if name == 'lines_dark' else 9, 52, .04)
    r = np.maximum(rosette(X, Y, w * .74, h * .56, h * .40, 34, 24, .055, px, .045) * ss(h * .17, h * .2, np.hypot(X - w * .74, Y - h * .56)), rosette(X, Y, w * .74, h * .56, h * .185, 15, 16, .09, px, .04))
    r = np.maximum(r, rosette(X, Y, w * .08, h * .9, h * .26, 18, 10, .18, px, .04))
    al = np.maximum(np.maximum(a * .55, b * .45), r * .8)
    al = down(al, 2)[..., 0]
    save(name, np.zeros((*al.shape, 3)) + (.0 if name == 'lines_dark' else 1), al, 40)


# ---------------------------------------------------------------- Hologrammfolie

def spectrum(t):
    t = t % 1
    return np.clip(np.stack([.5 + .5 * np.cos(TAU * (t - o)) for o in (0, .33, .67)], -1) * 1.15 + .1, 0, 1)


def seal_parts(X, Y, r):
    """Masken und Rillenrichtung des Staatssiegels: Strahlen, Ringe, Stern, Berge."""
    R, T = np.hypot(X, Y), np.arctan2(Y, X)
    n = np.zeros_like(R)
    orient = T.copy()
    cov = np.zeros_like(R)
    ring = (R < r) & (R > r * .93)
    cov = np.where(ring, .95, cov)
    zack = (R < r * .93) & (R > r * .60)
    k = np.floor(T / TAU * 48)
    cov = np.where(zack, np.where(k % 2 == 0, .85, .4), cov)
    orient = np.where(zack, T + k * .9, orient)
    r2 = (R < r * .60) & (R > r * .56)
    cov, orient = np.where(r2, .95, cov), np.where(r2, T * 2, orient)
    inner = R < r * .56
    cov, orient = np.where(inner, .34, cov), np.where(inner, Y / r * 5, orient)
    ang = (np.arctan2(Y + r * .13, X) + math.pi / 2) % (TAU / 5) - TAU / 10
    rr = np.hypot(X, Y + r * .13)
    star = rr * np.cos(ang) < 0
    e = rr * (np.cos(np.abs(ang)) * .0 + 1)
    a5 = (np.arctan2(X, -(Y + r * .13)) + TAU) % (TAU / 5)
    a5 = np.minimum(a5, TAU / 5 - a5)
    Rr, rs = r * .33, r * .13
    # Punkt im Sternzacken: Gerade zwischen Spitze und Innenecke
    px_, py_ = rr * np.sin(a5), rr * np.cos(a5)
    ix, iy = rs * math.sin(TAU / 10), rs * math.cos(TAU / 10)
    star = (ix * (py_ - Rr) - (iy - Rr) * px_) < 0
    side = np.sin((np.arctan2(X, -(Y + r * .13)) + TAU) % (TAU / 5) - TAU / 10) > 0
    cov, orient = np.where(star & inner, .98, cov), np.where(star & inner, np.where(side, .4, 1.7), orient)
    m = inner & (Y > r * .30 - np.interp(X / r, [-.56, -.27, -.1, .15, .56], [0, .24, .06, .30, 0]) * r) & ~star
    cov, orient = np.where(m, .9, cov), np.where(m, np.where(np.sin(X / r * 17) > 0, .9, 2.4), orient)
    return cov * (R < r), orient


def foil(name):
    k = int(name[-1])
    px, r = 64, 7.2
    X, Y = grid(15, 15, px)
    X, Y = X - 7.5, Y - 7.5
    cov, o = seal_parts(X, Y, r)
    sh = {1: 0, 2: 1.35}[k]
    groove = .82 + .18 * np.sin((X * np.cos(o) + Y * np.sin(o)) * 60)
    t = .55 * np.cos(o - .8 - sh) + (X * .045 + Y * .07) + sh * .37
    bright = (.35 + .65 * np.clip(np.cos(o * 1.0 - .6 - sh) * .5 + .62, 0, 1)) * groove
    col = spectrum(t) * .82 + .18
    rgb = (col * .62 + .40) * (.80 + .30 * bright[..., None])
    al = cov * (.22 + .58 * bright)
    R = np.hypot(X, Y)
    al *= np.clip((r - R) * px / 2, 0, 1)
    save(name, down(rgb, 2), down(al, 2)[..., 0], 84)


def sheet(name):
    """Durchsichtige Schutzfolie über der ganzen Karte: Siegelraster und Wellenlinien, schillernd."""
    k = int(name[-1])
    w, h, px = 85.6, 54, 28
    X, Y = grid(w, h, px)
    al, o = np.zeros_like(X), np.zeros_like(X)
    p = 17.0
    for j in range(-1, 5):
        for i in range(-1, 7):
            cx, cy = i * p + (p / 2 if j % 2 else 0) + 2, j * p * .82 + 6
            x0, x1, y0, y1 = [int(v * px) for v in (cx - 6.2, cx + 6.2, cy - 6.2, cy + 6.2)]
            sx, sy = slice(max(0, x0), max(0, x1)), slice(max(0, y0), max(0, y1))
            if X[sy, sx].size == 0:
                continue
            c, oo = seal_parts(X[sy, sx] - cx, Y[sy, sx] - cy, 5.8)
            al[sy, sx], o[sy, sx] = np.maximum(al[sy, sx], c * .8), np.where(c > 0, oo, o[sy, sx])
    wv = lines((Y + 2.2 * np.sin(X * .21) + X * .25) * .9, .16, px)
    o = np.where(al > .02, o, 1.1 + X * .03)
    al = np.maximum(al, wv * .7)
    sh = {1: 0, 2: 1.6}[k]
    t = .5 * np.cos(o - sh) + X * .022 + Y * .035 + sh * .31
    band = .25 + .75 * np.exp(-((X * .8 + Y * .6 - (26 if k == 1 else 62)) / 21) ** 2)
    save(name, down(spectrum(t) * .8 + .2, 2), down(al * band * (.45 + .55 * np.clip(np.cos(o - .5 - sh) * .5 + .6, 0, 1)), 2)[..., 0], 60)


# ---------------------------------------------------------------- Metall, Leder, Kunststoff

def star_poly(R, r, n):
    return [((R if i % 2 == 0 else r) * math.sin(i * math.pi / n), -(R if i % 2 == 0 else r) * math.cos(i * math.pi / n)) for i in range(2 * n)]


def bez(p0, c, p1, n=24):
    return [tuple((1 - t) ** 2 * a + 2 * t * (1 - t) * b + t * t * d for a, b, d in zip(p0, c, p1)) for t in np.linspace(0, 1, n)]


def path(start, segs):
    out, cur = [start], start
    for s in segs:
        if len(s) == 2:
            out += bez(cur, s[0], s[1])
            cur = s[1]
        else:
            out.append(s[0])
            cur = s[0]
    return out


def turn(p, k):
    for _ in range(k):
        p = (-p[1], p[0])
    return p


SHAPES = {
    'star': star_poly(22.4, 12.6, 7),
    'cross': [q for k in range(4) for q in (turn(p, k) for p in path((-4.3, -9.4), [((-4.8, -16), (-9.6, -20.2)), ((0, -25.4), (9.6, -20.2)), ((4.8, -16), (4.3, -9.4))]))],
    'shield': path((0, -23), [((5, -18.4), (14.6, -19.4)), ((18.6, -8), (16.6, 3)), ((14, 16.4), (0, 23)), ((-14, 16.4), (-16.6, 3)), ((-18.6, -8), (-14.6, -19.4)), ((-5, -18.4), (0, -23))]),
}


def band_poly(y, w, inset=0.0):
    w2, y2 = w - inset, y + inset * .85
    hgt = 4.6 - 2 * inset
    b = 2.6
    top = bez((-w2, y2), (0, y2 - b * 2 * w2 / (2 * w)), (w2, y2))
    bot = bez((w2, y2 + hgt), (0, y2 + hgt - b * 2 * w2 / (2 * w)), (-w2, y2 + hgt))
    return top + bot


def badge_height(shape, px, size=52):
    """Höhenfeld der Marke in mm, Körpermaske, Emaillemaske."""
    X, Y = grid(size, size, px)
    X, Y = X - size / 2, Y - size / 2
    o = size / 2
    R, T = np.hypot(X, Y), np.arctan2(X, -Y)
    M = polymask(X.shape, px, [SHAPES[shape]], o, o) > .5
    D = edt(M) / px
    rim = np.clip(D / .35, 0, 1) - .55 * ss(.75, 1.05, D)
    body = {'star': np.minimum(D * .42, 2.6), 'cross': 1.3 * (1 - np.exp(-D / 2.6)), 'shield': 1.5 * (1 - np.exp(-D / 3.2))}[shape]
    H = np.where(M, .5 + rim * .55 + body, 0)
    n = {'star': 84, 'cross': 72, 'shield': 72}[shape]
    tri = np.abs((T / TAU * n) % 1 - .5) * 2
    H += np.where(M & (D > 1.0), tri * .17 * np.clip(R / 20, 0, 1), 0)  # gravierte Strahlen
    if shape == 'star':
        for i in range(7):
            q = np.hypot(X - 21.6 * math.sin(i * TAU / 7), Y + 21.6 * math.cos(i * TAU / 7))
            b = q < 1.45
            H = np.where(b, 1.2 + np.sqrt(np.clip(1.45 ** 2 - q * q, 0, 9)) * 1.05, H)
            M |= b
    en = np.zeros_like(M)
    top = 3.1
    # Mittelstück: Seilrand, Emaillering, Perlrand, Relief
    d = R < 13.1
    prof = np.where(R > 11.8, top + .62 * np.sqrt(np.clip(1 - ((R - 12.45) / .65) ** 2, 0, 1)) + .16 * np.sin(T * 72 + (R - 12.45) * 5) * (np.abs(R - 12.45) < .6), top - .25)
    H = np.where(d, np.maximum(prof, 0), H)
    ring = (R < 11.75) & (R > 7.95)
    en |= ring
    H = np.where(ring, top - .30, H)
    bead = np.hypot(R - 7.35, ((T / TAU * 46) % 1 - .5) * TAU * 7.35 / 46)
    H = np.where(R <= 7.95, top - .05, H)
    H = np.where((R < 7.95) & (bead < .46), top + np.sqrt(np.clip(.46 ** 2 - bead ** 2, 0, 1)) * 1.1, H)
    inner = R < 6.75
    H = np.where(inner, top - .35 + .10 * np.abs((T / TAU * 60) % 1 - .5) * 2, H)
    hills = polymask(X.shape, px, [[(-6.6, 2.7), (-4.5, .4), (-3.4, 1.2), (-1.9, -.9), (-.7, .8), (.4, -.1), (2.3, -2.1), (3.6, .1), (4.5, -.6), (6.6, 2.7), (5.4, 5.2), (0, 6.9), (-5.4, 5.2)]], o, o) > .5
    hills &= inner
    hd = edt(hills) / px
    H = np.where(hills, top - .1 + np.minimum(hd * .55, 1.0) + .10 * noise(X.shape, .8 * px, 3, 3), H)
    sea = hills & (Y > 2.7)
    H = np.where(sea, top + .05 + .13 * np.abs(((Y * 1.5 + .22 * np.sin(X * 2.2)) % 1) - .5) * 2, H)
    st = polymask(X.shape, px, [[(x, y - 3.2) for x, y in star_poly(2.75, 1.12, 5)]], o, o) > .5
    H = np.where(st, top + .15 + np.minimum(edt(st) / px * 1.15, 1.2), H)
    # Schriftbänder
    for y, w in ((-18.2, 15), (14.4, 11)):
        sh = polymask(X.shape, px, [band_poly(y, w)], o, o) > .5
        D2 = edt(sh) / px
        H = np.where(sh, 4.2 + .5 * np.sqrt(np.clip(1 - (1 - np.clip(D2 / .4, 0, 1)) ** 2, 0, 1)), H)
        rec = polymask(X.shape, px, [band_poly(y, w, .62)], o, o) > .5
        H = np.where(rec, 4.35, H)
        en = (en & ~sh) | rec
        M |= sh
    return H, M, en


def worley(shape, px, dens, seed):
    h, w = shape[0] / px, shape[1] / px
    pts = np.random.default_rng(seed).uniform((-1, -1), (w + 1, h + 1), (int((w + 2) * (h + 2) * dens), 2))
    X, Y = grid(w, h, px)
    d, _ = cKDTree(pts).query(np.stack([X.ravel(), Y.ravel()], 1), k=2, workers=1)
    return d[:, 0].reshape(X.shape), d[:, 1].reshape(X.shape)


def leather_height(px, w=85.6, h=54):
    """Genarbtes Leder mit gewölbter Kante und Sattlernaht: Höhe in mm, Garnmaske."""
    X, Y = grid(w, h, px)
    X, Y = X[:int(h * px), :int(w * px)], Y[:int(h * px), :int(w * px)]
    wx, wy = noise(X.shape, 3 * px, 1, 3) * 6, noise(X.shape, 3 * px, 2, 3) * 6
    f1, f2 = worley(X.shape, px, 2.6, 7)
    g1, g2 = worley(X.shape, px, 9, 8)
    H = .20 * ss(0, .30, f2 - f1) + .07 * ss(0, .18, g2 - g1) + .10 * noise(X.shape, 9 * px, 4, 3)
    cre = np.abs(noise(X.shape, 11 * px, 12, 4, 1.8))
    H -= .10 * ss(.05, 0, cre)
    e = np.minimum(np.minimum(X, w - X), np.minimum(Y, h - Y))
    H += .9 * np.sqrt(np.clip(1 - (1 - np.clip(e / 1.1, 0, 1)) ** 2, 0, 1)) - .28 * np.exp(-((e - 2.5) / .34) ** 2)
    # Naht
    th = np.zeros_like(X)
    for horiz, pos, L in ((1, 2.5, w), (1, h - 2.5, w), (0, 2.5, h), (0, w - 2.5, h)):
        u, v = (X, Y) if horiz else (Y, X)
        n = round((L - 7) / 2.35)
        step = (L - 7) / n
        k = np.floor((u - 3.5) / step)
        c = 3.5 + (k + .5) * step
        ok = (k >= 0) & (k < n)
        du, dv = np.abs(u - c), v - pos + (u - c) * .10
        d = np.hypot(np.maximum(du - step * .34, 0), dv)
        s = np.sqrt(np.clip(1 - (d / .33) ** 2, 0, 1)) * ok
        s *= 1 + .10 * np.sin((u * 1.0 + dv * 2.2) * 15)
        th = np.maximum(th, s)
        hole = np.exp(-(np.hypot(du - step * .5, dv) / .24) ** 2) * ok
        H -= .55 * hole
    H = np.where(th > 0, np.maximum(H, H + th * .42), H)
    return H, th


def chip_height(px, w=12.4, h=10.2):
    """Kontaktflächen des Chips: Höhe in mm, Umrissmaske, Trennfugen."""
    X, Y = grid(w, h, px)
    cx, cy = X - w / 2, Y - h / 2
    q = np.hypot(np.maximum(np.abs(cx) - w / 2 + 1.5, 0), np.maximum(np.abs(cy) - h / 2 + 1.5, 0)) - 1.5
    M = q < -.02
    g = np.full(X.shape, 9.0)
    ad = lambda d: np.minimum(g, d)
    for y in (-1.75, 1.75):
        g = np.where(np.abs(cx) > 2.0, ad(np.abs(cy - y - np.sign(y) * .0)), g)
    pill = np.abs(np.hypot(np.maximum(np.abs(cx) - 1.0, 0), np.maximum(np.abs(cy) - 1.6, 0)) - 1.0)
    g = ad(pill)
    g = np.where(np.abs(cy) > 2.6, ad(np.abs(cx + np.sign(cy) * .0)), g)
    g = np.where(np.abs(cy) > 3.2, ad(np.abs(np.abs(cx) - 2.0 - (np.abs(cy) - 3.2) * .35)), g)
    H = .16 * ss(.05, .17, g) + .10 * ss(0, .3, -q)
    return H, M, g < .045


def pvc(name):
    """Kunststoffoberfläche: feine Körnung und Haarkratzer, nur als Deckschicht."""
    w, h, px = 85.6, 54, 16
    X, Y = grid(w, h, px)
    rng = np.random.default_rng(3)
    im = Image.new('L', (X.shape[1] * 2, X.shape[0] * 2), 0)
    d = ImageDraw.Draw(im)
    for _ in range(120):
        x, y, a, L = rng.uniform(0, w), rng.uniform(0, h), rng.normal(.5, .7), rng.exponential(7) + 1.5
        c = rng.uniform(-.03, .03)
        pts = []
        for i in range(14):
            pts.append((x * px * 2, y * px * 2))
            a += c
            x, y = x + math.cos(a) * L / 14, y + math.sin(a) * L / 14
        d.line(pts, fill=int(rng.uniform(25, 110)), width=1)
    s = down(np.asarray(im, float)[..., None] / 255, 2)[..., 0]
    e = np.minimum(np.minimum(X, w - X), np.minimum(Y, h - Y))
    lit = np.exp(-(((X * .78 + Y * .62) - 24) / 16) ** 2) + .5 * np.exp(-(((X * .78 + Y * .62) - 74) / 9) ** 2)
    g = blur(rng.normal(0, 1, X.shape), .8) * .030
    v = g + s * (.10 + .55 * lit) - .02 * ss(1.2, 0, e)
    save(name, np.where(v[..., None] > 0, 1.0, 0.0) * np.ones(3), np.clip(np.abs(v), 0, .5), 40, 10, 1000)


def cover(name):
    """Einband des Reisepasses mit Narbung, Rücken und bestoßenen Ecken in den drei Passfarben."""
    w, h, px = 125, 88, 13
    X, Y = grid(w, h, px)
    f1, f2 = worley(X.shape, px, 6.5, 3)
    H = .16 * ss(0, .22, f2 - f1) + .05 * noise(X.shape, .8 * px, 2, 3)
    H += -.7 * np.exp(-((X - 62.5) / .5) ** 2) + .35 * np.exp(-(((np.abs(X - 62.5)) - 2.4) / .9) ** 2)
    gy, gx = np.gradient(blur(H, .6), 1 / px)
    nz = 1 / np.sqrt(1 + gx * gx + gy * gy)
    dif = (gx * .5 + gy * .65 + 1.0) * nz - 1
    lit = .17 * np.exp(-(((X - 90) / 34) ** 2 + ((Y - 16) / 26) ** 2)) - .20 * ss(30, 95, np.hypot(X - 80, Y - 20))
    e = np.minimum(np.minimum(X, w - X), np.minimum(Y, h - Y))
    cr = np.hypot(np.minimum(X, w - X), np.minimum(Y, h - Y))
    wear = np.clip(ss(1.3, 0, e) * .22 + ss(5, 0, cr) * .4, 0, 1) * np.clip(noise(X.shape, .9 * px, 6, 3) + .45, 0, 1)
    v = dif * .55 + lit + wear * .8
    a = np.clip(np.abs(v), 0, .8)[..., None]
    tint = np.where(v[..., None] > 0, np.array([1, .97, .9]), 0.0)
    t = 1 - np.abs((X / w + Y / h) - 1)[..., None]
    for tail, c1, c2 in (('', '17294d', '0a1530'), ('_dienst', '1c3b2c', '0c2018'), ('_diplomat', '3a1016', '1d070a')):
        c1, c2 = (np.array([int(c[i:i + 2], 16) / 255 for i in (0, 2, 4)]) for c in (c1, c2))
        save(name + tail, (c1 * (1 - t) + c2 * t) * (1 - a) + tint * a, None, 72)


JOBS = [('bg_' + n, card_scene, n) for n in SCENES] + [(n, neutral, n) for n in ('lines_dark', 'lines_light')] \
    + [(n, foil, n) for n in ('foil1', 'foil2')] + [(n, sheet, n) for n in ('sheet1', 'sheet2')] \
    + [('pvc', pvc, 'pvc'), ('cover', cover, 'cover')]


def run(j):
    j[1](j[2])


if __name__ == '__main__':
    os.makedirs(OUT, exist_ok=True)
    todo = [j for j in JOBS if len(sys.argv) < 2 or any(a in j[0] for a in sys.argv[1:])]
    with Pool(3) as p:
        p.map(run, todo, chunksize=1)
