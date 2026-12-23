---
covers:
  - src/Web/Services/Files/MediaFormatClassifier.php
  - src/Web/Services/Files/MediaInfoResponsePresenter.php
  - src/Web/Config/VideoTranscodePrompt.php
  - src/Web/Controllers/FileStreamController.php
  - src/Web/Controllers/FileMediaInfoController.php
  - src/Web/Http/MimeTypes.php
  - src/Web/Http/PlayedFile.php
  - src/Web/Controllers/PlayerPreferencesController.php
  - src/Streaming/HlsVideoMode.php
  - src/Streaming/VideoCopyCheck.php
  - src/Streaming/HlsFirstSegment.php
  - src/Streaming/HlsFfmpegCommandBuilder.php
  - src/Streaming/HlsSessionManager.php
  - src/Streaming/HlsSegmentLayout.php
  - src/Streaming/HlsMp4Run.php
  - src/Streaming/HlsEncodeRun.php
  - src/Streaming/HlsInput.php
  - src/Streaming/SourceFacts.php
  - src/Streaming/SourceProbe.php
  - src/Streaming/HlsPlaylistBuilder.php
  - src/Streaming/KeyframeProber.php
  - src/Streaming/MatroskaKeyframeIndex.php
  - src/Streaming/Mp4KeyframeIndex.php
  - src/Streaming/Mp4SampleTimes.php
  - src/Streaming/Mp4SyncSamples.php
  - src/Streaming/HlsSessionStopper.php
  - src/Streaming/HlsSubject.php
  - src/Web/Services/Files/PlaybackSubjects.php
  - web/assets/js/app/audio-conversion.js
  - web/assets/js/app/playback-consent.js
  - web/assets/js/app/graphics-acceleration.js
  - web/assets/js/app/player-mount.js
  - web/assets/js/app/player-runtime.js
  - web/assets/js/app/player-seek-note.js
  - web/assets/js/app/preview-modals.js
  - setting:ui.player_video_transcode
  - setting:ui.player_transcode_resolution
---

# Video preview playback — who decides what the browser can play

The preview modal plays a library file by transcoding it to HLS on demand, through
`/ui/files/{id}/hls/{audioTrack}/…`, which `App\Web\Controllers\FileStreamController` serves.
Every one of those addresses starts or restarts ffmpeg, so each carries the page's token as
`_csrf`, and the playlist is served with it written onto every segment. docs/SECURITY.md
"CSRF is deny-by-default in the same place" says why.
This document covers one decision in that path: what happens to the video stream, and why the
answer cannot come from the server alone.

## The rule

The browser decides whether it can decode the video. The server names the codec precisely
enough for the question to have an answer.

The decision runs in five steps:

1. `App\Web\Services\Files\MediaFormatClassifier::browserVideoMimeType()` turns the
   mediainfo video track into an RFC 6381 media type, `video/mp4; codecs="hvc1.2.4.L120.B0"`
   for 10-bit HEVC. It is the single authority for that mapping. Null means no opinion and
   the client changes nothing. It is reserved for a format string that cannot be identified
   at all, such as a raw container codec ID (`V_QUICKTIME`) that leaked through in place of
   a format name.
2. It reaches the client as `video_mime` on `/ui/files/{id}/mediainfo`.
3. `decideVideoPlayback()` in `playback-consent.js` asks
   `MediaSource.isTypeSupported(video_mime)`.
4. If the answer is no, the client asks the user before appending anything. The section on
   consent below covers that question.
5. Once permitted, the client appends `&vcodec=h264` to every URL that scopes the HLS
   session, the probe, the playlist, and the stop, plus `&vres=<720p|…>` when the size is
   capped. The
   server then re-encodes video with libx264 instead of `-c:v copy`, which `HlsVideoMode`
   names.

## Why the server cannot answer it itself

The same file plays on one machine and not on the next, with the same browser build. HEVC
decoding on Windows is a hardware capability: Edge and Chrome play H.265 on a desktop with
a GPU, and cannot touch it inside a VM with no GPU passthrough. Nothing the server can see
tells those two apart, not the user agent, not the OS, not the file.

Without the probe, an all-x265 library opened in a VM fails on every single title with:

```
[preview] shaka init/load failed  {severity: 2, category: 4, code: 4032, data: []}
```

`4032` is `CONTENT_UNSUPPORTED_BY_BROWSER`: the player discards every variant as
undecodable before it fetches a frame. The server log reads healthy throughout, because
ffmpeg starts, segments are written, and `playlist.m3u8` and `seg_00000.ts` are served 200.
The server had been asked for something that browser could not use.

When the player meets `4032`, or `3016` (`VIDEO_ERROR`, the video element failing on what it was
given), `reportDecodeFailure()` in `player-mount.js` writes one console line for each failure, with
the codecs Shaka tried and each question the page asked the browser through
`MediaSource.isTypeSupported()` and `navigator.mediaCapabilities.decodingInfo()`, with its answer.
`recordTypeQuestions()` wraps both calls once for the page, after Shaka's polyfills, because Shaka
keeps the browser's answers for the life of the page and asks nothing again on a later load. The line
names what the browser was asked when a failure cannot be made to happen again, and nothing a person
reads on the page changes.

### Codecs that are named precisely so the answer comes back "no"

MPEG-4 Visual, which DivX and Xvid write, MPEG-1 and MPEG-2 video, and VC-1 are named rather
than nulled, because no browser decodes them in MSE. A null would read as "assume it plays", the stream would be
copied through, and the file would die with the same 4032. Named, the probe answers "no"
and the H.264 re-encode carries it. Being wrong that way costs one encode of a file that
would have played anyway, and being wrong the other way costs the file.

Order matters in that mapping. `MPEG-4 Visual` is matched before any plainer `MPEG` check,
and AVC before both, because `MPEG-4 AVC` is H.264, which every browser decodes.

## The container is a separate question

Direct play hands the raw file to the video element through `/ui/files/{id}/serve`, so the
browser must also open the container. A decodable codec does not settle that. Safari decodes
the H.264 inside a Matroska file but does not open Matroska. It shows a black frame at 0:00
that reports itself as playing, with no error for the player to catch.

- A page names its file by the ID it opened with, and a task or a media manager can replace the file
  since. `/ui/files/{id}/mediainfo` then answers for the file that took its place, with that file's ID in
  `media_file_id`, through `CurrentFile`, and the player opens its streams with that ID. A stream that plays goes on with the
  copy in the trash.
- `/ui/files/{id}/mediainfo` and the trashed, staged, and trash-copy variants carry
  `container_mime`, the Content-Type the serve routes answer with. `App\Web\Http\MimeTypes`
  maps the extension for both, and the trash suffix is dropped first.
- Every built-in video extension maps to its own video type. `MimeTypesTest` walks the
  extension groups to hold that, because a browser answers "" for
  `application/octet-stream`, and an F4V or 3GP file that played directly would then go
  through HLS.
- `decideVideoPlayback()` asks `canPlayType(container_mime)` on a video element. An empty
  answer rules out direct play, and the file plays over HLS, which repackages the same
  streams into MPEG-TS. Video is still copied, so no encode runs.
- A null `container_mime` means no opinion, as with `video_mime`. An extension whose type is
  not a `video/` type, such as one a user added to the video group, carries none.
- A trashed version, a trash copy, and a staged output decide the same way, because each has
  HLS routes behind it, as the next section describes.

The cost runs one way. A browser that answers "" for a container it would in fact open plays
that file through a remux it did not need. Chrome and Edge 157 answer "" for `video/quicktime`
and still play an H.264 MOV from the serve URL. MP4 is built on the QuickTime format, so for
QuickTime the client also asks about `video/mp4`, and either answer opens it. Measured with
H.264 and AAC clips served with the serve routes' types, Safari on macOS and the rest on Windows:

| Browser | Matroska | QuickTime | MP4 | MKV plays | MOV plays |
|---|---|---|---|---|---|
| Safari 27.2 | "" | maybe | maybe | Over HLS | Directly |
| Chrome 157, Edge 157 | maybe | "" | maybe | Directly | Directly, through the MP4 question |
| Firefox 159 | maybe | maybe | maybe | Directly | Directly |

The less common containers, measured the same way on Windows with Chrome 157, Edge 157, and
Firefox 160:

| File | Chrome, Edge | Firefox |
|---|---|---|
| F4V, H.264 | Directly, as `video/mp4` | Directly, as `video/mp4` |
| 3GP, H.264 | Directly, as `video/3gpp` | Over HLS, since it answers "" for `video/3gpp` |
| MPEG-TS, H.264 | Over HLS | Over HLS |
| AVI, H.264 without B-frames | Over HLS | Over HLS |
| AVI, H.264 or HEVC with B-frames | Converted after consent | Converted after consent |
| Ogg, Theora | Converted after consent | Converted after consent |

Theora is named `video/ogg; codecs="theora"`, which no browser accepts in MSE, so it takes
the H.264 encode. Copied into MPEG-TS it played sound under a black frame in Chrome and
Edge, and stalled at 0:00 in Firefox.

## An AVI with B-frames cannot be copied

An AVI file stores its pictures in the order they are decoded and keeps no display time. While a
video has no B-frames, the two orders are the same and a stream copy works. With B-frames, ffmpeg
has no display time to write, so it stops before the first picture with "first pts and dts value
must be set" and leaves a first segment of 1,880 bytes that holds the tables and a little sound.
Shaka read that segment and failed with "Cannot read properties of null (reading 'textTime')".
Measured with ffmpeg 7.1, each file remuxed into HLS as `HlsFfmpegCommandBuilder` does it:

| Video in the AVI | B-frames | First segment | Plays by |
|---|---|---|---|
| HEVC, 8-bit and 10-bit | Yes | 1,880 bytes, no picture | Encode |
| HEVC | No | Whole | Copy |
| H.264 | Yes | 1,880 bytes, no picture | Encode |
| H.264 | No | Whole | Copy |
| MPEG-4 Visual | Yes | 1,880 bytes, no picture | Encode, as no browser decodes it |
| MPEG-4 Visual | No | Whole | Encode, as no browser decodes it |

`-fflags +genpts` is no way around it. It gives each picture the time after the one decoded before
it, which plays B-frames out of order.

- `App\Streaming\VideoCopyCheck` asks ffprobe for the codec and `has_b_frames` of an AVI, and of no
  other container, because every other one the preview plays stores display times. It took about 35
  ms for a local file, and 2.4 s for a 1.8 GB file on a disk that answers each read after 50 ms. So
  an AVI whose MediaInfo names a format no browser plays, as most do, is not probed.
- The four MediaInfo answers carry it as `needs_video_encode`. `decideVideoPlayback()` then asks for
  the same consent as for a codec the browser cannot decode, with the AVI file as the reason, and
  the server encodes the video as for any conversion.
- A file ffprobe cannot read answers false, and the next section's check judges its stream.

## A stream with no picture is refused in words

Before shaka gets the playlist, the player asks `/hls/{audioTrack}/probe`, which answers once the
first segment holds a picture. `App\Streaming\HlsFirstSegment` reads the segment's transport
packets for the start of a video packet. A segment that ffmpeg is past, or whose ffmpeg has ended,
without one is a stream no player can open, and so is a session whose ffmpeg ended before it wrote
a segment. The probe then answers 422 with `FileStreamController::NO_PICTURE`, and the player shows
that sentence. A stream that names sound alone is that of a file with no video, and plays. A video
with no sound plays too, because the first audio track is optional in `HlsFfmpegCommandBuilder`. Its
stream also names one track, so the check reads the kind of the track and waits for the picture.
A segment still empty after the
probe's 15 seconds while ffmpeg runs is left to the player, because a slow machine may take longer
to encode it.

`playbackErrorMessage()` shows a message only when the server sent it, as a `StreamRefusal`. An
error of shaka or of a script becomes "This file cannot be previewed, because the player could not
read its stream."

## Consent — the second question, and why it is separate

"This browser cannot decode the file" and "therefore re-encode it" are not the same claim.
The first is discovered by the client and is not negotiable. The second commits the server
to a full-rate H.264 encode, running for as long as the file plays, once per viewer, which
on a NAS is the whole machine.

`ui.player_video_transcode` decides whether the prompt appears. It holds `ask`, the default,
`always`, or `never`. `App\Web\Config\VideoTranscodePrompt` owns the rule that anything
unreadable means ask, so a drifted stored value can never authorize an encode. Declining is
not a dead end, because the modal then offers to convert this once, which changes nothing
stored.

The prompt also carries the size cap, `ui.player_transcode_resolution`, which holds `source`,
`1080p`, `720p`, or `480p`. A 4K film re-encoded at source is where a small box loses the race with
playback outright, and the viewer experiences that as a stall rather than as a resolution.
Checking "remember" stores both answers, because remembering "always convert" while
forgetting "at 480p" would start doing the expensive thing that was just declined.

The client sends the preference as `vres=720p`, never a height, and
`HlsVideoMode::h264For()` maps it on the side that runs the encoder. Two shapes therefore
reach `HlsSessionManager::parseVideoModeParam()`: the player's `vcodec=h264&vres=720p`, and
this app's own playlist URIs, which carry the resolved `vcodec=h264_720` and no `vres`. An
already-sized `vcodec` wins. Without that precedence every segment URI in a downscaled
playlist would parse back as full-size and resolve into a different session directory than
the manifest it came from.

## Hardware acceleration — saying when the fix is free

`app/graphics-acceleration.js` asks WebGL what is drawing the page. A named software
rasterizer, such as SwiftShader, llvmpipe, or "Microsoft Basic Render Driver", means graphics
acceleration is off, which makes every HEVC file in a library undecodable at once and is
fixed by a browser checkbox rather than by server CPU. Both the consent prompt and the
playback note say so when it is found.

The answer is three-valued and callers keep it that way: `true` when a GPU was named,
`false` when a software renderer was named, and `null` when WebGL will not say what is
behind it, because the extension is absent, the browser masks it, or no context could be
had at all. `null` is unknown, not off, and claiming otherwise sends someone to toggle a
setting that was never the problem.

A refused context is `null` as well. Chrome and Edge with acceleration switched off still
hand out a context, a SwiftShader one, caught by name, so a refusal never covers the case the
module exists for. A refusal means WebGL is blocked for privacy, by Tor at its higher
security levels, Firefox with `webgl.disabled`, or a hardening extension, and video decoding
is untouched there.

The note claims "no software fallback" for H.265 alone. Browsers ship dav1d and decode AV1
in software, so an unplayable AV1 file is a browser too old to know the codec and has
nothing to do with the GPU.

## What the modes cost

| Mode | Video | When |
|------|-------|------|
| `HlsVideoMode::Copy`, the default | `-c:v copy` | The browser can decode the source codec. Free. |
| `HlsVideoMode::H264` | `-c:v libx264 -preset veryfast -crf 23 -pix_fmt yuv420p` | It cannot. Costs a live encode. |
| `H264At1080` / `H264At720` / `H264At480` | the same, plus `-vf scale=-2:min(ih\,N)` | The same, with a size cap. |

The cap is `min(ih,N)` rather than a flat height, because a flat `scale=-2:720` would
upscale a 480p source: more pixels to encode, a softer picture than the file already had,
and a bigger bill for the machine the cap was chosen to protect. The comma is escaped
because the filtergraph parser splits on commas before it looks inside a function call.

### The cap composes with the burn-in path

Burning bitmap subtitles in takes the other branch of `HlsFfmpegCommandBuilder::build()`,
an `-filter_complex` overlay rather than a plain `-vf`.

Both limits apply there and the tighter one wins: the burn-in preview profile's 480, and
whatever the viewer chose for the conversion. Both exist to spend less, so the smaller is
the only answer that agrees with both. `effectiveMaxHeight()` owns that rule, and both
branches format through `scaleFilter()`, so the expression exists once.

The preview profile is a cap as well, so a source shorter than 480 lines is left at its own
height rather than upscaled into the cheap path.

Inside the filtergraph, the comma before `scale` separates two filters and stays bare. The
one inside `min()` is an argument and is escaped, or the parser splits the expression in
half.

`Copy` stays the default and adds nothing to its command line, its session key, or its
playlist URIs: the `vcodec` parameter is omitted entirely for it, and
`HlsSessionManager::buildHlsSessionKey()` appends nothing. A re-encoding session gets its
own directory, whose key ends in `_vh264` or a sized mode such as `_vh264_720`, because the
two hold different bytes under the same segment names.

Notes on the encode:

- `-pix_fmt yuv420p` is required. This path exists mostly for 10-bit sources, and H.264
  High 10 is no more decodable than the HEVC it replaces.
- `-noaccurate_seek` is not applied. It exists because a stream-copied video can only begin
  at the preceding keyframe, so trimming audio to the exact timestamp drifts the two apart,
  and a re-encode trims both to the same point. The burn-in-subtitles path is exempt for
  the same reason.
- Color is left alone. A 10-bit HDR source flattened to 8-bit SDR looks washed out, and
  tone mapping costs more than the encode. Tone mapping is a change of its own, not a side
  effect of making playback work.

## A copied video with open GOPs

In an open GOP some of the pictures shown just before a keyframe follow it in the file, and the
keyframe is no IDR picture. x265 writes open GOPs unless it is told otherwise, and many H.264
broadcasts and discs have them. Shaka packages each MPEG-TS segment again as an MP4 part in the
browser, so each segment has to hold all that its pictures need, and Shaka has to know each kind
of picture. Two corrections see to that.

- ffmpeg puts H.264's decoding parameters before an IDR picture alone. When ffprobe says that the
  file holds them apart from the pictures (`is_avc`, kept in `SourceFacts::$parametersApart`),
  `HlsFfmpegCommandBuilder` puts them before every keyframe with
  `-bsf:v h264_mp4toannexb,dump_extra=freq=keyframe`. Without it, Shaka stops with its error 3018
  at the first segment that starts at another keyframe. HEVC needs no filter, because ffmpeg puts
  its parameters before every keyframe itself.
- Shaka 5.1.12 knows neither the pictures of an HEVC open GOP nor an H.264 keyframe that is no IDR
  picture. It left an empty sample in place of each of the former, at which Safari and the window of
  the Mac app stopped with "Media failed to decode" about two seconds into the video, and it found
  no point to start at after a seek to the latter. `tools/correct-shaka.mjs` corrects the vendored
  file as `tools/shaka.json` lists, and says what to do when a newer version is taken.
  `tests/js/shaka-open-gop.test.js` packages one segment of each kind and looks at every sample.

## Where a seek lands

A seek lands at the time it asks for in every file whose keyframes Tabularr knows before ffmpeg
starts. The playlist is marked as finished, so the player reads it once and seeks on its times
for the whole session, and a copied video can only be cut at a keyframe. So
`HlsSessionManager::planSegmentLayout()` makes a `HlsSegmentLayout`, whose segments start at the
keyframes, and keeps it in the session's `.segment_layout` for the restarts that seeks cause.

A seek made while the stream still loads is kept in the player and made at its first picture,
because the load starts the video at a position of its own. That holds for every load: the first
one, a change of the sound track, a subtitle that is burned in or taken out, and the recovery from a
stall. `mountVideoPlayer()` notes where the video was and whether it played before it takes the old
stream away, and a load that replaces one still under way takes both over, so the video goes on from
the same place, playing or paused as it was, and at the speed the person set. A place picked on the
time bar counts as a seek too. A file played from its own address is given no
start time, because shaka puts such a video at the start time it is given only after its first
picture, over a seek made while it loaded, so the player puts it where the load began or where the
person asked to go at that first picture itself. A video that waits paused, as the preview of the
timeline dialog does, asks the browser to read the whole file, because it shows its first picture
only once the browser reads past the file's header.

The recovery from a stall loads the stream again, and a probe the server refuses with a 404 says
the file is gone from under the player, as a file copied over, renamed, or moved while it played
is, whose row a scan retired. The player then shows the server's sentence, which
`PlayableFileLocator` writes from the row's delete reason, as in "The file changed on disk after
the player opened it. Open it again to play it as it is now." Any other refusal, such as a share
that does not answer, may pass at the next kick, so it keeps the player as it was.

A copied video is opened at a time of the file with `-seek_timestamp`. Without that option ffmpeg
counts from the first time in the file, which is just below 0 in an MKV whose sound was made by
ffmpeg as AC-3, E-AC-3, or Opus, and a restart then began one keyframe early.

A seek stops the ffmpeg that runs and starts another. The segment the old one was writing is deleted,
because it ends where ffmpeg was stopped and not where the playlist says, and a player that played
on into it would skip the rest.

| File | Where its segments start |
|---|---|
| A converted video, or one with burned-in subtitles | Every 4 seconds, where the encoder is told to put a keyframe |
| MKV and WebM | At the keyframes its Cues list, read by `MatroskaKeyframeIndex` |
| MP4, M4V, MOV, F4V, 3GP, and 3G2 | At the keyframes its moov box lists, read by `Mp4KeyframeIndex` |
| Any other file, or one of these without a list | A guess of 4 seconds each |

### The keyframes of an MP4

`Mp4KeyframeIndex` reads the tables that ffmpeg's own MP4 reader works from, and gives each
keyframe the time that reader gives it, because a start too many or too few moves every segment
after it. `Mp4SyncSamples` lists the keyframes, and `Mp4SampleTimes` works out when each is shown
from the length of the frames, their B-frame offsets, and the edit list. These were compared with
the segments ffmpeg 5.1, 7.1, and 9.1 cut:

- A seek names a position worked out for each keyframe, and not the keyframe's time plus the 0.131
  s that a Matroska file takes. ffmpeg looks for a keyframe of an MP4 by its decode time, whose
  distance from the time it is shown follows the frame rate. In a file that goes from 1 to 24
  frames a second, the fixed step began 6 of 13 restarts at an earlier keyframe.
- ffmpeg moves a whole run later when it begins below 0, which the decode times of a video with
  B-frames do. The first run of an MP4 then stood 0.08 s late, or as long as two frames where
  frames are slow. `HlsFfmpegCommandBuilder` raises those decode times with the `setts` filter and
  drops the sound before the run with `noise`, so the segments keep the times in the file. The
  first run of an MKV or a WebM gets the same two filters, with Cues and without them, and so does a
  restart at a keyframe shown in the first quarter of a second. A run that starts later gets no
  `setts` filter, because nothing in it is decoded before 0, and ffmpeg 5.1 gives the first picture
  of such a run a wrong time when the filter is there. A first run starts where the first keyframe
  is shown, which the Cues name, and a file without Cues names it by the time of its first video
  block, which `MatroskaKeyframeFrames::firstVideoTicks()` reads from the first cluster that holds
  video and stops there, so an MKV without Cues whose video starts late gets no filter either. It
  reads no further than `FIRST_VIDEO_SEARCH_SECONDS` past the first cluster, because every start and
  every seek reads it again, and a file whose video track held no block took a minute to read on a
  gigabit share; a video that starts later starts at 0.0 as before. The
  first run of a converted video and of one with burned-in subtitles gets them too, because the
  B-frames of libx264 and the first AAC packet put it below 0 as well. Its encoder then counts in the
  90 kHz ticks of a segment rather than in frames, so that the least decode time the filter gives is a
  tick and not a frame, and `-fps_mode passthrough` keeps ffmpeg from filling that clock with copies
  of each frame.
- An edit list that starts inside a group of pictures, as `ffmpeg -ss … -c copy` writes it, keeps
  the pictures before the start for the decoder. They share the first 20 ms of the stream, or
  half a percent of the time they span when that is longer.
- Keyframes less than a second apart are cut in groups of at least 4 seconds when they are evenly
  spaced, which covers a video of keyframes alone, and the group lasts a whole number of
  microseconds so that every run cuts at the same ones. ffmpeg 5.1 cuts a restarted run of a
  video of keyframes alone one frame early, which still holds the moment asked for.

These files have no list: a fragmented MP4, whose keyframes are spread over the file, an MP4
whose edit list joins several parts of the video, one whose keyframes are unevenly spaced
less than half a second apart on average, and one that is cut short or still being copied, whose
moov can name keyframes the file does not hold. The sizes and the counts in the file are not trusted.
A table is read 64 KB at a time, a count is checked against its box, and a file with a table of
more than 3 million entries, or with more than 500,000 keyframes, has no list. Reading the
tables of a two-hour film of 172,000 frames whose moov is at its end takes about 45 ms from a
local disk.

### A file without a list

A transport stream, an FLV, an H.264 or HEVC AVI without B-frames, an MKV or a WebM without Cues,
and the MP4 files above play by the guess. The player seeks on the times of the playlist it read,
so the session keeps that playlist in `.served.m3u8` and reads the player's times from it.

A seek to a segment that ffmpeg has not written starts a restart. `KeyframeProber` finds the
keyframe before the time the player means, and the restart writes the requested segment first, from
that keyframe on, so the video plays from the time that was asked for. The number of such a segment
says nothing about where it stands in the file, so the restart deletes the later segments of an
earlier run. The segment after one that exists goes on from where that one ends, because a player
that plays on asks for it.

A segment ffmpeg has already written is served as it is, and its video can start seconds or minutes
away from the time the guess gives it. Shaka then jumps to its first picture.
`app/player-seek-note` then says so over the picture for a few seconds, as in "This video can only
start at certain points, so it plays from 1:46 instead of 1:21." It compares where the seek landed
with where it was asked to, and shows past a difference of one second, so it needs no list of such
files. It stands between the subtitles at the top and at the bottom, in a live region a screen
reader follows, and it goes at the next seek. It never shows for a file that plays directly, for a
seek to the start, or for a move the player made itself, such as out of a stall or after a change
of the sound track.

### The end of a file without a list

The guess can name more segments than the file has, and a file that is cut short has fewer than its
length says. `HlsSessionManager::lastRun()` reads from ffmpeg's own list what its last run wrote. The
run has reached the end of the file when ffmpeg ended by itself and closed that list. An end well
short of the file's length counts only for a restart that wrote little, because ffmpeg closes its
list as well when something else ends it, such as a restart of Tabularr's service.

A file that is still being copied ends where the copy had got to when ffmpeg read it, which is not
its end. So each run notes the size and the modified time of the file as it starts, in the session's
`.source_stamp` file, through `UnreachableRootGuard`, so a share that went silent costs no wait. Once
the run has ended, a file whose size or modified time differs from that note has not reached its
end: no segment is marked the last one, and a request past the run starts another, which plays what
has been copied by then. A file that stops growing ends as any other, at the first run that starts
after its last change. A file that gives no answer is taken for unchanged.

- A request for a later segment, for a time at or after the start of the last one, is answered with
  the last one there is. A segment that is slow, a canceled session, and a run that failed are
  answered as any missing segment is.
- The last segment carries the header `X-Tabularr-Last-Segment`, and `watchStreamEnd()` in `app/player-mount` then
  ends the stream in shaka. So the video plays to its real end, the time bar shows its real length,
  and nothing asks for a segment again.
- Shaka only jumps forward to a picture. When the time asked for is past the real end, the player
  moves back to the first picture before the end, and the note names the time.
- A request past what has been copied of a file still being copied gets the newest part there is,
  whose segment carries the header `X-Tabularr-Earlier-Segment` when its run ended more than 30
  seconds before the time asked for. The player moves back to the first picture of that part and
  keeps the stream open, and `watchStreamEnd()` tells the note so, which then says "This video is
  still being copied, so it plays from 2:50, the last part copied so far." in place of the note about
  the points a video can start at, whose reason it is not.
- The guessed playlist ends with 100 spare segments of a millisecond each. A restart begins before
  the time it is asked for, so near the end it can write more segments than the guess has names for.

A click in the last minutes of a film of 20 minutes shows its picture within 0.4 to 1.8 seconds, as
measured with a TS, a fragmented MP4, and an MKV without Cues on a local disk.

## A file whose clock starts far from 0

Every player shows a file's time from 0, and ffmpeg reads a file's subtitles out from its first
time as well, but a file's own clock can start anywhere. A recording of a broadcast starts where the
broadcaster's clock stood, which can be hours from 0, a transport stream that ffmpeg wrote starts at
1.4 seconds, an MKV cut out of a longer recording keeps the times it had there, and an MP4 whose edit
list starts late begins at that time. `App\Streaming\SourceProbe` asks ffprobe once, when a session
starts, for the time the file's clock starts, the earliest of its tracks, and keeps it in the
session's `.source` file for the restarts.

- A start at least `SourceFacts::FAR_SECONDS`, half a second, from 0 is taken off every time: ffmpeg
  runs with `-start_at_zero`, a restart that copies the video opens the file at the keyframe's time
  plus the start, and the keyframe search reads the file's own times and answers on the session's.
  So the time bar, the time a click asks for, the layout, the seek note, Edit Subtitles, and Basic
  Sync all count from 0, as for any other file, and the first run gets the true-time filters as an
  MKV's does, because its first pictures are now decoded before 0.
- A start nearer 0 is the delay B-frames give a first picture or the priming of a sound track, so
  such a file plays on its own clock as before.
- The speech profile that Sync to Audio and New Subtitles' check compare a subtitle with is read on
  the same clock, by the same rule. Runtime step 119 took away the profiles and the settled checks
  kept from before for every video whose MediaInfo track delays say its clock starts that far from
  0, and runtime step 120 those of every video whose MediaInfo gives no track delay, whose start no
  step can read, so each is read again on this clock the next time something asks for it. A check
  that still waits kept its ask.
- ffmpeg writes the subtitles it reads out of a file from the file's first time, but mkvextract
  writes the times an MKV holds. So the embedded text cache takes the start off every time that
  mkvextract wrote from an MKV whose clock starts far from 0, and Retime Embedded Subtitles moves
  such a track to the player's clock before it retimes it and back after, because mkvmerge writes the
  times it is given. Edit Embedded Subtitles puts the start back on the times a person edited, and a
  cue they left keeps the time the video holds. The cache's manifest version 4 marks extractions made
  under this rule, so one made before is made again when asked for.
- An MKV cut from a longer recording keeps its layout, whose cues lose the start. Its Duration counts
  from 0 of its own clock, so it plays for its Duration less the start, unless its last cue lies past
  its Duration, which a muxer that wrote the length itself gives. A MediaInfo read keeps that length
  less the start already, as `LateClockLength` does, so its last cue lies past it too, and only a
  length read without the tracks' starts loses the start here. An MP4's list follows its edit
  list, so a shifted MP4 plays by the guess. An MP4 plays for the length ffprobe gives it, which
  runs from its first picture or sound, and never for more than its Duration. MediaInfo counts the
  Duration of an MP4 whose edit list starts late from 0, 610.146 seconds for a film of 600.125
  seconds after an empty edit of 10 seconds, and gives its tracks no delay, so a MediaInfo read takes
  the start and each track's length from the tracks' source delays and source lengths, and
  `LateClockLength` then takes the start off the Duration, as it does an MKV's. Where ffprobe gives no
  length, such an MP4 plays for its Duration.
- A browser plays a file from its serve URL on the file's own clock: Chrome opened an MKV cut at
  10:00 at 10:00 of a 30:00 time bar, and an MP4 whose edit list starts at 10 seconds at 0:09.98. So
  `/ui/files/{id}/mediainfo` carries `starts_far_from_zero`, which the earliest delay of the file's
  video and sound tracks in its MediaInfo says, and `decideVideoPlayback()` streams such a file
  rather than play it directly. Where MediaInfo gives no track delay, `SourceProbe` answers, one
  ffprobe of the file's header as a session starts with. A fast read of MediaInfo can leave the delays
  empty, Detailed MediaInfo set to Fast Scan Only leaves such a file so, and a file MediaInfo has not
  read yet has none, so this is the rule for such files. A file the
  player cannot open is said to start at 0, and the stream that opens it then says why.

The clock of a transport stream counts 2^33 ticks of 90 kHz and starts again at 0 after about 26.5
hours, which a recording can cross in its middle. ffmpeg's reader carries the count on past that
point, and reads a recording that starts in the last minute before it from below 0, so the start is
the same either way.

## Which video track plays

A video plays the first of its video tracks that is not a picture. An MP4 or a MOV can hold a cover
or a still picture as a video track before the film, which a transport stream cannot carry, so
mapping the first video track gave no picture at all. `SourceProbe` takes a track for a picture when
it is flagged as a cover or a still image, or when it holds a single frame of a picture's codec,
such as JPEG or PNG. A Motion JPEG film of many frames, or one whose frames are not counted, as in an
MKV, plays. A file whose video tracks are all pictures, such as an audiobook with its cover, plays
its sound alone. A file with several films plays the first one, as before. `Mp4KeyframeIndex` lists
the keyframes of the track that plays, so a film after a still picture has its layout, and a
Matroska file that plays another track than its first plays by the guess. ffmpeg counts a cover
flagged as one among the video tracks, and lists it first when the MP4 keeps its tags before its
tracks, though the MP4 holds no track for it, so `SourceFacts::trackInFile()` leaves such covers out
of the number the MP4's list is read by.

ffmpeg opens a file at a time by its first video track, and a still picture has one frame, shown
at 0, so `-ss` opened such a file at its start whatever time it named, and `-discard` comes too late
to change that. A restart of a file that plays another track than its first therefore reads the
file from its start at full speed, with `-readrate_initial_burst` reaching past the time, and seeks
the output, with `-output_ts_offset` putting back the time that seek takes off. A copied video
starts at the first keyframe decoded at or after the time it is given, so it is given a time halfway
back to the keyframe before, and a second back at most, which lies between the decode times of the
two whenever B-frames put decoding less than that ahead. Reading the first ten minutes of a
1.1 Mbit/s film from the lab's share took 0.6 seconds.

## How much a preview may write

ffmpeg outlives the request that started it, and a small file can hold far more video than its
size says. Each session directory holds its limit in `.hls.limit`, three times the source's size
and at least 64 GB. `HlsOutputDuty`, in the background runner, measures the running sessions every
2 seconds. It stops one past its limit, or one on a disk with less than 1 GB free, and logs a
warning. [SECURITY.md](SECURITY.md#media-files-nobody-vouches-for) lists the other limits.

## When nobody is watching

Closing a player, loading the page again, and leaving the page each send the session's stop. It
marks the session as canceled, ends ffmpeg, waits only until it has ended, and answers. The segments
are deleted after the answer, because those of a film of 60 Mbit/s fill 2 GB. `HlsProcessSupervisor`
ends a program named ffmpeg with `SIGKILL`, because nothing reads the segment it was writing. Any other
program set as ffmpeg, such as a script that starts it in a container, gets `SIGTERM` first and up to
200 ms to pass it on, and `SIGKILL` after that. `PosixStop` holds both.

A browser that crashes, loses its network, or sleeps sends nothing, so the server learns it from
silence. Every playlist and segment request touches the session's
`.hls.alive`, and an open player sends `POST …/hls/{audioTrack}/alive` with the session's query
every minute, paused or not, which touches it too. The request goes through `fetch()`, which marks
it as the page's own unless a person acted or the video played in the three seconds before it, so a
playing video keeps the web workers from Release Idle Memory and a paused one left in a tab does not,
as the paragraph of [PROCESS_LIFECYCLE.md](PROCESS_LIFECYCLE.md) on what counts as use says. `HlsIdleSessionDuty`, in the background
runner, looks every 30 seconds and ends a session whose marker is more than five minutes old: it
stops ffmpeg and deletes the whole folder, so a player that wakes from sleep asks for a segment
and starts a new conversion rather than being told playback was canceled. A session without the
marker goes by its newest file. A browser that slows a background tab's timers to once a minute
still keeps its session, because five minutes leaves room for four missed requests. The same
duty removes the folder a stop emptied, five minutes after its player last asked for it.

## Direct play

A file with at most one audio track and no audio that needs transcoding skips HLS and plays
the raw file from `/ui/files/{id}/serve`. That shortcut requires the same codec answer,
because a browser that cannot decode the video cannot decode it from the container either.

The player's address carries `play=1`, which no download link has. For it the route also answers a
video a task replaced, from its copy in the trash, so the player goes on with the file it opened. On
Windows `App\Web\Http\PlayedFile` answers it in parts of at most 4 MB, each read whole and closed
before it is sent, because the web server would otherwise hold the file open for as long as the
player reads one answer, and no task could move it. A media element asks for the next part by itself.
A read that fails, as one that comes while the file moves, ends a media element for good, so
`watchFilePlay()` of `app/player-mount` loads the file again where it stood, and shows the server's
reason when four tries are refused.

An audio file plays its default track from the serve route, with its waveform, when the browser
decodes it. A file with more than one audio track offers the video player's Audio list, and
any other track plays converted through `app/audio-conversion` with that track's index, because
an `<audio>` element plays only a file's first track. A converted player has no file to draw a
waveform from, so the waveform's box becomes a thin time line that still seeks.
## Files without a library row

A trash copy and a staged output have no `media_files` row, so they have HLS routes of their
own under `/ui/trash-copies/{id}/hls/{audioTrack}/…` and
`/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/…`, with the same probe, playlist, segment,
and stop addresses as a library file. A trashed version uses its row's own routes, which
resolve the row to its copy in the trash. `App\Web\Services\Files\PlaybackSubjects` turns each
kind into an `App\Streaming\HlsSubject`, which carries the file's real path, its length, and the
key its session folders start with: the row ID for a library file, `tc{id}` for a trash copy,
and `st{id}o{index}` for a staged output, so two kinds never share a session.

- The preview gives `app/player-mount` the file's route as `fileBase`, so every address the
  player asks for is built on it, and the same audio track menu, conversion consent, and
  stop on close work for every kind.
- A staged output's sessions end when its player closes, when its row is accepted or rejected,
  because `StagedOutputDecisions` stops them before it launches the install or moves the
  output, and when the Accept Staged Output run moves it, because `AcceptStagedOutput` stops
  them first through `HlsSessionStopper::stopSubjects()`. An encode therefore never reads a
  file that has gone, and no cache outlives the output.
- A library video that a task replaces with a new version has its conversions ended on Windows
  alone, because Windows refuses to move a file while ffmpeg reads it. `FileTransfer` asks
  `App\Streaming\TabularrFileReaders` just before any task moves, renames, or deletes a file, as
  docs/FILE_TRANSFER.md "Tabularr's own readers on Windows" says. The player then gets 409 for its next
  segment, and `watchStreamingErrors()` of `app/player-mount` starts a new conversion once the video
  has played what it holds, from the copy in the trash. A paused player starts none until it is played
  on. On Linux and macOS the old video moves while it plays, and the player goes on.
- A file's length comes from its MediaInfo record, the probe its staged row holds, or, for a
  trash copy and for a library file with no record, such as a trashed version, from MediaInfo
  run on the file itself, because a session with no length writes no playlist and its player
  waits for one that never comes.
- A session keeps the length it started with in `.duration`, which `HlsSessionManager` writes,
  so a later request of the same session reads it rather than probing the file again.

## The size of the player's window

The video player's window takes the largest size at which the whole picture, at the file's own
shape, fits the browser window beside the window's header and the track bar, so the picture fills the
player with no black band beside or below it but the film's own letterbox. `fitViewerToPicture()` in
`app/preview-modals` measures what the window holds around the picture each time, and what its body
scrolls once the window stops at its largest size, as a track bar that wraps in the narrow window of a
portrait video makes it do, sets the window's width and the
picture's height as `--viewer-width` and `--viewer-picture-height`, which the rules of
`.preview-modal-dialog--video` in `preview.css` read, and does it again when the browser window is
resized, when the video reads its first frame, and when the player puts a new video element in place.
A player in full screen is left to the browser. The audio player keeps the shell's medium size, and
the players inside Edit Subtitles and Staged Files' Adjust Cuts keep their own rules. The window of a
portrait video is narrower than most file names, so the title of the video player and of the audio
player shows the whole name in a tooltip, by the pointer and by Tab.

## The size of the subtitles' text

The video player hands an SRT or WebVTT subtitle to the browser as a text track, and the browser draws
it at 5 percent of the picture's height. The players of Edit Subtitles show text the page holds, such as
a cue as a person edits it, so `createCueLayer()` in `app/player-mount` draws it, at the bottom or the
top of the picture. Its size follows the width of the player rather than the browser window:
`.preview-shaka-host` in `preview.css` is a size container, and its `--preview-subtitle-size` is about
12.5px in the Small video, 17.5px in the Large one, and from about 1200px on 5 percent of the height of
a 16:9 picture as wide as the player. It is never smaller than `--text-micro`,
about 11px, at which most lines of 42 characters still fit the 240px video of a narrow window. In full
screen it is 5 percent of the screen's height at most, because a screen wider than 16:9 leaves black beside the picture. ASS
subtitles and image-based ones are drawn by renderers of their own, which size them with the picture.

## Picture-in-Picture

Shaka's `p` key, the Picture-in-Picture entry of its right-click menu, and the browser's own media
controls open Picture-in-Picture. In Edge and Chrome that is a Document Picture-in-Picture window,
into which Shaka moves the player's host, so all that is drawn over the video goes along: SRT, ASS,
and PGS subtitles, the text the page draws itself, the controls, and the notes. Shaka leaves a
placeholder in the page, whose button, Put the Video Back, closes the window, and puts the host back
in its place once the window closes.

A browser offers that window to a secure page alone, which is one opened over HTTPS or at `localhost`
or `127.0.0.1`. On a page opened over plain HTTP from another computer, and in a browser without that
window, Shaka opens the video element's own window, in which the browser draws the picture and Tabularr
can draw no subtitle.

`app/player-runtime` makes the window fit the player, because Shaka alone does not:

- Shaka copies the page's styles in as `<style>` elements with no nonce. The window keeps
  the page's Content Security Policy, which refuses them, with an error in the console. The corrections
  in `tools/shaka.json` take the copies out and have Shaka send the host the event
  `tabularr-player-window` once it stands in the window. `dress()` then adds Shaka's stylesheet and each
  stylesheet the layout preloads as `<link>` elements, which the policy allows, and copies the
  attributes of the page's root element, among them the theme. A `<link>` has no cascade layer, so a
  rule in the window wins by its specificity and its order alone.
- Shaka puts `.pip-mode` on the host while it stands in the window, and `preview.css` has it
  fill the window. The placeholder takes the class of the host and the shape of the picture, so
  nothing in the page moves while the window is open.
- JASSUB and libbitsub fit their canvases to the video by a `ResizeObserver`, and one
  that began to watch the video before it moved is told of no size it has afterwards. So each window the
  player moves to gets an observer of its own, which tells both.
- The browser draws no frames for a page whose tab is hidden, which is when a person looks
  at the window. `createCueLayer()` draws by the frames of the window the video stands in.
- Shaka draws the placeholder's icon as a plain `<div>`, which Tab does not reach and a screen reader
  says nothing of. `nameBackButton()` puts a `<button>` with a copy of the icon in its place, so Shaka's
  own listener on the icon never acts beside it.
- The control that had the focus keeps it in the window and back in the page, so `p` closes
  the window too. A person who went on in the page meanwhile keeps the focus there.

The video is in another document while the window is open, so code that looks for it in the page asks
`videoIn()` and `placeInPage()`, and code that listens to the events of every video listens through
`hearInPageAndWindow()`. A load that takes the place of the stream on screen, as a change of the sound
track does, says so to Shaka's `unload()`, because Shaka otherwise closes the window and leaves full
screen.

`tests/js/shaka-picture-in-picture.test.js` runs the bundled Shaka and fails where a newer version no
longer does its part. `tests/js/player-runtime-window.test.js` holds the rest.

## Audio files

No browser decodes DTS, AC-3, or TrueHD, so the audio preview converts such a file to AAC
through the same HLS routes, as the video player converts such a track. `app/audio-conversion`
starts the encode through the probe route, then loads the playlist into the audio player's own
`<audio>` element with shaka, and stops the session when the preview closes or the page goes
away. A converted file has no waveform, because there is no file for the browser to decode one
from. A conversion the server refuses puts its sentence above the player.

## If you are debugging this

- Nothing gets converted until someone says yes. A file "not converting" on a machine that
  needs it is `ui.player_video_transcode` set to `never`, not a broken probe.
- The player prints a sentence, not a code, in `playbackErrorMessage()` in
  `player-mount.js`. A bare "Shaka Error NNNN" reaching a user is a bug in that function.
  It takes a `converted` flag, because a 4032 means different things depending on whether
  a re-encode was asked for, and the message never claims a conversion that never ran.
- The chosen mode is in the HLS log at debug level, as `prepareHlsSession() launching ffmpeg … video=h264`.
- To reproduce a machine without HEVC on a machine that has it, override
  `MediaSource.isTypeSupported` to return false for `hvc1`/`hev1` before opening the modal.
