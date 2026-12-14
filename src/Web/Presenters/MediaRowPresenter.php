<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\VisibleText;
use App\Library\TitleTags\Models\TitleTag;
use App\MediaTable\Fields\EpisodeOrdinal;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\PageResolvedFields;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Results\TaskResultState;
use App\Web\Config\Icon;
use App\Web\Query\TrackFilterConditions;
use App\Web\Services\IconAvailability;
use App\Web\Services\StyleEvaluator;

/**
 * Renders media-table cells for a single request.
 *
 * It is bound to the per-render context, meaning the extension-to-icon map, the request's
 * {@see DateFormatter} and the active {@see StyleEvaluator}, and it produces the HTML the
 * table view, the single-row Mercure refresh and the tree file rows share.
 *
 * {@see MediaRowPresenterFactory} builds one per render. It is never cached on a
 * long-lived object, because it carries the request-scoped date formatter.
 */
final class MediaRowPresenter
{
    /**
     * The separator the SQL layer joins multi-track values with, and the token this presenter
     * splits them back apart on. {@see \App\Web\Services\MediaRowEnricher} and
     * `group_concat(..., ' | ')` produce it, and nothing else assumes its shape.
     */
    public const string MULTI_GLUE = ' | ';

    /**
     * How that separator is rendered. It is distinct from {@see MULTI_GLUE}, so the
     * divider's appearance can change without touching the data format.
     *
     * The literal spaces matter, because the span carries padding rather than margin and a
     * selection copied from the cell would otherwise read "AAC|AAC". `aria-hidden` keeps a
     * screen reader from announcing "AAC vertical-line AAC".
     */
    private const string MULTI_SEPARATOR = ' <span class="mv-sep" aria-hidden="true">|</span> ';

    /**
     * How many values a list cell shows before it says how many more there are. A title can hold
     * hundreds of keywords or other names, and a series repeats its title's lists on every row.
     */
    public const int LIST_CELL_VALUES = 50;

    /**
     * The columns whose value is a filesystem path and so follow the `ui.path_display`
     * setting. `file.folder_name` is absent, because it is a bare folder name rather than
     * a path and no mount root can match it.
     */
    private const array PATH_COLUMNS = ['file.file_path', 'file.folder_path', 'file.root_dir', 'file.library_folder'];

    /** The fields a whole number of percent is stored in, which show the sign. */
    private const array PERCENT_FIELDS = ['rating_rt_critic', 'rating_rt_audience'];

    /**
     * What a spec this app cannot read renders as.
     *
     * It is the neutral file glyph rather than nothing, because every path that reaches it
     * is a cell that expects an icon. An icon a catalog owes and has not delivered is a
     * different case and renders as nothing. See {@see renderIconHtml()}.
     */
    private const string PLAIN_FILE_ICON = IconSpecRenderer::PLAIN_FILE_ICON;

    /**
     * Whether each catalog icon on this page will draw, keyed by catalog and name.
     *
     * One style applies one icon to every row it matches, so a page of 942 rows asks about
     * a handful of distinct icons and pays a handful of `stat` calls rather than 942. The
     * memo lives here because {@see MediaRowPresenterFactory} builds this object per
     * render, and an answer latched anywhere longer-lived would outlast the outage it
     * recorded.
     *
     * @var array<string, bool>
     */
    private array $iconWillDraw = [];

    /**
     * @param array<string, string>  $fileIconMap      One icon spec per extension.
     * @param IconAvailability|null  $iconAvailability Null assumes every catalog icon
     *                                                 draws, which is the right answer for
     *                                                 a renderer with no data root behind it.
     */
    public function __construct(
        private readonly array             $fileIconMap,
        private readonly ?DateFormatter    $dateFormatter,
        private readonly ?StyleEvaluator   $styleEvaluator,
        private readonly LanguageUtils     $langUtils,
        private readonly ByteFormatter     $byteFormatter,
        private readonly ?PathDisplay      $pathDisplay = null,
        private readonly bool              $styledDividers = true,
        private readonly ?IconAvailability $iconAvailability = null,
        private readonly ?SearchMatchHighlighter $searchMatches = null,
    ) {}

    /**
     * The HTML (or plain text) inserted between multi-track values.
     *
     * Styled dividers cost one extra element per extra track; the off state
     * joins with the same glyph and spaces so a copied cell still yields
     * "AAC | AC3".
     */
    private function renderedTrackDivider(): string
    {
        return $this->styledDividers ? self::MULTI_SEPARATOR : self::MULTI_GLUE;
    }

    /**
     * Whether a rendered cell holds a value a style marks, which this presenter wraps in a
     * `style-deco` span or draws as a {@see StyleShapeHtml} shape.
     */
    public static function holdsStyledValue(string $cellHtml): bool
    {
        return str_contains($cellHtml, '<span class="style-deco"') || str_contains($cellHtml, '<span class="' . StyleShapeHtml::CLASS_NAME . '"');
    }

    /**
     * Wraps cell content in a style-deco span. The inner .style-deco-text span is emitted
     * only when an icon is present, because it is the marker the filename column's
     * icon-extraction regex splits on and with no icon it paints the same as the bare text
     * under `display: inline`.
     */
    private function wrapStyleDeco(string $content, string $vars, string $attrs, string $iconHtml, bool $iconOnly = false): string
    {
        if ($iconOnly && $iconHtml !== '') {
            return '<span class="style-deco" style="' . ViewEscape::escape($vars) . '"' . $attrs
                . ' data-style-icon-only="true" data-tooltip="' . $content . '" aria-label="' . $content . '" role="img">'
                . $iconHtml . '</span>';
        }

        $inner = $iconHtml === ''
            ? $content
            : $iconHtml . '<span class="style-deco-text">' . $content . '</span>';

        return '<span class="style-deco" style="' . ViewEscape::escape($vars) . '"' . $attrs . '>'
            . $inner . '</span>';
    }

    /**
     * The icon spec of a file extension. A missing or stale file keeps its type icon, because
     * the status lane carries those states.
     */
    private function resolveIconSpec(string $ext): string
    {
        $ext = strtolower(trim($ext));
        return $this->fileIconMap[$ext] ?? 'fa-file';
    }

    /**
     * Resolve a raw cell value to a human-readable language name for use
     * as a title / tooltip on flag icons.  Returns null for non-language values.
     */
    private function resolveLangTitle(string $rawValue): ?string
    {
        $trimmed = trim($rawValue);
        if ($trimmed === '' || $trimmed === '-') {
            return null;
        }
        // Already a full language name, which starts with an uppercase letter, so it is
        // used as-is and an "Original Language" value passes through unchanged.
        if (preg_match('/^[A-Z]/', $trimmed)) {
            return $trimmed;
        }
        // An ISO code, resolved through LanguageUtils, which names `enm` Middle English and never English.
        return $this->langUtils->getNameFromIso2($trimmed) ?? $this->langUtils->unmappedLanguageName($trimmed) ?? $trimmed;
    }

    /**
     * Renders an icon spec to HTML, whether it is Font Awesome, an Iconify SVG mask, a
     * self-hosted PNG, a UTF glyph or a flag image.
     *
     * It returns '' for a catalog icon that will not reach the browser, which is the
     * caller's cue to draw what it would have drawn had the spec named no icon. A spec
     * this app cannot read still returns {@see PLAIN_FILE_ICON}, because that is a
     * malformed value rather than a drawing the catalog owes.
     */
    private function renderIconHtml(string $spec, ?string $title = null): string
    {
        return IconSpecRenderer::render(
            trim($spec),
            $title,
            self::PLAIN_FILE_ICON,
            fn(string $catalog, string $name): bool => $catalog === 'selfhst'
                ? $this->selfhstWillDraw($name)
                : $this->iconifyWillDraw($catalog, $name),
        );
    }

    /** Whether an Iconify icon will draw, asked once per distinct icon on this page. */
    private function iconifyWillDraw(string $collection, string $name): bool
    {
        if ($this->iconAvailability === null) {
            return true;
        }

        return $this->iconWillDraw['iconify|' . $collection . '|' . $name]
            ??= $this->iconAvailability->iconifyWillDraw($collection, $name);
    }

    /** Whether a selfhst icon will draw, asked once per distinct icon on this page. */
    private function selfhstWillDraw(string $name): bool
    {
        if ($this->iconAvailability === null) {
            return true;
        }

        return $this->iconWillDraw['selfhst|' . $name]
            ??= $this->iconAvailability->selfhstWillDraw($name);
    }

    /**
     * The icon wrap for a style decoration, or '' when there is no icon to put in it.
     *
     * An icon the catalog has not delivered gets no wrap rather than an empty one, because
     * the wrap is 14 px wide and an empty one is the gap this removes. In the filename
     * column its absence is also what returns the row to its own file-type icon, since
     * {@see renderCellFromMetadata()} lifts an icon out of the cell only when there is a
     * wrap to lift.
     */
    private function renderDecoIconWrap(string $spec, ?string $title = null): string
    {
        if ($spec === '') {
            return '';
        }
        $iconHtml = $this->renderIconHtml($spec, $title);

        return $iconHtml === '' ? '' : '<span class="style-deco-icon-wrap">' . $iconHtml . '</span>';
    }

    /**
     * The row's own file-type icon, which is what the filename column draws whenever no
     * style decoration supplies one.
     *
     * {@see SettingsRegistry::FILE_ICON_DEFAULT_MAP} holds Font Awesome specs alone and has
     * no user-configurable override, so the empty answer a catalog icon can give does not
     * arise here today. The fallback stands because that map is the thing that would
     * change, and a filename column with no icon at all is not a state it has.
     */
    private function renderFileIconHtml(string $ext): string
    {
        $html = $this->renderIconHtml($this->resolveIconSpec($ext));

        return $html !== '' ? $html : self::PLAIN_FILE_ICON;
    }

    /** A filename as escaped HTML, with the active search's matches marked. */
    private function filenameHtml(string $filename): string
    {
        return $this->searchMatches !== null
            ? $this->searchMatches->html($filename)
            : ViewEscape::escape($filename);
    }

    /**
     * Fallback renderer for columns with no metadata entry (filename + extension).
     *
     * @param array<string, mixed> $row
     */
    private function renderCell(string $columnKey, array $row): string
    {
        if ($columnKey === 'file.filename') {
            $ext = strtolower(trim(Cast::toString($row['file_extension'] ?? '')));
            $iconHtml = $this->renderFileIconHtml($ext);
            return $iconHtml
                . ' <span class="filename-cell-text">' . $this->filenameHtml(Cast::toString($row['filename'] ?? '-')) . '</span>';
        }

        if ($columnKey === 'file.file_extension') {
            $rawExt = Cast::toString($row['file_extension'] ?? '');
            return ViewEscape::escape($rawExt !== '' ? $rawExt : '-');
        }

        return '-';
    }

    /**
     * Format a scalar (or " | "-joined multi) value for display according to
     * a display type ("bytes", "seconds", "resolution", …) and format style.
     */
    public function formatByDisplay(mixed $value, string $displayType, string $formatStyle): string
    {
        if ($value === null || $value === '' || $value === '-') {
            return '-';
        }

        $formatBytes = $this->byteFormatter->format(...);
        $dateFormatter = $this->dateFormatter;

        $bytesWithUnit = static function (int $bytes, string $unit) use ($formatBytes): string {
            if ($unit === 'auto') {
                return $formatBytes($bytes);
            }
            $map = ['bytes' => 1, 'kb' => 1024, 'mb' => 1024 ** 2, 'gb' => 1024 ** 3, 'tb' => 1024 ** 4];
            $divisor = $map[$unit] ?? 1;
            $number = (float) $bytes / (float) $divisor;
            $suffix = strtoupper($unit === 'bytes' ? 'B' : $unit);
            return number_format($number, $unit === 'bytes' ? 0 : 2) . ' ' . $suffix;
        };

        $secondsAs = static function (float $secondsValue, string $style): string {
            $wholeSeconds = (int) $secondsValue;
            return match ($style) {
                'minutes' => number_format($secondsValue / 60, 2) . ' min',
                'hours' => number_format($secondsValue / 3600, 2) . ' hr',
                'hms' => sprintf('%02d:%02d:%02d', intdiv($wholeSeconds, 3600), intdiv($wholeSeconds % 3600, 60), $wholeSeconds % 60),
                'ms' => number_format($secondsValue * 1000, 0) . ' ms',
                default => number_format($secondsValue, 2) . ' s',
            };
        };

        $minutesAs = static function (float $minutesValue, string $style): string {
            $totalSeconds = (int) round($minutesValue * 60);
            return match ($style) {
                'seconds' => number_format($minutesValue * 60, 2) . ' s',
                'hours' => number_format($minutesValue / 60, 2) . ' hr',
                'hms' => sprintf('%02d:%02d:%02d', (int) floor($minutesValue / 60), (int) floor($minutesValue) % 60, $totalSeconds % 60),
                'ms' => number_format($minutesValue * 60000, 0) . ' ms',
                default => number_format($minutesValue, 0) . ' min',
            };
        };

        $hoursAs = static function (float $hoursValue, string $style): string {
            $totalSeconds = (int) round($hoursValue * 3600);
            return match ($style) {
                'seconds' => number_format($hoursValue * 3600, 2) . ' s',
                'minutes' => number_format($hoursValue * 60, 2) . ' min',
                'hms' => sprintf('%02d:%02d:%02d', (int) floor($hoursValue), (int) floor($hoursValue * 60) % 60, $totalSeconds % 60),
                default => number_format($hoursValue, 2) . ' hr',
            };
        };

        $booleanAs = static function (mixed $item, string $style): string {
            if (!is_numeric($item)) {
                return Cast::toString($item);
            }
            $boolValue = (int) $item === 1;
            return match ($style) {
                'one_zero' => $boolValue ? '1' : '0',
                'true_false' => $boolValue ? 'True' : 'False',
                default => $boolValue ? 'Yes' : 'No',
            };
        };

        $midTruncate = static function (string $s, int $head, int $tail): string {
            $len = mb_strlen($s, 'UTF-8');
            if ($len <= $head + $tail + 1) {
                return $s;
            }
            return mb_substr($s, 0, $head, 'UTF-8') . '…' . mb_substr($s, -$tail, null, 'UTF-8');
        };

        $applyTextModifier = static function (string $item, string $style) use ($midTruncate): string {
            $item = VisibleText::validUtf8($item);

            return match ($style) {
                'uppercase' => mb_strtoupper($item, 'UTF-8'),
                'lowercase' => mb_strtolower($item, 'UTF-8'),
                'titlecase' => mb_convert_case($item, MB_CASE_TITLE, 'UTF-8'),
                'alphanumeric' => (string) preg_replace('/[^[:alnum:]]+/u', '', $item),
                'initials' => implode('', array_map(
                    static fn(string $w): string => mb_substr($w, 0, 1, 'UTF-8'),
                    array_filter(explode(' ', $item), static fn(string $word): bool => $word !== ''),
                )),
                'first_word' => (static function (string $s): string {
                    $parts = preg_split('/[^a-zA-Z0-9_\']+/u', $s, 2, PREG_SPLIT_NO_EMPTY);
                    return $parts[0] ?? $s;
                })($item),
                'last_word' => (static function (string $s): string {
                    $parts = preg_split('/[^a-zA-Z0-9_\']+/u', $s, -1, PREG_SPLIT_NO_EMPTY);
                    return $parts !== false && $parts !== [] ? end($parts) : $s;
                })($item),
                'mid_sm' => $midTruncate($item, 8, 8),
                'mid_md' => $midTruncate($item, 16, 16),
                'mid_lg' => $midTruncate($item, 32, 32),
                'path_sm' => $midTruncate($item, 32, 16),
                'path_lg' => $midTruncate($item, 64, 32),
                default => $item,
            };
        };

        $ratioAsProportional = static function (mixed $item): string {
            $intGcd = static function (int $a, int $b): int {
                $a = abs($a);
                $b = abs($b);
                if ($a === 0) {
                    return $b;
                }
                while ($b !== 0) {
                    $tmp = $a % $b;
                    $a = $b;
                    $b = $tmp;
                }
                return $a;
            };

            $raw = trim(Cast::toString($item));
            if ($raw === '') {
                return '-';
            }

            if (preg_match('/^(\d+)\s*[:\/]\s*(\d+)$/', $raw, $matches) === 1) {
                $left = (int) $matches[1];
                $right = (int) $matches[2];
                if ($left > 0 && $right > 0) {
                    $divisor = $intGcd($left, $right);
                    $divisor = $divisor > 0 ? $divisor : 1;
                    return ((int) ($left / $divisor)) . ':' . ((int) ($right / $divisor));
                }
            }

            if (!is_numeric($item)) {
                return $raw;
            }

            $ratio = (float) $item;
            if ($ratio <= 0) {
                return $raw;
            }

            $common = [
                '1:1'   => 1.0,
                '5:4'   => 1.25,
                '4:3'   => 4 / 3,
                '3:2'   => 1.5,
                '16:10' => 1.6,
                '5:3'   => 5 / 3,
                '16:9'  => 16 / 9,
                '17:9'  => 17 / 9,
                '21:9'  => 21 / 9,
                '32:9'  => 32 / 9,
            ];

            $bestLabel = '';
            $bestDistance = PHP_FLOAT_MAX;
            foreach ($common as $label => $candidate) {
                $distance = abs($ratio - $candidate);
                if ($distance < $bestDistance) {
                    $bestDistance = $distance;
                    $bestLabel = $label;
                }
            }

            if ($bestLabel !== '' && $bestDistance <= 0.02) {
                return $bestLabel;
            }

            $denominator = 1000;
            $numerator = (int) round($ratio * $denominator);
            if ($numerator <= 0) {
                return number_format($ratio, 3);
            }

            $divisor = $intGcd($numerator, $denominator);
            $divisor = $divisor > 0 ? $divisor : 1;
            return ((int) ($numerator / $divisor)) . ':' . ((int) ($denominator / $divisor));
        };

        $formatScalar = static function (mixed $item, string $type, string $style) use ($bytesWithUnit, $secondsAs, $minutesAs, $hoursAs, $booleanAs, $applyTextModifier, $ratioAsProportional, $dateFormatter): string {
            if ($item === '-') {
                return '-';
            }
            return match ($type) {
                'bytes' => is_numeric($item) ? $bytesWithUnit((int) $item, $style) : Cast::toString($item),
                'seconds' => is_numeric($item) ? $secondsAs((float) $item, $style) : Cast::toString($item),
                'minutes' => is_numeric($item) ? $minutesAs((float) $item, $style) : Cast::toString($item),
                'hours' => is_numeric($item) ? $hoursAs((float) $item, $style) : Cast::toString($item),
                'fps' => !is_numeric($item)
                    ? Cast::toString($item)
                    : match ($style) {
                        'fps_rounded' => number_format((float) $item, 0) . ' fps',
                        'fps_2' => number_format((float) $item, 2) . ' fps',
                        default => number_format((float) $item, 3) . ' fps',
                    },
                'boolean' => $booleanAs($item, $style),
                'unix_timestamp' => (is_numeric($item) && (int) $item > 0)
                    ? ($dateFormatter !== null ? $dateFormatter->styled($style, (int) $item) : (string) ((int) $item))
                    : '-',
                'ratio' => !is_numeric($item) && preg_match('/^\d+\s*[:\/]\s*\d+$/', trim(Cast::toString($item))) !== 1
                    ? Cast::toString($item)
                    : match ($style) {
                        'proportional' => $ratioAsProportional($item),
                        'decimal_2' => is_numeric($item) ? number_format((float) $item, 2) : Cast::toString($item),
                        default => is_numeric($item) ? number_format((float) $item, 3) : Cast::toString($item),
                    },
                'integer' => is_numeric($item)
                    ? match ($style) {
                        'raw' => (string) ((int) $item),
                        'compact' => (static function (int $n): string {
                            if ($n >= 1_000_000_000) {
                                return number_format($n / 1_000_000_000, 1) . 'B';
                            }
                            if ($n >= 1_000_000) {
                                return number_format($n / 1_000_000, 1) . 'M';
                            }
                            if ($n >= 1_000) {
                                return number_format($n / 1_000, 1) . 'K';
                            }
                            return (string) $n;
                        })((int) $item),
                        default => CountFormatter::format((int) $item),
                    }
                : Cast::toString($item),
                'bitrate' => is_numeric($item)
                    ? match ($style) {
                        'bps' => number_format((int) $item) . ' bps',
                        'mbps' => number_format((float) $item / 1_000_000, 1) . ' Mbps',
                        'auto_scale' => (static function (int $bps): string {
                            if ($bps >= 1_000_000_000) {
                                return number_format($bps / 1_000_000_000, 1) . ' Gbps';
                            }
                            if ($bps >= 1_000_000) {
                                return number_format($bps / 1_000_000, 1) . ' Mbps';
                            }
                            if ($bps >= 1_000) {
                                return number_format($bps / 1_000) . ' Kbps';
                            }
                            return number_format($bps) . ' bps';
                        })((int) $item),
                        default => number_format((float) $item / 1_000) . ' Kbps',
                    }
                : Cast::toString($item),
                'decimal' => is_numeric($item)
                    ? match ($style) {
                        'decimal_1' => number_format((float) $item, 1),
                        'decimal_2' => number_format((float) $item, 2),
                        default => number_format((float) $item, 3),
                    }
                : Cast::toString($item),
                // The packed ordinal of EpisodeOrdinal. The type name is the
                // catalog's, from MediaColumnReferenceCatalog::DISPLAY_TYPE_EXCEPTIONS, so
                // an arm spelled any other way is dead and the column renders its raw
                // packed number with none of its declared styles applied.
                'volume_plus_entry' => is_numeric($item)
                    ? (static function (mixed $packed, string $style): string {
                        ['volume' => $volume, 'entry' => $entry] = EpisodeOrdinal::unpack($packed);
                        if ($volume === 0 && $entry === 0) {
                            return '-';
                        }
                        return match ($style) {
                            'dotted' => sprintf('S%02d.E%02d', $volume, $entry),
                            'dash' => sprintf('S%02d - E%02d', $volume, $entry),
                            'x_padded' => sprintf('%02d x %02d', $volume, $entry),
                            'x_plain' => sprintf('%d x %d', $volume, $entry),
                            'numeric' => sprintf('%d.%02d', $volume, $entry),
                            default => sprintf('S%02dE%02d', $volume, $entry),
                        };
                    })($item, $style)
                    : Cast::toString($item),
                // resolution values are structured as "label:width:height" (e.g. "1080p:1920:1080")
                'resolution' => (static function (string $raw, string $style): string {
                    // Parse the structured "label:width:height" format produced by the SQL expression.
                    $parts = explode(':', $raw, 3);
                    $label = $parts[0];
                    $width = isset($parts[1]) ? (int) $parts[1] : 0;
                    $height = isset($parts[2]) ? (int) $parts[2] : 0;
                    $hasDims = $width > 0 && $height > 0;

                    return match ($style) {
                        'dimensions' => $hasDims ? "{$width} \u{00D7} {$height}" : $label,
                        'label_dimensions' => $hasDims ? "{$label} ({$width}\u{00D7}{$height})" : $label,
                        'uppercase' => strtoupper($label),
                        'lowercase' => strtolower($label),
                        default => $label,
                    };
                })(Cast::toString($item), $style),
                default => $applyTextModifier(Cast::toString($item), $style),
            };
        };

        // A plain-text join. This method's contract is an unescaped string, so the
        // rendered divider in MULTI_SEPARATOR belongs to the callers that emit HTML.
        if (is_string($value) && str_contains($value, self::MULTI_GLUE)) {
            $parts = array_map('trim', explode(self::MULTI_GLUE, $value));
            $parts = array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
            if ($parts === []) {
                return '-';
            }
            return implode(self::MULTI_GLUE, array_map(
                static fn(string $part): string => $formatScalar($part, $displayType, $formatStyle),
                $parts,
            ));
        }

        return $formatScalar($value, $displayType, $formatStyle);
    }

    /**
     * Format, escape and join a value that may carry {@see MULTI_GLUE}-separated
     * tracks, rendering the divider via {@see renderedTrackDivider()}.
     *
     * Used by the cell paths that have no per-part style decoration to hang the
     * split on; {@see renderCellFromMetadata} splits inline instead, because it
     * has to evaluate styles against each raw part before formatting it.
     */
    private function formatMultiEscaped(mixed $value, string $displayType, string $formatStyle): string
    {
        if (!is_string($value) || !str_contains($value, self::MULTI_GLUE)) {
            return ViewEscape::escape($this->formatByDisplay($value, $displayType, $formatStyle));
        }

        $parts = array_values(array_filter(
            array_map('trim', explode(self::MULTI_GLUE, $value)),
            static fn(string $part): bool => $part !== '',
        ));
        if ($parts === []) {
            return ViewEscape::escape($this->formatByDisplay('', $displayType, $formatStyle));
        }

        return implode($this->renderedTrackDivider(), array_map(
            fn(string $part): string => ViewEscape::escape($this->formatByDisplay($part, $displayType, $formatStyle)),
            $parts,
        ));
    }

    /**
     * Each track's form its cell does not show, by the track's position in the cell, split as the
     * cell's own value is.
     *
     * @return array<int, string>
     */
    private static function unshownParts(mixed $unshown, bool $isMulti): array
    {
        if (!is_string($unshown)) {
            return [];
        }

        return $isMulti ? array_map('trim', explode(self::MULTI_GLUE, $unshown)) : [trim($unshown)];
    }

    /**
     * The Result cell of a finder's results view: the file's state in the task's words, with
     * its stored report summary as the tooltip. A row the run has no result for reads Not
     * checked.
     *
     * @param array<array-key, mixed>|null $taskResult
     * @param mixed $words The column's `meta.words`, keyed by the TaskResultWording::WORD_* constants.
     */
    private function renderResultCell(?array $taskResult, mixed $words, string $columnKey, ?int $mediaFileId): string
    {
        $declared = [];
        foreach (is_array($words) ? $words : [] as $key => $word) {
            $declared[Cast::toString($key)] = Cast::toString($word);
        }
        $wording = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: $declared);
        $state = $taskResult['state'] ?? null;
        $state = $state instanceof TaskResultState ? $state : TaskResultState::NotChecked;
        $summary = Cast::toString($taskResult['report_summary'] ?? '');
        $titleAttr = $summary !== '' ? ' data-tooltip="' . ViewEscape::escape($summary) . '"' : '';
        $class = $state === TaskResultState::Match ? 'task-result-value' : 'task-result-empty';

        // A style names the state by its value, which every run shares, and not by the
        // run's word for it.
        return '<span class="' . $class . ' task-result-match" data-result-state="' . $state->value . '"' . $titleAttr . '>'
            . $this->decorateResultValue(ViewEscape::escape($state->label($wording)), $columnKey, $state->value, $mediaFileId) . '</span>';
    }

    /**
     * Wraps a result cell's escaped content in the first style its recorded value matches.
     * A list value matches as a set, as a title's tags do.
     */
    private function decorateResultValue(string $content, string $columnKey, mixed $value, ?int $mediaFileId): string
    {
        $evaluator = $this->styleEvaluator;
        if ($evaluator === null || !$evaluator->hasStyles($columnKey)) {
            return $content;
        }
        $raw = match (true) {
            is_array($value) => array_values(array_map(Cast::toString(...), array_filter($value, is_scalar(...)))),
            is_bool($value) => (int) $value,
            is_string($value), is_int($value), is_float($value) => $value,
            default => null,
        };
        $deco = $evaluator->evaluate($columnKey, $raw, $mediaFileId);
        if ($deco === null) {
            return $content;
        }

        return $this->wrapStyleDeco($content, $deco->inlineStyleVars(), $deco->dataAttrs(), $this->renderDecoIconWrap($deco->icon), $deco->iconOnly);
    }

    /**
     * Render a single table cell for a column key, resolving column metadata,
     * task-result columns, pseudo-columns, display formatting, and style
     * decorations.  This is the one public entry point the row partials call.
     *
     * @param array<string, mixed>                 $row
     * @param array<string, array<string, mixed>>  $metadataByKey
     * @param array<string, array<string, mixed>>  $columnConfigByKey
     */
    public function renderCellFromMetadata(
        string $columnKey,
        array  $row,
        array  $metadataByKey,
        array  $columnConfigByKey,
    ): string {
        $styleEvaluator = $this->styleEvaluator;
        // The row's media-file id, for a style rule the evaluator answers from a SQL match
        // set rather than from the cell text. See StyleEvaluator::applyMatchSet(). Zero, as
        // a folder marker or a synthetic row carries, reads as no id and leaves such a rule
        // undecided.
        $mediaFileId = Cast::toInt($row['id'] ?? 0);
        $mediaFileId = $mediaFileId > 0 ? $mediaFileId : null;

        // Task result columns, read from the run's recorded values.
        if (str_starts_with($columnKey, 'task_result.')) {
            $taskResult = $row['__task_result'] ?? null;
            $colConfig = $columnConfigByKey[$columnKey] ?? [];
            /** @var array{meta?: array{scope?: string, type?: string, words?: array<string, string>}, format?: string, default_format?: string} $colConfig */
            $colMeta = $colConfig['meta'] ?? [];
            $scope = Cast::toString($colMeta['scope'] ?? 'file');

            if ($scope === 'match') {
                return $this->renderResultCell(is_array($taskResult) ? $taskResult : null, $colMeta['words'] ?? [], $columnKey, $mediaFileId);
            }
            if (!is_array($taskResult)) {
                return '<span class="task-result-empty">' . $this->decorateResultValue('–', $columnKey, null, $mediaFileId) . '</span>';
            }

            $resultKey = substr($columnKey, strlen('task_result.'));
            $type = Cast::toString($colMeta['type'] ?? 'text');

            // Read value from the appropriate scope.
            /** @var array<string, mixed> $taskResult */
            $value = null;
            if ($scope === 'group') {
                $groupValues = $taskResult['group_values'] ?? null;
                if (is_array($groupValues)) {
                    $value = $groupValues[$resultKey] ?? null;
                }
            } else {
                $fileValues = $taskResult['file_values'] ?? null;
                if (is_array($fileValues)) {
                    $value = $fileValues[$resultKey] ?? null;
                }
            }

            if ($value === null || $value === '') {
                return '<span class="task-result-empty">' . $this->decorateResultValue('–', $columnKey, null, $mediaFileId) . '</span>';
            }

            // A group-scope value is a shared aggregate, so the group label becomes a
            // tooltip, reading "Show X, S02", and the user can tell which group it belongs
            // to.
            $titleAttr = '';
            if ($scope === 'group') {
                $groupLabel = Cast::toString($taskResult['group_label'] ?? '');
                if ($groupLabel !== '') {
                    $titleAttr = ' data-tooltip="' . ViewEscape::escape($groupLabel) . '"';
                }
            }

            return '<span class="task-result-value"' . $titleAttr . '>'
                . $this->decorateResultValue($this->formatMultiEscaped($value, $type, 'auto'), $columnKey, $value, $mediaFileId)
                . '</span>';
        }

        if (!isset($metadataByKey[$columnKey])) {
            return $this->renderCell($columnKey, $row);
        }

        $meta = $metadataByKey[$columnKey];
        /** @var array{row_key?: string, display?: array{type?: string}, default_format?: string} $meta */
        $rowKey = Cast::toString($meta['row_key'] ?? '');
        $displayType = Cast::toString($meta['display']['type'] ?? 'text');

        if ($rowKey === '') {
            return $this->renderCell($columnKey, $row);
        }

        $value = $row[$rowKey] ?? null;

        if (PageResolvedFields::isKey($columnKey)) {
            // The text its resolver worked out after the page was read, with its tooltip, such as a
            // sentence for each field Tabularr does not send to Plex. See PageResolvedFields.
            $text = Cast::toString($value);
            $why = Cast::toString($row[$rowKey . PageResolvedFields::WHY] ?? '');

            return '<span' . ($why !== '' ? ' data-tooltip="' . ViewEscape::escape($why) . '"' : '') . '>'
                . $this->decorateResultValue(ViewEscape::escape($text), $columnKey, $text, $mediaFileId) . '</span>';
        }

        // --- Pseudo-column overrides: compute display value from raw row data ---

        if ($columnKey === 'file.folder_name') {
            $filePath = Cast::toString($row['file_path'] ?? '');
            $filename = Cast::toString($row['filename'] ?? '');
            if ($filePath !== '' && $filename !== '' && strlen($filePath) > strlen($filename)) {
                $basepath = rtrim(substr($filePath, 0, -strlen($filename) - 1), '/');
                $lastSlash = strrpos($basepath, '/');
                $value = $lastSlash !== false ? substr($basepath, $lastSlash + 1) : ltrim($basepath, '/');
            }
            if (Cast::toString($value ?? '') === '') {
                $value = '-';
            }
        }

        // Path columns render in the user's chosen form. This runs before the format
        // style below, because `path_sm` and `path_lg` mid-truncate the value and
        // translating afterwards would match a mount root against a string with an
        // ellipsis in the middle. The row's own `data-file-path` is untouched, so every JS
        // lookup and file action still addresses the server path. A style reads the server path,
        // which is what a filter with its rule compares, so a rule that names a server folder
        // marks the cells the filter finds whichever form the cell shows.
        $storedText = null;
        if ($this->pathDisplay !== null && in_array($columnKey, self::PATH_COLUMNS, true)) {
            $pathValue = Cast::toString($value ?? '');
            if ($pathValue !== '' && $pathValue !== '-') {
                $storedText = $pathValue;
                $value = $this->pathDisplay->display($pathValue);
            }
        }
        // The next episode is stored with its day as `YYYY-MM-DD`, which it sorts and filters by,
        // and shows the day in the date format of Settings. A style reads the stored text, as a
        // filter does.
        if ($columnKey === 'title.next_episode' && $this->dateFormatter !== null && is_string($value) && $value !== '') {
            $storedText = $value;
            $value = NextEpisode::shown($value, $this->dateFormatter);
        }

        /** @var array{format?: string} $colConfigEntry */
        $colConfigEntry = $columnConfigByKey[$columnKey] ?? [];
        $style = Cast::toString($colConfigEntry['format'] ?? 'auto');
        if ($style === 'auto') {
            $style = Cast::toString($meta['default_format'] ?? 'auto');
        }

        if ($columnKey === 'title.title_tags') {
            $packed = trim(Cast::toString($value));
            $tagParts = $packed === '' ? [] : array_values(array_filter(
                array_map('trim', explode(chr(30), $packed)),
                static fn(string $part): bool => $part !== '',
            ));
            $tags = [];
            foreach ($tagParts as $tagPart) {
                [$tagKey, $label, $color, $icon] = array_pad(explode(chr(31), $tagPart, 4), 4, '');
                if ($tagKey !== '' && $label !== '') {
                    // The stored color travels as it is. TitleTagService accepts a
                    // palette token OR a hex and TitleTag::cssColor() resolves both,
                    // so a hex-only filter here dropped the PREFERRED form: every
                    // `style-*` tag reached this column with no color at all, and
                    // the one column that shows many chips at once was the one
                    // place they were all the same shade.
                    $tags[] = [
                        'key' => $tagKey,
                        'label' => $label,
                        'color' => $color,
                        'icon' => $icon,
                    ];
                }
            }

            $labels = array_column($tags, 'label');
            $keys = array_column($tags, 'key');
            $formatted = match ($style) {
                'count' => (string) count($tags),
                'first' => ViewEscape::escape($labels[0] ?? '-'),
                'pipe' => $labels === [] ? '-' : implode($this->renderedTrackDivider(), array_map(
                    ViewEscape::escape(...),
                    $labels,
                )),
                default => $this->renderTitleTagColumnChips($tags),
            };

            $deco = $styleEvaluator?->evaluate($columnKey, $keys, $mediaFileId);
            if ($deco !== null) {
                $iconHtml = $this->renderDecoIconWrap($deco->icon);
                $formatted = $this->wrapStyleDeco(
                    $formatted,
                    $deco->inlineStyleVars(),
                    $deco->dataAttrs(),
                    $iconHtml,
                );
            }

            return $formatted;
        }

        // --- Text transforms that run AFTER display formatting ------------
        // Language columns: uppercase the formatted text (before escaping).
        $isLanguageColumn = in_array($columnKey, ['video.language', 'video.language_normalized', 'audio.language', 'audio.language_normalized', 'text.language', 'text.language_normalized'], true);
        $applyUpper = static function (string $text) use ($isLanguageColumn): string {
            if (!$isLanguageColumn || $text === '-') {
                return $text;
            }
            return function_exists('mb_strtoupper') ? mb_strtoupper($text, 'UTF-8') : strtoupper($text);
        };

        // --- Build one or more formatted parts ---------------------------
        // Each part is processed through a pipeline:
        //   1. Evaluate style against the RAW value (before formatting)
        //   2. Format for display
        //   3. Apply text transforms (uppercase) to plain text
        //   4. Escape for HTML
        //   5. Wrap in .style-deco, applied last so the HTML markup never passes through
        //      a text transform or escaping.
        $hasColumnStyles = $styleEvaluator?->hasStyles($columnKey) ?? false;
        // A General-grain raw JSON cell is ONE document, however many ' | ' sequences the
        // text happens to contain (397 rows on the production library do). Splitting it would
        // draw track dividers through a single value and evaluate its style once per
        // fragment, so this column never takes the multi-track path.
        $keyParts = explode('.', $columnKey, 2);
        $isRawJsonCell = count($keyParts) === 2
            && MediaColumnReferenceCatalog::isTruncatedJsonPreviewColumn($keyParts[0], $keyParts[1]);
        $isMulti = !$isRawJsonCell && is_string($value) && str_contains($value, self::MULTI_GLUE);

        // Split every multi-track value, not just styled ones.  Formatting an
        // unsplit "a | b | c" and escaping it whole would emit the divider as
        // one flat text node, leaving nowhere to hang .mv-sep; per-part
        // formatting is what formatByDisplay does internally anyway, so the
        // rendered text is unchanged.
        // A part keeps its key from the split, which is its track position, so a style on
        // track 2 still finds the second track after an empty part is dropped.
        if ($isMulti) {
            $rawParts = array_map('trim', explode(self::MULTI_GLUE, $value));
            $partCount = count($rawParts);
            $rawParts = array_filter($rawParts, static fn(string $p): bool => $p !== '');
            // A value that was nothing but glue ("  |  ") filters down to zero
            // parts; formatByDisplay would have rendered that as the empty dash.
            if ($rawParts === []) {
                $rawParts = [''];
                $partCount = 1;
                $isMulti = false;
            }
        } else {
            /** @var string[] $rawParts */
            $rawParts = [Cast::toString($value)];
            $partCount = 1;
        }

        // A track cell's parts are judged on their own. Any other multi-value cell is one list,
        // and a media server's Library cell joins its list by a comma.
        $listValues = match (true) {
            $isMulti => isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$keyParts[0]]) ? [] : array_values($rawParts),
            ($keyParts[1] ?? '') === 'library_title' && is_string($value) && str_contains($value, ', ') => [$value, ...explode(', ', $value)],
            default => [],
        };
        // A list shows its first values and says how many more it holds, so a title with hundreds
        // of keywords does not write them all into every row of its series. The style still reads
        // every value of the list, as a filter does.
        $unlisted = 0;
        if ($listValues !== [] && count($rawParts) > self::LIST_CELL_VALUES) {
            $unlisted = count($rawParts) - self::LIST_CELL_VALUES;
            $rawParts = array_slice($rawParts, 0, self::LIST_CELL_VALUES, true);
        }
        // A stored code shows its name. The style reads the code.
        $suffix = in_array($keyParts[1] ?? '', self::PERCENT_FIELDS, true) ? '%' : '';
        $valueNames = MediaTableMetadata::filterFields()[$columnKey]['value_labels'] ?? null;
        $formattedParts = [];
        $filenameIconOnlyHtml = '';
        // A cell of one value is styled by the stored value, so a missing value stays missing and
        // a number stays a number, as the filter compares them.
        $storedValue = !$isMulti && (is_int($value) || is_float($value) || $value === null);
        $unshownParts = $hasColumnStyles ? self::unshownParts($row[MediaColumnReferenceCatalog::unshownFormKey($rowKey)] ?? null, $isMulti) : [];
        foreach ($rawParts as $partIndex => $rawPart) {
            // 1. Evaluate style against the RAW part (before any formatting), and against the
            //    form of the track the cell does not show.
            $unshown = $unshownParts[$partIndex] ?? '';
            $styledValue = match (true) {
                $storedText !== null && !$isMulti => $storedText,
                $storedValue => $value,
                default => $rawPart,
            };
            $partDeco = ($hasColumnStyles && $styleEvaluator !== null)
                ? $styleEvaluator->evaluate($columnKey, $styledValue, $mediaFileId, $partIndex, $partCount, $listValues, $unshown === '' || $unshown === $rawPart ? [] : [$unshown])
                : null;

            // 2. Format for display.
            $shownPart = is_array($valueNames) ? FieldValueNames::name($valueNames, $rawPart) : $rawPart;
            $displayText = $this->formatByDisplay($shownPart, $displayType, $style);
            if ($suffix !== '' && $displayText !== '-') {
                $displayText .= $suffix;
            }

            // 3. Apply text transforms (uppercase) to plain text.
            $displayText = $applyUpper($displayText);

            // 4. Escape, marking the search's matches in the filename.
            $displayText = $columnKey === 'file.filename'
                ? $this->filenameHtml($displayText)
                : ViewEscape::escape($displayText);

            // 5. Wrap in style decoration, applied last.
            if ($partDeco !== null) {
                $partVars = $partDeco->inlineStyleVars();
                $partAttrs = $partDeco->dataAttrs();
                $partIcon = $partDeco->icon !== ''
                    ? $this->renderDecoIconWrap($partDeco->icon, $this->resolveLangTitle($rawPart))
                    : '';
                $iconOnly = $partDeco->iconOnly && $partIcon !== '';
                if ($partDeco->shape !== null && !$iconOnly) {
                    $displayText = StyleShapeHtml::render($partDeco->shape, $displayText, $partDeco->textColorVar());
                }
                if ($partDeco->shape === null || $iconOnly || $partDeco->hasFrame()) {
                    $displayText = $this->wrapStyleDeco($displayText, $partVars, $partAttrs, $partIcon, $partDeco->iconOnly);
                }
                if ($columnKey === 'file.filename' && $partDeco->iconOnly && $partIcon !== '') {
                    $filenameIconOnlyHtml = $displayText;
                    $displayText = '';
                }
            }

            $formattedParts[] = $displayText;
        }

        $formatted = implode($this->renderedTrackDivider(), $formattedParts);
        if ($unlisted > 0) {
            $formatted .= $this->renderedTrackDivider() . '<span class="mv-more">and ' . CountFormatter::format($unlisted) . ' more</span>';
        }

        if ($columnKey === 'file.filename') {
            if ($filenameIconOnlyHtml !== '') {
                return $filenameIconOnlyHtml
                    . ' <span class="filename-cell-text"></span>';
            }
            $display = $formatted !== '-' ? $formatted : $this->filenameHtml(Cast::toString($row['filename'] ?? '-'));
            $ext = strtolower(trim(Cast::toString($row['file_extension'] ?? '')));
            // If the style decoration includes an icon, pull it out into the grid's
            // icon column so it replaces the default file-type icon and the text
            // column can truncate naturally with text-overflow: ellipsis.
            //
            // A decoration whose icon the catalog has not delivered emits no wrap, so this
            // is false and the row keeps its own file-type icon. Applying a style is then
            // never worse than not applying one, which a 14 px gap where the chosen icon
            // belongs was.
            $hasDecoIcon = str_contains($display, 'style-deco-icon-wrap');
            if ($hasDecoIcon) {
                // Carry the style vars from .style-deco onto the extracted icon wrap
                // so color custom properties survive the move.
                $decoStyle = '';
                if (preg_match('{<span class="style-deco" style="([^"]*)"}s', $display, $sm)) {
                    $decoStyle = $sm[1];
                }
                $iconHtml = '';
                if (preg_match('{<span class="style-deco-icon-wrap">(.+?)</span>\s*<span class="style-deco-text">}s', $display, $m)) {
                    $iconHtml = '<span class="style-deco-icon-wrap" style="' . $decoStyle . '">' . $m[1] . '</span>';
                    $display = str_replace($m[0], '<span class="style-deco-text">', $display);
                }
            } else {
                $iconHtml = $this->renderFileIconHtml($ext);
            }
            return $iconHtml
                . ' <span class="filename-cell-text">' . $display . '</span>';
        }

        if ($columnKey === 'file.file_extension') {
            // $formatted has already been through the pipeline above, so it is escaped and
            // may carry the .style-deco wrapper. Escaping it a second time here rendered the
            // whole decoration as visible text in every row of a styled extension column.
            if ($formatted !== '' && $formatted !== '-') {
                return $formatted;
            }
            // The column's own value is empty, so the row's stored extension is the last
            // source of text. It never reached the pipeline, so it is escaped once here.
            $rawExt = Cast::toString($row['file_extension'] ?? '');
            return $rawExt !== '' ? ViewEscape::escape($rawExt) : '-';
        }

        // A style-decorated value already contains HTML markup, so it is not escaped
        // again.
        // With the unified pipeline above, every part is escaped before the wrapper
        // is applied, so we can return $formatted directly regardless of decoration.
        return $formatted;
    }

    /**
     * @param list<array{key: string, label: string, color: string, icon: string}> $tags
     */
    private function renderTitleTagColumnChips(array $tags): string
    {
        if ($tags === []) {
            return '-';
        }

        $visible = array_slice($tags, 0, SettingsRegistry::TITLE_TAG_CHIP_DISPLAY_LIMIT);
        $parts = [];
        foreach ($visible as $tag) {
            // A chip is a link wherever it appears. The same chip in the detail
            // panel already opened the filtered browser view; here it was an inert
            // span, so the same thing behaved two ways on one screen. The row-click
            // guard ignores anchors, so this does not fight the detail panel.
            $parts[] = TitleTagChip::render($tag, href: TitleTag::filterUrl($tag['key']));
        }

        // The overflow marker stays a span: it stands for several tags at once, so
        // there is no one view it could open.
        $overflow = count($tags) - count($visible);
        if ($overflow > 0) {
            $parts[] = TitleTagChip::plain('+' . $overflow, extraClass: 'title-tag-overflow');
        }

        return '<span class="title-tag-column-chips">' . implode('', $parts) . '</span>';
    }
}
