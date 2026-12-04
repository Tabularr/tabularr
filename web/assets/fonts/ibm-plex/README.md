# IBM Plex

The app's two faces, IBM Plex Sans for the interface and IBM Plex Mono for paths, logs and
code. `web/assets/css/app/fonts.css` declares them, and docs/STYLE_GUIDELINES.md
"4. Typography" says which text takes which.

The files are IBM's own split woff2 builds, unmodified apart from the file names, taken from
the npm packages IBM publishes from github.com/IBM/plex:

| Face | Package | Files |
|---|---|---|
| IBM Plex Sans | `@ibm/plex-sans-variable@0.2.0` (IBM Plex Sans Var 3.0) | `IBMPlexSansVar-{Roman,Italic}-*.woff2`, renamed from `IBM Plex Sans Var-*.woff2` |
| IBM Plex Mono | `@ibm/plex-mono@2.5.0` | `IBMPlexMono-{Regular,Medium,SemiBold,Bold,Italic}-*.woff2` |

Plex Sans is the variable build, so one file per subset carries every weight from 100 to
700. Each face is split into IBM's subsets: Latin1, Latin2, Latin3 (Vietnamese), Greek,
Cyrillic and Pi (arrows, math and spaces). Plex Mono has no Greek. A browser downloads a
subset only when a page draws a character in its `unicode-range`.

`LICENSE.txt` is IBM's SIL Open Font License 1.1, which both packages ship. To upgrade,
replace the files from a newer release of the same packages, keep the names, and update the
versions here and in docs/SECURITY.md.
