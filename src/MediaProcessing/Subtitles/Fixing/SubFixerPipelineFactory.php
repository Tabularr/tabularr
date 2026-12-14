<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\FixingPlugins\BreakLines;
use App\MediaProcessing\Subtitles\FixingPlugins\DetectUndesired;
use App\MediaProcessing\Subtitles\FixingPlugins\FixMusic;
use App\MediaProcessing\Subtitles\FixingPlugins\FixSdh;
use App\MediaProcessing\Subtitles\FixingPlugins\MergeOverlapping;
use App\MediaProcessing\Subtitles\FixingPlugins\MergeRepeatingLines;
use App\MediaProcessing\Subtitles\FixingPlugins\MergeTooFast;
use App\MediaProcessing\Subtitles\FixingPlugins\ModifyTimes;
use App\MediaProcessing\Subtitles\FixingPlugins\MoveMusicUp;
use App\MediaProcessing\Subtitles\FixingPlugins\MoveSdhUp;
use App\MediaProcessing\Subtitles\FixingPlugins\MoveUncrowdedDown;
use App\MediaProcessing\Subtitles\FixingPlugins\RemoveOverlaps;
use App\MediaProcessing\Subtitles\FixingPlugins\RepairOverlappingLyrics;
use App\MediaProcessing\Subtitles\FixingPlugins\RepairTiming;
use App\MediaProcessing\Subtitles\FixingPlugins\ShortenLongDuration;
use App\MediaProcessing\Subtitles\FixingPlugins\SplitLines;
use App\MediaProcessing\Subtitles\FixingPlugins\UnBreakLines;

/**
 * Builds the per-run object graph for one SubFixer run.
 *
 * The work belongs in a factory, because everything it builds is per-run;
 * {@see SubFixerPipeline} says why none of it can be a container singleton.
 * `NoNewOfInjectableClassRule` allowlists `*Factory` callers so a factory can `new` its
 * products instead of suppressing the rule.
 *
 * Stateless, per the Factories rules in CODING_STANDARDS: the run's varying value,
 * {@see SubFixerOptions}, is a `create()` argument and is never stored here.
 */
final class SubFixerPipelineFactory
{
    /**
     * The languages whose subtitles get the English OCR repairs: English, and `enm`, Middle
     * English, which some release writers tag English subtitles with and which `en` does not
     * cover. `l'homme` is French, not a misread `I'm`.
     */
    private const array ENGLISH_REPAIR_LANGUAGES = ['en', 'enm'];

    /** The tag a name that claims no language reads as. */
    private const array NO_LANGUAGE = ['und'];

    /**
     * The language rule and the detector reach each {@see SrtFile} here, because the container
     * never builds one.
     */
    public function __construct(
        private readonly SubtitleLanguageFromName $language,
        private readonly TextLanguageDetector $detector,
    ) {}

    /**
     * The plugins, in registration order.
     *
     * SrtFile looks plugins up by short class name, such as 'MergeTooFast', which is how
     * PluginRegistry keys them.
     *
     * @var list<class-string<PluginInterface>>
     */
    private const array PLUGINS = [
        BreakLines::class,
        DetectUndesired::class,
        FixMusic::class,
        FixSdh::class,
        MergeOverlapping::class,
        MergeRepeatingLines::class,
        MergeTooFast::class,
        ModifyTimes::class,
        MoveMusicUp::class,
        MoveSdhUp::class,
        MoveUncrowdedDown::class,
        RemoveOverlaps::class,
        RepairOverlappingLyrics::class,
        RepairTiming::class,
        ShortenLongDuration::class,
        SplitLines::class,
        UnBreakLines::class,
    ];

    /**
     * Wire one run's collaborators and register every plugin.
     *
     * @param SubFixerOptions $options The run's options.
     * @return Result<SubFixerPipeline> Failure when a plugin cannot be registered.
     */
    public function create(SubFixerOptions $options): Result
    {
        $textTools = new SubFixerTextTools($options);
        $printer = new ConsoleReportPrinter($options, $textTools);
        $reports = new FixReportCollector();
        $finalizer = new SrtFinalizer($options, $textTools, $printer);
        // Stateless and holds nothing from this run. It is built here so the whole graph
        // has one owner.
        $analyzer = new CueAnalyzer();
        // Per-run, unlike the analyzer: it writes this run's unfixable-symbol report.
        $transformer = new CueTextTransformer($textTools, $printer, $reports);
        $srtLineFactory = new SrtLineFactory($options, $printer, $textTools, $analyzer, $transformer);
        $pluginManager = new PluginRegistry($options, $printer, $reports, $textTools, $srtLineFactory);

        foreach (self::PLUGINS as $plugin) {
            $registered = $pluginManager->registerPlugin($plugin);
            if ($registered->isFailure()) {
                // A registration failure is a Result, not an `echo` and an `exit`.
                return Result::dependencyFailure(
                    'Could not register plugin ' . $plugin . '.',
                )->withCategory(LogCategory::forClass(self::class))->withCause($registered);
            }
        }

        return Result::successWithObject(
            new SubFixerPipeline(
                $options,
                $textTools,
                $printer,
                $reports,
                $finalizer,
                $srtLineFactory,
                $pluginManager,
            ),
            'Wired ' . count(self::PLUGINS) . ' plugins.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Build the per-file state object for one subtitle file.
     *
     * Lives here rather than on {@see SubFixerPipeline} so that every `new` of a
     * class with injectable dependencies stays inside the factory. `$sourceText` replaces
     * the file's text, so a preview never reads or needs the file. `$textBeforeClean` is the text of
     * the cues before the clean that ran first, which {@see LostMusicNotes} reads. `$standsFor` is
     * the subtitle a working copy at `$realPath` stands for, whose name says its language.
     */
    public function createSrtFile(SubFixerPipeline $pipeline, string $realPath, ?string $sourceText = null, ?string $textBeforeClean = null, ?string $standsFor = null): SrtFile
    {
        return new SrtFile(
            $realPath,
            $pipeline->options,
            $pipeline->pluginManager,
            $pipeline->printer,
            $pipeline->finalizer,
            $pipeline->textTools,
            $pipeline->srtLineFactory,
            new EnglishRepairRule($this->englishByName(basename($standsFor ?? $realPath)), $this->detector),
            $sourceText,
            $textBeforeClean,
        );
    }

    /**
     * Whether a subtitle's name claims English, true, another language, false, or no language,
     * null, in which case {@see EnglishRepairRule} reads the text.
     */
    private function englishByName(string $baseName): ?bool
    {
        if ($this->language->matchesLanguages($baseName, self::ENGLISH_REPAIR_LANGUAGES)) {
            return true;
        }

        return $this->language->matchesLanguages($baseName, self::NO_LANGUAGE) ? null : false;
    }
}
