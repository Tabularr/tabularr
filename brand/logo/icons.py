"""Writes the app's icons and the favicons from the kit's own files. build.py calls build(),
after the kit, so one run keeps every icon in step with the kit.

Each output is a kit file copied, or the app icon rasterized:

- web/assets/img/brand/: the kit files the app's pages show, and the favicon as an SVG and a
  32 px PNG. The website serves the same favicon from here.
- desktop/icons/icon.ico and icon.png: the desktop window's icon, which Tauri builds into
  the Windows exe and the Linux window, and which the Windows installer uses.
- desktop/icons/hicolor/: the Linux icon theme sizes the packages install.
- desktop/icons/icon.icns: the macOS icon, which the Mac app and the server bundle
  `deploy/run-app.sh` builds on a Mac both carry, so every Finder view and privacy prompt shows
  this drawing.
- desktop/assets/tabularr-wordmark.svg: the kit's wordmark for a dark ground, which the desktop
  window's splash sets under the moving grid as the stacked lockup does.
- desktop/icons/tray/: the Linux tray's two states, running and stopped, as 40 px PNGs the
  window builds in. They are the Windows tray's largest frames.
- deploy/windows/tray-icons/: the Windows tray's app icon, plain, gray when stopped, and in
  the eight frames of each spin: the gold cell while a task runs, a teal cell on paper tiles
  while the server starts and a red one while it stops, each with a faded cell behind it.
- kit/svg/icon/, kit/png/icon/ and kit/ico/icon/: the app icon and the tray's states in the
  download kit, the same bytes the app ships. The app version is the SVG, a PNG at each size a
  platform asks for and the Windows .ico. Each state is its PNGs and its .ico.

An icon sits on light and dark taskbars, menus, tabs and desktops, and a browser's or a
system's color scheme says nothing about which, so the app icon is one drawing everywhere:
the dark mark on a rounded slate square with the mark's own 20% corners. At every size the
border of slate is as wide as the gaps, so every line in the grid has one weight. From 48 px
it is the kit's mark inside that border. Under that the tiles and gaps are fitted to whole
pixels, and any pixels left over are a transparent margin around the slate square. The
square's corner is never rounder than a tile's corner plus a gap, or a corner tile pokes
through it.

The SVG favicon is the one exception. A browser draws it on its own tab strip and reads its
media queries in the browser's color scheme, which follows the strip. So under a dark scheme it
turns into the light mark on a paper square, which stands out on a dark strip where slate would
sink into it. The 32 px PNG, for a browser that takes no SVG favicon, stays the slate icon.
"""

import io
import os
import re
import shutil
import struct

from PIL import Image

import build as b

REPO = os.path.dirname(os.path.dirname(b.HERE))
WEB = os.path.join(REPO, "web", "assets", "img", "brand")
DESKTOP = os.path.join(REPO, "desktop", "icons")
TRAY = os.path.join(REPO, "deploy", "windows", "tray-icons")
LINUX_TRAY = os.path.join(REPO, "desktop", "icons", "tray")
KIT_ICON = "tabularr-icon"
APP_ID = "com.tabularr.tabularr"


# The kit files the app shows unchanged: the dark lockup on the Light and Dark themes' slate bars
# and on a dark sign-in card, the light lockup on a light card, and the mark on its own, the
# light one on the Light theme's pages and the dark one on the Dark theme's, where a table marks
# the order Tabularr uses with it.
COPIED = [
    "svg/horizontal/tabularr-horizontal-dark.svg",
    "svg/horizontal/tabularr-horizontal-light.svg",
    "svg/mark/tabularr-mark-dark.svg",
    "svg/mark/tabularr-mark-light.svg",
]
FAVICON = "tabularr-favicon.svg"
# The wordmark the desktop window's splash sets on the app icon's slate.
SPLASH_WORDMARK = "svg/wordmark/tabularr-wordmark-dark.svg"
SPLASH_WORDMARK_OUT = os.path.join(REPO, "desktop", "assets", "tabularr-wordmark.svg")
FAVICON_PNG = "tabularr-favicon-32x32.png"

# The sizes each platform asks for. Windows picks from the .ico by display scale: 16 to 40 for
# title bars, lists and the taskbar, 48 and up for the desktop and Explorer's large views. The
# Linux sizes are the hicolor theme's own folders.
ICON_MARK = "dark"
ICO_SIZES = [16, 20, 24, 32, 40, 48, 64, 96, 128, 256]
WINDOW_PNG = 512
HICOLOR_SIZES = [16, 22, 24, 32, 48, 64, 96, 128, 256, 512]
SMALL_BELOW = 48
APP_PNG_SIZES = sorted(set(ICO_SIZES + HICOLOR_SIZES + [WINDOW_PNG]))

# The macOS icon's entries, as iconutil writes an iconset: each type, its size, and whether it
# holds ARGB rather than a PNG. macOS draws a PNG in the 16 and 32 pixel types as noise in small
# lists such as System Settings, so those two are run-length ARGB.
ICNS_TYPES = [
    ("ic04", 16, True), ("ic05", 32, True), ("ic11", 32, False), ("ic12", 64, False),
    ("ic07", 128, False), ("ic13", 256, False), ("ic08", 256, False), ("ic14", 512, False),
    ("ic09", 512, False), ("ic10", 1024, False),
]

# Each small size's tile and gap in whole pixels. The border equals the gap, and the rest of the
# side is a transparent margin, which has to come out a whole pixel count on each side. Lines
# are 2 px wherever the size allows, since a 1 px edge of slate fades into a light taskbar.
# The square's corner is no rounder than a tile's corner plus the line, or the corner tiles
# poke through it.
SMALL_FIT = {16: (4, 1), 20: (4, 2), 22: (4, 2), 24: (4, 2), 32: (8, 2), 40: (10, 2)}

# The tray's still states and the color each one gives the middle row of the grid, gold cell
# included. A running server keeps the row's own teal and gold.
TRAY_SIZES = [16, 20, 24, 32, 40]
TRAY_ROWS = {"running": None, "stopped": "#8b929c"}
STATUS_ROW = 1
STATUS_CELLS = (0, 1, 2)

# A spin steps one cell clockwise around the edge of the grid, one frame per cell, starting from
# the gold cell's own place at the end of the middle row. A task spins the gold cell on the
# running icon. Starting and stopping spin a teal or red cell on paper tiles, and their first
# frame is the state's icon in the kit. The cell the spin just left keeps its color halfway to
# paper, even on the teal row, so each frame shares a lit cell with the last and reads as motion.
SPIN_PATH = [(1, 2), (2, 2), (2, 1), (2, 0), (1, 0), (0, 0), (0, 1), (0, 2)]
SPINS = {"task": None, "starting": b.hexcolor(b.TEAL), "stopping": "#d9403a"}


def kit_svg(path):
    """A kit SVG's width, height and drawing, without its root element, title or ids."""
    with open(os.path.join(b.KIT, path), encoding="utf-8") as f:
        text = f.read()
    _, _, w, h = (float(v) for v in re.search(r'viewBox="([^"]+)"', text).group(1).split())
    body = re.sub(r"^.*?</title>\n", "", text, flags=re.S).rsplit("</svg>", 1)[0].strip()
    return w, h, re.sub(r' id="[^"]*"', "", body)


def small_icon_svg(size, status=None, gold=(1, 2), spin=None, tail=None):
    """The app icon under 48 px: fitted tiles on slate inside a transparent margin, with the gold
    cell at gold (row, column). A status color repaints the middle row. A spin color instead
    leaves every tile paper but the one at gold. A tail cell takes the gold cell's color halfway
    to paper."""
    tile, gap = SMALL_FIT[size]
    margin = (size - 3 * tile - 4 * gap) / 2
    square = size - 2 * margin
    front, (row_color, _, gold_color), *_ = b.GROUNDS["dark"]
    colors = [[front] * 3, [row_color] * 3, [front] * 3]
    colors[gold[0]][gold[1]] = gold_color
    if spin:
        colors = [[front] * 3 for _ in range(3)]
        colors[gold[0]][gold[1]] = b.from_hex(spin)
    if tail:
        head = colors[gold[0]][gold[1]]
        colors[tail[0]][tail[1]] = tuple((h + p) / 2 for h, p in zip(head, front))
    if status:
        for col in STATUS_CELLS:
            colors[STATUS_ROW][col] = b.from_hex(status)
    body = (f'<rect x="{b.fmt(margin)}" y="{b.fmt(margin)}" width="{b.fmt(square)}" height="{b.fmt(square)}" '
            f'rx="{b.fmt(min(b.CORNER * square, b.CORNER * tile + gap))}" fill="{b.hexcolor(b.SLATE)}"/>\n')
    for row in range(3):
        for col in range(3):
            x, y = margin + gap + col * (tile + gap), margin + gap + row * (tile + gap)
            body += (f'<rect x="{b.fmt(x)}" y="{b.fmt(y)}" width="{tile}" height="{tile}" '
                     f'rx="{b.fmt(b.CORNER * tile)}" fill="{b.hexcolor(colors[row][col])}"/>\n')
    return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{size}" height="{size}" viewBox="0 0 {size} {size}">\n'
            f'<title>Tabularr</title>\n{body}</svg>\n')


def favicon_svg(size=16):
    """The small app icon, slate in a light color scheme, and a paper square holding slate tiles
    in a dark one. The teal and gold tiles stay as they are."""
    svg = small_icon_svg(size)
    slate, paper = b.hexcolor(b.SLATE), b.hexcolor(b.PAPER)
    style = (f'<style>.ground{{fill:{slate}}}.ink{{fill:{paper}}}'
             f'@media (prefers-color-scheme: dark){{.ground{{fill:{paper}}}.ink{{fill:{slate}}}}}</style>\n')
    svg = svg.replace('</title>\n', '</title>\n' + style, 1)
    svg = svg.replace(f'fill="{slate}"', 'class="ground"', 1)
    return svg.replace(f'fill="{paper}"', 'class="ink"')


def full_icon_svg():
    """The app icon from 48 px: the kit's mark inside a slate border as wide as its gaps."""
    w, _, body = kit_svg(f"svg/mark/tabularr-mark-{ICON_MARK}.svg")
    side = w + 2 * b.G
    tile = b.d_of(b.rrect(0, 0, side, side, min(b.CORNER * side, b.R + b.G)))
    dx = dy = b.G
    return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{b.fmt(side)}" height="{b.fmt(side)}" '
            f'viewBox="0 0 {b.fmt(side)} {b.fmt(side)}">\n<title>Tabularr</title>\n'
            f'<path fill="{b.hexcolor(b.SLATE)}" d="{tile}"/>\n<g transform="translate({b.fmt(dx)} {b.fmt(dy)})">\n{body}\n</g>\n</svg>\n')


def png_bytes(edge, name, svg_text, size):
    """An icon drawing at size pixels square, as PNG bytes."""
    out = os.path.join(edge.tmp, f"{name}-{size}.png")
    edge.png(svg_text, out, size, size)
    with open(out, "rb") as f:
        return f.read()


def app_icon_png(edge, size):
    """The app icon at size pixels square, as PNG bytes."""
    return png_bytes(edge, "icon", small_icon_svg(size) if size < SMALL_BELOW else full_icon_svg(), size)


def ico(frames):
    """An .ico of the given PNG frames: 32-bit bitmaps under 256 px, PNG at 256, as Windows reads best."""
    entries = []
    for size, data in sorted(frames.items()):
        if size >= 256:
            entries.append((size, data))
            continue
        image = Image.open(io.BytesIO(data)).convert("RGBA")
        rows = []
        for y in reversed(range(size)):
            row = bytearray()
            for x in range(size):
                r, g, bl, a = image.getpixel((x, y))
                row += bytes((bl, g, r, a))
            rows.append(bytes(row))
        mask_row = bytes(((size + 31) // 32) * 4)
        header = struct.pack("<IiiHHIIiiII", 40, size, size * 2, 1, 32, 0, 0, 0, 0, 0, 0)
        entries.append((size, header + b"".join(rows) + mask_row * size))
    out = bytearray(struct.pack("<HHH", 0, 1, len(entries)))
    offset = 6 + 16 * len(entries)
    for size, data in entries:
        n = 0 if size >= 256 else size
        out += struct.pack("<BBBBHHII", n, n, 0, 0, 1, 32, len(data), offset)
        offset += len(data)
    for _, data in entries:
        out += data
    return bytes(out)


def icns_runs(values):
    """A channel in icns run-length form: 0x80+n-3 then the byte for a run of n, else n-1 then n bytes."""
    out, i = bytearray(), 0
    while i < len(values):
        run = 1
        while i + run < len(values) and run < 130 and values[i + run] == values[i]:
            run += 1
        if run >= 3:
            out += bytes((0x80 + run - 3, values[i]))
            i += run
            continue
        start = i
        while i < len(values) and i - start < 128:
            if i + 2 < len(values) and values[i] == values[i + 1] == values[i + 2]:
                break
            i += 1
        out += bytes((i - start - 1,)) + bytes(values[start:i])
    return bytes(out)


def icns(frames):
    """A macOS .icns of the given PNG frames, laid out as ICNS_TYPES says."""
    entries = b""
    for kind, size, argb in ICNS_TYPES:
        data = frames[size]
        if argb:
            channels = Image.open(io.BytesIO(data)).convert("RGBA").split()
            red, green, blue, alpha = (channel.tobytes() for channel in channels)
            data = b"ARGB" + b"".join(icns_runs(c) for c in (alpha, red, green, blue))
        entries += kind.encode("ascii") + struct.pack(">I", 8 + len(data)) + data
    return b"icns" + struct.pack(">I", 8 + len(entries)) + entries


def write_bytes(path, data):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "wb") as f:
        f.write(data)


def spin_svg(size, name, step):
    """Frame step of the spin called name at size pixels."""
    return small_icon_svg(size, gold=SPIN_PATH[step], spin=SPINS[name], tail=SPIN_PATH[step - 1])


def kit_path(fmt, version, size=None):
    """A kit icon file's path, named as every kit file is: tabularr-icon-<version>[-<w>x<h>].<format>."""
    suffix = f"-{size}x{size}" if size else ""
    return os.path.join(b.KIT, fmt, "icon", f"{KIT_ICON}-{version}{suffix}.{fmt}")


def write_kit_state(state, tray):
    """A tray state's PNGs and .ico in the kit."""
    for size in TRAY_SIZES:
        write_bytes(kit_path("png", state, size), tray[size])
    write_bytes(kit_path("ico", state), ico(tray))


def build(edge):
    """Writes every icon and returns the sizes made, for the build's report."""
    if os.path.isdir(WEB):
        shutil.rmtree(WEB)
    for path in COPIED:
        os.makedirs(WEB, exist_ok=True)
        shutil.copyfile(os.path.join(b.KIT, path), os.path.join(WEB, os.path.basename(path)))
    b.write(os.path.join(WEB, FAVICON), favicon_svg())
    shutil.copyfile(os.path.join(b.KIT, SPLASH_WORDMARK), SPLASH_WORDMARK_OUT)

    frames = {size: app_icon_png(edge, size) for size in APP_PNG_SIZES}
    app_ico = ico({s: frames[s] for s in ICO_SIZES})
    b.write(kit_path("svg", "app"), full_icon_svg())
    for size in APP_PNG_SIZES:
        write_bytes(kit_path("png", "app", size), frames[size])
    write_bytes(kit_path("ico", "app"), app_ico)
    write_bytes(os.path.join(WEB, FAVICON_PNG), frames[32])
    if os.path.isdir(TRAY):
        shutil.rmtree(TRAY)
    if os.path.isdir(LINUX_TRAY):
        shutil.rmtree(LINUX_TRAY)
    for state, status in TRAY_ROWS.items():
        tray = {s: png_bytes(edge, f"tray-{state}", small_icon_svg(s, status), s) for s in TRAY_SIZES}
        write_bytes(os.path.join(TRAY, f"tabularr-tray-{state}.ico"), ico(tray))
        write_bytes(os.path.join(LINUX_TRAY, f"{state}.png"), tray[TRAY_SIZES[-1]])
        if status:
            write_kit_state(state, tray)
    for name, color in SPINS.items():
        for step in range(len(SPIN_PATH)):
            tray = {s: png_bytes(edge, f"tray-{name}-{step}", spin_svg(s, name, step), s) for s in TRAY_SIZES}
            write_bytes(os.path.join(TRAY, f"tabularr-tray-{name}-{step}.ico"), ico(tray))
            if color and step == 0:
                write_kit_state(name, tray)
    write_bytes(os.path.join(DESKTOP, "icon.ico"), app_ico)
    write_bytes(os.path.join(DESKTOP, "icon.png"), frames[WINDOW_PNG])
    mac_frames = {**frames, 1024: app_icon_png(edge, 1024)}
    write_bytes(os.path.join(DESKTOP, "icon.icns"), icns(mac_frames))
    hicolor = os.path.join(DESKTOP, "hicolor")
    if os.path.isdir(hicolor):
        shutil.rmtree(hicolor)
    for size in HICOLOR_SIZES:
        write_bytes(os.path.join(hicolor, f"{size}x{size}", "apps", f"{APP_ID}.png"), frames[size])
    b.write(os.path.join(hicolor, "scalable", "apps", f"{APP_ID}.svg"), full_icon_svg())
    return {"ico": ICO_SIZES, "window": [WINDOW_PNG], "hicolor": HICOLOR_SIZES, "icns": sorted({s for _, s, _ in ICNS_TYPES}),
            "tray": TRAY_SIZES}
