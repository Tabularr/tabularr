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

The four short films and their subtitles were taken from the copies of the releases on the Internet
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

`SpeechAlignerTest` also lines subtitles up with a feature film of dense dialogue, which the three
short films are too short to show a drift of each piece on.

| File | Film | Made by | License |
|---|---|---|---|
| `Night of the Living Dead (1968).en.srt` | Night of the Living Dead, the times of its English subtitles, with each line's text replaced by its number | Image Ten, directed by George A. Romero | Public domain |
| `Night of the Living Dead (1968).profile.zlib` | The speech profile of the film's 96 minutes and 42 seconds | Read from the film's audio | Public domain, as the film |

Night of the Living Dead is in the public domain in the United States, because its 1968 release
carried no copyright notice. The film and its subtitle were taken from the Internet Archive item
`notld-4-k`, which marks them with the Public Domain Mark 1.0: the profile from `NOTLD 4K.ia.mp4`,
and the times from `NOTLD 4K.srt`, keeping the 991 cues with words a person reads and replacing
each cue's text with "Line" and its number, so no one's wording of the dialogue is copied. The
profile was read on a lab guest with the same FFmpeg filter chain as the program's, from the film's
stereo audio downmixed to one channel at 16 kHz, and the subtitle lines up with it unchanged.

`SpeechAlignerTest` also lines up four television episodes whose faults no subtitle built from the
films above reproduced: Grey's Anatomy, whose opening the aligner once placed in the wrong stretch of
the video, Coming From America, whose line that runs over a join of two pieces a second apart
the aligner once took out, and Looney Tunes Cartoons and Bob's Burgers, whose subtitles the aligner
once lined up by one shift that stood out though it was right for one stretch only.

| File | Episode | What it holds |
|---|---|---|
| `Greys Anatomy S10E09.en.srt` | Grey's Anatomy, season 10, episode 9 | The start and end times of the 999 cues of an English subtitle in sync with the episode, each cue's text replaced by "Line" and its number |
| `Greys Anatomy S10E09.profile.zlib` | The same episode | The speech profile of its 43 minutes and 4 seconds |
| `Coming From America (2024) S01E05.en.srt` | Coming From America, season 1, episode 5 | The start and end times of the 651 cues of an English subtitle in sync with the episode, each cue's text replaced by "Line" and its number |
| `Coming From America (2024) S01E05.profile.zlib` | The same episode | The speech profile of its 41 minutes and 21 seconds |
| `Looney Tunes Cartoons S02 with ad breaks.en.srt` | An episode of Looney Tunes Cartoons, season 2 | The start and end times of the 150 cues of an English subtitle in sync with the episode, with ad breaks of 234, 74, and 86 seconds the episode lacks added before three of them |
| `Looney Tunes Cartoons S02 with ad breaks.profile.zlib` | The same episode | The speech profile of its 10 minutes and 1 second |
| `Bobs Burgers S08E09.en.srt` | Bob's Burgers, season 8, episode 9 | The start and end times of the 610 cues of an English subtitle of another release of the episode, which runs up to seven seconds off its speech in steps |
| `Bobs Burgers S08E09.profile.zlib` | The same episode | The speech profile of its 21 minutes and 35 seconds |

The episodes are under copyright, so none of their files holds any of them that a person could
watch, hear, or read. A profile holds only how loud the speech band is a hundred times a second, in
the same form as the films' profiles, from which no sound can be played back, and a subtitle holds
only when each line starts and ends, with no line of its text. Grey's Anatomy's two files come from
the subtitle sync corpus's case `89f01e8d7ba0-ss2806710-e9`, where the profile was read with the
same FFmpeg filter chain from the center channel of the episode's 5.1 audio. Coming From America's
profile was read on a lab guest with the command of `SpeechProfileCommand`, from the episode's
stereo audio downmixed to one channel, and encoded by `SpeechProfileEncoder` as Tabularr encodes a
profile it keeps. Every line of each counts as spoken, as every line of its original subtitle does,
so the aligner reads each fixture as it read the original. Looney Tunes Cartoons comes from the
corpus's case `83ae3614ce1a-ad_breaks` and Bob's Burgers from its case `36d12dfd4902-ss1739126-e8`,
each profile read as Grey's Anatomy's was from the center channel of the episode's 5.1 audio. Their
originals hold lines that describe a sound or a song, which the aligner does not count as spoken, so
such a line reads "[Sound]" or "♪ Song ♪" in place of "Line" and its number, which keeps the lines the
aligner counts as spoken the same as the original's without any of its words.
