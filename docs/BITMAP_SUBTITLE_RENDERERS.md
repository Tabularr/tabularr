---
covers:
  - web/assets/js/bitmap-subtitle-adapter.js
  - web/assets/js/libbitsub.js
  - web/assets/js/libpgs-js.js
  - web/assets/js/libbitsub
  - web/assets/js/app/player-mount.js
  - web/assets/js/app/preview-modals.js
  - src/Web/Controllers/FileSubtitleController.php
  - src/Web/Http/ToolStream.php
  - src/Streaming/MpegTsPesUnwrapper.php
  - src/Streaming/HlsFfmpegCommandBuilder.php
  - src/Web/Views/layout.php
  - setting:ui.player_bitmap_subtitle_mode
---

# Bitmap Subtitle Renderers (PGS / VobSub / DVB)

A PGS, VobSub, or DVB subtitle is a stream of images, so the browser cannot draw it as text. The
video preview modal draws such a track in one of three modes: in the browser, or burned into
the video on the server at 480 lines or at full size. This document covers each mode and what
wires it together.

## Modes

| Mode | Stored value | Drawn by | Server cost |
|---|---|---|---|
| Browser Renderer | `js` | libbitsub in the page | None beyond reading the stream |
| Burn in at 480p | `burn_preview` | ffmpeg, onto the video | A live H.264 encode capped at 480 lines |
| Burn in at Full Quality | `burn_full` | ffmpeg, onto the video | A live H.264 encode at the source's size |

- `ui.player_bitmap_subtitle_mode` sets the starting mode for a browser that has never chosen
  one, from Bitmap Subtitle Rendering in the media table's playback settings. Its default is
  `js`.
- A browser remembers its own choice under the `localStorage` key
  `mediaUi.bitmapSubtitleMode`, which wins over the setting.
- The preview modal shows the mode picker under Bitmap Subtitles, behind a header button that
  appears while a bitmap track is selected. A badge beside it says how the track is drawn now,
  or the renderer's error, and a hint beside the badge says what the mode does. The hint is
  hidden while the badge shows this browser's error, because "This browser draws them" would
  contradict it, and it shows again once a track draws.
- When the modal opens, the track marked default is selected unless it is a bitmap track. A
  bitmap track is selected first only when the file has no other subtitle.

## Browser renderer

The player runtime loads three scripts on the first open of a player. `src/Web/Views/layout.php`
lists their URLs, each only when its file exists.

| File | Role |
|---|---|
| `web/assets/js/libbitsub.js` | Defines `window.libbitsub.createRenderer()`, which imports the vendored module and fetches the stream |
| `web/assets/js/libpgs-js.js` | Defines `window.libpgsjs.createRenderer()` as an alias of the libbitsub one |
| `web/assets/js/bitmap-subtitle-adapter.js` | Defines `window.BitmapSubtitleRendererFactory`, which finds a renderer and returns a handle with `destroy()`, and with `resize()`, which fits the canvas to the video again |

- libbitsub 1.13.3 is vendored under `web/assets/js/libbitsub/` as esm.sh's bundle of it, with
  the wasm of the package's `pkg/` folder beside it. The module loads that wasm from beside
  itself, so the page makes no request to another origin.
- 1.13.0 is the first release that limits the memory and the time a PGS, DVB, or VobSub stream
  may take while it is read, so a damaged track cannot make the page run out of memory or stop
  answering. `PlayerVendoringTest` keeps the vendored release at 1.13.0 or later, and keeps the
  loader's `libbitsub.version` equal to the module's own.
- `libbitsub.js` fetches the stream itself and hands the bytes to the renderer. Given a URL,
  libbitsub fetches it again when its worker fails to start, which for an embedded track is
  a second demux of the whole video.
- libbitsub reads the stream in its worker after the renderer is made and reports how that
  went only through its `onLoaded` and `onError` callbacks. `libbitsub.js` gives the handle back
  once `onLoaded` has fired, rejects with libbitsub's own error from `onError`, and rejects with
  "The subtitle track holds no picture that this browser can read." when the stream was read
  and holds no cue, as an empty stream does.
- libbitsub's own `seeked` handler sets the cue index it last drew to -1, which is also the
  index of a gap between cues, so after a seek back into a gap it took the frame for drawn and
  left the later cue on screen. `libbitsub.js` listens for `seeked` after it, sets that index to
  -2, which no cue has, and asks for the frame at the video's time again, which clears it. PGS
  marks each clear with a cue of its own and never had the fault.
- The adapter tries `window.CustomBitmapSubtitleFactory` first. It then asks
  `window.libbitsub.createRenderer` once, with `{video, sourceUrl, subtitleTrack}`, and passes
  its error out. Only without it does it try the `createRenderer` functions of
  `window.libpgsjs` and `window.libpgs` in several shapes, then a list of constructor globals,
  and throw when none answers.
- `createBitmapSubtitleRenderer()` in `player-mount.js` mounts the handle on the video
  element. A failure leaves the video playing, and the badge says "This browser could not draw
  the subtitles.", the renderer's reason, and "Choose Burn in at 480p or Burn in at Full Quality
  instead."

## Embedded subtitle endpoint

`GET /ui/files/{mediaFileId}/embedded-subtitle?track=N&format=…` streams one subtitle track
of a library file through ffmpeg, mapped as `0:s:N`, with the command `EmbeddedSubtitleReader`
builds, because every read of a subtitle track inside a video goes through it. It starts a process, so it takes the
page's token in its query as `_csrf`, and `app/preview-modals` adds it to every track address.

| `format` | Output | Reader |
|---|---|---|
| `vtt`, the default | WebVTT | Shaka Player's text tracks |
| `srt` | The SRT text | The text preview, which View of a subtitle track a run wrote opens |
| `ass` | The ASS script | JASSUB |
| `sup` | A PGS track's packets copied into ffmpeg's `sup` muxer | The browser renderer |
| `pes` | A DVB track's packets copied into MPEG-TS, sent as the PES packets it carries | The browser renderer |
| `mks` | Any other bitmap track's packets copied into a Matroska file | The browser renderer |

- The player asks for a PGS track as `sup`, a DVB track as `pes`, and every other bitmap track
  as `mks`, because ffmpeg's `sup` muxer refuses every codec but PGS and the answer, already sent
  as a 200, then carries no bytes. It hands the renderer a file name ending in `.sup`, `.dvb`, or
  `.mks` with the stream, because libbitsub picks its reader by that name, and reads `.mks` as
  VobSub.
- libbitsub 1.13.3 reads a DVB subtitle only as raw segments, as MPEG PES packets, or in its own
  wrapper, never from Matroska, and ffmpeg has no muxer that writes bare PES packets. So `pes`
  copies the track into MPEG-TS with `-muxdelay 0 -muxpreload 0`, because the muxer's default
  delay would move every cue 1.4 s later, and `MpegTsPesUnwrapper` sends the payloads of the
  transport packets of the one stream whose packets start with a PES start code, joined into
  whole PES packets. Read straight from MPEG-TS, libbitsub found only the PES packets short
  enough to fit in one transport packet, which are the clears, and drew nothing.
- `ToolStream::send()` takes the unwrapper as a filter that each piece passes through before it
  is sent. Its byte limit counts what ffmpeg wrote.

- `ToolStream` sends it, and ends ffmpeg at `EMBEDDED_SUBTITLE_STREAM_MAX_BYTES`, 256 MB, after 20
  minutes without a byte, and when the browser leaves. ffmpeg also ends at that size itself, because on
  Windows it writes to a file ahead of a browser that reads slowly.
- The endpoint serves a trashed copy as it serves a live file, because the preview offers
  the same track list for both.
- A staged output and a trash copy have no library row, so they have endpoints of their own,
  `GET /ui/staged/{id}/outputs/{index}/embedded-subtitle` and
  `GET /ui/trash-copies/{id}/embedded-subtitle`, which take the same query and read the file
  their locator resolves, as the serve routes do. `App\Web\Services\Files\PlaybackSubjects`
  resolves the three kinds, and `app/preview-modals` builds every track address on the
  file's own route, its `fileBase`.
- `GET /ui/staged/{id}/outputs/{index}/subtitles` lists the subtitle outputs of the same row
  that sit beside a staged video and are named after it, such as the subtitle a split cut for
  its part, and `/subtitle-vtt` on each of them converts it as a library subtitle file is
  converted, so the Staged Files player offers them in its Subs menu.
- The extraction demuxes the whole source. The response kills ffmpeg when the browser
  disconnects, so an abandoned read frees its worker.
- On POSIX, ffmpeg runs through a shell that closes every inherited descriptor above
  stderr. A child holding the web server's sockets keeps keep-alive connections open that
  nothing reads.
- Edit Subtitles reads a PGS stream from the embedded text cache through
  `/ui/subtitles/source-file`, as [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md#the-embedded-text-cache)
  describes, rather than from this endpoint.

## Burn-in

A burn-in reloads the HLS session with the subtitle stream drawn onto the video, so the
picture the browser receives already holds the subtitles.
`HlsFfmpegCommandBuilder::build()` takes the track and the profile, `preview` or `full`.

| Profile | Filter | Encoder |
|---|---|---|
| `preview` | `overlay`, then `scale=-2:min(ih\,480)` | libx264 `-preset superfast -crf 29` |
| `full` | `overlay` | libx264 `-preset veryfast -crf 23` |

- Both profiles write `-pix_fmt yuv420p` and stereo AAC at 192 kb/s.
- A conversion size the viewer chose also caps a burn-in, and the smaller of the two caps
  wins. [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md#the-cap-composes-with-the-burn-in-path)
  holds that rule.
- Most of the preview profile's saving is in the pixel count, so its 480-line cap is the
  profile rather than a detail of it.
- The subtitle is drawn onto the video track that plays, which a still picture before the film
  is not, and the first run keeps the times of its source, as
  [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md#where-a-seek-lands) says.
- The burn and its profile are part of the HLS session key, so a burned session and a plain
  one of the same file never share segments.
