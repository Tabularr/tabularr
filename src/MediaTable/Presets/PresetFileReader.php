<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Database\Migration\PresetShapes;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\Json;
use App\Library\References\ReferenceDirectory;

/**
 * Reads a preset file, whoever wrote it, for a builder's Import, a settings file, and the preset
 * website.
 *
 * A file of an earlier shape is converted, {@see LibraryRuleReferences} matches the libraries it
 * names, {@see ImportedPresetCheck} takes what this version can use, and every caller gets the same
 * words for the rest. A refusal of a file that a later version
 * made starts by saying so.
 */
final readonly class PresetFileReader
{
    /** The kinds of preset a file can hold. */
    public const array KINDS = ['column', 'filter', 'style'];

    /**
     * @param ReferenceDirectory|null $references what a file's library names are matched to, or
     *        null on the preset website, which has no libraries and keeps the names
     */
    public function __construct(private PresetShapes $shapes, private ?ReferenceDirectory $references) {}

    /**
     * @param string|null $kind The kind the file has to hold, or null for any of {@see KINDS}.
     * @return Result<ImportedPreset>
     */
    public function read(string $json, ?string $kind = null): Result
    {
        $tooLarge = ImportLimit::refusal(ImportLimit::bytesOf($json), 'preset');
        if ($tooLarge !== null) {
            return self::failure($tooLarge);
        }
        $file = RequestJson::decodeValue(trim(Json::withoutBom($json)), $jsonError);
        if ($jsonError !== null) {
            return self::failure('The preset could not be read. Its text is not valid JSON.');
        }
        if (!is_array($file)) {
            return self::failure(self::notAPreset($kind));
        }
        $maker = PresetMaker::fromFile($file[PresetMaker::KEY] ?? null);
        $read = $this->readFile($file, $kind, $maker);

        return $read->isFailure() && $maker !== null && $maker->isLater() ? self::failure($maker->sentence() . ' ' . ReaderMessage::of($read)) : $read;
    }

    /**
     * @param array<array-key, mixed> $file
     * @return Result<ImportedPreset>
     */
    private function readFile(array $file, ?string $wanted, ?PresetMaker $maker): Result
    {
        $kind = Cast::toString($file['preset_type'] ?? '');
        if (!in_array($kind, self::KINDS, true) || ($wanted !== null && $wanted !== $kind)) {
            return self::failure(self::notAPreset($wanted));
        }
        $converted = $this->presentConfig($kind, $file['config'] ?? null, $file['version'] ?? PresetShapes::FIRST);
        if ($converted->isFailure()) {
            return $converted;
        }
        $config = $converted->getValue();
        $isOfKind = match ($kind) {
            'column' => array_is_list($config),
            'filter' => is_array($config[UiPreset::FILTER_RULES_KEY] ?? null),
            default  => is_array($config['styles'] ?? null),
        };
        if (!$isOfKind) {
            return self::failure(self::notAPreset($kind));
        }
        $index = $this->references?->index();
        if ($index?->isFailure() === true) {
            return self::failure('The libraries here could not be read.');
        }
        ['config' => $config, 'notes' => $leftOut, 'problem' => $problem] = LibraryRuleReferences::readConfig($kind, $config, $index?->getValue());
        if ($problem !== null) {
            return self::failure($problem);
        }
        $checked = ImportedPresetCheck::check($kind, Cast::toString($file['name'] ?? ''), $config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['name' => $name, 'config' => $kept, 'notes' => $notes] = $checked->getValue();

        return Result::successWithObject(new ImportedPreset($kind, $name, $kept, [...PresetNote::sentences($leftOut), ...$notes], $maker, PresetSource::claimed($file[PresetSource::KEY] ?? null)?->withWords($file), self::description($file['description'] ?? null)), 'Read a ' . $kind . ' preset file.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The description a file gives its preset, without characters that do not show and no longer than
     * a preset's, because a description past the limit is no reason to refuse the preset it describes.
     */
    private static function description(mixed $given): string
    {
        return is_string($given) ? PresetLimits::fitDescription($given) : '';
    }

    /**
     * A config in the present shape. A version this app does not know fails.
     *
     * @param mixed $version The version the config's file gives beside it.
     * @return Result<array<array-key, mixed>>
     */
    public function presentConfig(string $kind, mixed $config, mixed $version): Result
    {
        if (!is_array($config)) {
            return self::failure(self::notAPreset($kind));
        }
        if (!is_int($version) || $version < PresetShapes::FIRST) {
            return self::failure(PresetNote::notAVersion($version, 'a ' . $kind . ' preset'));
        }
        $known = $this->shapes->version($kind);
        if ($version > $known) {
            return self::failure('The preset is in format ' . $version . ', and this version reads up to format ' . $known . '.');
        }

        return Result::successWithArray($this->shapes->converted($kind, $config, $version), 'Read a ' . $kind . ' preset.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private static function notAPreset(?string $kind): string
    {
        return 'This file is not a ' . (in_array($kind, self::KINDS, true) ? $kind : 'Media Table') . ' preset.';
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
