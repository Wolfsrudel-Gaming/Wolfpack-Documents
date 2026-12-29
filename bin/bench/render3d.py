"""Rendert Werkbank und Werkzeuge der Fälscherwerkstatt mit Blender/Cycles nach public/assets/img/bench/*.webp.
Aufruf: python3 bin/bench/render3d.py [name …]   (braucht das Python-Modul bpy, dazu numpy und pillow)
Einheit: 1 cm = 1 Blender-Einheit. Die Schatten kommen aus dem Bild selbst (Schattenfänger auf dem Tisch)."""
import math, os, sys, tempfile
import bpy
import numpy as np
from PIL import Image

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'public', 'assets', 'img', 'bench')
TMP = tempfile.mkdtemp()
SAMPLES = int(os.environ.get('SAMPLES', '72'))
R = math.radians


# ---------------------------------------------------------------- Szene
def scene(w, h, px, tilt=0, look=(0, 0, 0), catcher=True, energy=1.0):
    """Bildausschnitt w × h cm, px Bildpunkte je cm. tilt: Kamera so viele Grad aus der Senkrechten gekippt."""
    bpy.ops.wm.read_factory_settings(use_empty=True)
    sc = bpy.context.scene
    sc.render.engine = 'CYCLES'
    sc.cycles.device = 'CPU'
    sc.cycles.samples = SAMPLES
    sc.cycles.use_denoising = True
    sc.cycles.max_bounces = 7
    sc.render.film_transparent = True
    sc.render.resolution_x, sc.render.resolution_y = round(w * px), round(h * px)
    sc.render.image_settings.file_format = 'PNG'
    sc.render.image_settings.color_mode = 'RGBA'
    sc.view_settings.view_transform = 'Standard'
    cam = bpy.data.cameras.new('c')
    cam.type = 'ORTHO'
    cam.ortho_scale = max(w, h)
    cam.clip_end = 400
    ob = bpy.data.objects.new('c', cam)
    d = 80
    ob.location = (look[0], look[1] - d * math.sin(R(tilt)), look[2] + d * math.cos(R(tilt)))
    ob.rotation_euler = (R(tilt), 0, 0)
    sc.collection.objects.link(ob)
    sc.camera = ob
    wd = bpy.data.worlds.new('w')
    sc.world = wd
    wd.use_nodes = True
    n = wd.node_tree
    tc, mp, gr, ramp = (n.nodes.new(x) for x in ('ShaderNodeTexCoord', 'ShaderNodeMapping', 'ShaderNodeTexGradient', 'ShaderNodeValToRGB'))
    mp.inputs['Rotation'].default_value = (0, R(90), 0)
    mp.inputs['Location'].default_value = (.5, 0, 0)
    mp.inputs['Scale'].default_value = (.5, .5, .5)
    n.links.new(tc.outputs['Generated'], mp.inputs['Vector'])
    n.links.new(mp.outputs['Vector'], gr.inputs['Vector'])
    n.links.new(gr.outputs['Color'], ramp.inputs['Fac'])
    ramp.color_ramp.elements[0].color = (.80, .86, 1.0, 1)
    ramp.color_ramp.elements[1].color = (.05, .05, .06, 1)
    bg = n.nodes.get('Background') or n.nodes.new('ShaderNodeBackground')
    out = n.nodes.get('World Output') or n.nodes.new('ShaderNodeOutputWorld')
    n.links.new(ramp.outputs['Color'], bg.inputs['Color'])
    bg.inputs['Strength'].default_value = .42 * energy
    n.links.new(bg.outputs['Background'], out.inputs['Surface'])
    s = max(w, h, 14)
    area((-s * .8, s * .75, s * 1.15), s * .55, 2.6 * s * s * 5.2 * energy, (1, .93, .82))
    area((s * 1.1, s * .2, s * .9), s * .5, .5 * s * s * 5.2 * energy, (.8, .9, 1))
    # helle Fläche über der Bank, die sich nur im Metall spiegelt
    card = area((-s * .25, s * .1, s * 1.5), s * 1.5, math.pi * (s * 1.5) ** 2 * .75, (1, .98, .95))
    card.visible_diffuse = False
    if catcher:
        bpy.ops.mesh.primitive_plane_add(size=400, location=(0, 0, 0))
        bpy.context.object.is_shadow_catcher = True
    return sc


def area(loc, size, energy, color):
    l = bpy.data.lights.new('l', 'AREA')
    l.size, l.energy, l.color = size, energy, color
    o = bpy.data.objects.new('l', l)
    o.location = loc
    v = -np.array(loc, float)
    o.rotation_euler = (math.atan2(math.hypot(v[0], v[1]), -v[2]), 0, math.atan2(v[1], v[0]) - math.pi / 2)
    bpy.context.scene.collection.objects.link(o)
    return o


def save(name, q=90):
    p = os.path.join(TMP, name + '.png')
    bpy.context.scene.render.filepath = p
    bpy.ops.render.render(write_still=True)
    os.makedirs(OUT, exist_ok=True)
    im = Image.open(p)
    if bpy.context.scene.render.film_transparent:
        # Schatten zum Bildrand hin auslaufen lassen, sonst sieht man die Kante
        a = np.asarray(im).astype(float)
        h, w = a.shape[:2]
        e = np.minimum(np.minimum(np.arange(w), np.arange(w)[::-1])[None, :], np.minimum(np.arange(h), np.arange(h)[::-1])[:, None]) / (min(w, h) * .09)
        a[..., 3] *= np.where(a[..., :3].sum(-1) < 12, np.clip(e, 0, 1) ** 1.3, np.clip(e * 4, 0, 1))
        im = Image.fromarray(a.round().astype('uint8'), 'RGBA')
    im.save(os.path.join(OUT, name + '.webp'), quality=q, method=6, alpha_quality=92)
    print(name, im.size, os.path.getsize(os.path.join(OUT, name + '.webp')) // 1024, 'KB', flush=True)


# ---------------------------------------------------------------- Material
def lin(c):
    if isinstance(c, str):
        c = [int(c[i:i + 2], 16) / 255 for i in (1, 3, 5)]
        c = [x / 12.92 if x <= .04045 else ((x + .055) / 1.055) ** 2.4 for x in c]
    return tuple(c)[:3] + (1,)


def mat(color, metal=0, rough=.4, coat=0, trans=0, emit=0, bump=0, bscale=8, stretch=(1, 1, 1), var=0, color2=None, ior=1.45, sheen=0):
    m = bpy.data.materials.new('m')
    m.use_nodes = True
    n = m.node_tree
    b = n.nodes['Principled BSDF']
    b.inputs['Base Color'].default_value = lin(color)
    b.inputs['Metallic'].default_value = metal
    b.inputs['Roughness'].default_value = rough
    b.inputs['Coat Weight'].default_value = coat
    b.inputs['Coat Roughness'].default_value = .08
    b.inputs['Transmission Weight'].default_value = trans
    b.inputs['IOR'].default_value = ior
    b.inputs['Sheen Weight'].default_value = sheen
    if emit:
        b.inputs['Emission Color'].default_value = lin(color)
        b.inputs['Emission Strength'].default_value = emit
    if bump or var:
        tc, mp, no = n.nodes.new('ShaderNodeTexCoord'), n.nodes.new('ShaderNodeMapping'), n.nodes.new('ShaderNodeTexNoise')
        mp.inputs['Scale'].default_value = stretch
        no.inputs['Scale'].default_value = bscale
        no.inputs['Detail'].default_value = 8
        no.inputs['Roughness'].default_value = .62
        n.links.new(tc.outputs['Object'], mp.inputs['Vector'])
        n.links.new(mp.outputs['Vector'], no.inputs['Vector'])
        if bump:
            bp = n.nodes.new('ShaderNodeBump')
            bp.inputs['Strength'].default_value = bump
            bp.inputs['Distance'].default_value = .05
            n.links.new(no.outputs['Fac'], bp.inputs['Height'])
            n.links.new(bp.outputs['Normal'], b.inputs['Normal'])
        if var:
            r = n.nodes.new('ShaderNodeValToRGB')
            r.color_ramp.elements[0].position, r.color_ramp.elements[1].position = .5 - var / 2, .5 + var / 2
            r.color_ramp.elements[0].color, r.color_ramp.elements[1].color = lin(color), lin(color2 or color)
            n.links.new(no.outputs['Fac'], r.inputs['Fac'])
            n.links.new(r.outputs['Color'], b.inputs['Base Color'])
    return m


def wood(a, b, stretch, rough=.42, coat=.25, scale=3.2):
    return mat(a, rough=rough, coat=coat, bump=.16, bscale=scale, stretch=stretch, var=.42, color2=b)


def steel(rough=.24, c='#c9ccd0'):
    return mat(c, metal=1, rough=rough, bump=.05, bscale=40, stretch=(.05, 1, 1))


# ---------------------------------------------------------------- Körper
def put(ob, m, loc=(0, 0, 0), rot=(0, 0, 0), parent=None):
    ob.location = loc
    ob.rotation_euler = tuple(R(x) for x in rot)
    if m:
        ob.data.materials.clear()
        ob.data.materials.append(m)
    if parent:
        ob.parent = parent
    return ob


def mesh(verts, faces, smooth=True):
    me = bpy.data.meshes.new('m')
    me.from_pydata([tuple(v) for v in verts], [], faces)
    me.update()
    if smooth:
        me.shade_smooth()
    o = bpy.data.objects.new('o', me)
    bpy.context.scene.collection.objects.link(o)
    return o


def bevel(o, w, seg=4):
    b = o.modifiers.new('b', 'BEVEL')
    b.width, b.segments, b.limit_method, b.angle_limit = w, seg, 'ANGLE', R(30)
    o.modifiers.new('n', 'WEIGHTED_NORMAL')
    return o


def box(x, y, z, m, loc=(0, 0, 0), rot=(0, 0, 0), r=.05, parent=None):
    a, b, c = x / 2, y / 2, z / 2
    o = mesh([(-a, -b, -c), (a, -b, -c), (a, b, -c), (-a, b, -c), (-a, -b, c), (a, -b, c), (a, b, c), (-a, b, c)],
             [(0, 3, 2, 1), (4, 5, 6, 7), (0, 1, 5, 4), (1, 2, 6, 5), (2, 3, 7, 6), (3, 0, 4, 7)])
    if r:
        bevel(o, r)
    return put(o, m, loc, rot, parent)


def lathe(profile, m, loc=(0, 0, 0), rot=(0, 0, 0), seg=96, parent=None, ribs=0, depth=0):
    """Drehkörper um z aus (Radius, Höhe). ribs/depth: Rändelung."""
    v, f = [], []
    for r, z in profile:
        for i in range(seg):
            a = 2 * math.pi * i / seg
            k = r * (1 - depth * (.5 + .5 * math.cos(a * ribs))) if ribs else r
            v.append((k * math.cos(a), k * math.sin(a), z))
    for j in range(len(profile) - 1):
        for i in range(seg):
            f.append((j * seg + i, j * seg + (i + 1) % seg, (j + 1) * seg + (i + 1) % seg, (j + 1) * seg + i))
    o = mesh(v, f)
    es = o.modifiers.new('e', 'EDGE_SPLIT')
    es.split_angle = R(38)
    return put(o, m, loc, rot, parent)


def plate(pts, thick, m, loc=(0, 0, 0), rot=(0, 0, 0), r=.03, parent=None, holes=()):
    """Flache Form aus einem Umriss (cm), auf Dicke gezogen."""
    cu = bpy.data.curves.new('p', 'CURVE')
    cu.dimensions, cu.fill_mode, cu.extrude, cu.bevel_depth, cu.bevel_resolution = '2D', 'BOTH', max(thick / 2 - r, .001), r, 3
    for ps in (pts, *holes):
        s = cu.splines.new('POLY')
        s.points.add(len(ps) - 1)
        for i, p in enumerate(ps):
            s.points[i].co = (p[0], p[1], 0, 1)
        s.use_cyclic_u = True
    o = bpy.data.objects.new('p', cu)
    bpy.context.scene.collection.objects.link(o)
    return put(o, m, loc, rot, parent)


def rrect(w, h, r, n=8):
    p = []
    for cx, cy, a0 in ((w / 2 - r, h / 2 - r, 0), (-w / 2 + r, h / 2 - r, 90), (-w / 2 + r, -h / 2 + r, 180), (w / 2 - r, -h / 2 + r, 270)):
        p += [(cx + r * math.cos(R(a0 + 90 * i / n)), cy + r * math.sin(R(a0 + 90 * i / n))) for i in range(n + 1)]
    return p


def circle(r, n=64, x=0, y=0):
    return [(x + r * math.cos(2 * math.pi * i / n), y + r * math.sin(2 * math.pi * i / n)) for i in range(n)]


def tube(points, r, m, parent=None, loc=(0, 0, 0), rot=(0, 0, 0), res=8):
    cu = bpy.data.curves.new('t', 'CURVE')
    cu.dimensions, cu.bevel_depth, cu.bevel_resolution, cu.use_fill_caps = '3D', r, res, True
    s = cu.splines.new('NURBS')
    s.points.add(len(points) - 1)
    for i, p in enumerate(points):
        s.points[i].co = (*p, 1)
    s.use_endpoint_u, s.order_u, s.resolution_u = True, 4, 16
    o = bpy.data.objects.new('t', cu)
    bpy.context.scene.collection.objects.link(o)
    return put(o, m, loc, rot, parent)


def text(t, size, m, loc, rot=(0, 0, 0), parent=None, depth=.004, font=None):
    cu = bpy.data.curves.new('x', 'FONT')
    cu.body, cu.size, cu.align_x, cu.align_y, cu.extrude = t, size, 'CENTER', 'CENTER', depth
    o = bpy.data.objects.new('x', cu)
    bpy.context.scene.collection.objects.link(o)
    return put(o, m, loc, rot, parent)


def empty(loc=(0, 0, 0), rot=(0, 0, 0)):
    o = bpy.data.objects.new('e', None)
    bpy.context.scene.collection.objects.link(o)
    o.location, o.rotation_euler = loc, tuple(R(x) for x in rot)
    return o


# ---------------------------------------------------------------- Werkbank
def bench():
    """Tisch mit Schneidematte, 1600 × 900 Entwurfspunkte (64 × 36 cm bei 25 je cm)."""
    sc = scene(64, 36, 30, catcher=False, energy=.62)
    sc.render.film_transparent = False
    for i in range(6):
        w = wood('#3a2415', '#6e4a2c', (.05, 1.3, 1), rough=.5, coat=.1, scale=2.6)
        box(110, 6.94, 2, w, (i * 3.1 - 8, -17.3 + i * 7, -1.02), r=.06)
    box(120, 60, .2, mat('#0b0705', rough=.9), (0, 0, -1.4), r=0)
    green = mat('#1d4a40', rough=.72, bump=.12, bscale=90, var=.5, color2='#235549')
    line = mat('#8fb8a4', rough=.8)
    faint = mat('#3b6e60', rough=.8)
    plate(rrect(45.5, 33.4, 1.1), .24, green, (-7.6, 0, .1), r=.05)
    for i in range(-20, 21):
        box(.022 if i % 5 else .05, 30, .004, line if i % 5 == 0 else faint, (-7.6 + i, 0, .222), r=0)
    for i in range(-15, 16):
        box(40, .022 if i % 5 else .05, .004, line if i % 5 == 0 else faint, (-7.6, i, .222), r=0)
    for i in range(0, 41, 5):
        text(str(i), .5, line, (-27.6 + i, -15.6, .222))
    # Kleinkram am Rand
    p = empty((29.4, -13.6, .36), (0, 0, 74))
    lathe([(0, -7), (.36, -7), (.36, 6), (.1, 7.2), (0, 7.3)], mat('#c9942b', rough=.35, coat=.5), rot=(0, 90, 0), seg=6, parent=p)
    for x, y, a in ((27.4, 14.8, 20), (29.6, 13.6, -35), (28.2, 12.2, 70)):
        c = [(-.9, 0, 0), (-1.2, .35, 0), (-.9, .7, 0), (1, .7, 0), (1.3, .33, 0), (1, 0, 0), (-.6, 0, 0), (-.8, .22, 0), (-.6, .5, 0), (.7, .5, 0)]
        tube(c, .05, steel(.2), loc=(x, y, .07), rot=(0, 0, a), res=4)
    for x, y in ((25.6, 15.8), (30.6, 10.4)):
        lathe([(0, .02), (.42, .02), (.46, .1), (.4, .2), (.12, .3), (.1, .9), (.3, 1.0), (.3, 1.12), (0, 1.16)], mat('#b3261e', rough=.3, coat=.6), (x, y, 0))
    save('bench', 84)


def lightbox():
    """Leuchttisch 36 × 28 cm, Leuchtfläche 33 × 25 cm."""
    scene(39, 31, 26, energy=.8)
    plate(rrect(36, 28, 1.2), 1.5, mat('#d9dcdf', metal=.75, rough=.36, bump=.03, bscale=60, stretch=(.04, 1, 1)), (0, 0, .75), r=.14, holes=[rrect(33, 25, .5)[::-1]])
    plate(rrect(33.3, 25.3, .5), .3, mat((.96, .985, 1.0), rough=.25, emit=1.02), (0, 0, .95), r=.03)
    for x, y in ((-17.2, 13.2), (17.2, 13.2), (-17.2, -13.2), (17.2, -13.2)):
        lathe([(0, 0), (.3, 0), (.3, .06), (.22, .1), (0, .1)], steel(.3), (x * .985, y * .985, 1.5))
    save('lightbox', 88)


def bottles():
    for name, c, dark in (('ink_c', '#00a3d9', 0), ('ink_m', '#d8107a', 0), ('ink_y', '#f5c400', 0), ('ink_k', '#17181b', 0), ('ink_w', '#eef1f3', 1)):
        scene(5.4, 9.2, 46, tilt=52, look=(0, 0, 3.0))
        glass = mat(c, rough=.12, coat=1, bump=.0)
        lathe([(0, .02), (1.62, .02), (1.75, .14), (1.75, 3.7), (1.6, 4.15), (.85, 4.6), (.78, 4.75), (.78, 5.0), (0, 5.0)], glass)
        lathe([(1.765, 1.0), (1.785, 1.02), (1.785, 3.0), (1.765, 3.02)], mat('#f3f0e6', rough=.65))
        lathe([(1.79, 2.5), (1.792, 2.5), (1.792, 2.86), (1.79, 2.86)], mat(c if not dark else '#9aa3ab', rough=.6))
        t = {'ink_c': 'CYAN', 'ink_m': 'MAGENTA', 'ink_y': 'GELB', 'ink_k': 'SCHWARZ', 'ink_w': 'VERDÜNNER'}[name]
        ink = mat('#22262b', rough=.7)
        for i, ch in enumerate(t):
            a = (i - (len(t) - 1) / 2) * (.36 if len(t) < 8 else .3) / 1.79
            text(ch, .46 if len(t) < 8 else .38, ink, (1.795 * math.sin(a), -1.795 * math.cos(a), 1.85), (90, 0, math.degrees(a)))
        lathe([(0, 5.0), (.98, 5.0), (1.02, 5.06), (1.02, 5.75), (.92, 5.86), (.5, 5.9)], mat('#1a1b1d', rough=.38), ribs=28, depth=.05, seg=168)
        lathe([(.46, 5.86), (.52, 6.1), (.62, 6.5), (.62, 7.2), (.45, 7.6), (.2, 7.74), (0, 7.76)], mat('#7a1f1a', rough=.5))
        save(name, 90)


def dropper():
    """Pipette, Spitze unten in der Bildmitte."""
    scene(2.4, 11, 46, tilt=90, look=(0, 0, 5.5), catcher=False)
    lathe([(0, .1), (.07, .1), (.1, .2), (.17, 1.6), (.36, 2.2), (.36, 6.6), (0, 6.6)], mat('#e9f3f6', rough=.05, trans=.75, coat=1))
    lathe([(0, 6.3), (.62, 6.3), (.66, 6.4), (.66, 7.0), (.6, 7.1), (.5, 7.1)], mat('#1a1b1d', rough=.38), ribs=22, depth=.06, seg=132)
    lathe([(.5, 7.1), (.56, 7.4), (.64, 7.9), (.62, 9.2), (.42, 9.9), (.18, 10.1), (0, 10.12)], mat('#7a1f1a', rough=.5))
    save('dropper', 90)


def bowl():
    """Porzellanschale; Innenfläche der Farbe zeichnet die Seite."""
    scene(16, 14, 40, tilt=30, look=(0, .3, .8))
    lathe([(0, .3), (4.6, .3), (5.7, .75), (6.3, 1.5), (6.62, 2.35), (6.75, 2.42), (6.86, 2.35), (6.6, 1.4), (5.9, .5), (4.6, .02), (0, .02)], mat('#f4f3ee', rough=.16, coat=1), seg=160)
    lathe([(6.66, 2.42), (6.76, 2.47), (6.86, 2.40)], mat('#2f5f8f', rough=.2, coat=1), seg=160)
    save('bowl', 90)


def rod():
    """Rührstab aus Glas, Spitze unten links (Anker)."""
    scene(13, 13, 34)
    o = empty((0, 0, 1.3), (0, 0, 45))
    lathe([(0, -8), (.22, -8), (.3, -7.8), (.3, 7.4), (.24, 7.6), (0, 7.7)], mat('#dbe9ee', rough=.06, trans=.55, coat=1), rot=(0, 90, 0), parent=o)
    save('rod', 90)


def squeegee():
    """Siebdruckrakel von oben, 25 cm breit, Gummikante unten."""
    scene(27, 6.4, 30)
    w = wood('#a56a34', '#d09a5c', (.07, 1.4, 1), rough=.36, coat=.5)
    box(25, 2.7, 2.2, w, (0, .8, 2.6), (16, 0, 0), r=.5)
    box(24.6, .75, 1.5, mat('#2c5d8a', rough=.45), (0, -.95, 1.5), (16, 0, 0), r=.06)
    for x in (-9, 0, 9):
        lathe([(0, 0), (.28, 0), (.28, .05), (.2, .1), (0, .1)], steel(.3, '#b98b3a'), (x, .75, 3.71), (16, 0, 0))
    save('squeegee', 90)


def scalpel():
    """Skalpell, Klingenspitze links unten (Anker 6 %, 88 %)."""
    scene(16, 16, 34)
    o = empty((0, 0, .55), (0, 0, 45))
    st = steel(.22)
    plate([(-10, -.05), (-8.6, -.62), (-6.6, -.62), (-6.4, -.3), (-6.4, .42), (-7.4, .44)], .06, steel(.12, '#dfe3e6'), (0, 0, 0), r=.012, parent=o)
    plate([(-9.95, -.08), (-8.58, -.66), (-6.62, -.66), (-6.64, -.5), (-8.5, -.5), (-9.6, -.08)], .062, steel(.05, '#ffffff'), (0, 0, .002), r=.005, parent=o)
    box(3.0, .62, .42, st, (-5.0, .05, 0), r=.12, parent=o)
    box(12.2, .98, .5, st, (2.6, .05, 0), r=.2, parent=o)
    for i in range(26):
        box(.12, 1.02, .54, steel(.4, '#8d9196'), (-2.7 + i * .24, .05, 0), r=.03, parent=o)
    text('No. 11', .5, mat('#6b6f74', metal=1, rough=.6), (6.3, .05, .256), parent=o)
    save('scalpel', 90)


def ruler():
    """Stahllineal, 34 cm, waagerecht, Schnittkante unten."""
    scene(36, 4.4, 30)
    plate(rrect(34.4, 3.0, .18), .14, steel(.3, '#d3d6d9'), (0, 0, .09), r=.03, holes=[circle(.42, x=16.3)[::-1]])
    ink = mat('#1b1c1e', rough=.6)
    for i in range(0, 321):
        l = .95 if i % 10 == 0 else (.68 if i % 5 == 0 else .42)
        box(.022, l, .003, ink, (-16.6 + i * .1, -1.5 + .06 + l / 2, .162), r=0)
        if i % 10 == 0:
            text(str(i // 10), .46, ink, (-16.6 + i * .1, -.22, .162), depth=.001)
    text('mm  ROSTFREI', .3, ink, (13.6, .95, .162), depth=.001)
    save('ruler', 90)


def stamp():
    """Handstempel schräg von oben; Stempelplatte in Bildmitte unten."""
    scene(9.6, 12.4, 42, tilt=38, look=(0, .6, 3.2))
    w = wood('#5b2412', '#8a4322', (1.2, 1.2, .12), rough=.25, coat=1, scale=2.4)
    lathe([(0, .5), (3.0, .5), (3.06, .56), (3.06, 1.1), (2.95, 1.2), (1.5, 1.45), (1.05, 1.9), (.85, 2.7), (.95, 3.6), (1.45, 4.6), (1.75, 5.6), (1.7, 6.5), (1.3, 7.2), (.7, 7.5), (0, 7.58)], w, seg=128)
    lathe([(3.07, .72), (3.1, .74), (3.1, .92), (3.07, .94)], steel(.2, '#c79a3f'), seg=128)
    lathe([(0, .05), (2.9, .05), (2.95, .1), (2.95, .5), (0, .5)], mat('#7d1f22', rough=.7), seg=128)
    save('stamp', 90)


def inkpad():
    """Offenes Stempelkissen von oben."""
    scene(15, 11, 34)
    tin = mat('#20242a', metal=.6, rough=.35, coat=.4)
    plate(rrect(13, 9, .9), 1.1, tin, (0, 0, .56), r=.1, holes=[rrect(11.8, 7.8, .5)[::-1]])
    plate(rrect(12, 8, .5), .5, mat('#17305e', rough=.95, bump=.9, bscale=34, var=.6, color2='#0e2147', sheen=.3), (0, 0, .62), r=.16)
    save('inkpad', 88)


def pen():
    """Füller, Federspitze links unten (Anker)."""
    scene(15, 15, 34)
    o = empty((0, 0, 1.0), (0, 0, 45))
    body = mat('#12151b', rough=.14, coat=1)
    gold = steel(.16, '#d9ab4a')
    plate([(-9.2, 0), (-8.2, -.32), (-6.9, -.44), (-6.4, -.3), (-6.4, .3), (-6.9, .44), (-8.2, .32)], .05, gold, (0, 0, .12), r=.02, parent=o)
    box(1.6, .02, .055, mat('#2a2015', rough=.6), (-8.2, 0, .125), r=0, parent=o)
    lathe([(0, -6.9), (.34, -6.9), (.44, -6.4), (.5, -4.2), (0, -4.2)], body, rot=(0, 90, 0), parent=o)
    lathe([(.52, -4.2), (.56, -4.18), (.56, -4.0), (.52, -3.98)], gold, rot=(0, 90, 0), parent=o)
    lathe([(0, -4), (.55, -4), (.64, -2), (.66, 3), (.6, 7), (.4, 8.4), (0, 8.6)], body, rot=(0, 90, 0), parent=o)
    for z in (2.0, 2.35):
        lathe([(.655, z), (.685, z + .03), (.685, z + .2), (.655, z + .23)], gold, rot=(0, 90, 0), parent=o)
    save('pen', 90)


def heatgun():
    """Heißluftpistole von oben, Düse links (Anker 5 %, 40 %)."""
    scene(25, 19, 28)
    red, dark = mat('#a32018', rough=.38, coat=.5), mat('#1c1d20', rough=.55)
    o = empty((2.0, 2.6, 3.0), (0, 0, 0))
    lathe([(1.0, -13.2), (1.12, -13.25), (1.2, -13.1), (1.2, -10.4), (1.65, -9.6), (1.65, -8.4), (0, -8.4)], steel(.32, '#a9a49b'), rot=(0, 90, 0), parent=o)
    lathe([(0, -13), (1.0, -13), (1.0, -12.9)], mat('#3a1208', rough=.8, emit=.0), rot=(0, 90, 0), parent=o)
    lathe([(0, -8.5), (1.9, -8.5), (2.0, -8.3), (2.0, -7.2), (1.95, -7.0)], dark, rot=(0, 90, 0), parent=o)
    lathe([(1.95, -7.1), (2.3, -6.4), (2.55, -4), (2.6, 3), (2.45, 6), (2.0, 7.4), (1.0, 7.9), (0, 7.9)], red, rot=(0, 90, 0), parent=o)
    for i in range(7):
        box(.22, 3.3, .3, dark, (4.2 + i * .42 - 1, 0, 2.38 - max(0, i - 3) * .1), r=.05, parent=o)
    text('2000 W', .85, mat('#f2efe8', rough=.5), (-2.6, .2, 2.57), parent=o)
    g = plate([(-1.4, 1), (1.7, 1), (3.0, -8.6), (2.5, -9.6), (-.3, -9.8), (-.9, -9.0)], 3.0, red, (2.4, -1.4, -.2), r=.7, parent=o)
    plate([(-.7, -2.8), (1.7, -2.8), (2.4, -8.0), (-.2, -8.2)], 3.1, dark, (2.4, -1.4, -.2), r=.5, parent=o)
    box(.8, 1.8, 1.2, dark, (.75, -3.6, -.1), (0, 0, 8), r=.25, parent=o)
    save('heatgun', 90)


def loupe():
    """Lupe: Ring mit freier Mitte, Griff nach rechts unten."""
    scene(22, 22, 32)
    lathe([(6.1, .9), (6.16, .6), (6.45, .5), (6.72, .6), (6.78, .95), (6.6, 1.3), (6.3, 1.32), (6.1, .9)], steel(.18, '#c9a45a'), (-2.6, 2.6, .5), seg=160)
    o = empty((2.35, -2.35, 1.45), (0, 0, -45))
    lathe([(0, -.3), (.42, -.3), (.46, 1.0), (.62, 1.1), (.62, 1.5), (0, 1.5)], steel(.2, '#c9a45a'), rot=(0, 90, 0), parent=o)
    lathe([(0, 1.5), (.62, 1.5), (.8, 2.4), (.72, 4), (.9, 7.4), (.82, 8.8), (.5, 9.3), (0, 9.4)], wood('#2a120a', '#52281a', (1.4, 1.4, .14), rough=.22, coat=1), rot=(0, 90, 0), parent=o)
    save('loupe', 90)


def tweezers():
    """Pinzette, Spitze links unten (Anker)."""
    scene(14, 14, 34)
    o = empty((0, 0, .8), (0, 0, 45))
    st = steel(.2)
    for s in (1, -1):
        p = [(-8.6, .05), (-5.5, .22), (-2, .62), (2, .78), (6, .5), (7.8, .12), (7.8, -.06), (6, .18), (2, .4), (-2, .26), (-5.5, .04), (-8.6, -.02)]
        plate([(x, y * s) for x, y in (p if s > 0 else p[::-1])], .55, st, (0, .02 * s, 0), r=.05, parent=o)
    for i in range(12):
        box(.1, .1, .58, steel(.4, '#8d9196'), (-1.4 + i * .28, .66, 0), r=.02, parent=o)
        box(.1, .1, .58, steel(.4, '#8d9196'), (-1.4 + i * .28, -.66, 0), r=.02, parent=o)
    save('tweezers', 90)


def spreader():
    """Folienrakel mit Filzkante unten."""
    scene(13, 10, 34)
    plate(rrect(11, 7.2, .7), .35, mat('#2f7fc0', rough=.3, coat=.8), (0, .5, 1.0), (8, 0, 0), r=.12)
    text('FOLIE', 1.1, mat('#e9f2fa', rough=.5), (0, .9, 1.24), (8, 0, 0))
    box(11, .9, .6, mat('#24272b', rough=1, bump=.8, bscale=50, sheen=.6), (0, -3.0, .5), (8, 0, 0), r=.15)
    save('spreader', 90)


def laminator():
    """Laminiergerät von oben, Einzug unten. 34 × 13 cm."""
    scene(37, 15.5, 27)
    body, dark = mat('#d6d9dc', rough=.45, bump=.04, bscale=120), mat('#23262b', rough=.4)
    box(34, 11.4, 5.4, body, (0, .6, 2.7), r=.9)
    box(33.9, .6, 5.0, dark, (0, 3.4, 2.75), r=.1)
    box(24.4, 1.5, .5, dark, (-3.4, -4.1, 5.24), r=.18)
    box(23.4, .5, .3, mat('#050506', rough=.9), (-3.4, -4.1, 5.42), r=.08)
    box(7.6, 8.2, .3, dark, (12.2, -.9, 5.36), r=.22)
    for i in range(16):
        box(20, .16, .3, mat('#9fa4a9', rough=.6), (-4.2, 1.0 + i * .16 * 2 - 1.6, 5.3), r=.05) if i < 9 else None
    text('THERMOLAM  A4', .95, mat('#5d646b', rough=.6), (-9.2, 5.0, 5.42))
    save('laminator', 90)


def knob():
    """Drehknopf mit Marke nach oben, 5 cm."""
    scene(6.4, 6.4, 40)
    lathe([(0, 0), (2.5, 0), (2.56, .1), (2.45, 1.5), (2.3, 1.72), (0, 1.8)], mat('#2a2d32', rough=.4, coat=.3), ribs=40, depth=.05, seg=240)
    lathe([(0, 1.79), (1.9, 1.79), (1.9, 1.86), (0, 1.9)], steel(.3), seg=128)
    box(.3, 1.5, .1, mat('#e8442e', rough=.4, emit=.4), (0, 1.25, 1.9), r=.04)
    save('knob', 90)


def roller():
    """Gummiwalze (Andruckrolle) mit Griff nach rechts unten; Walze waagerecht."""
    scene(19, 17, 30)
    rub = mat('#26282c', rough=.55, coat=.2)
    lathe([(0, -5), (1.35, -5), (1.45, -4.9), (1.45, 4.9), (1.35, 5), (0, 5)], rub, (-2.4, 3.6, 1.5), (0, 90, 0))
    tube([(-7.6, 3.6, 1.5), (-8.2, 3.6, 1.6), (-8.3, 2, 2.2), (-7.4, .2, 2.6), (-2.4, -.4, 2.8), (-1.6, -1.2, 2.8), (-.6, -2.0, 2.8)], .22, steel(.22))
    tube([(2.8, 3.6, 1.5), (3.2, 3.6, 1.5)], .22, steel(.22))
    tube([(-7.8, 3.6, 1.5), (-7.2, 3.6, 1.5)], .22, steel(.22))
    o = empty((-.6, -2.0, 2.8), (0, 0, -42))
    lathe([(0, 0), (.7, 0), (.9, 1), (.75, 3), (.95, 6.4), (.8, 7.8), (0, 8.2)], wood('#a4351f', '#c04a2c', (1, 1, .1), rough=.25, coat=1), rot=(0, 90, 0), parent=o)
    save('roller', 90)


ALL = dict(bench=bench, lightbox=lightbox, bottles=bottles, dropper=dropper, bowl=bowl, rod=rod, squeegee=squeegee, scalpel=scalpel, ruler=ruler, stamp=stamp, inkpad=inkpad,
           pen=pen, heatgun=heatgun, loupe=loupe, tweezers=tweezers, spreader=spreader, laminator=laminator, knob=knob, roller=roller)
if __name__ == '__main__':
    for n in sys.argv[1:] or ALL:
        ALL[n]()
