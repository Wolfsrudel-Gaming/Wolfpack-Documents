"""Rendert Dienstmarken, Lederetui, Chip und Passwappen mit Blender/Cycles aus den Höhenfeldern in textures.py.
Aufruf: python3 bin/cards/render3d.py [namensteil]   (braucht das Python-Modul bpy, dazu numpy, scipy, pillow)"""
import math, os, sys, tempfile
import bpy
import numpy as np
from PIL import Image
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import textures as T
from scipy.ndimage import gaussian_filter as blur, distance_transform_edt as edt

U = .1  # 1 mm = 0,1 Blender-Einheiten
TMP = tempfile.mkdtemp()


def studio(strength=1.0, warm=1.0):
    """Studioumgebung als Panorama: Softboxen, heller Himmel, dunkler Horizont."""
    w, h = 1024, 512
    u, v = np.meshgrid((np.arange(w) + .5) / w, (np.arange(h) + .5) / h)
    az, el = (u - .5) * 360, (v - .5) * 180  # el −90…90
    box = lambda a, e, da, de, s: s / (1 + np.exp((np.abs((az - a + 180) % 360 - 180) - da) / 1.6)) / (1 + np.exp((np.abs(el - e) - de) / 1.6))
    L = .30 + .55 * np.clip(el / 90, 0, 1) ** 1.2
    L = L + box(125, 58, 34, 15, 5.0) + box(-60, 48, 22, 10, 2.4) + box(30, 30, 70, 5, 1.6) + box(-140, 32, 24, 8, 1.8)
    L = np.where(el < 6, L * .12, L)
    img = np.stack([L * warm, L * (.98 * .5 + .5 * warm), L * (2 - warm), np.ones_like(L)], -1)
    im = bpy.data.images.new('studio', w, h, float_buffer=True)
    im.pixels.foreach_set(img.astype('f').ravel())
    im.pack()
    wd = bpy.data.worlds.new('w')
    bpy.context.scene.world = wd
    wd.use_nodes = True
    n = wd.node_tree
    e = n.nodes.new('ShaderNodeTexEnvironment')
    e.image = im
    bg = n.nodes.get('Background') or n.nodes.new('ShaderNodeBackground')
    bg.inputs['Strength'].default_value = strength
    n.links.new(e.outputs['Color'], bg.inputs['Color'])
    out = n.nodes.get('World Output') or n.nodes.new('ShaderNodeOutputWorld')
    n.links.new(bg.outputs['Background'], out.inputs['Surface'])


def reset(w, h, px, samples):
    bpy.ops.wm.read_factory_settings(use_empty=True)
    sc = bpy.context.scene
    sc.render.engine = 'CYCLES'
    sc.cycles.device = 'CPU'
    sc.cycles.samples = samples
    sc.cycles.use_denoising = True
    sc.cycles.max_bounces = 6
    sc.render.film_transparent = True
    sc.render.resolution_x, sc.render.resolution_y = round(w * px), round(h * px)
    sc.render.image_settings.file_format = 'PNG'
    sc.render.image_settings.color_mode = 'RGBA'
    sc.view_settings.view_transform = 'Standard'
    cam = bpy.data.cameras.new('c')
    cam.type = 'ORTHO'
    cam.ortho_scale = max(w, h) * U
    ob = bpy.data.objects.new('c', cam)
    ob.location = (0, 0, 20)
    sc.collection.objects.link(ob)
    sc.camera = ob
    return sc


def relief(H, mask, px, attrs, mat):
    """Höhenfeld (mm) als Netz; attrs: Name → Feld, als Punktattribut für das Material."""
    h, w = H.shape
    X, Y = np.meshgrid(((np.arange(w) + .5) / px - w / px / 2) * U, -((np.arange(h) + .5) / px - h / px / 2) * U)
    idx = np.arange(h * w).reshape(h, w)
    q = np.stack([idx[1:, :-1], idx[1:, 1:], idx[:-1, 1:], idx[:-1, :-1]], -1)
    keep = mask[1:, :-1] & mask[1:, 1:] & mask[:-1, 1:] & mask[:-1, :-1]
    f = q[keep]
    used = np.zeros(h * w, bool)
    used[f.ravel()] = True
    new = np.cumsum(used) - 1
    co = np.stack([X, Y, H * U], -1).reshape(-1, 3)[used].astype('f')
    f = new[f]
    me = bpy.data.meshes.new('m')
    me.vertices.add(len(co))
    me.vertices.foreach_set('co', co.ravel())
    me.loops.add(f.size)
    me.loops.foreach_set('vertex_index', f.ravel().astype('i'))
    me.polygons.add(len(f))
    me.polygons.foreach_set('loop_start', np.arange(0, f.size, 4, dtype='i'))
    for k, v in attrs.items():
        me.attributes.new(k, 'FLOAT', 'POINT').data.foreach_set('value', v.reshape(-1)[used].astype('f'))
    me.update(calc_edges=True)
    me.shade_smooth()
    ob = bpy.data.objects.new('m', me)
    bpy.context.scene.collection.objects.link(ob)
    me.materials.append(mat)
    return ob


class Mat:
    def __init__(self):
        self.m = bpy.data.materials.new('x')
        self.m.use_nodes = True
        self.t = self.m.node_tree
        self.b = next(n for n in self.t.nodes if n.type == 'BSDF_PRINCIPLED')

    def attr(self, name):
        n = self.t.nodes.new('ShaderNodeAttribute')
        n.attribute_name = name
        return n.outputs['Fac']

    def mix(self, fac, a, b):
        n = self.t.nodes.new('ShaderNodeMix')
        n.data_type = 'RGBA'
        i = [x for x in n.inputs if x.type == 'RGBA']
        self.t.links.new(fac, n.inputs[0])
        for s, v in zip(i, (a, b)):
            self.t.links.new(v, s) if hasattr(v, 'links') else setattr(s, 'default_value', (*v, 1))
        return next(x for x in n.outputs if x.type == 'RGBA')

    def ramp(self, src, a, b, c, d):
        n = self.t.nodes.new('ShaderNodeMapRange')
        self.t.links.new(src, n.inputs[0])
        for i, v in enumerate((a, b, c, d)):
            n.inputs[i + 1].default_value = v
        return n.outputs[0]

    def noise(self, scale, detail=4, stretch=None):
        co = self.t.nodes.new('ShaderNodeTexCoord').outputs['Object']
        if stretch:
            mp = self.t.nodes.new('ShaderNodeMapping')
            mp.inputs['Scale'].default_value = stretch
            self.t.links.new(co, mp.inputs[0])
            co = mp.outputs[0]
        n = self.t.nodes.new('ShaderNodeTexNoise')
        n.inputs['Scale'].default_value, n.inputs['Detail'].default_value = scale, detail
        self.t.links.new(co, n.inputs['Vector'])
        return next(o for o in n.outputs if o.name in ('Fac', 'Factor'))

    def set(self, name, v):
        s = self.b.inputs[name]
        self.t.links.new(v, s) if hasattr(v, 'links') else setattr(s, 'default_value', (*v, 1) if isinstance(v, tuple) else v)
        return self

    def bump(self, src, strength, dist=.002):
        n = self.t.nodes.new('ShaderNodeBump')
        n.inputs['Strength'].default_value, n.inputs['Distance'].default_value = strength, dist
        self.t.links.new(src, n.inputs['Height'])
        self.t.links.new(n.outputs[0], self.b.inputs['Normal'])
        return self


def shoot(sc):
    sc.render.filepath = os.path.join(TMP, 'r.png')
    bpy.ops.render.render(write_still=True)
    return np.asarray(Image.open(sc.render.filepath).convert('RGBA'), float) / 255


def ao_of(H, px, r):
    return np.clip(1 - 1.5 * np.clip(blur(H, r * px) - H, 0, 1) - .8 * np.clip(blur(H, r * .3 * px) - H, 0, 1), 0, 1)


GOLD, SILVER = (1.0, .63, .20), (.80, .82, .85)


def badge(name):
    _, shape, met = name.split('_')
    px, out = 24, 20
    H, M, en = T.badge_height(shape, px)
    H = blur(H, px * .03)
    sc = reset(52, 52, out, 72)
    studio(1.05, 1.03 if met == 'gold' else .99)
    m = Mat()
    ao = m.attr('ao')
    base = m.mix(m.ramp(ao, .35, .95, 0, 1), (.10, .05, .012) if met == 'gold' else (.05, .055, .065), GOLD if met == 'gold' else SILVER)
    e = m.attr('en')
    m.set('Base Color', m.mix(e, base, (0, 0, 0)))
    m.set('Metallic', m.ramp(e, .4, .6, 1, 0))
    grain = m.noise(3.2, 6)
    m.set('Roughness', m.ramp(grain, .35, .7, .13, .30)).set('Coat Weight', m.ramp(e, .4, .6, 0, 1)).set('Coat Roughness', .03)
    m.bump(m.noise(55, 3, (1, .12, 1)), .10, .004)
    relief(H, M, px, {'ao': ao_of(H, px, .5), 'en': en.astype(float)}, m.m)
    bpy.ops.mesh.primitive_plane_add(size=30, location=(0, 0, .02))
    bpy.context.object.is_shadow_catcher = True
    sun = bpy.data.lights.new('k', 'AREA')
    sun.energy, sun.size = 260, 2.5
    so = bpy.data.objects.new('k', sun)
    so.location = (-3.4, 5.2, 7.5)
    so.rotation_euler = (math.atan2(5.2, 7.5) * -1, math.atan2(-3.4, 7.5), 0)
    sc.collection.objects.link(so)
    r = shoot(sc)
    # Emaille bleibt durchsichtig (die Behördenfarbe liegt darunter): nur Glanz und Kantenschatten
    k = out / px
    E = np.asarray(Image.fromarray((blur(en.astype(float), .6) * 255).astype('uint8')).resize(r.shape[1::-1], Image.LANCZOS), float) / 255
    d = edt(E > .5) / out
    gl = np.clip(r[..., :3].mean(-1) - .20, 0, 1)  # gleichmäßigen Himmelsanteil abziehen, sonst wirkt die Farbe milchig
    dark = np.clip(.62 * T.ss(.75, 0, d) + .06, 0, 1)
    ea = np.maximum(gl * .85, dark * (1 - gl))
    ec = np.clip(gl * .85 / np.maximum(gl * .85 + dark * (1 - gl), 1e-3), 0, 1)
    E = E[..., None]
    rgb = r[..., :3] * (1 - E) + ec[..., None] * E
    T.save(name, rgb, r[..., 3] * (1 - E[..., 0]) + ea * E[..., 0], 88)


def leather(name):
    px, w, h = 17, 85.6, 54
    H, th = T.leather_height(px)
    H = blur(H, .8)
    sc = reset(w, h, px, 56)
    studio(.75, 1.02)
    m = Mat()
    t = m.ramp(m.attr('th'), .05, .3, 0, 1)
    hide = m.mix(m.ramp(m.attr('ao'), .3, 1, 0, 1), (.006, .0045, .004), (.034, .024, .019))
    m.set('Base Color', m.mix(t, hide, (.42, .28, .14))).set('Roughness', m.ramp(m.noise(2.2, 5), .3, .7, .34, .56)).set('Specular IOR Level', .42)
    m.bump(m.noise(60, 3), .12, .004)
    relief(H, np.ones(H.shape, bool), px, {'ao': ao_of(H, px, .25), 'th': th}, m.m)
    r = shoot(sc)
    rgb = r[..., :3]
    e = r[..., 3:]
    T.save(name, rgb + (1 - e) * .02, q=80)


def chip(name):
    px, w, h = 44, 12.4, 10.2
    H, M, gap = T.chip_height(px)
    H = blur(H, px * .02)
    sc = reset(w, h, 34, 72)
    studio(1.0, 1.02)
    m = Mat()
    m.set('Base Color', m.mix(m.attr('gap'), (1.0, .70, .32), (.05, .03, .01))).set('Metallic', 1.0).set('Roughness', m.ramp(m.noise(9, 4, (1, .08, 1)), .3, .7, .22, .40))
    m.bump(m.noise(26, 3, (1, .05, 1)), .25, .003)
    relief(H, M, px, {'gap': blur(gap.astype(float), 1)}, m.m)
    r = shoot(sc)
    T.save(name, r[..., :3], r[..., 3], 88)


def crest(name):
    """Goldgeprägtes Wappen des Passeinbands (ohne Schrift; die steht als Text darüber)."""
    px, size = 34, 40
    X, Y = T.grid(size, size, px)
    X, Y = X - 20, Y - 20
    R, A = np.hypot(X, Y), np.arctan2(X, -Y)
    f = lambda polys: T.polymask(X.shape, px, polys, 20, 20) > .5
    M = (np.abs(R - 18.4) < .28) | (np.abs(R - 12.9) < .22) | (np.hypot(R - 17.7, ((A / T.TAU * 96) % 1 - .5) * T.TAU * 17.7 / 96) < .24)
    # Strahlenkranz, Stern, Berge, Wellen
    M |= (R < 12.1) & (R > 6.6) & (np.abs((A / T.TAU * 40) % 1 - .5) < .17 * (1 - (R - 6.6) / 9)) & (Y < 3.2)
    star = f([[(x, y - 3.4) for x, y in T.star_poly(5.2, 2.05, 5)]])
    hills = f([[(-11.9, 5.4), (-8, 1.2), (-6, 3.1), (-3.4, -.4), (-1.2, 2.8), (.8, 1.1), (4.2, -2.4), (6.4, 1.6), (8, .4), (11.9, 5.4)]]) & (R < 12.1)
    sea = (R < 12.1) & (Y > 5.9) & (np.abs(((Y + .22 * np.sin(X * 1.4)) / 1.05) % 1 - .5) < .27)
    clear = edt(~star) / px > .55
    M = (M & clear & ~(edt(~hills) / px < .5)) | star | hills | sea
    H = np.minimum(edt(M) / px * .5, .22) + np.where(star, np.minimum(edt(star) / px * .55, .8), 0) + np.where(hills, np.minimum(edt(hills) / px * .3, .7) + .10 * T.noise(X.shape, 1.3 * px, 5, 3), 0)
    H = blur(H, 1.2)
    sc = reset(size, size, 17, 72)
    studio(1.0, 1.04)
    m = Mat()
    m.set('Base Color', (1.0, .62, .20)).set('Metallic', 1.0).set('Roughness', m.ramp(m.noise(7, 5), .3, .7, .24, .46))
    m.bump(m.noise(40, 4), .35, .006)
    relief(H, M, px, {}, m.m)
    r = shoot(sc)
    T.save(name, r[..., :3], r[..., 3] * .96, 86)


JOBS = {f'badge_{s}_{m}': badge for s in T.SHAPES for m in ('gold', 'silver')} | {'leather': leather, 'chip': chip, 'crest': crest}
if __name__ == '__main__':
    for n, f in JOBS.items():
        if len(sys.argv) < 2 or any(a in n for a in sys.argv[1:]):
            f(n)
