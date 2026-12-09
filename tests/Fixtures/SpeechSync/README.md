# Speech sync fixtures

These files are the fixed set `SpeechAlignerTest` lines subtitles up with. They come from four
open films of the Blender Foundation and Blender Studio, each released under a Creative Commons
Attribution license, which allows copying and changing them when the film and its makers are
named, as this table does.

| File | Film | Made by | License |
|---|---|---|---|
| `Tears of Steel (2012).es.srt` | Tears of Steel, its Spanish subtitles | Blender Foundation, mango.blender.org | CC BY 3.0 |
| `Cosmos Laundromat (2015).en.srt` | Cosmos Laundromat: First Cycle, its English subtitles | Blender Institute, gooseberry.blender.org | CC BY 4.0 |
| `Sprite Fright (2021).pt.srt` | Sprite Fright, its Portuguese subtitles | Blender Studio, studio.blender.org | CC BY 4.0 |
| `Sintel (2010).en.srt` | Sintel, its English subtitles | Blender Foundation, durian.blender.org | CC BY 3.0 |
| `program.profile.zlib` | The speech profile of Tears of Steel, Cosmos Laundromat, and Sprite Fright played one after another | Read from the three films' audio | CC BY, as the films |

The films and their subtitles were taken from the copies of the releases on the Internet
Archive, in the items `TearsOfSteel_esp`, `CosmosLaundromatFirstCycle`,
`sprite-fright-blender-open-movie`, and `sintel-torrent`. The subtitles are as released, except
that the two cues of translator credits at the start of the Sprite Fright subtitle are taken out.

The profile is one byte for each hundredth of a second of the program's 34 minutes and 55 seconds,
each the number of half decibels under the loudest level of the speech band, compressed with PHP's
`gzcompress`. It was read with the FFmpeg filter chain of `App\MediaProcessing\Subtitles\Timing`'s
speech profile from each film's stereo audio, downmixed to one channel at 16 kHz: two high passes
at 300 Hz, two low passes at 3,400 Hz, the square of each sample, two low passes at 30 Hz, and a
resample to 100 values a second. Tears of Steel starts at 0 seconds of the program, Cosmos
Laundromat at 734.167, and Sprite Fright at 1,464.783, which is where the test places each film's
subtitle.
