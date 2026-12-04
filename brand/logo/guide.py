"""Writes the Tabularr brand guidelines as HTML, with every diagram drawn from build.py's own
geometry, and prints them to PDF with Edge. build.py calls build(); run that, not this."""

import html
import os
import re

import build as b
import icons

GUIDE = os.path.join(b.HERE, "guide")
HTML = os.path.join(GUIDE, "tabularr-brand-guidelines.html")
PDF = os.path.join(b.HERE, "tabularr-brand-guidelines.pdf")

RED = "#e5484d"
SOFT = "#8a929c"
INK = b.hexcolor(b.SLATE)
TEAL = b.hexcolor(b.TEAL)


# ---------------------------------------------------------------- drawing helpers

def art(w, h, body, cls="art", bg=None, pad=0.0):
    """An inline SVG that scales to its box; pad is added on every side in the drawing's units."""
    rect = f'<rect x="{-pad}" y="{-pad}" width="{w + 2 * pad}" height="{h + 2 * pad}" fill="{bg}"/>' if bg else ""
    return (f'<svg class="{cls}" viewBox="{b.fmt(-pad)} {b.fmt(-pad)} {b.fmt(w + 2 * pad)} {b.fmt(h + 2 * pad)}" '
            f'xmlns="http://www.w3.org/2000/svg">{rect}{body}</svg>')


def logo(kind, ground, cls="art", bg=None, pad=0.0):
    w, h, body = b.layout(kind, ground)
    return art(w, h, body, cls, bg, pad)


class Pen:
    """Guide marks in one drawing: dimension lines, labels and outlines, sized for its scale."""

    def __init__(self, unit, label=0.8):
        self.u, self.label = unit, label
        self.out = []

    def text(self, x, y, label, size=1.0, fill=RED, anchor="start", weight=400):
        self.out.append(f'<text x="{b.fmt(x)}" y="{b.fmt(y)}" font-family="IBM Plex Sans" font-size="{b.fmt(size * self.u)}" '
                        f'font-weight="{weight}" fill="{fill}" text-anchor="{anchor}">{html.escape(label)}</text>')

    def line(self, x1, y1, x2, y2, dash=False, color=RED, width=0.08):
        d = f' stroke-dasharray="{b.fmt(0.3 * self.u)} {b.fmt(0.2 * self.u)}"' if dash else ""
        self.out.append(f'<line x1="{b.fmt(x1)}" y1="{b.fmt(y1)}" x2="{b.fmt(x2)}" y2="{b.fmt(y2)}" '
                        f'stroke="{color}" stroke-width="{b.fmt(width * self.u)}"{d}/>')

    def dim_h(self, x1, x2, y, label, below=True):
        """A horizontal dimension: a line with end ticks and a centered label."""
        t = 0.25 * self.u
        self.line(x1, y, x2, y)
        self.line(x1, y - t, x1, y + t)
        self.line(x2, y - t, x2, y + t)
        self.text((x1 + x2) / 2, y + (0.35 + self.label if below else -0.45) * self.u, label, self.label, anchor="middle")

    def dim_v(self, x, y1, y2, label, right=True):
        t = 0.25 * self.u
        self.line(x, y1, x, y2)
        self.line(x - t, y1, x + t, y1)
        self.line(x - t, y2, x + t, y2)
        self.text(x + (0.45 if right else -0.45) * self.u, (y1 + y2) / 2 + 0.35 * self.label * self.u, label, self.label,
                  anchor="start" if right else "end")

    def outline(self, path, dash=True, color=RED, width=0.08, dx=0.0, dy=0.0, scale=1.0):
        d = f' stroke-dasharray="{b.fmt(0.3 * self.u)} {b.fmt(0.2 * self.u)}"' if dash else ""
        self.out.append(f'<path d="{b.d_of(path, dx, dy, scale)}" fill="none" stroke="{color}" '
                        f'stroke-width="{b.fmt(width * self.u)}"{d}/>')

    def dot(self, x, y, r=0.18, color=RED):
        self.out.append(f'<circle cx="{b.fmt(x)}" cy="{b.fmt(y)}" r="{b.fmt(r * self.u)}" fill="{color}"/>')

    def svg(self):
        return "".join(self.out)


# ---------------------------------------------------------------- diagrams

def mark_diagram():
    """The mark at full size with its grid and the overall size."""
    u = b.T / 4.2
    pen = Pen(u)
    below = b.GRID
    pen.dim_h(0, b.T, below + 0.9 * u, "t")
    pen.dim_h(b.T, b.P, below + 0.9 * u, "g")
    pen.dim_h(0, b.P, below + 3.0 * u, "pitch = t + g")
    pen.dim_h(0, b.GRID, below + 5.1 * u, "4 t = 512")
    pen.dim_v(b.GRID + 0.9 * u, 0, below, "4 t")
    body = b.mark_svg(0, 0, 1.0, "light") + pen.svg()
    return art(b.GRID + 4.6 * u, below + 6.4 * u, body, pad=0.4 * u)


def hollow_diagram():
    """The hollow tile of the one-color versions, with its ring and its center."""
    u = b.T / 7
    pen = Pen(u, label=1.0)
    pen.dim_h(0, b.RING, b.T + 0.9 * u, "t / 4")
    pen.dim_h(b.RING, b.T - b.RING, b.T + 0.9 * u, "t / 2")
    body = f'<path d="{b.d_of(b.hollow_tile(0, 0))}" fill="{INK}"/>' + pen.svg()
    return art(b.T, b.T + 2.6 * u, body, pad=0.4 * u)


def rr_diagram():
    """The rr ligature at large size: the a-r space, the tip, its cut-out and the stem spacing."""
    w = b.Word(b.DARK_INK_WEIGHT)
    a, r1, r2 = w.glyphs[5], w.glyphs[6], w.glyphs[7]
    s, u = w.space, w.stem / 2.4
    x1, t0, t1 = w.tip
    pen = Pen(u)
    body = [f'<path d="{b.d_of(g)}" fill="{INK}"/>' for g in (a, r1, r2)]
    pen.outline(w.cut, color=RED, width=0.06)
    # The a-r space, below the baseline.
    pen.dim_h(a.bounds[2], r1.bounds[0], 0.9 * u, "s")
    # The same space around the tip: above it to the right, and below it.
    pen.dim_h(x1, x1 + s, t0 - 0.9 * u, "s", below=False)
    pen.dim_v(x1 - 0.3 * w.stem, t1, t1 + s, "s", right=False)
    # The second r's stem sits RR_SPACE stems past the tip.
    stem_x = r2.bounds[0]
    pen.line(x1, t1 + 0.2 * u, x1, 0.6 * u, dash=True, color=SOFT, width=0.05)
    pen.dim_h(x1, stem_x, 0.9 * u, f"{b.fmt(b.RR_SPACE)} stem")
    # Callouts, set clear of the letters with leaders to the two corners of the cut.
    lx = r2.bounds[2] + 1.0 * u
    for (px, py), ly, label in (((x1 + s, t0), t0 + 0.5 * u, "square corner: the cut runs past the top"),
                                ((x1 + s - 0.3 * w.radius, t1 + s - 0.3 * w.radius), t1 + s + 0.3 * u,
                                 "rounded at the tip's own radius")):
        pen.line(px, py, lx - 0.2 * u, ly - 0.25 * u, color=RED, width=0.04)
        pen.dot(px, py, 0.12)
        pen.text(lx, ly, label, 0.62)
    x0 = a.bounds[0] - 0.6 * u
    right = lx + 13.5 * u
    top = t0 - 2.2 * u
    bottom = 2.4 * u
    inner = "".join(body) + pen.svg()
    return (f'<svg class="art" viewBox="{b.fmt(x0)} {b.fmt(top)} {b.fmt(right - x0)} {b.fmt(bottom - top)}" '
            f'xmlns="http://www.w3.org/2000/svg">{inner}</svg>')


def weight_pair():
    """650 on white beside 600 on black, the same word at the same size."""
    cells = []
    for ground in ("light", "dark"):
        bg = b.hexcolor(b.GROUNDS[ground][3])
        cells.append(f'<div class="weight-cell" style="background:{bg}">{logo("wordmark", ground)}'
                     f'<span style="color:{SOFT}">Rubik {b.weight_for(ground)}</span></div>')
    return '<div class="weight-pair">' + "".join(cells) + "</div>"


def horizontal_diagram():
    word = b.word_for("light")
    w, h, body, m = b.layout_horizontal(word, "light")
    u = b.T / 2.4
    pen = Pen(u, label=1.15)
    grid_y = -m["top"]
    cap_y, base_y = grid_y + m["baseline"] - m["cap"], grid_y + m["baseline"]
    for yy, label in ((cap_y, "cap line"), (base_y, "baseline")):
        pen.line(-0.5 * u, yy, w + 0.5 * u, yy, color=RED, width=0.06)
        pen.text(w + 0.8 * u, yy + 0.4 * u, label, 1.15)
    for yy in (grid_y, grid_y + b.GRID):
        pen.line(-0.5 * u, yy, b.GRID + 0.5 * u, yy, dash=True, color=SOFT, width=0.06)
    pen.dim_v(-1.2 * u, grid_y, grid_y + b.GRID, "4 t", right=False)
    pen.dim_h(b.GRID, m["x_word"], grid_y + b.GRID + 1.2 * u, "1.5 t")
    return art(w + 12.5 * u, h + 3.0 * u, f'<g transform="translate({b.fmt(5.2 * u)} 0)">{body}{pen.svg()}</g>', pad=0.3 * u)


def stacked_diagram():
    word = b.word_for("light")
    w, h, body, m = b.layout_stacked(word, "light")
    u = b.T / 2.6
    pen = Pen(u, label=1.0)
    gx = m["grid_x"] + b.GRID / 2
    pen.line(gx, -0.8 * u, gx, h + 0.8 * u, dash=True, color=SOFT, width=0.06)
    gb = b.GRID
    pen.dim_v(gx + 0.6 * u, gb, gb + b.T, "1 t")
    cl, bl = m["baseline"] - m["cap"], m["baseline"]
    for yy in (cl, bl):
        pen.line(-0.5 * u, yy, w + 0.5 * u, yy, color=RED, width=0.06)
    pen.dim_v(w + 1.0 * u, cl, bl, "cap = 1 pitch")
    return art(w + 7.0 * u, h + 2.0 * u, f'<g transform="translate(0 {b.fmt(1.0 * u)})">{body}{pen.svg()}</g>', "art stacked-art", pad=0.3 * u)


def clear_space_diagram():
    w, h, body = b.layout("horizontal", "light")
    u = b.T / 2.6
    pen = Pen(u)
    out = [f'<rect x="{b.fmt(-b.P)}" y="{b.fmt(-b.P)}" width="{b.fmt(w + 2 * b.P)}" height="{b.fmt(h + 2 * b.P)}" '
           f'fill="{TEAL}" fill-opacity="0.08" stroke="{TEAL}" stroke-width="{b.fmt(0.08 * u)}" '
           f'stroke-dasharray="{b.fmt(0.3 * u)} {b.fmt(0.2 * u)}"/>',
           f'<rect x="0" y="0" width="{b.fmt(w)}" height="{b.fmt(h)}" fill="#fff"/>']
    # One pitch, drawn as the mark's own unit in each margin.
    for x, y in ((-b.P, (h - b.P) / 2), (w, (h - b.P) / 2), ((w - b.P) / 2, -b.P), ((w - b.P) / 2, h)):
        out.append(f'<rect x="{b.fmt(x)}" y="{b.fmt(y)}" width="{b.fmt(b.P)}" height="{b.fmt(b.P)}" '
                   f'fill="{TEAL}" fill-opacity="0.22"/>')
        pen.text(x + b.P / 2, y + b.P / 2 + 0.3 * u, "1 pitch", 0.95, fill=TEAL, anchor="middle", weight=500)
    return art(w, h, "".join(out) + body + pen.svg(), pad=b.P + 0.3 * u)


def sizes():
    """The mark and the horizontal lockup at the sizes the guide names, each on whole pixels."""
    cells = "".join(
        f'<div class="size-cell"><div style="height:{px}px">{logo("mark", "light", cls="fixed")}</div><span>{px} px</span></div>'
        for px in (48, 32, 24, 16))
    lockups = "".join(
        f'<div class="size-cell"><div style="height:{px}px">{logo("horizontal", "light", cls="fixed")}</div><span>{px} px</span></div>'
        for px in (48, 32, 24))
    return f'<div class="size-row"><div class="size-cells">{cells}{lockups}</div></div>'


# ---------------------------------------------------------------- color and versions

def swatch(name, rgb, note, oklch=None):
    hx = b.hexcolor(rgb)
    r, g, bl = (round(v * 255) for v in rgb)
    text_color = "#fff" if b.luminance(rgb) < 0.4 else INK
    ok = f"<br>{oklch}" if oklch else ""
    return (f'<div class="swatch"><div class="chip" style="background:{hx};color:{text_color}">{name}</div>'
            f'<div class="values">{hx.upper()}<br>RGB {r} {g} {bl}{ok}</div><p>{note}</p></div>')


VERSIONS = [
    ("light", "Light", "White and light grounds. The default.", "#ffffff"),
    ("dark", "Dark", "Black, slate, and other dark grounds, such as Tabularr's top bar.", "#000000"),
    ("teal", "Teal", "Allowed on the brand teal. Its middle row turns slate. Not in the kit.", TEAL),
    ("black", "Black", "One color, for print, engraving, and stamps. The gold cell is hollow.", "#ffffff"),
    ("white", "White", "One color, reversed out of any dark ground. The gold cell is hollow.", INK),
]


def versions_grid():
    cells = []
    for ground, name, note, bg in VERSIONS:
        border = " bordered" if bg == "#ffffff" else ""
        cells.append(f'<div class="version"><div class="version-art{border}" style="background:{bg}">'
                     f'{logo("horizontal", ground)}</div><h3>{name}</h3><p>{note}</p>'
                     + (f'<code>tabularr-*-{ground}</code>' if ground in b.VERSIONS else '') + '</div>')
    return '<div class="versions">' + "".join(cells) + "</div>"


def misuse_grid():
    w, h, body = b.layout("horizontal", "light")
    pad = 0.4 * b.T
    word = b.word_for("light")
    cap = b.CAP
    recolored = body.replace(INK, "#7c3aed").replace(TEAL, "#ef4444")
    m = b.layout_horizontal(word, "light")[3]
    retyped = (b.mark_svg(0, -m["top"], 1.0, "light") +
               f'<text x="{b.fmt(m["x_word"])}" y="{b.fmt(-m["top"] + m["baseline"])}" font-family="Rubik" '
               f'font-weight="500" font-size="{b.fmt(cap / 0.7)}" fill="{INK}">Tabularr</text>')
    word_w = word.width(cap)
    rearranged = (word.svg(0, -m["top"] + m["baseline"], cap, b.SLATE) +
                  b.mark_svg(word_w + b.T, -m["top"], 1.0, "light"))
    busy = "linear-gradient(120deg,#39424c,#7fb3c9 55%,#39424c)"
    dw, dh, described = b.layout("horizontal-descriptor", "light")
    tag = 0.25 * cap
    tagline = (f'<text x="0" y="{b.fmt(dh + 2 * tag)}" font-family="Rubik" font-weight="500" font-size="{b.fmt(tag / 0.7)}" '
               f'fill="{INK}">Every file. Every track. Every source. One table.</text>')
    items = [
        ("Don't stretch or squash it.", art(w, h, f'<g transform="translate(0 {b.fmt(0.18 * h)}) scale(1 0.64)">{body}</g>', pad=pad), "#fff"),
        ("Don't recolor it.", art(w, h, recolored, pad=pad), "#fff"),
        ("Don't retype the wordmark.", art(w, h, retyped, pad=pad), "#fff"),
        ("Don't add shadows, glows, or outlines.",
         art(w, h, '<defs><filter id="fx" x="-20%" y="-20%" width="140%" height="160%"><feDropShadow dx="10" dy="14" '
                   'stdDeviation="9" flood-opacity="0.45"/></filter></defs>'
                   f'<g filter="url(#fx)">{body}</g>', pad=pad), "#fff"),
        ("Don't use the light version on a dark ground.", art(w, h, body, pad=pad), "#000"),
        ("Don't rotate it.", art(w, h, f'<g transform="rotate(-8 {w / 2} {h / 2})">{body}</g>', pad=3 * pad), "#fff"),
        ("Don't rearrange the lockup.", art(word_w + b.T + b.GRID, h, rearranged, pad=pad), "#fff"),
        ("Don't put it on a ground that hides its tiles.", art(w, h, body, pad=pad), busy),
        ("Don't set a tagline under the descriptor.", art(dw, dh + 2.2 * tag, described + tagline, pad=pad), "#fff"),
    ]
    cross = ('<svg class="cross" viewBox="0 0 20 20"><circle cx="10" cy="10" r="10" fill="#e5484d"/>'
             '<path d="M6 6 L14 14 M14 6 L6 14" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/></svg>')
    cells = "".join(f'<div class="misuse"><div class="misuse-art" style="background:{bg}">{svg_}</div><p>{cross}{label}</p></div>'
                    for label, svg_, bg in items)
    return f'<div class="misuses">{cells}</div>'


def avatars():
    """The avatars, cropped to a circle as a platform shows them."""
    cells = "".join(f'<div>{logo("avatar", g, cls="avatar")}<span>{g}</span></div>' for g in b.AVATAR_GROUNDS)
    return f'<div class="avatars">{cells}</div>'


# ---------------------------------------------------------------- app icon

TRAY_STATES = [
    ("running", "Running", "The row's own teal and gold. The server is up."),
    ("stopped", "Stopped", "Gray. The server is not running."),
]

SPIN_ROWS = [("task", "A task"), ("starting", "Starting"), ("stopping", "Stopping")]


def icon_at(svg_text, px):
    """An icon drawing shown px square, inline."""
    return re.sub(r'width="[^"]*" height="[^"]*"', f'width="{px}" height="{px}"', svg_text, count=1)


def app_icon(size, px=None):
    """The app icon as the build draws it for size pixels, shown px square."""
    drawing = icons.small_icon_svg(size) if size < icons.SMALL_BELOW else icons.full_icon_svg()
    return icon_at(drawing, px or size)


def icon_grounds():
    """The app icon at the sizes a platform asks for, on a light and a dark taskbar."""
    sizes = (16, 20, 24, 32, 40, 48, 64)
    rows = ""
    for ground in ("light", "dark"):
        cells = "".join(f'<div class="icon-cell">{app_icon(s)}<span>{s}</span></div>' for s in sizes)
        rows += f'<div class="icon-ground {ground}">{cells}</div>'
    return rows


def icon_zoom():
    """The 16, 32 and 48 px drawings enlarged to one size, so the fitting shows."""
    cells = "".join(f'<div class="icon-cell">{app_icon(s, 96)}<span>{s} px, shown {96 // s}×</span></div>' for s in (16, 32, 48))
    return f'<div class="icon-zoom">{cells}</div>'


def tray_states():
    """Each still tray state at 32 and 16 px, with its meaning."""
    cells = ""
    for state, name, note in TRAY_STATES:
        status = icons.TRAY_ROWS[state]
        pair = "".join(icon_at(icons.small_icon_svg(s, status), s) for s in (32, 16))
        cells += f'<div class="tray-cell"><div class="tray-icons">{pair}</div><h3>{name}</h3><p>{note}</p></div>'
    return f'<div class="tray">{cells}</div>'


def spin_frames():
    """The eight frames of each spin, named."""
    rows = ""
    for name, title in SPIN_ROWS:
        cells = "".join(icon_at(icons.spin_svg(24, name, step), 24) for step in range(len(icons.SPIN_PATH)))
        rows += f'<div class="spin"><h3>{title}</h3><div class="frames">{cells}</div></div>'
    return rows


def favicon_pair():
    """The favicon on a light tab strip, and with its square turned to paper on a dark one."""
    slate, paper = b.hexcolor(b.SLATE), b.hexcolor(b.PAPER)
    light = icons.small_icon_svg(16)
    dark = light.replace(slate, "SLATE").replace(paper, slate).replace("SLATE", paper)
    return (f'<div class="icon-ground light favicon"><div class="icon-cell">{icon_at(light, 32)}<span>Light strip</span></div></div>'
            f'<div class="icon-ground dark favicon"><div class="icon-cell">{icon_at(dark, 32)}<span>Dark strip</span></div></div>')


def file_table():
    rows = "".join(f"<tr><td><code>{ground}</code></td><td>{name}</td><td>{note}</td></tr>" for ground, name, note, _ in VERSIONS)
    return f'<table class="files"><tr><th>Version</th><th>Name</th><th>Use on</th></tr>{rows}</table>'


# ---------------------------------------------------------------- pages

CSS = """
@font-face { font-family: 'Rubik'; src: url('../fonts/rubik/Rubik%5Bwght%5D.ttf') format('truetype'); font-weight: 300 900; }
@font-face { font-family: 'IBM Plex Sans'; src: url('PLEX/IBMPlexSansVar-Roman-Latin1.woff2') format('woff2'); font-weight: 100 700; }
@font-face { font-family: 'IBM Plex Sans'; font-style: italic; src: url('PLEX/IBMPlexSansVar-Italic-Latin1.woff2') format('woff2'); font-weight: 100 700; }
@font-face { font-family: 'IBM Plex Mono'; src: url('PLEX/IBMPlexMono-Regular-Latin1.woff2') format('woff2'); font-weight: 400; }
@page { size: 11in 8.5in; margin: 0; }
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body { font-family: 'IBM Plex Sans', sans-serif; color: INK; -webkit-print-color-adjust: exact; print-color-adjust: exact; font-size: 10pt; line-height: 1.5; }
.page { width: 11in; height: 8.5in; padding: 0.6in 0.7in 0.75in; position: relative; overflow: hidden; page-break-after: always; break-after: page; }
.page:last-child { page-break-after: auto; break-after: auto; }
.kicker { font-size: 8pt; letter-spacing: 0.14em; text-transform: uppercase; color: TEAL; font-weight: 600; margin: 0 0 4pt; }
h1 { font-size: 26pt; font-weight: 300; letter-spacing: -0.01em; line-height: 1.1; margin: 0 0 14pt; }
h2 { font-size: 13pt; font-weight: 500; margin: 0 0 6pt; }
h3 { font-size: 10pt; font-weight: 600; margin: 8pt 0 2pt; }
p { margin: 0 0 7pt; }
ul { margin: 0 0 8pt; padding-left: 14pt; }
li { margin: 0 0 4pt; }
code { font-family: 'IBM Plex Mono', Consolas, monospace; font-size: 8.5pt; color: #4b5563; }
.footer { position: absolute; left: 0.7in; right: 0.7in; bottom: 0.35in; display: flex; justify-content: space-between; font-size: 7.5pt; color: SOFT; }
.cols { display: grid; grid-template-columns: 1.15fr 1fr; gap: 0.45in; align-items: start; }
.cols.even { grid-template-columns: 1fr 1fr; }
.cols.lockups { grid-template-columns: 1.5fr 1fr; }
.cols.descriptor { grid-template-columns: 1.3fr 1fr; }
.cols.descriptor .art { display: block; width: 100%; margin-bottom: 0.3in; }
.descriptor-pair { display: grid; grid-template-columns: 0.55fr 1fr; gap: 0.3in; align-items: center; }
.stacked-art { max-height: 3.6in; width: auto; max-width: 100%; }
.art { width: 100%; height: auto; display: block; }
.fixed { height: 100%; width: auto; display: block; }
.cover { display: flex; flex-direction: column; justify-content: center; align-items: flex-start; }
.cover .art { width: 7.2in; margin: 0 0 0.5in; }
.cover h1 { font-size: 34pt; }
.family { display: grid; grid-template-columns: 1.6fr 1fr; grid-template-rows: auto auto; gap: 0.3in 0.45in; }
.family .cell .frame { border: 1px solid #e3e6ea; border-radius: 10px; padding: 0.3in; display: flex; align-items: center; justify-content: center; height: 2.1in; }
.family .cell .frame .art { max-height: 100%; width: auto; max-width: 100%; }
.avatars { display: grid; grid-template-columns: repeat(4, max-content); gap: 6pt 0.2in; margin: 4pt 0 8pt; }
.avatars div { text-align: center; font-size: 7.5pt; color: SOFT; }
.avatars .avatar { width: 0.7in; height: 0.7in; border-radius: 50%; display: block; box-shadow: 0 0 0 1px #e3e6ea; margin-bottom: 4pt; }
.weight-pair { display: grid; grid-template-columns: 1fr 1fr; gap: 0.2in; margin: 6pt 0 10pt; }
.weight-cell { border: 1px solid #e3e6ea; border-radius: 8px; padding: 0.22in 0.25in 0.12in; }
.weight-cell span { display: block; font-size: 7.5pt; margin-top: 6pt; }
.size-row h3 { margin-top: 0; }
.size-row { margin-bottom: 0.25in; }
.size-cells { display: flex; align-items: flex-end; gap: 0.3in; flex-wrap: wrap; }
.size-cell span { display: block; font-size: 7.5pt; color: SOFT; margin-top: 4pt; }
.swatches { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.22in 0.25in; }
.swatch .chip { height: 0.9in; border-radius: 8px; padding: 8pt 10pt; font-weight: 600; font-size: 10pt; border: 1px solid rgba(0,0,0,0.08); display: flex; align-items: flex-end; }
.swatch .values { font-family: 'IBM Plex Mono', Consolas, monospace; font-size: 8pt; margin: 6pt 0 3pt; color: #374151; }
.swatch p { font-size: 8pt; color: #4b5563; margin: 0; }
.versions { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.2in 0.22in; }
.version-art { border-radius: 8px; height: 1.05in; padding: 0.18in; display: flex; align-items: center; justify-content: center; }
.version-art.bordered { border: 1px solid #e3e6ea; }
.version-art .art { max-height: 100%; width: 100%; }
.version h3 { margin-top: 6pt; }
.version p { font-size: 8pt; color: #4b5563; margin: 0 0 2pt; }
.misuses { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.18in 0.3in; }
.misuse-art { border: 1px solid #e3e6ea; border-radius: 8px; height: 1.1in; display: flex; align-items: center; justify-content: center; overflow: hidden; background: #fff; }
.misuse-art .art { max-height: 100%; width: 100%; }
.misuse p { display: flex; gap: 6pt; align-items: flex-start; font-size: 8.5pt; margin-top: 6pt; }
.cross { width: 12pt; height: 12pt; flex: none; margin-top: 1pt; }
table.files { border-collapse: collapse; width: 100%; font-size: 8.5pt; margin-bottom: 10pt; }
table.files th { text-align: left; font-weight: 600; border-bottom: 1.5px solid INK; padding: 4pt 6pt 4pt 0; }
table.files td { border-bottom: 1px solid #e3e6ea; padding: 4pt 6pt 4pt 0; vertical-align: top; }
.note { font-size: 8.5pt; color: #4b5563; }
.icon-ground { display: flex; align-items: flex-end; gap: 14pt; padding: 10pt 12pt 6pt; border-radius: 8px; margin-bottom: 6pt; }
.icon-ground.light { background: #f3f3f3; box-shadow: inset 0 0 0 1px #e3e6ea; }
.icon-ground.dark { background: #202020; }
.icon-ground.dark span { color: #9aa1aa; }
.icon-ground.favicon { display: inline-flex; margin-right: 6pt; }
.icon-cell svg { display: block; margin: 0 auto; }
.icon-cell span { display: block; font-size: 7pt; color: SOFT; margin-top: 3pt; text-align: center; }
.icon-zoom { display: flex; gap: 0.3in; margin: 4pt 0 8pt; }
.tray { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8pt; margin-bottom: 8pt; }
.tray-cell { border: 1px solid #e3e6ea; border-radius: 8px; padding: 8pt; }
.tray-icons { display: flex; align-items: flex-end; gap: 8pt; }
.tray-cell h3 { margin-top: 6pt; }
.tray-cell p { font-size: 8pt; color: #4b5563; margin: 0; }
.spin { display: flex; align-items: center; gap: 10pt; margin-bottom: 4pt; }
.spin h3 { width: 52pt; margin: 0; }
.spin .frames { margin-bottom: 0; padding-top: 5pt; padding-bottom: 5pt; }
.frames { display: flex; gap: 10pt; padding: 8pt 10pt; border-radius: 8px; background: #f3f3f3; box-shadow: inset 0 0 0 1px #e3e6ea; margin-bottom: 8pt; width: max-content; }
.rules li { font-size: 9.5pt; }
""".replace("INK", INK).replace("TEAL", TEAL).replace("SOFT", SOFT).replace("PLEX", "../../../web/assets/fonts/ibm-plex")


def page(kicker, title, content, n, cls=""):
    head = (f'<p class="kicker">{kicker}</p><h1>{title}</h1>' if title else "")
    foot = f'<div class="footer"><span>Tabularr brand guidelines</span><span>{n}</span></div>' if n else ""
    return f'<section class="page {cls}">{head}{content}{foot}</section>'


def pages():
    light, dark = b.DARK_INK_WEIGHT, b.LIGHT_INK_WEIGHT
    out = []

    out.append(page("", "", f"""
        {logo("horizontal", "light")}
        <p class="kicker">Brand guidelines</p>
        <h1>The Tabularr logo</h1>
        <p class="note">Construction, wordmark, lockups, color, and use. November 2026.</p>""", 0, "cover"))

    family = [
        ("horizontal", "Horizontal lockup", "The primary logo. Use it wherever there is room for it."),
        ("stacked", "Stacked lockup", "For square and tall spaces, such as a splash screen or a sticker."),
        ("mark", "Mark", "On its own where the name is already present or there is no room for it: the app icon, the favicon, an avatar."),
        ("wordmark", "Wordmark", "Text-only placements, such as a footer or a credit line, where the mark appears nearby."),
    ]
    cells = "".join(f'<div class="cell"><div class="frame">{logo(k, "light")}</div><h3>{t}</h3><p>{d}</p></div>' for k, t, d in family)
    out.append(page("01 · The logo", "Four parts, one system", f'<div class="family">{cells}</div>', 2))

    out.append(page("02 · The mark", "A table with a selected row", f"""
        <div class="cols">
          <div>{mark_diagram()}</div>
          <div>
            <p>Nine tiles on a 3 by 3 grid. The middle row is teal, teal, gold: a selected row, with gold marking the selected cell.</p>
            <ul class="rules">
              <li>Tiles are <b>t</b> wide with gaps of <b>g = t / 2</b>, so the pitch is 1.5 t.</li>
              <li>The whole mark is 4 t square: 512 by 512 at t = {b.fmt(b.T)}, flush on all four sides.</li>
              <li>Every tile's corners are 20% of its side.</li>
              <li>The tiles are square, so they read as cells rather than as a picture of a table.</li>
              <li>Nothing sits behind the tiles, so their outer edge is the mark's edge at every size.</li>
            </ul>
          </div>
        </div>""", 3))

    out.append(page("03 · One color", "The gold cell, without gold", f"""
        <div class="cols even">
          <div>
            <p>The colored row is what sets the mark apart from any other grid of squares. One color cannot draw that row, so the black and white versions make the gold cell's tile hollow.</p>
            <ul class="rules">
              <li>The ring is t / 4 wide, which leaves a center of t / 2.</li>
              <li>The center is a rounded square with the same 20% corners.</li>
              <li>The center is cut out, not painted, so the version works on any ground.</li>
            </ul>
            <div style="max-width:1.6in">{hollow_diagram()}</div>
          </div>
          <div>
            <div class="weight-pair">
              <div class="weight-cell">{logo("mark", "black")}<span>Black, on white</span></div>
              <div class="weight-cell" style="background:{INK}">{logo("mark", "white")}<span style="color:#d7dbe0">White, on slate</span></div>
              <div class="weight-cell">{logo("mark", "light")}<span>Light, on white</span></div>
              <div class="weight-cell" style="background:{TEAL}">{logo("mark", "teal")}<span style="color:#e6f2f0">Teal, on teal</span></div>
            </div>
          </div>
        </div>""", 4))

    out.append(page("04 · The wordmark", "Rubik, outlined, with a cut rr", f"""
        <div class="cols">
          <div>{rr_diagram()}{weight_pair()}</div>
          <div>
            <ul class="rules">
              <li>Rubik, tracking −25 (Illustrator units), outlined. Never typed: the files are the wordmark.</li>
              <li>Weight {light} for dark ink on a light ground, and {dark} for light ink on a dark ground. {light} sits between Rubik's SemiBold and Bold and exists only in these files.</li>
              <li>Light type on a dark ground looks bolder than the same outline dark on light. Measured on screen the two are the same width, so the light-ink wordmark is drawn {light - dark} lighter to look the same.</li>
            </ul>
            <h2>The rr</h2>
            <ul class="rules">
              <li>The second r's stem sits {b.fmt(b.RR_SPACE)} of a stem past the first r's arm tip.</li>
              <li>The cut-out is that tip with each edge moved out by <b>s</b>, the space between a and r.</li>
              <li>The cut runs above the second r, so its top corner stays square. Its lower corner is rounded at the tip's own radius, no rounder.</li>
              <li>The second r stays legible down to the smallest lockup.</li>
            </ul>
            <h2>Type beside the logo</h2>
            <ul class="rules">
              <li>Rubik belongs to the logo alone. Don't set titles, headings, or text in it.</li>
              <li>Set headings in IBM Plex Sans, Tabularr's own typeface.</li>
            </ul>
          </div>
        </div>""", 5))

    out.append(page("05 · Lockups", "Mark and wordmark, locked together", f"""
        <div class="cols lockups">
          <div>{horizontal_diagram()}
            <ul class="rules">
              <li>The cap height is 3 t, centered on the grid, so the cap line and the baseline cross the middle of the top and bottom rows.</li>
              <li>One and a half tiles (1.5 t) of space from the grid to the T.</li>
            </ul>
          </div>
          <div>{stacked_diagram()}
            <ul class="rules">
              <li>The cap height is one pitch.</li>
              <li>One tile of space below the grid.</li>
              <li>The grid and the wordmark share one center line.</li>
            </ul>
          </div>
        </div>
        <p class="note">Use the lockup files as they are. Don't scale the mark or the wordmark inside a lockup, and don't rebuild one from the parts.</p>""", 6))

    out.append(page("06 · Descriptor", "Media Library Manager, under the name", f"""
        <div class="cols descriptor">
          <div>
            {logo("horizontal-descriptor", "light")}
            <div class="descriptor-pair">{logo("stacked-descriptor", "light")}{logo("horizontal-descriptor", "dark", bg="#000000", pad=0.4 * b.T)}</div>
            {logo("wide-descriptor", "light")}
          </div>
          <div>
            <ul class="rules">
              <li>The descriptor says what Tabularr is. Use these lockups where people meet Tabularr for the first time, such as a link preview, the installer, the download page, or a README.</li>
              <li>Under the word it is spaced capitals a fifth of the word's cap height, from the T's stem to the last r's stem.</li>
              <li>It sits one of its own cap heights below the baseline in the horizontal lockup, and one and a half in the stacked lockup.</li>
              <li>Teal, Rubik {b.DESC_WEIGHT}, and {b.DESC_WEIGHT - (b.DARK_INK_WEIGHT - b.LIGHT_INK_WEIGHT)} on a dark ground. The one color versions set it in their own ink.</li>
              <li>The wide lockup adds a rule one word gap past the lockup, as tall as the capitals, in the tile color at 35%. The descriptor follows one word gap later, in title case, Rubik {b.DESC_WIDE_WEIGHT}, two fifths of the word's cap height.</li>
              <li>Each lockup is one drawing, so the gap scales with it. Keep the mark at least 48 px tall, and use the plain lockup below that.</li>
              <li>A tagline never joins them. Where a tagline appears, use the plain lockup.</li>
            </ul>
          </div>
        </div>""", 7))

    out.append(page("07 · Clear space and size", "Room to breathe, and whole pixels on screen", f"""
        <div class="cols">
          <div>{clear_space_diagram()}
            <p class="note">Keep one pitch (1.5 t) clear on every side, measured from the ink. The mark alone takes the same margin.</p>
            <h2 style="margin-top:16pt">Avatars</h2>
            {avatars()}
            <p class="note">For profile pictures and app stores that crop to a circle, use the avatar files, never the mark. The mark's corners reach past a circle drawn on its square. An avatar centers the mark on its ground and sizes the square so the circle clears the farthest ink by one gap (t / 2). Every avatar keeps the teal row and the gold cell, the slate one included.</p>
          </div>
          <div>{sizes()}
            <p class="note">One drawing serves every size. On a screen, set the mark or the lockup in steps of 8 px: 16, 24, 32, 40, 48, and so on. Each step puts every tile, gap, cap line, and baseline on whole pixels, so the edges stay sharp.</p>
            <p class="note">The smallest sizes are 16 px for the mark and 24 px tall for a lockup.</p>
            <p class="note">The app icon, the tray icon, and the favicon put the mark on a slate rounded square, which the next page draws. The square belongs to the mark alone. A lockup never sits on it.</p>
          </div>
        </div>""", 8))

    out.append(page("08 · App icon", "One icon on every ground", f"""
        <div class="cols even">
          <div>
            {icon_grounds()}
            <p class="note">The dark mark on a slate rounded square with the mark's own 20% corners, in every theme. A taskbar, a menu, or a desktop can be light or dark, and nothing says which, so the icon is one drawing on both.</p>
            <h2 style="margin-top:12pt">Fitted under 48 px</h2>
            {icon_zoom()}
            <ul class="rules">
              <li>At every size the slate border is as wide as the gaps, so every line in the grid has one weight. From 48 px the icon is the kit's mark inside that border.</li>
              <li>Under 48 px each size is its own drawing, with its tiles and gaps on whole pixels.</li>
              <li>Pixels left over go to a transparent margin around the square, never to a wider border.</li>
              <li>The square's corner is no rounder than a tile's corner plus a gap, so no tile pokes through it.</li>
            </ul>
          </div>
          <div>
            <h2>The tray</h2>
            <p class="note">The Windows notification area shows the app icon, with its middle row gray while the server is stopped.</p>
            {tray_states()}
            <h2>The spins</h2>
            {spin_frames()}
            <p class="note">While something is under way, one cell steps clockwise around the grid's edge, a cell every 250 ms, so it goes around every two seconds. The cell it just left stays half faded, so the step reads as motion. The gold cell circles the running icon while a task runs. A teal cell circles paper tiles while the server starts, and a red one while it stops.</p>
            <h2>The favicon</h2>
            {favicon_pair()}
            <p class="note">A browser draws the favicon on its own tab strip, so on a dark strip the square turns paper and its light tiles turn slate. The teal and gold tiles stay as they are.</p>
            <p class="note">Use the icon files as they are. Don't scale a small size down from a large one, and don't put the square behind a lockup.</p>
          </div>
        </div>""", 9))

    swatches = "".join([
        swatch("Slate", b.SLATE, "The ink: tiles and wordmark on light grounds.", "oklch(0.375 0.021 251)"),
        swatch("Teal", b.TEAL, "The selected row. Tabularr's accent color.", "oklch(0.616 0.103 185)"),
        swatch("Gold", b.GOLD, "The selected cell. Tabularr's second accent.", "oklch(0.84 0.15 84)"),
        swatch("Paper", b.PAPER, "The light ink, a touch under white so it never glares."),
    ])
    out.append(page("09 · Color", "Slate ink, a teal row, a gold cell", f'<div class="swatches">{swatches}</div>', 10))

    out.append(page("10 · Versions", "Pick the version by its ground", f"""
        {versions_grid()}
        <p class="note" style="margin-top:10pt">Light ink versions (dark, teal, white) set the wordmark at {dark}; dark ink versions at {light}.</p>""", 11))

    out.append(page("11 · Misuse", "Keep it as drawn", misuse_grid(), 12))

    out.append(page("12 · Files", "The download kit", f"""
        <div class="cols">
          <div>
            <p>Every part comes in every version, as SVG and PNG. Names follow one pattern:</p>
            <p><code>tabularr-&lt;part&gt;-&lt;version&gt;.svg</code></p>
            <p>Parts are <code>horizontal</code>, <code>stacked</code>, <code>mark</code>, and <code>wordmark</code>, and the lockups with the descriptor, <code>horizontal-descriptor</code>, <code>stacked-descriptor</code>, and <code>wide-descriptor</code>. The <code>avatar</code> comes in light, dark, and slate, on a square of its ground.</p>
            <p>The <code>icon</code> is the app icon, <code>tabularr-icon-app</code>, as an SVG for 48 px and up, a PNG at every size from 16 to 512 px, and a Windows <code>.ico</code>. Its <code>starting</code>, <code>stopping</code>, and <code>stopped</code> versions are the tray's states, as PNGs from 16 to 40 px and an <code>.ico</code>.</p>
            {file_table()}
          </div>
          <div>
            <h3>SVG</h3>
            <p>The masters. Every shape is real geometry: no masks, clip paths, strokes, or embedded fonts, so they open cleanly in Illustrator, Figma, and browsers. Artboards are tight to the ink; add the clear space yourself.</p>
            <h3>PNG</h3>
            <p>Transparent. Marks at 16, 32, 48, 512, and 1024 px tall, horizontal lockups and wordmarks at 1200 and 2400 px wide, stacked lockups at 800 and 1600 px wide, and wide lockups at 1600 and 3200 px wide. Avatars are opaque, at 512 and 1024 px square. Icon PNGs under 48 px are each fitted to whole pixels, so use the size you need rather than scaling one.</p>
            <h3>Font</h3>
            <p>The wordmark is outlined Rubik (SIL Open Font License, included). Nobody needs the font to use the logo. Headings and text around the logo use IBM Plex Sans, never Rubik.</p>
          </div>
        </div>""", 13))
    return out


def build(edge):
    """Writes the HTML, prints it to PDF and returns the PDF's path."""
    doc = (f'<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Tabularr brand guidelines</title>'
           f'<style>{CSS}</style></head><body>{"".join(pages())}</body></html>')
    b.write(HTML, doc)
    edge.pdf(HTML, PDF)
    return PDF
