"""Cuts the app's Font Awesome solid font to the glyphs a website page can show.

glyphs.php lists them: the icon of each page and task in site/data/app-names.json, each menu
group's icon, and the marks the site draws beside a block. This writes
site/public/assets/icons.woff2 and site/public/assets/icons.css, which SiteIconsTest holds to
that list and to each other.

Run: python tools/site-icons/build.py  (needs fonttools and brotli; SITE_ICONS_PYLIB names their
folder, and PHP names the PHP binary when it is not php)
"""

import hashlib
import io
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
REPOSITORY = os.path.dirname(os.path.dirname(HERE))
sys.path.insert(0, os.environ.get("SITE_ICONS_PYLIB", ""))

from fontTools import subset  # noqa: E402
from fontTools.ttLib import TTFont  # noqa: E402

FONTAWESOME = os.path.join(REPOSITORY, "web", "assets", "fontawesome")
ASSETS = os.path.join(REPOSITORY, "site", "public", "assets")
PHP = os.environ.get("PHP", "php")


def glyphs() -> list:
    """The glyphs glyphs.php lists, such as fa-plug."""
    out = subprocess.run([PHP, os.path.join(HERE, "glyphs.php")], check=True, capture_output=True, text=True).stdout
    return [line.strip() for line in out.splitlines() if line.strip()]


def codepoints() -> dict:
    """Each glyph's codepoint, read from the app's Font Awesome stylesheet, where several selectors share one rule."""
    with open(os.path.join(FONTAWESOME, "css", "all.min.css"), encoding="utf-8") as handle:
        css = handle.read()
    points = {}
    for selectors, point in re.findall(r'((?:\.fa-[a-z0-9-]+:before,?)+)\{content:"\\([0-9a-f]+)"\}', css):
        for name in re.findall(r"\.(fa-[a-z0-9-]+):before", selectors):
            points[name] = int(point, 16)
    return points


def version() -> str:
    """The Font Awesome release the app ships, from its stylesheet's banner."""
    with open(os.path.join(FONTAWESOME, "css", "all.min.css"), encoding="utf-8") as handle:
        banner = handle.read(400)
    match = re.search(r"Font Awesome Free ([0-9.]+)", banner)
    return match.group(1) if match else ""


def font(points: list) -> bytes:
    """The solid font cut to the codepoints, the same bytes on every run."""
    source = TTFont(os.path.join(FONTAWESOME, "webfonts", "fa-solid-900.woff2"), recalcTimestamp=False)
    options = subset.Options()
    options.flavor = "woff2"
    options.layout_features = []
    options.name_IDs = []
    options.notdef_outline = False
    cutter = subset.Subsetter(options)
    cutter.populate(unicodes=sorted(points))
    cutter.subset(source)
    buffer = io.BytesIO()
    source.flavor = "woff2"
    source.save(buffer)
    return buffer.getvalue()


def stylesheet(names: list, points: dict, woff2: bytes) -> str:
    rules = "\n".join(f'.{name}::before {{ content: "\\{points[name]:x}"; }}' for name in names)
    digest = hashlib.sha256(woff2).hexdigest()
    return (
        f"/* Font Awesome Free {version()} solid, cut by tools/site-icons/build.py to the {len(names)} glyphs a page\n"
        "   of the website can show. Icons: CC BY 4.0. Font: SIL OFL 1.1. https://fontawesome.com/license/free\n"
        f"   icons.woff2 sha256: {digest} */\n"
        '@font-face { font-family: "Font Awesome 6 Free"; font-style: normal; font-weight: 900; font-display: block; '
        'src: url("icons.woff2") format("woff2"); }\n'
        "/* stylelint-disable-next-line font-family-no-missing-generic-family-keyword -- "
        "a generic family would draw an icon's codepoint as a box. */\n"
        '.fa-solid { display: inline-block; font-family: "Font Awesome 6 Free"; font-style: normal; font-weight: 900; '
        "font-variant: normal; line-height: 1; text-rendering: auto; }\n"
        f"{rules}\n"
    )


def main() -> None:
    names = glyphs()
    points = codepoints()
    missing = [name for name in names if name not in points]
    if missing:
        sys.exit("Font Awesome has no glyph named " + ", ".join(missing))
    woff2 = font([points[name] for name in names])
    with open(os.path.join(ASSETS, "icons.woff2"), "wb") as handle:
        handle.write(woff2)
    with open(os.path.join(ASSETS, "icons.css"), "w", encoding="utf-8", newline="\n") as handle:
        handle.write(stylesheet(names, points, woff2))
    print(f"Wrote {len(names)} glyphs: icons.woff2 {len(woff2)} bytes")


if __name__ == "__main__":
    main()
