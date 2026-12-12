<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

class SubFixerTextTools
{
    public function __construct(
        private readonly SubFixerOptions $config,
    ) {}


    /**
     * @param string $str
     * @return int
     */
    public function getLongestLineCharCount(string $str): int
    {
        $lines = explode("\n", $str);
        $maxLength = 0;

        foreach ($lines as $line) {
            // Trailing spaces draw nothing, so a row that fits keeps its break when they follow it.
            $length = mb_strlen(rtrim($line, " 	"));
            if ($length > $maxLength) {
                $maxLength = $length;
            }
        }
        return $maxLength;
    }

    /**
     * @param string $str
     * @return int
     */
    public function getShortestLineCharCount(string $str): int
    {
        $lines = explode("\n", $str);
        $minLength = mb_strlen($str);

        foreach ($lines as $line) {
            $length = mb_strlen(rtrim($line, " 	"));
            if ($length < $minLength) {
                $minLength = $length;
            }
        }
        return $minLength;
    }

    public function isOdd(int $number): bool
    {
        if ($number == 0) {
            return false;
        }
        if ($number % 2 == 0) {
            return false;
        }

        return true;
    }

    /**
     * @param string $str
     * @param int $type
     * @return string
     */
    public function cleanLine(string $str, int $type = 0): string
    {
        if ($type === 0) {
            // default = remove all
            $str = $this->strip('/(?:\{\\\\an.\}|<\/?(i|b|font|br).*?>|\s*(?:[♫♪♬])\s*|[\[\]()"\/\\\\])/uism', $str);
            $str = $this->strip('/[{}<>]/m', $str);
        }
        if ($type === $this->config->STRIP_KEEP_NOTES) {
            // don't strip musical notes
            $str = $this->strip('/(?:\{\\\\an.\}|<\/?(i|b|font|br).*?>|[\[\]()"\/\\\\])/ism', $str);
            $str = $this->strip('/(?:[{}<>])/um', $str);
        }
        if ($type === $this->config->STRIP_KEEP_SYMBOLS) {
            // don't strip symbols
            $str = $this->strip('/(?:\{\\\\an.\}|<\/?(i|b|font|br).*?>|\s*(?:[♫♪♬])\s*)/uism', $str);
        }
        if ($type === $this->config->STRIP_TAGS) {
            // strip tags
            $str = $this->strip('/(?:\{.+?\}|<\/?(i|b|font|br).*?>)/ism', $str);
        }
        return $str;
    }

    /**
     * Strip everything $pattern matches, and hand the subject back unchanged when PCRE
     * refuses it.
     *
     * Half the patterns above carry `/u` and half do not. PCRE rejects a `/u` pattern on a
     * subject that is not valid UTF-8, so `preg_replace()` returns null, and a `(string)`
     * cast on that yields `''`. A CP1252 cue then cleans away to nothing, because callers
     * compare the result against `''` to decide a line is empty; those callers are
     * {@see \App\MediaProcessing\Subtitles\FixingPlugins\FixMusic} and
     * {@see \App\MediaProcessing\Subtitles\FixingPlugins\FixSdh}. Every cue with an
     * accented byte in it is dropped, while the STRIP_TAGS type, whose pattern has no `/u`,
     * cleans the same cue.
     *
     * The pipeline converts to UTF-8 before it gets here, so this is the second line of
     * defense. It guarantees that a line which cannot be cleaned is kept rather than
     * deleted.
     */
    private function strip(string $pattern, string $subject): string
    {
        return trim(preg_replace($pattern, '', $subject) ?? $subject);
    }


    /**
     * The parts a row was parted into, without those that hold only spaces. Such a part holds no
     * word, and Wrap Long Lines measures each part by its length after trimming, which is zero.
     *
     * @param string[] $array
     * @return string[]
     */
    public function removeEmptyBreaks(array $array): array
    {
        $new = [];
        foreach ($array as $str) {
            if (trim($str) !== '') {
                $new[] = $str;
            }
        }
        return $new;
    }

    /**
     * Milliseconds from a cue time, or 0 for text that is not one.
     *
     * The hours are optional, and the fraction is a decimal one, so `00:03,50` is 3,500 ms.
     */
    public function convertToMs(string $str): int
    {
        if (preg_match('/\A(?:(\d+):)?(\d+):(\d+)[,.](\d{1,3})\z/', trim($str), $time) !== 1) {
            return 0;
        }
        $msHours = (int) $time[1] * 60 * 60 * 1000;
        $msMinutes = (int) $time[2] * 60 * 1000;
        $msSeconds = (int) $time[3] * 1000;
        $msMilliseconds = (int) str_pad($time[4], 3, '0');

        return $msHours + $msMinutes + $msSeconds + $msMilliseconds;
    }

    /**
     * @param int $num
     * @return string
     */
    public function convertToSeconds(int $num): string
    {
        $hours = (int) ($num / 60 / 60 / 1000);
        $num -= ($hours * 60 * 60 * 1000);
        $minutes = (int) ($num / 60 / 1000);
        $num -= ($minutes * 60 * 1000);
        $seconds = (int) ($num / 1000);
        $num -= ($seconds * 1000);
        $milliseconds = $num;

        $hours = str_pad((string) $hours, 2, '0', STR_PAD_LEFT);
        $minutes = str_pad((string) $minutes, 2, '0', STR_PAD_LEFT);
        $seconds = str_pad((string) $seconds, 2, '0', STR_PAD_LEFT);
        $milliseconds = str_pad((string) $milliseconds, 3, '0', STR_PAD_LEFT);
        return $hours . ':' . $minutes . ':' . $seconds . ',' . $milliseconds;
    }


    /**
     * @param string $type
     * @return array<string, string[]>
     */
    public function getSentenceSplittingRegex(string $type): array
    {
        $vRegexArray = [];

        $code = match ($type) {
            'split' => 1,
            'forced_split' => 2,
            'break' => 3,
            'forced_break' => 4,
            default => 0,
        };

        $abbrWords = ['dr', 'mr', 'ms', 'mrs', 'prof', 'capt', 'gen', 'sen', 'rev', 'hon', 'st', 'assoc'];

        // Start with best case splits.
        $vRegex = [];
        $vRegex[] = "(\S\s(?=-\h\S))"; // -
        $vRegex[] = "(\]\s|\)\s)"; // ])
        $vRegex[] = "(\s(?=\[)|\s(?=\())"; // [(
        $vRegex[] = "(?<!\b" . implode("|\b", $abbrWords) . ")(\.\"?\s)"; // .
        $vRegex[] = "(!\"?\s|\?\"?\s|;\"?\s|:\"?\s)"; // !?;:
        $vRegex[] = "(,\"?\s)"; // ,
        $vRegex[] = "(\s(?=\"\S))"; // "

        // splits with tags
        $vRegex[] = "(\]<\/?i>|\)<\/?i>)"; // ])<i>
        $vRegex[] = "(<\/?i>\[|<\/?i>\()"; // <i>[(
        $vRegex[] = "(?<!\b" . implode("|\b", $abbrWords) . ")(\.\"?<\/?i>)"; // .<i>
        $vRegex[] = "(!\"?<\/?i>|\?\"?<\/?i>|;\"?<\/?i>|:\"?<\/?i>)"; // !?;:<i>
        $vRegex[] = "(,\"?<\/?i>)"; // ,<i>

        //removed because line breaking function is not accurate, it causes line splitting on 2nd run
        //this is a very problematic assumption that breaks were created correctly
        //$vRegex[] = "(\\n)"; // \n

        $vRegexArray['split'] = $vRegex;

        if ($code >= 2) {
            // Force split.
            $vRegex = [];
            $vRegex[] = "(\S\s(?=-\h\S))"; // -

            $prepositions = "about |across |against |along |among |around |as |at |before |beneath |below |beside |besides |between |beyond |but |by |concerning |despite |during |except |excluding |for |from |in |inside |into |like |near |of |on |onto |outside |regarding |since |through |to |toward |towards |under |underneath |unlike |until |upon |versus |with |within |without ";
            $others = "|which |that |who |whom ";
            $vRegex[] = " (?=" . $prepositions . $others . ")"; // space

            $transitional = "and |again |besides |equally important |finally |further |furthermore |nor |too |next |lastly |moreover |whereas |but |yet |however |nevertheless |where |compared to |up against |balanced against |vis a vis |but |although |conversely |meanwhile |after all |because |since |obviously |evidently |furthermore |moreover |besides |indeed |yet |still |however |nevertheless |despite |once in a while |sometimes |immediately |thereafter |soon |after a |finally |then |later |previously |formerly |next |definitely |extremely |obviously |indeed |absolutely |positively |naturally |surprisingly |always |forever |perennially |eternally |never |emphatically |unquestionably |certainly |undeniably |next |then |following this |now |after |afterward |subsequently |finally |consequently |previously |before this |simultaneously |concurrently |thus |therefore |hence |soon |therefore |accordingly |consequently ";
            $others = "|once ";
            $vRegex[] = " (?=" . $transitional . $others . ")"; // space

            $vRegexArray['forced_split'] = $vRegex;
        }

        if ($code >= 3) {
            // Break.
            $vRegex = [];
            $notTitles = "\b" . implode("\b|\b", $abbrWords) . "\b";
            $notTitlesWithDot = "\b" . implode("\.|\b", $abbrWords) . "\.";
            $notWords = "\ba|\ban|\bthe|\bI|\b\d";
            $notRelativePronouns = "\bwhich|\bthat|\bwho|\bwhom";
            $vRegex[] = "(?<!" . $notTitles . "|" . $notTitlesWithDot . "|" . $notWords . "|" . $notRelativePronouns . ") "; // space

            $vRegexArray["break"] = $vRegex;
        }

        if ($code >= 4) {
            // Force break.
            $vRegex = [];
            $vRegex[] = "(\S\s(?=-\h\S))"; // -
            $vRegex[] = " "; // force a break
            $vRegex[] = "-10"; // try to move the halfway if all else fails
            $vRegex[] = "+10"; // try to move the halfway if all else fails

            $vRegexArray['forced_break'] = $vRegex;
        }

        return $vRegexArray;
    }
}
