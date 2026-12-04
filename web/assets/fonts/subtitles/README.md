# Subtitle preview faces

The faces JASSUB draws an ASS preview with, so the box Cover Burned-in Subtitles shows is
the size a player draws. `app/subtitle-fonts.js` maps each family name to its files, and
`App\MediaProcessing\Subtitles\Cover\CoverFonts` lists the same families as the cover's
font suggestions. A page loads a face only when a script names its family.

| Face | Release | Files | License |
|---|---|---|---|
| Liberation Sans Bold | Liberation Fonts 2.1.5, github.com/liberationfonts/liberation-fonts | `LiberationSans-Bold.ttf` | `LICENSE-Liberation.txt`, SIL Open Font License 1.1 |
| Noto Sans | Noto Sans 2.015, the hinted builds in github.com/notofonts/notofonts.github.io | `NotoSans-Regular.ttf`, `NotoSans-Bold.ttf` | `LICENSE-Noto.txt`, SIL Open Font License 1.1 |
| DejaVu Sans | DejaVu Fonts 2.37, `dejavu-sans-ttf-2.37.zip` from github.com/dejavu-fonts/dejavu-fonts | `DejaVuSans.ttf` | `LICENSE-DejaVu.txt`, the Bitstream Vera and Arev license |

Liberation Sans Regular is `web/assets/js/jassub-default.woff2`, the face JASSUB ships, and
Roboto Regular is `web/assets/shaka/roboto-400.ttf`, the face the video player ships. DejaVu
Sans and Roboto have no bold here, so libass draws their bold by thickening the regular face.

The files are unmodified. To upgrade, replace them from a newer release of the same project,
keep the names, and update the versions here and in docs/SECURITY.md.
