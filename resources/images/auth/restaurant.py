"""
The 3D restaurant on the account pages, modelled and rendered with Blender.

Writes two pictures: the scene with every brand-coloured part left white, and a mask of those parts.
The page lays the brand colour over the mask, so the picture follows whatever colour is set in the theme.

    pip install bpy==5.2.6 pillow --extra-index-url https://download.blender.org/pypi/
    python restaurant.py <output folder> [width] [samples]

It takes about 10 minutes at full size; `restaurant.py preview 800 20` gives a rough look in under one.
"""
import math
import os
import random
import sys

import bpy  # first, because it provides bmesh and mathutils
import bmesh
from mathutils import Matrix, Vector
from PIL import Image, ImageChops, ImageDraw

OUT = os.path.abspath(sys.argv[1])
WIDTH = int(sys.argv[2]) if len(sys.argv) > 2 else 1440
SAMPLES = int(sys.argv[3]) if len(sys.argv) > 3 else 128
HEIGHT = round(WIDTH * 0.8)

bpy.ops.wm.read_factory_settings(use_empty=True)
scene = bpy.context.scene
random.seed(4)


# Materials -----------------------------------------------------------------------------------------------------------

def material(name, colour, rough=0.55, metal=0.0, glow=0.0):
    value = colour.lstrip('#')
    linear = [((c / 255) / 12.92 if c / 255 <= 0.04045 else ((c / 255 + 0.055) / 1.055) ** 2.4) for c in bytes.fromhex(value)]
    m = bpy.data.materials.new(name)
    node = m.node_tree.nodes['Principled BSDF']
    node.inputs['Base Color'].default_value = (*linear, 1)
    node.inputs['Roughness'].default_value = rough
    node.inputs['Metallic'].default_value = metal
    if glow:
        node.inputs['Emission Color'].default_value = (*linear, 1)
        node.inputs['Emission Strength'].default_value = glow
    return m


BRAND = material('brand', '#FAFAFA', 0.5)
BRAND_LIT = material('brand lit', '#FAFAFA', 0.5, glow=0.25)
WHITE = material('white', '#F6F4F1')
WALL = material('wall', '#F1EEEA', 0.8)
TILE = material('tile', '#FBFAF8', 0.25)
SAGE = [material(f'sage {i}', c, 0.3) for i, c in enumerate(('#A9C2B4', '#B3CABD', '#A1BBAC'))]
NAVY = material('navy', '#2B2C4E', 0.45)
INK = material('ink', '#1F1F39', 0.5)
GREY = material('grey', '#C9C8D2', 0.5)
OAK = [material(f'oak {i}', c, 0.6) for i, c in enumerate(('#E3C7A4', '#DFC19C', '#E7CDAD'))]
WOOD = material('wood', '#C99B6B', 0.5)
STEEL = material('steel', '#C6CAD3', 0.28, 0.85)
LEAF = [material(f'leaf {i}', c, 0.5) for i, c in enumerate(('#5E8F63', '#73A376', '#4B7A55'))]
POT = material('pot', '#E9E2DA', 0.6)
TOMATO = material('tomato', '#D9584A', 0.4)
CHEESE = material('cheese', '#F0C25E', 0.45)
GLASS = material('glass', '#BFD9E6', 0.1)
SKIN = [material(f'skin {i}', c, 0.55) for i, c in enumerate(('#8A5A3C', '#E3B08D', '#5E3B28', '#C68A62'))]
HAIR = [material(f'hair {i}', c, 0.6) for i, c in enumerate(('#2A211E', '#5A3A28', '#1E1A1C', '#3A2A24'))]
CLOTH = [material(f'cloth {i}', c, 0.75) for i, c in enumerate(('#7C86B8', '#E8DCC8', '#8FB3A3', '#494C7D'))]


# Shapes --------------------------------------------------------------------------------------------------------------

def finish(obj, mat, bevel=0.0, parent=None):
    obj.data.materials.append(mat)
    if bevel:
        mod = obj.modifiers.new('bevel', 'BEVEL')
        mod.width, mod.segments, mod.limit_method = bevel, 4, 'ANGLE'
    for face in obj.data.polygons:
        face.use_smooth = True
    mod = obj.modifiers.new('normals', 'WEIGHTED_NORMAL')
    mod.keep_sharp = True
    obj.parent = parent
    return obj


def solid(build, x, y, z, turn):
    """An object from a bmesh builder. Much faster than Blender's own "add" operators in a scene this size."""
    mesh, bm = bpy.data.meshes.new('solid'), bmesh.new()
    build(bm)
    bm.to_mesh(mesh)
    bm.free()
    obj = bpy.data.objects.new('solid', mesh)
    scene.collection.objects.link(obj)
    obj.location, obj.rotation_euler = (x, y, z), [math.radians(a) for a in turn]
    return obj


def group(x=0, y=0, z=0, turn=0, scale=1):
    empty = bpy.data.objects.new('group', None)
    scene.collection.objects.link(empty)
    empty.location, empty.rotation_euler, empty.scale = (x, y, z), (0, 0, math.radians(turn)), (scale,) * 3
    return empty


def box(x, y, z, sx, sy, sz, mat, bevel=0.03, parent=None, turn=(0, 0, 0)):
    """A rounded box, placed by the middle of its underside."""
    obj = solid(lambda bm: bmesh.ops.create_cube(bm, size=1, matrix=Matrix.Diagonal((sx, sy, sz, 1))), x, y, z + sz / 2, turn)
    return finish(obj, mat, min(bevel, sx / 2.01, sy / 2.01, sz / 2.01), parent)


def cylinder(x, y, z, r, h, mat, bevel=0.02, parent=None, top=None, turn=(0, 0, 0)):
    obj = solid(lambda bm: bmesh.ops.create_cone(bm, cap_ends=True, segments=64, radius1=r, radius2=r if top is None else top, depth=h), x, y, z + h / 2, turn)
    return finish(obj, mat, min(bevel, h / 2.01, r / 2.01), parent)


def ball(x, y, z, r, mat, scale=(1, 1, 1), parent=None, turn=(0, 0, 0)):
    obj = solid(lambda bm: bmesh.ops.create_uvsphere(bm, u_segments=40, v_segments=20, radius=r), x, y, z, turn)
    obj.scale = scale
    return finish(obj, mat, 0, parent)


def outline(points, depth, mat, parent, bevel=0.01):
    """A flat shape in the x/z plane, given thickness towards the viewer."""
    mesh = bpy.data.meshes.new('outline')
    n = len(points)
    mesh.from_pydata([(x, 0, z) for x, z in points] + [(x, depth, z) for x, z in points], [],
                     [list(range(n)), list(range(2 * n - 1, n - 1, -1))] + [[i, i + n, (i + 1) % n + n, (i + 1) % n] for i in range(n)])
    obj = bpy.data.objects.new('outline', mesh)
    scene.collection.objects.link(obj)
    return finish(obj, mat, bevel, parent)


def digit(text, x, y, z, size, mat, parent):
    curve = bpy.data.curves.new('digit', 'FONT')
    curve.body, curve.size, curve.extrude, curve.align_x, curve.align_y = str(text), size, 0.006, 'CENTER', 'CENTER'
    curve.offset = size * 0.018
    obj = bpy.data.objects.new('digit', curve)
    scene.collection.objects.link(obj)
    curve.materials.append(mat)
    obj.location, obj.rotation_euler, obj.parent = (x, y, z), (math.radians(90), 0, 0), parent
    return obj


# Furniture and people ------------------------------------------------------------------------------------------------

def chair(x, y, turn, mat, legs, parent):
    c = group(x, y, 0, turn)
    c.parent = parent
    box(0, 0, 0.43, 0.56, 0.54, 0.1, mat, 0.045, c)
    box(0, 0.25, 0.6, 0.56, 0.085, 0.42, mat, 0.04, c, (-8, 0, 0))
    for sx in (-0.21, 0.21):
        cylinder(sx, -0.2, 0, 0.03, 0.45, legs, 0.005, c)
        cylinder(sx, 0.21, 0, 0.03, 0.66, legs, 0.005, c)
    return c


def guest(x, y, turn, i, parent):
    g = group(x, y, 0.5, turn)
    g.parent = parent
    cylinder(0, 0.02, 0, 0.23, 0.56, CLOTH[i], 0.12, g, top=0.15)
    for side in (-1, 1):
        ball(side * 0.2, -0.16, 0.3, 0.075, CLOTH[i], (1, 2.5, 1), g, (18, 0, side * 14))
        ball(side * 0.155, -0.36, 0.265, 0.062, SKIN[i], (1, 1, 1), g)
    ball(0, 0, 0.73, 0.185, SKIN[i], (1, 1, 1.06), g)
    ball(0, 0.035, 0.775, 0.198, HAIR[i], (1, 0.95, 0.94), g)
    if i % 2:
        ball(0, 0.14, 0.95, 0.09, HAIR[i], (1, 1, 1), g)


def plate(x, y, z, parent, food=0):
    cylinder(x, y, z, 0.13, 0.03, TILE, 0.012, parent, top=0.19)
    if food == 0:
        for a, m in ((0, LEAF[1]), (120, TOMATO), (240, CHEESE)):
            ball(x + 0.065 * math.cos(math.radians(a)), y + 0.065 * math.sin(math.radians(a)), z + 0.045, 0.06, m, (1, 1, 0.75), parent)
    else:
        cylinder(x, y, z + 0.025, 0.15, 0.03, WOOD, 0.012, parent)
        cylinder(x, y, z + 0.04, 0.125, 0.025, CHEESE, 0.008, parent)
        for a in range(0, 360, 72):
            cylinder(x + 0.075 * math.cos(math.radians(a)), y + 0.075 * math.sin(math.radians(a)), z + 0.055, 0.027, 0.018, TOMATO, 0.006, parent)


def drink(x, y, z, parent, mat):
    cylinder(x, y, z, 0.05, 0.16, mat, 0.012, parent, top=0.062)
    cylinder(x, y, z + 0.155, 0.05, 0.012, WHITE, 0.004, parent)


def table(number, x, y, round_top=True, brand=False, guests=(), turn=0):
    t = group(x, y, 0, turn)
    top, legs = (BRAND, BRAND) if brand else (WHITE, NAVY)
    if round_top:
        cylinder(0, 0, 0.72, 0.62, 0.075, top, 0.03, t)
        cylinder(0, 0, 0.04, 0.055, 0.7, legs, 0.01, t)
        cylinder(0, 0, 0, 0.3, 0.05, legs, 0.02, t)
        places = [(0, 0.86, 0), (0.86, 0, -90), (0, -0.86, 180), (-0.86, 0, 90)]
    else:
        box(0, 0, 0.72, 1.9, 1.08, 0.085, top, 0.04, t)
        for sx in (-0.8, 0.8):
            for sy in (-0.4, 0.4):
                cylinder(sx, sy, 0, 0.045, 0.74, legs, 0.01, t)
        places = [(-0.45, 0.8, 0), (0.45, 0.8, 0), (-0.45, -0.8, 180), (0.45, -0.8, 180)]
    for place in places:
        chair(*place, BRAND if brand else WOOD, BRAND if brand else NAVY, t)
    for place, look in guests:
        px, py, angle = places[place]
        guest(px, py, angle, look, t)
    # The number stand always faces the viewer
    stand = group(0 if round_top else 0.62, 0 if round_top else -0.18, 0.795, 45 - turn)
    stand.parent = t
    box(0, 0, 0, 0.27, 0.07, 0.035, NAVY, 0.012, stand)
    box(0, 0, 0.03, 0.25, 0.03, 0.27, TILE, 0.012, stand)
    digit(number, 0, -0.018, 0.165, 0.235, INK, stand)
    return t


def plant(x, y, size=1.0, leaves=17, z=0):
    p = group(x, y, z, random.random() * 90, size)
    cylinder(0, 0, 0, 0.2, 0.4, POT, 0.03, p, top=0.27)
    cylinder(0, 0, 0.385, 0.235, 0.02, WOOD, 0.004, p)
    for i in range(leaves):
        angle, lean = i * 137.5, 12 + 52 * (i / leaves)
        reach = 0.36
        a, l = math.radians(angle), math.radians(lean)
        ball(math.cos(a) * math.sin(l) * reach, math.sin(a) * math.sin(l) * reach, 0.42 + math.cos(l) * reach, 0.1, LEAF[i % 3], (0.34, 1.05, 3.7), p, (0, lean, angle))


# The room ------------------------------------------------------------------------------------------------------------

W, D, H = 9.0, 8.0, 2.5

box(W / 2 - 0.1, D / 2 + 0.1, -0.42, W + 0.55, D + 0.55, 0.36, WHITE, 0.16)
for i in range(16):
    left = 0.0
    row = i * 0.35
    while left < W - 0.01:
        length = min(random.uniform(1.6, 3.2), W - left)
        if W - left - length < 0.5:
            length = W - left
        box(left + length / 2, row + 0.175, -0.07, length - 0.008, 0.342, 0.07, random.choice(OAK), 0.008)
        left += length
for i in range(15):
    for j in range(4):
        box(0.3 + i * 0.6, 5.9 + j * 0.6, -0.07, 0.59, 0.59, 0.07, TILE if (i + j) % 2 else GREY, 0.008)

# Back wall, tiled behind the kitchen
box(W / 2 - 0.1, D + 0.1, -0.07, W + 0.2, 0.2, H + 0.07, WALL, 0.05)
for i in range(17):
    for j in range(5):
        box(0.37 + i * 0.5 + (0.0 if j % 2 else -0.12), D - 0.015, 0.98 + j * 0.2, 0.488, 0.05, 0.188, random.choice(SAGE), 0.012)

# Side wall, with a window
for y, z, sy, sz in ((0.65, -0.07, 1.3, H + 0.07), (6.1, -0.07, 4.0, H + 0.07), (2.7, -0.07, 2.84, 0.87), (2.7, 2.1, 2.84, H - 2.1)):
    box(-0.1, y, z, 0.2, sy, sz, WALL, 0.02)
box(-0.04, 2.7, 0.78, 0.36, 2.96, 0.07, WOOD, 0.02)
box(-0.1, 2.7, 2.06, 0.24, 2.86, 0.06, WOOD, 0.015)
for y in (1.31, 2.7, 4.09):
    box(-0.1, y, 0.82, 0.14, 0.07, 1.27, WOOD, 0.015)
for y, s in ((1.75, 0.5), (3.55, 0.46)):
    plant(0.02, y, s, 11, 0.85)

# Pictures on the side wall
for y, mat in ((5.0, NAVY), (5.75, CHEESE)):
    box(0.025, y, 1.2, 0.05, 0.58, 0.76, WOOD, 0.012)
    box(0.045, y, 1.25, 0.03, 0.48, 0.66, WHITE, 0.004)
    cylinder(0.06, y, 1.43, 0.15, 0.03, mat, 0.004, turn=(0, 90, 0)).location.z = 1.58

# Kitchen: units, hob, hood, oven, fridge, shelves
box(4.3, 7.62, 0.06, 5.9, 0.66, 0.8, NAVY, 0.03)
box(4.3, 7.6, 0.86, 6.0, 0.74, 0.08, TILE, 0.025)
for i in range(7):
    if i not in (3, 4):
        box(1.72 + i * 0.86, 7.27, 0.14, 0.8, 0.04, 0.64, NAVY, 0.015)
        box(1.72 + i * 0.86, 7.235, 0.68, 0.34, 0.03, 0.03, STEEL, 0.01)
box(4.73, 7.25, 0.12, 1.5, 0.07, 0.7, STEEL, 0.03)
box(4.73, 7.205, 0.2, 1.16, 0.03, 0.36, INK, 0.015)
box(4.73, 7.19, 0.66, 1.2, 0.05, 0.04, WHITE, 0.015)
box(4.73, 7.6, 0.94, 1.44, 0.6, 0.03, INK, 0.012)
cylinder(4.38, 7.62, 0.97, 0.23, 0.26, STEEL, 0.02)
cylinder(4.38, 7.62, 1.225, 0.2, 0.02, TOMATO, 0.006)
cylinder(5.08, 7.62, 0.97, 0.18, 0.06, INK, 0.015, top=0.24)
cylinder(5.08, 7.27, 1.0, 0.025, 0.34, WOOD, 0.01, turn=(90, 0, 0))
box(4.73, 7.72, 1.86, 1.5, 0.52, 0.13, STEEL, 0.03)
box(4.73, 7.8, 1.97, 0.56, 0.36, 0.75, STEEL, 0.03)
box(8.25, 7.5, 0, 1.0, 0.86, 2.08, STEEL, 0.07)
box(8.25, 7.065, 0.1, 0.94, 0.05, 0.62, STEEL, 0.03)
box(8.25, 7.065, 0.78, 0.94, 0.05, 1.22, STEEL, 0.03)
box(7.9, 7.02, 1.0, 0.045, 0.05, 0.6, NAVY, 0.015)
box(7.9, 7.02, 0.34, 0.045, 0.05, 0.28, NAVY, 0.015)
for x in (2.55, 6.75):
    box(x, 7.8, 1.5, 1.7, 0.34, 0.06, WOOD, 0.015)
for i, (r, h, m) in enumerate(((0.08, 0.3, LEAF[2]), (0.08, 0.24, CHEESE), (0.1, 0.2, WHITE), (0.08, 0.27, TOMATO), (0.1, 0.17, NAVY))):
    cylinder(1.95 + i * 0.3, 7.79, 1.56, r, h, m, 0.025)
for i in range(3):
    for j in range(3 - i % 2):
        cylinder(6.25 + i * 0.45, 7.79, 1.56 + j * 0.06, 0.12, 0.05, TILE, 0.015, top=0.16)
box(2.1, 7.6, 0.94, 0.62, 0.42, 0.04, WOOD, 0.015)
for dx, m in ((-0.14, TOMATO), (0.02, LEAF[1]), (0.17, CHEESE)):
    ball(2.1 + dx, 7.58, 1.04, 0.08, m)
plant(0.5, 7.4, 1.25)

# Counter between the kitchen and the tables
COUNTER = 5.75
box(5.35, COUNTER, 0, 5.3, 0.62, 0.96, WHITE, 0.04)
for i in range(26):
    box(2.84 + i * 0.2, COUNTER - 0.32, 0.08, 0.13, 0.06, 0.82, WOOD, 0.02)
box(5.35, COUNTER, 0.95, 5.56, 0.82, 0.09, NAVY, 0.035)
TOP = 1.04
till = group(4.0, COUNTER + 0.05, TOP, 45)
box(0, 0.06, 0, 0.34, 0.26, 0.035, WHITE, 0.012, till)
box(0, 0.07, 0.02, 0.07, 0.05, 0.2, WHITE, 0.012, till)
box(0, 0.0, 0.13, 0.64, 0.05, 0.43, INK, 0.022, till, (-14, 0, 0))
box(0, -0.03, 0.155, 0.56, 0.02, 0.35, TILE, 0.006, till, (-14, 0, 0))
plate(6.7, COUNTER, TOP, None, 1)
plate(7.3, COUNTER, TOP, None, 0)
cylinder(6.15, COUNTER - 0.1, TOP, 0.095, 0.025, NAVY, 0.008)
ball(6.15, COUNTER - 0.1, TOP + 0.03, 0.082, STEEL, (1, 1, 0.8))
ball(6.15, COUNTER - 0.1, TOP + 0.105, 0.018, STEEL)
plant(7.82, COUNTER, 0.42, 11, TOP)

# The cook
cook = group(5.9, 6.62, 0, 10)
cylinder(0, 0, 0, 0.25, 0.75, NAVY, 0.05, cook, top=0.27)
cylinder(0, 0, 0.7, 0.28, 0.72, TILE, 0.14, cook, top=0.17)
for side in (-1, 1):
    ball(side * 0.25, -0.12, 1.14, 0.08, TILE, (1, 2.4, 1), cook, (28, 0, side * 10))
    ball(side * 0.21, -0.33, 1.05, 0.066, SKIN[0], (1, 1, 1), cook)
ball(0, 0, 1.56, 0.195, SKIN[0], (1, 1, 1.05), cook)
ball(0, 0.03, 1.575, 0.2, HAIR[0], (1, 0.95, 0.85), cook)
cylinder(0, 0.01, 1.66, 0.185, 0.2, TILE, 0.02, cook, top=0.2)
for a in range(0, 360, 60):
    ball(0.11 * math.cos(math.radians(a)), 0.01 + 0.11 * math.sin(math.radians(a)), 1.88, 0.125, TILE, (1, 1, 0.85), cook)
ball(0, 0.01, 1.93, 0.14, TILE, (1, 1, 0.8), cook)

# Tables
one = table(1, 1.5, 4.25, guests=((3, 2), (2, 1)))
plate(-0.33, 0.02, 0.795, one, 0)
plate(0.05, -0.34, 0.795, one, 1)
drink(-0.1, 0.34, 0.795, one, CHEESE)
table(2, 1.55, 1.4, turn=20)
table(3, 7.55, 4.05, turn=45)
six = table(5, 7.55, 1.3, guests=((3, 0), (1, 3)), turn=8)
plate(-0.34, 0.02, 0.795, six, 1)
plate(0.34, -0.06, 0.795, six, 0)
drink(0.1, 0.33, 0.795, six, TOMATO)
four = table(4, 4.75, 2.55, round_top=False, brand=True, guests=((1, 3), (2, 2)))
plate(0.45, 0.28, 0.805, four, 0)
drink(0.12, 0.32, 0.805, four, CHEESE)
plate(-0.45, -0.26, 0.805, four, 1)
plant(8.55, 0.45, 0.95)


# The order: phone at table 4, a trail through the air, and the ticket over the counter -------------------------------

def facing(x, y, z, scale, lean):
    g = group(x, y, z, 45, scale)
    g.rotation_euler[0] = math.radians(lean)
    return g


phone = facing(4.42, 2.5, 1.3, 0.94, -12)
box(0, 0, 0, 0.8, 0.09, 1.5, INK, 0.042, phone)
box(0, -0.045, 0.05, 0.71, 0.02, 1.4, TILE, 0.009, phone)
box(0, -0.058, 1.13, 0.71, 0.02, 0.32, BRAND_LIT, 0.009, phone)
box(-0.1, -0.07, 1.26, 0.38, 0.012, 0.055, TILE, 0.005, phone)
for i, m in enumerate((CHEESE, TOMATO, LEAF[1])):
    z = 0.85 - i * 0.245
    box(-0.22, -0.06, z, 0.18, 0.035, 0.18, m, 0.015, phone)
    box(0.1, -0.058, z + 0.11, 0.34, 0.012, 0.04, INK, 0.005, phone)
    box(0.04, -0.058, z + 0.03, 0.22, 0.012, 0.035, GREY, 0.005, phone)
box(0, -0.065, 0.12, 0.58, 0.03, 0.15, BRAND_LIT, 0.014, phone)

ticket = facing(5.25, 5.55, 2.05, 1.0, -8)
teeth = [(-0.56 + i * 1.12 / 14, 0.0 if i % 2 else 0.07) for i in range(15)]
outline(teeth + [(0.56, 1.62), (-0.56, 1.62)], 0.05, TILE, ticket, 0.008)
cylinder(0, 0, 1.2, 0.22, 0.05, BRAND_LIT, 0.012, ticket, turn=(90, 0, 0)).location = (0, -0.02, 1.24)
digit(4, 0, -0.052, 1.235, 0.33, TILE, ticket)
for i, w in enumerate((0.5, 0.36, 0.44)):
    z = 0.82 - i * 0.17
    box(-0.4 + w / 2, -0.008, z, w, 0.02, 0.055, INK, 0.008, ticket)
    box(0.34, -0.008, z, 0.12, 0.02, 0.055, GREY, 0.008, ticket)
box(0, -0.008, 0.27, 0.8, 0.02, 0.09, BRAND_LIT, 0.008, ticket)

start, lift, end = Vector((4.5, 2.62, 2.95)), Vector((4.3, 3.9, 4.75)), Vector((4.62, 5.0, 3.5))
for i in range(11):
    t = i / 10
    p = start * (1 - t) ** 2 + lift * 2 * t * (1 - t) + end * t * t
    ball(*p, 0.05 + 0.035 * t, BRAND_LIT)


# Light, camera and output --------------------------------------------------------------------------------------------

ground = solid(lambda bm: bmesh.ops.create_grid(bm, x_segments=1, y_segments=1, size=30), W / 2, D / 2, -0.43, (0, 0, 0))
ground.is_shadow_catcher = True

sun = bpy.data.lights.new('sun', 'SUN')
sun.energy, sun.angle, sun.color = 2.7, math.radians(14), (1, 0.965, 0.92)
sun_obj = bpy.data.objects.new('sun', sun)
scene.collection.objects.link(sun_obj)
sun_obj.rotation_euler = Vector((0.42, 0.62, -1.0)).to_track_quat('-Z', 'Y').to_euler()

world = bpy.data.worlds.new('world')
scene.world = world
world.node_tree.nodes['Background'].inputs[0].default_value = (0.93, 0.95, 1, 1)
world.node_tree.nodes['Background'].inputs[1].default_value = 0.62

camera = bpy.data.cameras.new('camera')
camera.lens, camera.sensor_width, camera.clip_end = 85, 36, 200
eye = bpy.data.objects.new('camera', camera)
scene.collection.objects.link(eye)
scene.camera = eye
target = Vector((4.62, 3.88, 0.98))
elevation, distance = math.radians(33), 33.6
eye.location = target + Vector((math.cos(elevation) * math.sin(math.radians(45)), -math.cos(elevation) * math.cos(math.radians(45)), math.sin(elevation))) * distance
eye.rotation_euler = (target - eye.location).to_track_quat('-Z', 'Y').to_euler()

render = scene.render
render.engine = 'CYCLES'
render.resolution_x, render.resolution_y = WIDTH, HEIGHT
render.film_transparent = True
render.image_settings.file_format = 'PNG'
render.image_settings.color_mode = 'RGBA'
scene.view_settings.view_transform = 'Standard'
scene.cycles.samples = SAMPLES
scene.cycles.use_denoising = True

os.makedirs(OUT, exist_ok=True)
render.filepath = os.path.join(OUT, 'scene.png')
bpy.ops.render.render(write_still=True)

# The mask: brand parts glow white, everything else is black
ground.hide_render = True
sun_obj.hide_render = True
world.node_tree.nodes['Background'].inputs[1].default_value = 0
for m in bpy.data.materials:
    nodes, links = m.node_tree.nodes, m.node_tree.links
    flat = nodes.new('ShaderNodeEmission')
    flat.inputs['Strength'].default_value = 1 if m in (BRAND, BRAND_LIT) else 0
    links.new(flat.outputs[0], next(n for n in nodes if n.type == 'OUTPUT_MATERIAL').inputs['Surface'])
scene.cycles.samples = 48
scene.cycles.use_denoising = False
scene.cycles.max_bounces = 0
scene.view_settings.view_transform = 'Raw'
render.image_settings.color_mode = 'RGB'
render.film_transparent = False
render.filepath = os.path.join(OUT, 'mask.png')
bpy.ops.render.render(write_still=True)

# Clear the faintest noise from the floor shadow, fade it out before the edge, and trim the empty space above and beside the walls
picture = Image.open(os.path.join(OUT, 'scene.png'))
fade, edge = Image.new('L', picture.size, 255), round(WIDTH * 0.035)
for i in range(edge):
    ImageDraw.Draw(fade).rectangle((i, i, WIDTH - 1 - i, HEIGHT - 1 - i), outline=round(255 * i / edge))
picture.putalpha(ImageChops.multiply(picture.getchannel('A').point(lambda a: max(0, a - 5) * 255 // 250), fade))
trim = (round(WIDTH * 0.05), round(HEIGHT * 0.12), WIDTH, HEIGHT)
picture.crop(trim).save(os.path.join(OUT, 'restaurant.webp'), quality=84, method=6)

cover = Image.open(os.path.join(OUT, 'mask.png')).convert('L').crop(trim)
mask = Image.new('RGBA', cover.size, (0, 0, 0, 0))
mask.putalpha(cover)
mask.save(os.path.join(OUT, 'restaurant-brand.webp'), quality=60, alpha_quality=70, method=6)
