"""Erzeugt die maschinenlesbar wirkende Kartenschrift „WP OCR“ (eigene Zeichnung, keine Fremdlizenz).
Aufruf: python3 bin/cards/ocrfont.py public/assets/fonts/wpocr.woff2   (braucht fonttools, shapely, brotli)"""
import math, sys
from shapely.geometry import LineString, Point
from shapely.ops import unary_union
from fontTools.fontBuilder import FontBuilder
from fontTools.pens.ttGlyphPen import TTGlyphPen

ADV, H, X, W = 602, 700, 500, 84
L, R, M = 98, 504, 301


def arc(cx, cy, rx, ry, a0, a1, p=2.35):
    pts = []
    n = max(6, int(abs(a1 - a0) / 6))
    for i in range(n + 1):
        a = math.radians(a0 + (a1 - a0) * i / n)
        c, s = math.cos(a), math.sin(a)
        pts.append((cx + rx * math.copysign(abs(c) ** (2 / p), c), cy + ry * math.copysign(abs(s) ** (2 / p), s)))
    return pts


rx, ry = (R - L) / 2, H / 2
xr = X / 2
O = arc(M, ry, rx, ry, 90, 450)
o = arc(M, xr, 190, xr, 90, 450)
G = {
    'A': [[(L - 8, 0), (M, H), (R + 8, 0)], [(165, 215), (437, 215)]],
    'B': [[(L + 16, 0), (L + 16, H), (290, H)] + arc(290, 530, 165, 170, 90, -90) + [(L + 16, 360)], [(290, 360)] + arc(290, 180, 200, 180, 90, -90) + [(L + 16, 0)]],
    'C': [arc(M + 14, ry, rx, ry, 48, 312)],
    'D': [[(L + 14, 0), (L + 14, H), (250, H)] + arc(250, ry, 245, ry, 90, -90) + [(L + 14, 0)]],
    'E': [[(R - 10, H), (L + 24, H), (L + 24, 0), (R - 4, 0)], [(L + 24, 365), (R - 60, 365)]],
    'F': [[(R - 4, H), (L + 30, H), (L + 30, 0)], [(L + 30, 350), (R - 60, 350)]],
    'G': [arc(M + 10, ry, rx, ry, 50, 270) + [(R - 6, 0), (R - 6, 320), (330, 320)]],
    'H': [[(L + 8, 0), (L + 8, H)], [(R - 8, 0), (R - 8, H)], [(L + 8, 360), (R - 8, 360)]],
    'I': [[(M, 0), (M, H)], [(170, H), (432, H)], [(170, 0), (432, 0)]],
    'J': [[(190, H), (430, H), (430, 200)] + arc(265, 190, 165, 190, 0, -140)],
    'K': [[(L + 16, 0), (L + 16, H)], [(R - 6, H), (L + 16, 290)], [(215, 385), (R, 0)]],
    'L': [[(L + 34, H), (L + 34, 0), (R - 2, 0)]],
    'M': [[(L - 4, 0), (L - 4, H), (M, 270), (R + 4, H), (R + 4, 0)]],
    'N': [[(L + 6, 0), (L + 6, H), (R - 6, 0), (R - 6, H)]],
    'O': [O], 'Q': [O, [(330, 160), (R + 6, -30)]],
    'P': [[(L + 20, 0), (L + 20, H), (290, H)] + arc(290, 500, 200, 200, 90, -90) + [(L + 20, 300)]],
    'R': [[(L + 14, 0), (L + 14, H), (280, H)] + arc(280, 510, 190, 190, 90, -90) + [(L + 14, 320)], [(290, 320), (R, 0)]],
    'S': [arc(M, 515, 180, 185, 38, 215) + [(M, 355)] + arc(M, 180, 200, 180, 65, -142)],
    'T': [[(L - 6, H), (R + 6, H)], [(M, H), (M, 0)]],
    'U': [[(L + 6, H), (L + 6, 220)] + arc(M, 220, rx - 6, 220, 180, 360) + [(R - 6, H)]],
    'V': [[(L - 4, H), (M, 0), (R + 4, H)]],
    'W': [[(L - 12, H), (180, 0), (M, 440), (422, 0), (R + 12, H)]],
    'X': [[(L, H), (R, 0)], [(R, H), (L, 0)]],
    'Y': [[(L, H), (M, 330), (R, H)], [(M, 330), (M, 0)]],
    'Z': [[(L + 6, H), (R - 6, H), (L + 6, 0), (R - 2, 0)]],
    '0': [arc(M, ry, 178, ry, 90, 450, 2.1)],
    '1': [[(180, 560), (320, H), (320, 0)], [(170, 0), (470, 0)]],
    '2': [arc(M - 6, 505, 180, 195, 158, -20) + [(L + 16, 0), (R - 8, 0)]],
    '3': [[(L + 30, H), (R - 30, H), (270, 420)] + arc(275, 210, 205, 210, 75, -140)],
    '4': [[(370, H), (L - 4, 190), (R + 8, 190)], [(395, 380), (395, 0)]],
    '5': [[(R - 34, H), (L + 50, H), (L + 40, 400)] + arc(278, 215, 200, 220, 112, -140)],
    '6': [[(400, H), (175, 400)] + arc(M, 210, 190, 210, 150, 510)],
    '7': [[(L + 6, H), (R - 6, H), (300, 330), (262, 0)]],
    '8': [arc(M, 530, 158, 170, 270, 630), arc(M, 180, 196, 180, 90, 450)],
    '9': [arc(M, H - 210, 190, 210, -30, 330) + [], [(427, 300), (202, 0)]],
    '<': [[(R - 6, 600), (L + 6, 330), (R - 6, 60)]],
    '>': [[(L + 6, 600), (R - 6, 330), (L + 6, 60)]],
    '-': [[(150, 320), (452, 320)]], '–': [[(110, 320), (492, 320)]], '_': [[(80, -90), (522, -90)]],
    '/': [[(120, -40), (482, 740)]], '.': [[(M, 20), (M + 1, 20)]], ',': [[(320, 20), (255, -130)]],
    ':': [[(M, 60), (M + 1, 60)], [(M, 430), (M + 1, 430)]], '·': [[(M, 330), (M + 1, 330)]], '#': [[(210, 60), (260, 640)], [(345, 60), (395, 640)], [(110, 450), (500, 450)], [(100, 250), (490, 250)]],
    '+': [[(M, 100), (M, 540)], [(90, 320), (512, 320)]], "'": [[(M, H), (M, 520)]], '"': [[(220, H), (220, 520)], [(382, H), (382, 520)]],
    '(': [arc(520, 330, 250, 460, 130, 230)], ')': [arc(82, 330, 250, 460, 50, -50)], '*': [[(M, 200), (M, 560)], [(140, 290), (462, 470)], [(140, 470), (462, 290)]],
    'a': [arc(290, 320, 180, 180, 155, 0) + [(470, 0)], arc(275, 145, 178, 145, 90, 270) + [(330, 0), (470, 90)], [(275, 290), (470, 290)]],
    'b': [[(L + 14, H), (L + 14, 0)], arc(M, xr, 188, xr, 90, 450)], 'c': [arc(M + 14, xr, 195, xr, 48, 312)],
    'd': [[(R - 14, H), (R - 14, 0)], arc(M, xr, 188, xr, 90, 450)], 'e': [[(L + 14, 262), (R - 14, 262)] + arc(M, xr, 190, xr, 5, 315)],
    'f': [arc(420, 520, 150, 180, 75, 180) + [(270, 0)], [(130, 440), (450, 440)]],
    'g': [arc(M, xr, 188, xr, 90, 450), [(R - 14, X), (R - 14, -40)] + arc(M, -40, 188, 160, 0, -140)],
    'h': [[(L + 14, H), (L + 14, 0)], [(L + 14, 300)] + arc(M, 310, 188, 190, 180, 0) + [(R - 14, 0)]],
    'i': [[(180, X), (310, X), (310, 0)], [(160, 0), (460, 0)], [(305, H - 20), (306, H - 20)]],
    'j': [[(210, X), (380, X), (380, -30)] + arc(230, -30, 150, 170, 0, -120), [(378, H - 20), (379, H - 20)]],
    'k': [[(L + 24, H), (L + 24, 0)], [(R - 20, X), (L + 24, 190)], [(230, 280), (R, 0)]],
    'l': [[(180, H), (300, H), (300, 90)] + arc(400, 90, 100, 90, 180, 290)],
    'm': [[(L - 14, 0), (L - 14, X)], [(L - 14, 390)] + arc(192, 390, 108, 110, 180, 0) + [(M - 1, 0)], [(M - 1, 390)] + arc(409, 390, 108, 110, 180, 0) + [(517, 0)]],
    'n': [[(L + 14, X), (L + 14, 0)], [(L + 14, 300)] + arc(M, 310, 188, 190, 180, 0) + [(R - 14, 0)]], 'o': [o],
    'p': [[(L + 14, X), (L + 14, -200)], arc(M, xr, 188, xr, 90, 450)], 'q': [[(R - 14, X), (R - 14, -200)], arc(M, xr, 188, xr, 90, 450)],
    'r': [[(180, X), (180, 0)], [(180, 290)] + arc(390, 290, 210, 210, 180, 65)],
    's': [arc(M - 4, 372, 160, 128, 30, 225) + [(M, 262)] + arc(M, 130, 178, 130, 65, -150)],
    't': [[(250, 660), (250, 170)] + arc(400, 170, 150, 170, 180, 300), [(120, X), (460, X)]],
    'u': [[(L + 14, X), (L + 14, 190)] + arc(M, 190, 188, 190, 180, 360) + [(R - 14, X)], [(R - 14, 190), (R - 14, 0)]],
    'v': [[(L + 6, X), (M, 0), (R - 6, X)]], 'w': [[(L - 14, X), (185, 0), (M, 330), (417, 0), (R + 14, X)]],
    'x': [[(L + 10, X), (R - 10, 0)], [(R - 10, X), (L + 10, 0)]], 'y': [[(L + 6, X), (M + 10, 0)], [(R - 6, X), (210, -200)]],
    'z': [[(L + 20, X), (R - 20, X), (L + 20, 0), (R - 14, 0)]],
}
dot = lambda x, y: [(x, y), (x + 1, y)]
for b, u in (('A', 'Ä'), ('O', 'Ö'), ('U', 'Ü'), ('a', 'ä'), ('o', 'ö'), ('u', 'ü')):
    G[u] = G[b] + [dot(200, (H if b.isupper() else X) + 150), dot(402, (H if b.isupper() else X) + 150)]
G['ß'] = [[(L + 20, 0), (L + 20, 520)] + arc(275, 530, 157, 170, 180, -60) + [(330, 385)] + arc(300, 190, 200, 195, 75, -110)]

glyphs, cmap, met = {}, {}, {}


def draw(strokes):
    pen = TTGlyphPen(None)
    if strokes:
        s = unary_union([(Point(p[0]).buffer(W * .72, 10) if len(p) == 2 and abs(p[0][0] - p[1][0]) == 1 else LineString(p).buffer(W / 2, 8)) for p in strokes]).simplify(1.6)
        for poly in (s.geoms if hasattr(s, 'geoms') else [s]):
            for i, ring in enumerate([poly.exterior, *poly.interiors]):
                c = [(round(x), round(y)) for x, y in ring.coords[:-1]]
                if (ring.is_ccw) == (i == 0):
                    c.reverse()
                pen.moveTo(c[0])
                for q in c[1:]:
                    pen.lineTo(q)
                pen.closePath()
    return pen.glyph()


order = ['.notdef', 'space']
glyphs['.notdef'] = draw([[(L, 0), (L, H), (R, H), (R, 0), (L, 0)]])
glyphs['space'] = draw([])
cmap[32] = cmap[160] = 'space'
for ch, st in G.items():
    n = 'u%04X' % ord(ch)
    order.append(n)
    glyphs[n] = draw(st)
    cmap[ord(ch)] = n
fb = FontBuilder(1000, isTTF=True)
fb.setupGlyphOrder(order)
fb.setupCharacterMap(cmap)
fb.setupGlyf(glyphs)
fb.setupHorizontalMetrics({n: (ADV, getattr(glyphs[n], 'xMin', 0) if glyphs[n].numberOfContours else 0) for n in order})
fb.setupHorizontalHeader(ascent=900, descent=-240)
fb.setupNameTable({'familyName': 'WP OCR', 'styleName': 'Regular', 'copyright': 'Wolfpack Documents'})
fb.setupOS2(sTypoAscender=900, sTypoDescender=-240, usWinAscent=950, usWinDescent=260)
fb.setupPost(isFixedPitch=1)
fb.font.flavor = 'woff2'
fb.save(sys.argv[1])
print(len(G), 'Zeichen')
