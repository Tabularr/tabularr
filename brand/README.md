# Tabularr brand

The Tabularr logo: the mark, the wordmark, and both lockups, with the guidelines for using them.

The GNU Affero General Public License covers Tabularr except its brand: the
logo, the Tabularr name, and the robot drawings in web/assets/img/robot/. Their
terms are in brand/README.md.

- `logo/tabularr-brand-guidelines.pdf` is the guide: construction, wordmark, lockups, clear
  space, minimum sizes, the app icon and the tray's states, color, versions, and misuse.
- `logo/kit/svg/` holds the masters and `logo/kit/png/` transparent exports, one folder per
  part. Names follow `tabularr-<part>-<version>.svg`, and the guide's last page lists the
  versions. `logo/kit/svg/avatar/` holds the mark on a square of its ground, sized for
  profile pictures that a platform crops to a circle.
- `logo/kit/svg/icon/`, `logo/kit/png/icon/`, and `logo/kit/ico/icon/` hold the app icon,
  `tabularr-icon-app`, and the Windows tray's `starting`, `stopping`, and `stopped` states.
  Starting and stopping are the first frames of their spins. They are the same bytes the app
  ships. Each PNG under 48 px is its own drawing fitted to whole
  pixels.
- `logo/build.py` draws every file from one set of rules, and `logo/guide.py` writes the guide.

## Using the logo and the robot drawings

The logo and the robot drawings, which wear the logo, are not covered by the AGPL that covers
this repository's code. You may use the files unchanged to refer to Tabularr: in an article,
a review, a list of tools, a package, or a link to the project. Don't alter them, combine them with another mark, or use them in a way that
suggests the project endorses you or your product.

The wordmark is outlined Rubik, by the Rubik Project Authors, under the SIL Open Font License
1.1 (`logo/fonts/rubik/OFL.txt`). Using the logo needs no font.

## Using the name

The name "Tabularr" means the releases of this project, and the AGPL grants no rights to it.
You may use it to refer to Tabularr, as in an article, a review, or a package of an unchanged
release. A modified version you distribute or host takes a name of its own, and may say that
it is based on Tabularr. Don't use the name in a product, domain, or account name in a way
that suggests it is this project.

Rubik belongs to the logo alone. Headings beside the logo use IBM Plex Sans.

## Rebuilding

Every change to the logo, an icon, or a page of the guide runs `python logo/build.py` and
commits everything it writes. No file the build writes is edited by hand.

- The build rewrites the kit, the guide, and `logo/tabularr-logo-kit.zip`, the download bundle,
  which is not tracked.
- `logo/icons.py` writes the app's icons in the same run: the favicon, the lockups, and the
  marks in `web/assets/img/brand/`, the desktop window's `desktop/icons/icon.ico` and
  `icon.png`, the Linux icon theme sizes in `desktop/icons/hicolor/`, the macOS icon
  `desktop/icons/icon.icns` that the Mac app and its server bundle carry, the splash's wordmark
  in `desktop/assets/`, and the Windows tray's states in `deploy/windows/tray-icons/`. It writes
  the icon files of the kit from the same bytes.
- The guide is printed from `logo/guide.py`, which draws every diagram and icon from the build's
  own geometry. A change that alters what a page shows or says, such as a new size, color,
  state, or rule, edits that page in `guide.py` in the same branch, so the PDF never describes
  an older logo.
- The build ends by writing `logo/built-from.txt`, the hash of each source it read.
  `LogoBuildTest` fails while any source differs from its hash, so a source changed without a
  rebuild cannot merge.
- The build is deterministic. A run on unchanged sources rewrites the kit and the icons byte for
  byte, and only the PDF, which carries its print date, shows as changed.

The website's Brand page offers the same zip, which the site's release step builds from the
tracked kit and guide.

The build needs skia-pathops, fonttools, uharfbuzz, and Pillow, with `LOGO_PYLIB` naming their
folder when they are not installed, and Microsoft Edge for the PNG and PDF exports, with
`LOGO_EDGE` naming it when it is elsewhere.
