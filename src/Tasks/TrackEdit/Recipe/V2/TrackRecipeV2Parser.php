<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;

/**
 * Parses and validates a stored version 2 track recipe.
 *
 * It refuses an unknown key, a mode the track type does not offer, a language that does not
 * normalize and a template with an unknown token. {@see TrackRecipeRefusal} names the control
 * a refusal belongs to. A missing setting reads as Leave as Is. A field the chosen mode does
 * not read is validated and then dropped, so the parsed recipe equals its stored shape.
 */
final class TrackRecipeV2Parser
{
    private const int MAX_LANGUAGES = 100;
    private const int MAX_FORMATS = 50;
    private const int MAX_FORMAT_LENGTH = 64;
    private const int MAX_TEMPLATE_LENGTH = 1024;

    public function __construct(
        private readonly TrackLanguageNormalizer $languages,
        private readonly TrackCustomRuleParser $customRules,
    ) {}

    /**
     * @param array<string, mixed> $raw
     * @return Result<TrackRecipeV2>
     */
    public function parse(array $raw): Result
    {
        $object = $this->object($raw, 'track_recipe', ['version', 'audio', 'text', 'video', 'custom_rules']);
        if ($object->isFailure()) {
            return $object;
        }
        if (($raw['version'] ?? null) !== TrackRecipeV2::VERSION) {
            return $this->fail('track_recipe.version must be ' . TrackRecipeV2::VERSION . '.', NameMark::fromStars('was made for another version of Tabularr. Import it again, or make it again in the *Tracks Preset Builder*.'));
        }
        $audio = $this->parseType($raw['audio'] ?? [], StreamKind::Audio);
        if ($audio->isFailure()) {
            return $audio;
        }
        $text = $this->parseType($raw['text'] ?? [], StreamKind::Text);
        if ($text->isFailure()) {
            return $text;
        }
        $video = $this->parseType($raw['video'] ?? [], StreamKind::Video);
        if ($video->isFailure()) {
            return $video;
        }
        $customRules = $this->customRules->parse($raw['custom_rules'] ?? []);
        if ($customRules->isFailure()) {
            return $customRules;
        }

        return Result::successWithObject(
            TrackRecipeV2Factory::recipe($video->getValue(), $audio->getValue(), $text->getValue(), $customRules->getValue()),
            'Recipe parsed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return Result<TrackRecipeV2>
     */
    public function parseJson(string $json): Result
    {
        $raw = Json::decodeValue($json, $jsonError, true, 32);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure('The recipe is not valid JSON: ' . $jsonError, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return Result::invalidJsonFailure('The recipe JSON must hold an object.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var array<string, mixed> $raw */
        return $this->parse($raw);
    }

    /**
     * @return Result<TrackTypeSettings>
     */
    private function parseType(mixed $raw, StreamKind $kind): Result
    {
        $path = $kind->value;
        $keys = match ($kind) {
            StreamKind::Video => ['default', 'missing_language', 'names'],
            StreamKind::Audio => ['keep', 'order', 'default', 'missing_language', 'names'],
            StreamKind::Text => ['keep', 'order', 'default', 'forced', 'sdh', 'missing_language', 'names'],
        };
        $object = $this->object($raw, $path, $keys);
        if ($object->isFailure()) {
            return $object;
        }
        $type = $object->getValue();
        $keep = $kind === StreamKind::Video
            ? Result::successWithObject(new KeepSetting())
            : $this->parseKeep($type['keep'] ?? [], $kind, "$path.keep");
        if ($keep->isFailure()) {
            return $keep;
        }
        $order = $kind === StreamKind::Video
            ? Result::successWithObject(new OrderSetting())
            : $this->parseOrder($type['order'] ?? [], $kind, "$path.order");
        if ($order->isFailure()) {
            return $order;
        }
        $default = $this->parseDefault($type['default'] ?? [], $kind, "$path.default");
        if ($default->isFailure()) {
            return $default;
        }
        $forced = $this->parseFlagMode($type['forced'] ?? [], $kind, "$path.forced");
        if ($forced->isFailure()) {
            return $forced;
        }
        $sdh = $this->parseFlagMode($type['sdh'] ?? [], $kind, "$path.sdh");
        if ($sdh->isFailure()) {
            return $sdh;
        }
        $missing = $this->parseMissingLanguage($type['missing_language'] ?? [], $kind, "$path.missing_language");
        if ($missing->isFailure()) {
            return $missing;
        }
        $names = $this->parseNames($type['names'] ?? [], $kind, "$path.names");
        if ($names->isFailure()) {
            return $names;
        }

        return Result::successWithObject(TrackRecipeV2Factory::typeSettings(
            $kind,
            $keep->getValue(),
            $order->getValue(),
            $default->getValue(),
            $missing->getValue(),
            $names->getValue(),
            $forced->getValue()['mode'],
            $sdh->getValue()['mode'],
        ));
    }

    /**
     * @return Result<KeepSetting>
     */
    private function parseKeep(mixed $raw, StreamKind $kind, string $path): Result
    {
        $flagKeys = $kind === StreamKind::Audio ? ['remove_commentary'] : ['keep_forced', 'remove_sdh'];
        $object = $this->object($raw, $path, ['mode', 'languages', ...$flagKeys, 'remove_no_language', 'one_per_language', 'if_none_match']);
        if ($object->isFailure()) {
            return $object;
        }
        $keep = $object->getValue();
        $mode = $this->mode(KeepMode::class, $keep['mode'] ?? 'leave', KeepMode::offeredFor($kind), "$path.mode");
        if ($mode->isFailure()) {
            return $mode;
        }
        $languages = $this->languageList($keep['languages'] ?? [], "$path.languages");
        if ($languages->isFailure()) {
            return $languages;
        }
        $flags = [];
        foreach ([...$flagKeys, 'remove_no_language', 'one_per_language'] as $key) {
            $value = $keep[$key] ?? false;
            if (!is_bool($value)) {
                return $this->fail("$path.$key must be true or false.");
            }
            $flags[$key] = $value;
        }
        $ifNoneMatch = $this->mode(IfNoneMatch::class, $keep['if_none_match'] ?? 'keep_all', IfNoneMatch::offeredFor($kind), "$path.if_none_match");
        if ($ifNoneMatch->isFailure()) {
            return $ifNoneMatch;
        }
        if ($mode->getValue() === KeepMode::Leave) {
            return Result::successWithObject(new KeepSetting());
        }
        if ($mode->getValue() === KeepMode::None) {
            return Result::successWithObject(new KeepSetting(KeepMode::None));
        }

        return Result::successWithObject(new KeepSetting(
            mode: $mode->getValue(),
            languages: $languages->getValue(),
            removeCommentary: $flags['remove_commentary'] ?? false,
            removeSdh: $flags['remove_sdh'] ?? false,
            keepForced: $flags['keep_forced'] ?? false,
            removeNoLanguage: $flags['remove_no_language'] ?? false,
            onePerLanguage: $flags['one_per_language'] ?? false,
            ifNoneMatch: $ifNoneMatch->getValue(),
        ));
    }

    /**
     * @return Result<OrderSetting>
     */
    private function parseOrder(mixed $raw, StreamKind $kind, string $path): Result
    {
        $object = $this->object($raw, $path, ['mode', 'rules']);
        if ($object->isFailure()) {
            return $object;
        }
        $order = $object->getValue();
        $mode = $this->mode(OrderMode::class, $order['mode'] ?? 'leave', OrderMode::offeredFor($kind), "$path.mode");
        if ($mode->isFailure()) {
            return $mode;
        }
        $rawRules = $order['rules'] ?? [];
        if (!is_array($rawRules) || !array_is_list($rawRules)) {
            return $this->fail("$path.rules must be a list.");
        }
        $rules = [];
        $seen = [];
        foreach ($rawRules as $index => $rawRule) {
            $rule = $this->parseSortRule($rawRule, $kind, "$path.rules[$index]");
            if ($rule->isFailure()) {
                return $rule;
            }
            $by = $rule->getValue()->by;
            if (isset($seen[$by->value])) {
                return $this->fail("$path.rules[$index].by repeats the criterion {$by->value} of an earlier rule.", 'sorts by what an earlier rule sorts by. Remove it, or choose something else.');
            }
            $seen[$by->value] = true;
            $rules[] = $rule->getValue();
        }
        if ($mode->getValue() === OrderMode::Leave) {
            return Result::successWithObject(new OrderSetting());
        }

        return Result::successWithObject(new OrderSetting($mode->getValue(), $rules));
    }

    /**
     * @return Result<SortRule>
     */
    private function parseSortRule(mixed $raw, StreamKind $kind, string $path): Result
    {
        $object = $this->object($raw, $path, ['by', 'values', 'direction']);
        if ($object->isFailure()) {
            return $object;
        }
        $rule = $object->getValue();
        $by = $this->mode(SortCriterion::class, $rule['by'] ?? null, SortCriterion::offeredFor($kind), "$path.by");
        if ($by->isFailure()) {
            return $by;
        }
        $criterion = $by->getValue();
        if ($criterion->ranksByValues()) {
            if (array_key_exists('direction', $rule)) {
                return $this->fail("$path.direction must be absent, because a {$criterion->value} rule ranks by its values.");
            }
            $values = $criterion === SortCriterion::Language
                ? $this->languageList($rule['values'] ?? [], "$path.values", true)
                : $this->formatList($rule['values'] ?? [], "$path.values");
            if ($values->isFailure()) {
                return $values;
            }
            return Result::successWithObject(new SortRule($criterion, $values->getValue()));
        }
        if (array_key_exists('values', $rule)) {
            return $this->fail("$path.values must be absent, because a {$criterion->value} rule sorts in a direction.");
        }
        $direction = $this->mode(SortDirection::class, $rule['direction'] ?? null, $criterion->directions(), "$path.direction");
        if ($direction->isFailure()) {
            return $direction;
        }

        return Result::successWithObject(new SortRule($criterion, [], $direction->getValue()));
    }

    /**
     * @return Result<DefaultSetting>
     */
    private function parseDefault(mixed $raw, StreamKind $kind, string $path): Result
    {
        $object = $this->object($raw, $path, ['mode', 'language', 'position']);
        if ($object->isFailure()) {
            return $object;
        }
        $mode = $this->mode(DefaultMode::class, $object->getValue()['mode'] ?? 'leave', DefaultMode::offeredFor($kind), "$path.mode");
        if ($mode->isFailure()) {
            return $mode;
        }
        $language = $this->modeLanguage($object->getValue()['language'] ?? null, $mode->getValue() === DefaultMode::Language, "$path.language");
        if ($language->isFailure()) {
            return $language;
        }
        $isPosition = $mode->getValue() === DefaultMode::Position;
        $position = $object->getValue()['position'] ?? null;
        if ($position === null && $isPosition) {
            return $this->fail("$path.position is required for the position mode.", 'needs a track number. Type one from 1 to ' . DefaultSetting::MAX_POSITION . '.');
        }
        if ($position !== null && (!is_int($position) || $position < 1 || $position > DefaultSetting::MAX_POSITION)) {
            return $this->fail("$path.position must be a whole number from 1 to " . DefaultSetting::MAX_POSITION . '.', 'needs a track number. Type one from 1 to ' . DefaultSetting::MAX_POSITION . '.');
        }

        return Result::successWithObject(new DefaultSetting($mode->getValue(), $language->getValue()['language'], $isPosition ? $position : null));
    }

    /**
     * @return Result<MissingLanguageSetting>
     */
    private function parseMissingLanguage(mixed $raw, StreamKind $kind, string $path): Result
    {
        $object = $this->object($raw, $path, ['mode', 'language']);
        if ($object->isFailure()) {
            return $object;
        }
        $mode = $this->mode(MissingLanguageMode::class, $object->getValue()['mode'] ?? 'leave', MissingLanguageMode::offeredFor($kind), "$path.mode");
        if ($mode->isFailure()) {
            return $mode;
        }
        $language = $this->modeLanguage($object->getValue()['language'] ?? null, $mode->getValue() === MissingLanguageMode::Language, "$path.language");
        if ($language->isFailure()) {
            return $language;
        }

        return Result::successWithObject(new MissingLanguageSetting($mode->getValue(), $language->getValue()['language']));
    }

    /**
     * @return Result<NamesSetting>
     */
    private function parseNames(mixed $raw, StreamKind $kind, string $path): Result
    {
        $allowed = NamesRole::offeredFor($kind) === [] ? ['mode', 'template'] : ['mode', 'template', 'exceptions'];
        $object = $this->object($raw, $path, $allowed);
        if ($object->isFailure()) {
            return $object;
        }
        $mode = $this->mode(NamesMode::class, $object->getValue()['mode'] ?? 'leave', NamesMode::offeredFor($kind), "$path.mode");
        if ($mode->isFailure()) {
            return $mode;
        }
        $template = $object->getValue()['template'] ?? null;
        $isTemplate = $mode->getValue() === NamesMode::Template;
        if ($template === null && $isTemplate) {
            return $this->fail("$path.template is required for the template mode.", 'has no template. Type one, or choose another mode.');
        }
        $checked = $template === null ? Result::successWithString('') : $this->template($template, $isTemplate, "$path.template");
        if ($checked->isFailure()) {
            return $checked;
        }
        $exceptions = $this->namesExceptions($object->getValue()['exceptions'] ?? [], $kind, "$path.exceptions");
        if ($exceptions->isFailure()) {
            return $exceptions;
        }
        if (!$isTemplate) {
            return Result::successWithObject(new NamesSetting($mode->getValue()));
        }

        return Result::successWithObject(new NamesSetting($mode->getValue(), $checked->getValue(), $exceptions->getValue()));
    }

    /**
     * The exceptions of Track Names. Each names a role the track type offers, once, and a
     * template that is not blank.
     *
     * @return Result<list<NamesException>>
     */
    private function namesExceptions(mixed $raw, StreamKind $kind, string $path): Result
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return $this->fail("$path must be a list.");
        }
        $exceptions = [];
        $used = [];
        foreach ($raw as $index => $rawException) {
            $itemPath = "{$path}[$index]";
            $object = $this->object($rawException, $itemPath, ['role', 'template']);
            if ($object->isFailure()) {
                return $object;
            }
            $role = $this->mode(NamesRole::class, $object->getValue()['role'] ?? null, NamesRole::offeredFor($kind), "$itemPath.role");
            if ($role->isFailure()) {
                return $role;
            }
            $roleValue = $role->getValue();
            if (in_array($roleValue, $used, true)) {
                return $this->fail("$itemPath.role repeats the role {$roleValue->value}.", 'is for the same tracks as an earlier one. Remove it, or choose other tracks.');
            }
            $used[] = $roleValue;
            $template = $this->template($object->getValue()['template'] ?? null, true, "$itemPath.template");
            if ($template->isFailure()) {
                return $template;
            }
            $exceptions[] = new NamesException($roleValue, $template->getValue());
        }

        /** @var Result<list<NamesException>> $result */
        $result = Result::successWithArray($exceptions);
        return $result;
    }

    /**
     * A title template: text within the length cap whose tokens all exist. A template the
     * mode reads may not be blank.
     *
     * @return Result<string>
     */
    private function template(mixed $template, bool $required, string $path): Result
    {
        if (!is_string($template) || strlen($template) > self::MAX_TEMPLATE_LENGTH) {
            return $this->fail("$path must be text of at most " . self::MAX_TEMPLATE_LENGTH . ' bytes.', 'has a template that is too long. Shorten it.');
        }
        if ($required && trim($template) === '') {
            return $this->fail("$path is empty.", 'has no template. Type one, or ' . (str_contains($path, 'exceptions') ? 'remove the exception.' : 'choose another mode.'));
        }
        $known = TrackTitleTokens::ids();
        foreach (TrackTitleTemplate::tokenIds($template) as $token) {
            if (!in_array($token, $known, true)) {
                return $this->fail("$path uses the unknown title token {{$token}}.", "uses {{$token}} in its template, which is no title token. Remove it, or add one of the tokens under the template.");
            }
        }

        return Result::successWithString($template);
    }

    /**
     * The mode of Forced Flag or SDH Flag, which only subtitles offer.
     *
     * @return Result<array{mode: FlagMode}>
     */
    private function parseFlagMode(mixed $raw, StreamKind $kind, string $path): Result
    {
        if ($kind !== StreamKind::Text) {
            return Result::successWithArray(['mode' => FlagMode::Leave]);
        }
        $object = $this->object($raw, $path, ['mode']);
        if ($object->isFailure()) {
            return $object;
        }
        $mode = $this->mode(FlagMode::class, $object->getValue()['mode'] ?? 'leave', FlagMode::offeredFor($kind), "$path.mode");
        if ($mode->isFailure()) {
            return $mode;
        }

        return Result::successWithArray(['mode' => $mode->getValue()]);
    }

    /**
     * The language a mode such as A Language reads. It is required in that mode, validated
     * when given in another, and kept only in that mode.
     *
     * @return Result<array{language: ?string}>
     */
    private function modeLanguage(mixed $raw, bool $required, string $path): Result
    {
        if ($raw === null && $required) {
            return $this->fail("$path is required for the language mode.", 'needs a language. Choose one, or choose another mode.');
        }
        if ($raw === null) {
            return Result::successWithArray(['language' => null]);
        }
        $language = $this->language($raw, $path, false);
        if ($language->isFailure()) {
            return $language;
        }

        return Result::successWithArray(['language' => $required ? $language->getValue()['code'] : null]);
    }

    /**
     * A list of unique languages, each a lowercase ISO 639-1 code or the original language.
     * An Order list may also hold `und`, which ranks the tracks with no language.
     *
     * @return Result<list<string>>
     */
    private function languageList(mixed $raw, string $path, bool $allowNoLanguage = false): Result
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_LANGUAGES) {
            return $this->fail("$path must be a list of at most " . self::MAX_LANGUAGES . ' languages.', 'holds more than ' . self::MAX_LANGUAGES . ' languages, or a list this version cannot read. Choose the languages again.');
        }
        $codes = [];
        foreach ($raw as $index => $item) {
            $language = $allowNoLanguage && is_string($item) && strtolower(trim($item)) === TrackRecipeV2::NO_LANGUAGE
                ? Result::successWithArray(['code' => TrackRecipeV2::NO_LANGUAGE])
                : $this->language($item, "{$path}[$index]", true);
            if ($language->isFailure()) {
                return $language;
            }
            $code = $language->getValue()['code'];
            if (in_array($code, $codes, true)) {
                return $this->fail("{$path}[$index] repeats the language $code.", "lists the language $code twice. Remove one of them.");
            }
            $codes[] = $code;
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray($codes);
        return $result;
    }

    /**
     * @return Result<array{code: string}>
     */
    private function language(mixed $raw, string $path, bool $allowOriginal): Result
    {
        if (!is_string($raw)) {
            return $this->fail("$path must be a language code or name.", 'holds a language this version cannot read. Choose it again.');
        }
        if ($allowOriginal && $raw === TrackRecipeV2::ORIGINAL_LANGUAGE) {
            return Result::successWithArray(['code' => $raw]);
        }
        $code = $this->languages->normalize($raw);
        if ($code === null) {
            return $this->fail("$path is $raw, which is not a known language code or name.", match (true) {
                trim($raw) === '' => 'needs a language. Choose one, or choose another mode.',
                strlen($raw) > self::MAX_FORMAT_LENGTH => 'holds a text that is no language. Remove it, or choose another.',
                default => "holds $raw, which is no language Tabularr knows. Remove it, or choose another.",
            });
        }

        return Result::successWithArray(['code' => $code]);
    }

    /**
     * A list of unique format names, such as AAC or E-AC-3, compared without case.
     *
     * @return Result<list<string>>
     */
    private function formatList(mixed $raw, string $path): Result
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_FORMATS) {
            return $this->fail("$path must be a list of at most " . self::MAX_FORMATS . ' formats.', 'holds more than ' . self::MAX_FORMATS . ' formats, or a list this version cannot read. Choose the formats again.');
        }
        $formats = [];
        $seen = [];
        foreach ($raw as $index => $item) {
            $format = is_string($item) ? trim($item) : '';
            if ($format === '' || strlen($format) > self::MAX_FORMAT_LENGTH) {
                return $this->fail("{$path}[$index] must be a format name of 1 to " . self::MAX_FORMAT_LENGTH . ' bytes.', 'lists a format with no name, or one that is too long. Remove it.');
            }
            if (isset($seen[strtolower($format)])) {
                return $this->fail("{$path}[$index] repeats the format $format.", "lists the format $format twice. Remove one of them.");
            }
            $seen[strtolower($format)] = true;
            $formats[] = $format;
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray($formats);
        return $result;
    }

    /**
     * The enum case a string names, refused when the track type does not offer it.
     *
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @param list<T> $offered
     * @return Result<T>
     */
    private function mode(string $enum, mixed $raw, array $offered, string $path): Result
    {
        $case = is_string($raw) ? $enum::tryFrom($raw) : null;
        if ($case === null || !in_array($case, $offered, true)) {
            $names = array_map(static fn(\BackedEnum $item): string => (string) $item->value, $offered);
            return $this->fail("$path must be one of " . implode(', ', $names) . '.', 'is set to something this version does not offer. Choose it again.');
        }

        return Result::successWithObject($case);
    }

    /**
     * An object with string keys, all of them in `$allowed`. An empty list reads as an empty
     * object, because JSON stores an empty PHP array as `[]`.
     *
     * @param list<string> $allowed
     * @return Result<array<string, mixed>>
     */
    private function object(mixed $raw, string $path, array $allowed): Result
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return $this->fail("$path must be an object.");
        }
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return $this->fail("$path.$key is not a known key.", NameMark::fromStars('holds a setting this version does not know. Set it again in the *Tracks Preset Builder*.'));
            }
        }
        /** @var array<string, mixed> $raw */
        return Result::successWithArray($raw);
    }

    /**
     * @param string $technical starts with the path of the value
     * @return Result<never>
     */
    private function fail(string $technical, string $say = ''): Result
    {
        return TrackRecipeRefusal::of($technical, $say, self::class);
    }
}
