"""Builds the Tabularr logo kit: the mark, the wordmark and both lockups as SVG and PNG, the
brand guidelines PDF (guide.py), the app's icons and favicons (icons.py) and a zip of the kit
and the guide for the website's brand page.

Every shape is real geometry, so no file needs a mask, a stroke or a clip path. The wordmark is
outlined Rubik, so no file needs the font. One drawing serves every size.

Run: python build.py  (needs skia-pathops, fonttools, uharfbuzz and Pillow; LOGO_PYLIB names their folder)
PNG and PDF export drive Microsoft Edge headless; LOGO_EDGE names it when it is elsewhere.
"""

import hashlib
import io
import math
import os
import re
import shutil
import subprocess
import sys
import tempfile
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.environ.get("LOGO_PYLIB", ""))

from pathops import Path, PathOp, op  # noqa: E402
from fontTools.ttLib import TTFont  # noqa: E402
from fontTools.varLib.instancer import instantiateVariableFont  # noqa: E402
from fontTools.pens.recordingPen import RecordingPen  # noqa: E402
from fontTools.pens.svgPathPen import SVGPathPen  # noqa: E402
from fontTools.pens.transformPen import TransformPen  # noqa: E402
import uharfbuzz as hb  # noqa: E402

KIT = os.path.join(HERE, "kit")

# The files every output is drawn from, and the stamp that records their hashes when a build
# finishes. LogoBuildTest compares the two, so a source changed without a rebuild fails the gate.
SOURCES = ["build.py", "guide.py", "icons.py", "fonts/rubik/Rubik[wght].ttf"]
STAMP = os.path.join(HERE, "built-from.txt")
EDGE = os.environ.get("LOGO_EDGE", r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe")

# The wordmark: Rubik, outlined, tracking in Illustrator's units (1/1000 em). Dark ink on a
# light ground is 650. Light ink on a dark ground is drawn at 600, because light type on a
# dark ground looks bolder than the same outline dark on light.
FONT = os.path.join(HERE, "fonts", "rubik", "Rubik[wght].ttf")
TRACKING = -25
DARK_INK_WEIGHT = 650
LIGHT_INK_WEIGHT = 600

# The rr: the second r's stem sits this share of a stem past the first r's arm tip, and the
# tip, its edges moved out by the a-r space, is cut out of the second r.
RR_SPACE = 0.14

# Geometry, in mark units. The mark is nine tiles on a 3 by 3 grid, with gaps of half a tile, so
# it is 4 t square. This tile makes it 512 x 512. On a screen, a grid of a multiple of 8 px puts
# every tile and gap on whole pixels.
CORNER = 0.2
T = 128.0         # tile
G = T / 2         # gap between tiles
P = T + G         # pitch
R = CORNER * T    # tile corner radius
GRID = 3 * T + 2 * G  # the grid's side, 4 t

# Horizontal lockup: the word's cap height is 3 t, centered on the grid, so the cap line and the
# baseline cross the middle of the top and bottom rows and land on whole pixels with the tiles.
CAP = 3 * T
# The space from the grid to the T.
WORD_GAP = 1.5 * T

# The one-color versions cannot color the middle row, so the gold cell's tile is hollow. Its
# inner square keeps the tile's 20% corners.
RING = T / 4


# ---------------------------------------------------------------- color

def oklch_to_srgb(l, c, h):
    a = c * math.cos(math.radians(h))
    b = c * math.sin(math.radians(h))
    l_ = l + 0.3963377774 * a + 0.2158037573 * b
    m_ = l - 0.1055613458 * a - 0.0638541728 * b
    s_ = l - 0.0894841775 * a - 1.2914855480 * b
    lc, mc, sc = l_ ** 3, m_ ** 3, s_ ** 3
    rgb = (
        4.0767416621 * lc - 3.3077115913 * mc + 0.2309699292 * sc,
        -1.2684380046 * lc + 2.6097574011 * mc - 0.3413193965 * sc,
        -0.0041960863 * lc - 0.7034186147 * mc + 1.7076147010 * sc,
    )
    return tuple(max(0.0, min(1.0, encode(v))) for v in rgb)


def encode(v):
    return 12.92 * v if v <= 0.0031308 else 1.055 * v ** (1 / 2.4) - 0.055


def decode(v):
    return v / 12.92 if v <= 0.04045 else ((v + 0.055) / 1.055) ** 2.4


def luminance(rgb):
    r, g, b = (decode(v) for v in rgb)
    return 0.2126 * r + 0.7152 * g + 0.0722 * b


def hexcolor(rgb):
    return "#" + "".join(f"{round(v * 255):02x}" for v in rgb)


def from_hex(h):
    return tuple(int(h[i:i + 2], 16) / 255 for i in (1, 3, 5))


def snap(rgb):
    return from_hex(hexcolor(rgb))


BLACK = (0.0, 0.0, 0.0)
WHITE = (1.0, 1.0, 1.0)
TEAL = snap(oklch_to_srgb(0.616, 0.103, 185))   # the light theme's --accent
GOLD = snap(oklch_to_srgb(0.84, 0.15, 84))      # --accent2
SLATE = snap(oklch_to_srgb(0.375, 0.021, 251))  # the light theme's --frame
PAPER = from_hex("#f2f2f2")                     # the light ink, a touch under white


# ---------------------------------------------------------------- geometry

def rrect(x, y, w, h, r):
    k = 0.5522847498 * r
    p = Path()
    pen = p.getPen()
    pen.moveTo((x + r, y))
    pen.lineTo((x + w - r, y))
    pen.curveTo((x + w - r + k, y), (x + w, y + r - k), (x + w, y + r))
    pen.lineTo((x + w, y + h - r))
    pen.curveTo((x + w, y + h - r + k), (x + w - r + k, y + h), (x + w - r, y + h))
    pen.lineTo((x + r, y + h))
    pen.curveTo((x + r - k, y + h), (x, y + h - r + k), (x, y + h - r))
    pen.lineTo((x, y + r))
    pen.curveTo((x, y + r - k), (x + r - k, y), (x + r, y))
    pen.closePath()
    return p


def union(paths):
    result = Path()
    for p in paths:
        result = op(result, p, PathOp.UNION)
    return result


def front_tile(col, row):
    return rrect(col * P, row * P, T, T, R)


def hollow_tile(col, row):
    """The tile with its center cut out, for the gold cell in one color."""
    x, y = col * P + RING, row * P + RING
    inner = T - 2 * RING
    return op(front_tile(col, row), rrect(x, y, inner, inner, CORNER * inner), PathOp.DIFFERENCE)


def d_of(path, dx=0.0, dy=0.0, scale=1.0):
    pen = SVGPathPen(None, ntos=lambda v: f"{v:.2f}".rstrip("0").rstrip("."))
    path.draw(TransformPen(pen, (scale, 0, 0, scale, dx, dy)))
    return pen.getCommands()


# ---------------------------------------------------------------- wordmark

def moved(path, dx, dy=0.0):
    q = Path()
    path.draw(TransformPen(q.getPen(), (1, 0, 0, 1, dx, dy)))
    return q


def instance(weight):
    """Rubik at one weight, for fontTools and for HarfBuzz."""
    font = TTFont(FONT)
    instantiateVariableFont(font, {"wght": weight}, inplace=True)
    sfnt = io.BytesIO()
    font.save(sfnt)
    return font, hb.Font(hb.Face(sfnt.getvalue()))


class Word:
    """The outlined wordmark at one weight, baseline at y = 0, in font units.

    The second r moves in to RR_SPACE stems past the first r's arm tip and loses the tip's
    cut-out. The second r stays legible down to the smallest lockup.
    """

    def __init__(self, weight):
        font, hbfont = instance(weight)
        buf = hb.Buffer()
        buf.add_str("Tabularr")
        buf.guess_segment_properties()
        hb.shape(hbfont, buf, {"kern": True, "liga": True})
        glyphset, order = font.getGlyphSet(), font.getGlyphOrder()
        upem = font["head"].unitsPerEm
        glyphs, x = [], 0
        for info, pos in zip(buf.glyph_infos, buf.glyph_positions):
            g = Path()
            glyphset[order[info.codepoint]].draw(TransformPen(g.getPen(), (1, 0, 0, -1, x + pos.x_offset, -pos.y_offset)))
            glyphs.append(union([g]))
            x += pos.x_advance + TRACKING * upem / 1000
        l0, _, l1, _ = glyphs[4].bounds
        self.stem = l1 - l0
        self.space = glyphs[6].bounds[0] - glyphs[5].bounds[2]  # the a-r space
        self.weight = weight
        r1, r2 = glyphs[6], glyphs[7]
        r2 = moved(r2, r1.bounds[2] + RR_SPACE * self.stem - r2.bounds[0])
        self.cut = self._tip_cutout(glyphset, r1)
        glyphs[7] = op(r2, self.cut, PathOp.DIFFERENCE)
        self.glyphs = glyphs
        self.path = union(glyphs)
        self.cap = font["OS/2"].sCapHeight
        self.bounds = self.path.bounds
        self.label = f"Rubik {weight}, tracking {TRACKING}"

    def _tip_cutout(self, glyphset, r1):
        """The first r's arm tip with each edge moved out by the a-r space. Its corners keep the
        tip's own radius, so the cut is no rounder than the r. It reaches above the second r, so
        the stem it cuts keeps a square top corner and only its lower corner is rounded."""
        rec = RecordingPen()
        glyphset["r"].draw(rec)
        points = [args[-1] for _, args in rec.value if args]
        xmax = max(x for x, _ in points)
        edge = [-y for x, y in points if abs(x - xmax) < 0.5]  # the tip's straight end, y down
        x0, _, x1, _ = r1.bounds
        strip = rrect(x1 - 0.06 * (x1 - x0), -10 * self.stem, 0.02 * (x1 - x0), 20 * self.stem, 0)
        _, t0, _, t1 = op(r1, strip, PathOp.INTERSECTION).bounds
        self.tip = (x1, t0, t1)
        self.radius = ((min(edge) - t0) + (t1 - max(edge))) / 2
        left = x1 - 0.5 * (x1 - x0)
        s = self.space
        return rrect(left - s, t0 - s, x1 - left + 2 * s, t1 - t0 + 2 * s, self.radius)

    def width(self, cap):
        return (self.bounds[2] - self.bounds[0]) * cap / self.cap

    def svg(self, x, baseline, cap, color):
        """The wordmark at a cap height of cap, its ink starting at x."""
        s = cap / self.cap
        dx = x - self.bounds[0] * s
        return f'<path id="wordmark" fill="{hexcolor(color)}" d="{d_of(self.path, dx, baseline, s)}"/>'


# ---------------------------------------------------------------- versions

# name: front tile, middle row, wordmark ink, the ground it is made for
GROUNDS = {
    "light": (SLATE, (TEAL, TEAL, GOLD), SLATE, WHITE),
    "dark": (PAPER, (TEAL, TEAL, GOLD), PAPER, BLACK),
    "teal": (PAPER, (SLATE, SLATE, GOLD), PAPER, TEAL),
    "black": (BLACK, (BLACK,) * 3, BLACK, WHITE),
    "white": (WHITE, (WHITE,) * 3, WHITE, SLATE),
    # Every avatar keeps the teal row and the gold cell. On slate the paper tiles hold the
    # mark's outline, so the teal row needs no contrast floor of its own.
    "slate": (PAPER, (TEAL, TEAL, GOLD), PAPER, SLATE),
}
# The grounds every part is drawn on. The dark version serves slate grounds too, and teal is
# drawn only in the guide, as an allowed variation.
VERSIONS = ("light", "dark", "black", "white")
ONE_COLOR = ("black", "white")
KINDS = ("horizontal", "stacked", "mark", "wordmark")


def weight_for(ground):
    return LIGHT_INK_WEIGHT if luminance(GROUNDS[ground][2]) > 0.5 else DARK_INK_WEIGHT


_words = {}


def word_for(ground):
    key = weight_for(ground)
    if key not in _words:
        _words[key] = Word(key)
    return _words[key]


def mark_svg(x, y, scale, ground):
    """The mark's group, with the grid's top left corner at (x, y)."""
    tile, mid, _, _ = GROUNDS[ground]
    out = ['<g id="mark">']
    for row in range(3):
        for col in range(3):
            fill = mid[col] if row == 1 else tile
            shape = hollow_tile(col, row) if ground in ONE_COLOR and (row, col) == (1, 2) else front_tile(col, row)
            out.append(f'<path fill="{hexcolor(fill)}" d="{d_of(shape, x, y, scale)}"/>')
    out.append("</g>")
    return "\n".join(out)


def svg(width, height, body, title, background=None):
    bg = f'<rect id="background" width="{fmt(width)}" height="{fmt(height)}" fill="{hexcolor(background)}"/>\n' if background else ""
    return (
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{fmt(width)}" height="{fmt(height)}" '
        f'viewBox="0 0 {fmt(width)} {fmt(height)}">\n<title>{title}</title>\n{bg}{body}\n</svg>\n'
    )


def fmt(v):
    return f"{v:.2f}".rstrip("0").rstrip(".")


def layout_mark(ground, pad=0.0):
    return GRID + 2 * pad, GRID + 2 * pad, mark_svg(pad, pad, 1.0, ground)


def layout_horizontal(word, ground, pad=0.0):
    """The cap band is centered on the grid, and the T stands WORD_GAP past the grid."""
    x_word = GRID + WORD_GAP
    baseline = (GRID + CAP) / 2
    s = CAP / word.cap
    top = min(0.0, baseline + word.bounds[1] * s)
    bottom = max(GRID, baseline + word.bounds[3] * s)
    w = x_word + word.width(CAP) + 2 * pad
    h = bottom - top + 2 * pad
    body = mark_svg(pad, pad - top, 1.0, ground) + "\n" + word.svg(x_word + pad, pad - top + baseline, CAP, GROUNDS[ground][2])
    return w, h, body, dict(cap=CAP, top=top, baseline=baseline, x_word=x_word)


def layout_stacked(word, ground, pad=0.0):
    """Cap height is one pitch; one tile of space below the grid; the grid centers on the word."""
    cap = P
    word_w = word.width(cap)
    width = max(word_w, GRID)
    grid_x = (width - GRID) / 2
    word_x = (width - word_w) / 2
    baseline = GRID + T + cap
    s = cap / word.cap
    w = width + 2 * pad
    h = baseline + max(0.0, word.bounds[3] * s) + 2 * pad
    body = mark_svg(grid_x + pad, pad, 1.0, ground) + "\n" + word.svg(word_x + pad, baseline + pad, cap, GROUNDS[ground][2])
    return w, h, body, dict(cap=cap, grid_x=grid_x, baseline=baseline)


def layout_word(word, ground, pad=0.0):
    """The wordmark alone, at the horizontal lockup's cap height, its artboard tight to the ink."""
    s = CAP / word.cap
    top, bottom = word.bounds[1] * s, word.bounds[3] * s
    w, h = word.width(CAP) + 2 * pad, bottom - top + 2 * pad
    return w, h, word.svg(pad, pad - top, CAP, GROUNDS[ground][2])


# ---------------------------------------------------------------- descriptor

# The descriptor says what Tabularr is, where people meet it for the first time. Under the word
# it is spaced capitals a fifth of the word's cap height, spanning the T's stem to the last r's
# stem, and its gap below the baseline counts its own cap heights. The wide lockup sets it in
# title case after a rule.
DESCRIPTOR = "Media Library Manager"
DESC_UNDER = 0.2
DESC_GAP = {"horizontal-descriptor": 1.0, "stacked-descriptor": 1.5}
DESC_WEIGHT = 600        # dark ink; light ink is drawn lighter by the wordmark's own step
DESC_WIDE = 0.4
DESC_WIDE_WEIGHT = 500   # one weight on every ground, because teal on white is the weakest pairing
RULE_WIDTH = T / 10
RULE_OPACITY = 0.35      # the rule is the front tile's color at the back layer's strength


class Line:
    """One line of Rubik at one weight, outlined per glyph, baseline at y = 0, in font units."""

    def __init__(self, text, weight):
        font, hbfont = instance(weight)
        buf = hb.Buffer()
        buf.add_str(text)
        buf.guess_segment_properties()
        hb.shape(hbfont, buf, {"kern": True})
        glyphset, order = font.getGlyphSet(), font.getGlyphOrder()
        self.glyphs = []
        for info, pos in zip(buf.glyph_infos, buf.glyph_positions):
            g = Path()
            glyphset[order[info.codepoint]].draw(TransformPen(g.getPen(), (1, 0, 0, -1, pos.x_offset, -pos.y_offset)))
            self.glyphs.append((g, pos.x_advance))
        self.cap = font["OS/2"].sCapHeight

    def path(self, tracking=0.0):
        """The line with tracking font units added after every glyph."""
        placed, x = [], 0.0
        for g, advance in self.glyphs:
            placed.append(moved(g, x))
            x += advance + tracking
        return union(placed)

    def fitted(self, width):
        """The line tracked so its ink is width font units wide."""
        x0, _, x1, _ = self.path().bounds
        return self.path((width - (x1 - x0)) / (len(self.glyphs) - 1))


def descriptor_ink(ground):
    """Teal, or the wordmark's own ink in the one color versions."""
    return GROUNDS[ground][2] if ground in ONE_COLOR else TEAL


def word_stems(word):
    """The T stem's left edge and the last r stem's right edge at the baseline, in font units."""
    strip = rrect(-1e5, -0.1 * word.cap, 2e5, 0.1 * word.cap, 0)
    return op(word.glyphs[0], strip, PathOp.INTERSECTION).bounds[0], op(word.glyphs[7], strip, PathOp.INTERSECTION).bounds[2]


def descriptor_under(word, ground, word_x, baseline, cap, gap):
    """The spaced descriptor under a wordmark whose ink starts at word_x, and its ink's bottom."""
    s = cap / word.cap
    left, right = word_stems(word)
    light_ink = luminance(GROUNDS[ground][3]) < 0.5
    line = Line(DESCRIPTOR.upper(), DESC_WEIGHT - (DARK_INK_WEIGHT - LIGHT_INK_WEIGHT if light_ink else 0))
    dcap = DESC_UNDER * cap
    ds = dcap / line.cap
    path = line.fitted((right - left) * s / ds)
    x = word_x + (left - word.bounds[0]) * s - path.bounds[0] * ds
    y = baseline + (gap + 1) * dcap
    svg_ = f'<path id="descriptor" fill="{hexcolor(descriptor_ink(ground))}" d="{d_of(path, x, y, ds)}"/>'
    return svg_, y + path.bounds[3] * ds


def layout_horizontal_descriptor(word, ground, pad=0.0):
    """The horizontal lockup with the descriptor under the word."""
    w, h, body, m = layout_horizontal(word, ground, pad)
    gap = DESC_GAP["horizontal-descriptor"]
    desc, bottom = descriptor_under(word, ground, m["x_word"] + pad, pad - m["top"] + m["baseline"], m["cap"], gap)
    return w, max(h, bottom + pad), body + "\n" + desc


def layout_stacked_descriptor(word, ground, pad=0.0):
    """The stacked lockup with the descriptor under the word."""
    w, h, body, m = layout_stacked(word, ground, pad)
    word_x = (w - word.width(m["cap"])) / 2
    gap = DESC_GAP["stacked-descriptor"]
    desc, bottom = descriptor_under(word, ground, word_x, m["baseline"] + pad, m["cap"], gap)
    return w, max(h, bottom + pad), body + "\n" + desc


def layout_wide_descriptor(word, ground, pad=0.0):
    """The horizontal lockup, a rule one word gap past it and the descriptor one word gap past
    the rule. The rule spans the cap band, and the descriptor centers on it."""
    w, h, body, m = layout_horizontal(word, ground, pad)
    cap = m["cap"]
    baseline = pad - m["top"] + m["baseline"]
    rule_x = w - pad + WORD_GAP
    opacity = "" if ground in ONE_COLOR else f' fill-opacity="{fmt(RULE_OPACITY)}"'
    rule = (f'<rect id="rule" x="{fmt(rule_x)}" y="{fmt(baseline - cap)}" width="{fmt(RULE_WIDTH)}" '
            f'height="{fmt(cap)}" fill="{hexcolor(GROUNDS[ground][0])}"{opacity}/>')
    line = Line(DESCRIPTOR, DESC_WIDE_WEIGHT)
    dcap = DESC_WIDE * cap
    ds = dcap / line.cap
    path = line.path()
    x = rule_x + RULE_WIDTH + WORD_GAP - path.bounds[0] * ds
    y = baseline - (cap - dcap) / 2
    desc = f'<path id="descriptor" fill="{hexcolor(descriptor_ink(ground))}" d="{d_of(path, x, y, ds)}"/>'
    return x + path.bounds[2] * ds + pad, h, body + "\n" + rule + "\n" + desc


DESC_LAYOUTS = {
    "horizontal-descriptor": layout_horizontal_descriptor,
    "stacked-descriptor": layout_stacked_descriptor,
    "wide-descriptor": layout_wide_descriptor,
}
DESC_KINDS = tuple(DESC_LAYOUTS)


AVATAR_MARGIN = G  # the ring between the mark's farthest ink and the avatar's circle
AVATAR_GROUNDS = ("light", "dark", "slate")


def outline_points(path, steps=32):
    """Points along a path's outline, its curves flattened."""
    rec = RecordingPen()
    path.draw(rec)
    out, cur = [], (0.0, 0.0)
    for verb, args in rec.value:
        if verb == "curveTo":
            (x0, y0), (x1, y1), (x2, y2), (x3, y3) = cur, *args
            for i in range(1, steps + 1):
                t = i / steps
                u = 1 - t
                out.append((u ** 3 * x0 + 3 * u * u * t * x1 + 3 * u * t * t * x2 + t ** 3 * x3,
                            u ** 3 * y0 + 3 * u * u * t * y1 + 3 * u * t * t * y2 + t ** 3 * y3))
        if args:
            cur = args[-1]
            out.append(cur)
    return out


def layout_avatar(ground):
    """The mark centered on a square of its ground, whose inscribed circle clears the ink by AVATAR_MARGIN.

    A platform that crops an avatar to a circle then keeps all of the mark. The farthest ink is
    the grid's four corner tiles.
    """
    center = GRID / 2
    ink = [q for c in range(3) for r in range(3) for q in outline_points(front_tile(c, r))]
    radius = max(math.hypot(x - center, y - center) for x, y in ink) + AVATAR_MARGIN
    side = 2 * radius
    ground_rect = f'<rect id="ground" width="{fmt(side)}" height="{fmt(side)}" fill="{hexcolor(GROUNDS[ground][3])}"/>'
    return side, side, ground_rect + "\n" + mark_svg(radius - center, radius - center, 1.0, ground)


def layout(kind, ground, pad=0.0):
    """Width, height and body of one kit file."""
    if kind == "avatar":
        return layout_avatar(ground)
    word = word_for(ground)
    if kind in DESC_LAYOUTS:
        return DESC_LAYOUTS[kind](word, ground, pad)
    if kind == "mark":
        return layout_mark(ground, pad)
    if kind == "wordmark":
        return layout_word(word, ground, pad)
    if kind == "horizontal":
        return layout_horizontal(word, ground, pad)[:3]
    return layout_stacked(word, ground, pad)[:3]


# ---------------------------------------------------------------- kit

TITLES = {"horizontal": "horizontal lockup", "stacked": "stacked lockup", "mark": "mark", "wordmark": "wordmark", "avatar": "avatar",
          "horizontal-descriptor": "horizontal lockup with descriptor", "stacked-descriptor": "stacked lockup with descriptor",
          "wide-descriptor": "wide lockup with descriptor"}
PNG_SIZES = {"mark": [("h", 16), ("h", 32), ("h", 48), ("h", 512), ("h", 1024)], "horizontal": [("w", 1200), ("w", 2400)],
             "stacked": [("w", 800), ("w", 1600)], "wordmark": [("w", 1200), ("w", 2400)],
             "avatar": [("h", 512), ("h", 1024)], "horizontal-descriptor": [("w", 1200), ("w", 2400)],
             "stacked-descriptor": [("w", 800), ("w", 1600)], "wide-descriptor": [("w", 1600), ("w", 3200)]}


def kit_files():
    """Every kit file as (name, kind, ground)."""
    files = [(f"tabularr-{kind}-{ground}", kind, ground) for kind in KINDS + DESC_KINDS for ground in VERSIONS]
    files += [(f"tabularr-avatar-{ground}", "avatar", ground) for ground in AVATAR_GROUNDS]
    return files


def write(path, content):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        f.write(content)


class Edge:
    """Headless Edge for rasterizing SVG and printing HTML, with a throwaway profile."""

    def __init__(self):
        self.tmp = tempfile.mkdtemp(prefix="tabularr-logo-")

    def run(self, args, url):
        base = [EDGE, "--headless=new", "--disable-gpu", "--hide-scrollbars", "--force-device-scale-factor=1",
                f"--user-data-dir={os.path.join(self.tmp, 'profile')}"]
        subprocess.run(base + args + [url], capture_output=True, timeout=120, check=False)

    def png(self, svg_text, out, w, h):
        """svg_text drawn at w x h pixels on a transparent ground."""
        src = os.path.join(self.tmp, "frame.svg")
        sized = re.sub(r'width="[^"]*" height="[^"]*"', f'width="{w}" height="{h}"', svg_text, count=1)
        write(src, sized)
        os.makedirs(os.path.dirname(out), exist_ok=True)
        if os.path.exists(out):
            os.remove(out)
        self.run(["--default-background-color=00000000", f"--screenshot={out}", f"--window-size={w},{h}"], "file:///" + src.replace("\\", "/"))
        if not os.path.exists(out):
            raise RuntimeError(f"Edge wrote no {out}")

    def pdf(self, html_path, out):
        if os.path.exists(out):
            os.remove(out)
        self.run([f"--print-to-pdf={out}", "--no-pdf-header-footer", "--print-to-pdf-no-header"], "file:///" + html_path.replace("\\", "/"))
        if not os.path.exists(out):
            raise RuntimeError(f"Edge wrote no {out}")

    def close(self):
        shutil.rmtree(self.tmp, ignore_errors=True)


def build_kit(edge):
    if os.path.isdir(KIT):
        shutil.rmtree(KIT)
    for name, kind, ground in kit_files():
        w, h, body = layout(kind, ground)
        text = svg(w, h, body, f"Tabularr {TITLES[kind]}, {ground}")
        write(os.path.join(KIT, "svg", kind, f"{name}.svg"), text)
        for axis, n in PNG_SIZES[kind]:
            pw, ph = (n, round(n * h / w)) if axis == "w" else (round(n * w / h), n)
            edge.png(text, os.path.join(KIT, "png", kind, f"{name}-{pw}x{ph}.png"), pw, ph)
    shutil.copy(os.path.join(HERE, "fonts", "rubik", "OFL.txt"), os.path.join(KIT, "RUBIK-OFL.txt"))


def build_zip(pdf):
    out = os.path.join(HERE, "tabularr-logo-kit.zip")
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for root, _, files in os.walk(KIT):
            for f in sorted(files):
                full = os.path.join(root, f)
                z.write(full, os.path.join("tabularr-logo-kit", os.path.relpath(full, KIT)))
        z.write(pdf, os.path.join("tabularr-logo-kit", os.path.basename(pdf)))
    return out


def source_hash(name):
    """A source's SHA-256, with CRLF read as LF so a checkout's line endings change nothing."""
    with open(os.path.join(HERE, name), "rb") as f:
        data = f.read()
    if not name.endswith(".ttf"):
        data = data.replace(b"\r\n", b"\n")
    return hashlib.sha256(data).hexdigest()


def write_stamp():
    lines = [f"{source_hash(name)}  {name}" for name in SOURCES]
    write(STAMP, "\n".join(lines) + "\n")


def main():
    import guide  # guide.py draws its diagrams from this module
    import icons  # icons.py reads the kit this run writes

    edge = Edge()
    try:
        build_kit(edge)
        pdf = guide.build(edge)
        sizes = icons.build(edge)
    finally:
        edge.close()
    out = build_zip(pdf)
    write_stamp()
    report()
    print(f"kit: {sum(len(f) for _, _, f in os.walk(KIT))} files, zip {os.path.getsize(out) // 1024} KiB")
    print("icons: " + ", ".join(f"{name} {' '.join(map(str, px))}" for name, px in sizes.items()))


def report():
    print(f"teal {hexcolor(TEAL)} gold {hexcolor(GOLD)} slate {hexcolor(SLATE)} paper {hexcolor(PAPER)}")
    for weight in (DARK_INK_WEIGHT, LIGHT_INK_WEIGHT):
        w = Word(weight)
        print(f"Rubik {weight}: stem {fmt(w.stem)}, a-r space {fmt(w.space)}, tip radius {fmt(w.radius)} (font units)")


if __name__ == "__main__":
    main()
