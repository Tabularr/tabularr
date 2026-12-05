<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\TagSets;

use App\Core\Models\Result;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\Library\TitleTags\TagSets\TagSetGroup;
use App\Library\TitleTags\TagSets\TagSetRule;
use App\Library\TitleTags\TagSets\TagSetTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A tag set is read whole or refused, and a set that carries a connection, a link, a send, a
 * safety policy, a switch that is on, or anything naming a library is refused by name.
 */
final class TagSetFileReaderTest extends TestCase
{
    /**
     * @param list<array<string, mixed>>|null $rules the rules in place of the fixture's own
     * @return array<string, mixed>
     */
    private static function file(?array $rules = null): array
    {
        return [
            'version'     => 1,
            'made_with'   => '0.1.0',
            'preset_type' => 'tag_set',
            'name'        => 'Video Quality',
            'config'      => [
                'groups' => [['key' => 'video', 'name' => 'Video', 'color' => 'style-blue', 'icon' => 'fa-film']],
                'tags'   => [
                    ['key' => 'dv', 'label' => 'Dolby Vision', 'description' => '', 'color' => 'style-violet', 'icon' => 'fa-sun', 'group' => 'video', 'follow_group_color' => false, 'follow_group_icon' => false, 'media_panel' => true],
                    ['key' => 'remux', 'label' => 'Remux', 'description' => 'A disc copied whole.', 'color' => '', 'icon' => '', 'group' => '', 'follow_group_color' => false, 'follow_group_icon' => false, 'media_panel' => false],
                ],
                'rules'  => $rules ?? self::rules(),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function rules(): array
    {
        return [
            ['name' => 'Dolby Vision', 'description' => 'Tags a title with a Dolby Vision file.', 'tags' => ['dv'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'file_extensions' => '@video, iso', 'conditions' => [
                ['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['Dolby Vision']],
            ]],
            ['name' => 'Remux', 'description' => '', 'tags' => ['remux'], 'assignment_mode' => 'add_only', 'file_match_mode' => 'any_file', 'file_extensions' => '', 'conditions' => [
                ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Remux']],
            ]],
        ];
    }

    /**
     * @param array<array-key, mixed>|string $file
     * @return Result<TagSet>
     */
    private static function read(array|string $file): Result
    {
        return (new TagSetFileReader())->read(is_string($file) ? $file : (string) json_encode($file, JSON_PRESERVE_ZERO_FRACTION));
    }

    /** The set read whole. */
    private static function readSet(): TagSet
    {
        $read = self::read(self::file());
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /**
     * The file with each value set at its dotted place, where `+` adds to a list.
     *
     * @param array<string, mixed> $changes
     * @return array<array-key, mixed>
     */
    private static function changed(array $changes): array
    {
        $file = self::file();
        foreach ($changes as $path => $value) {
            $file = self::with($file, explode('.', $path), $value);
        }

        return $file;
    }

    /**
     * @param array<array-key, mixed> $part
     * @param list<string> $path
     * @return array<array-key, mixed>
     */
    private static function with(array $part, array $path, mixed $value): array
    {
        $key = array_shift($path);
        if ($key === null) {
            return $part;
        }
        $index = ctype_digit($key) ? (int) $key : $key;
        if ($path === []) {
            if ($key === '+') {
                $part[] = $value;
            } else {
                $part[$index] = $value;
            }

            return $part;
        }
        $inner = $part[$index] ?? [];
        $part[$index] = self::with(is_array($inner) ? $inner : [], $path, $value);

        return $part;
    }

    public function testASetIsReadWithItsGroupsTagsAndRules(): void
    {
        $set = self::readSet();

        self::assertSame('Video Quality', $set->name);
        self::assertSame(['Video'], array_map(static fn(TagSetGroup $group): string => $group->name, $set->groups));
        self::assertSame(['Dolby Vision', 'Remux'], array_map(static fn(TagSetTag $tag): string => $tag->label, $set->tags));
        self::assertSame('video', $set->tags[0]->group);
        self::assertNull($set->tags[1]->group);
        self::assertNull($set->tags[1]->color);
        self::assertFalse($set->tags[1]->showInMediaPanel);
        self::assertSame(['dv'], $set->rules[0]->tags);
        self::assertSame('Tabularr 0.1.0', $set->maker?->label());
        self::assertSame(self::file()['config'], $set->config());
    }

    /**
     * A rule names the files it looks at as the rule dialog does. A set written before rules had
     * file extensions looks at every file, a group is read by its spelling alone, because the set
     * comes from another install with groups of its own, and a word that is no extension is refused.
     */
    public function testARuleReadsItsFileExtensions(): void
    {
        $rules = self::rules();
        unset($rules[0]['file_extensions']);
        $rules[1]['file_extensions'] = ' .MKV;@Their-Group ';
        $read = self::read(self::file($rules));
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['', 'mkv, @their-group'], array_map(static fn(TagSetRule $rule): string => $rule->fileExtensions, $read->getValue()->rules));

        $rules[1]['file_extensions'] = '*.mkv';
        self::assertSame('Rule 2: “*.mkv” is not a file extension. Write an extension the way it ends a file name, such as mkv, or an extension group, such as @video.', self::read(self::file($rules))->getMessage());
        $rules[1]['file_extensions'] = ['@video'];
        self::assertSame('Rule 2’s file extensions are not a line of text.', self::read(self::file($rules))->getMessage());
    }

    public function testWhatExportWritesReadsBackTheSame(): void
    {
        $set = self::readSet();

        $again = self::read(TagSetFile::json($set, '0.1.0'));

        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame($set->config(), $again->getValue()->config());
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function forbidden(): iterable
    {
        yield 'a connection beside the config' => [['connections' => [['config_key' => 'sonarr-main']]], 'The file holds “connections”. A tag set never carries a connection.'];
        yield 'a connection on a tag' => [['config.tags.0.connection_key' => 'sonarr-main'], 'Tag 1 holds “connection_key”. A tag set never carries a connection.'];
        yield 'sync settings in the config' => [['config.tag_sync_connections' => [['mode' => 'automatic']]], 'The set holds “tag_sync_connections”. A tag set never carries a connection.'];
        yield 'a link on a tag' => [['config.tags.0.links' => [['remote_key' => '7']]], 'Tag 1 holds “links”. A tag set never carries a link to a connection.'];
        yield 'the links of a configuration export' => [['config.tag_mappings' => [['remote_key' => '7', 'tag_id' => 1]]], 'The set holds “tag_mappings”. A tag set never carries a link to a connection.'];
        yield 'a send on a rule' => [['config.rules.0.sends' => [['connection' => 3]]], 'Rule 1 holds “sends”. A tag set never sends to a connection.'];
        yield 'a safety policy in the config' => [['config.policies' => [['name' => 'Keep', 'mode' => 'protect_destructive']]], 'The set holds “policies”. A tag set never carries a safety policy.'];
        yield 'a rule that is a policy' => [['config.rules.0.kind' => 'policy'], 'Rule 1 holds “kind”. A tag set never carries a safety policy.'];
        yield 'a rule that is on' => [['config.rules.0.enabled' => true], 'Rule 1 holds “enabled”. Every rule of a tag set arrives turned off.'];
        yield 'a condition on a library' => [['config.rules.0.conditions.+' => ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies'], 'by' => 'name']], 'Rule 1, condition 2 reads Library. A tag set never names a library.'];
        yield 'a library by its config key' => [['config.rules.0.conditions.0.keys' => ['movies']], 'Rule 1, condition 1 holds “keys”. A tag set never names a library.'];
        yield 'a whole folder of a library' => [['config.rules.1.conditions.0' => ['source' => 'file', 'field' => 'file_path', 'operator' => 'starts_with', 'values' => ['/mnt/user/media/Movies']]], 'Rule 2, condition 1 holds the folder “/mnt/user/media/Movies”. A tag set never names a library.'];
        yield 'a Windows folder anywhere in a value' => [['config.rules.1.conditions.0' => ['source' => 'title', 'field' => 'title_path', 'operator' => 'contains', 'values' => ['D:\\Media\\Anime']]], 'Rule 2, condition 1 holds the folder “D:\\Media\\Anime”. A tag set never names a library.'];
        yield 'a network share' => [['config.rules.1.conditions.0' => ['source' => 'file', 'field' => 'file_path', 'operator' => 'contains', 'values' => ['\\\\nas\\media']]], 'Rule 2, condition 1 holds the folder “\\\\nas\\media”. A tag set never names a library.'];
        yield 'an item of a person\'s connection' => [['config.rules.1.conditions.0' => ['source' => 'mediamanager_title', 'field' => 'remote_id', 'operator' => 'eq', 'values' => ['4412']]], 'Rule 2, condition 1 reads Remote ID, which names one item of a connection. A tag set never names a library.'];
        yield 'the tags of the library it came from' => [['config.rules.1.conditions.0' => ['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => ['keep-forever']]], 'Rule 2, condition 1 reads the title tags. A rule of a tag set reads what a title and its files are, never the tags of the library it came from.'];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('forbidden')]
    public function testASetThatCarriesWhatItMayNotIsRefused(array $changes, string $message): void
    {
        $read = self::read(self::changed($changes));

        self::assertTrue($read->isFailure());
        self::assertSame($message, $read->getMessage());
    }

    public function testAFolderPartWithinAPathIsTaken(): void
    {
        $read = self::read(self::changed(['config.rules.1.conditions.0' => ['source' => 'title', 'field' => 'title_path', 'operator' => 'contains', 'values' => ['/anime/']]]));

        self::assertTrue($read->isSuccess(), $read->getMessage());
    }

    /** A text past the limit is refused by its size before it is decoded, and one at the limit is read. */
    public function testATextPastTheLimitIsRefusedByItsSize(): void
    {
        $file = (string) json_encode(self::file(), JSON_PRESERVE_ZERO_FRACTION);
        $atLimit = $file . str_repeat(' ', TagSetFile::MOST_BYTES - strlen($file));

        self::assertTrue(self::read($atLimit)->isSuccess());
        self::assertSame('The tag set is 2.00 MB, and a tag set takes at most 2.00 MB.', self::read($atLimit . ' ')->getMessage());
        self::assertSame('The tag set is 25.00 MB, and a tag set takes at most 2.00 MB.', self::read(str_repeat('[', 25 * 1024 * 1024))->getMessage());
    }

    /**
     * A browser sends each line end of a form's text as CRLF, so a set the dialog measured at the
     * limit with LF line ends arrives larger, and is read by the size it had in the dialog.
     */
    public function testASetAtTheLimitIsReadWhateverItsLineEnds(): void
    {
        $file = (string) json_encode(self::file(), JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        $lines = substr_count($file, "\n");
        $atLimit = str_replace("\n", str_repeat(' ', intdiv(TagSetFile::MOST_BYTES - strlen($file), $lines)) . "\n", $file);
        $atLimit .= str_repeat(' ', TagSetFile::MOST_BYTES - strlen($atLimit));
        self::assertSame(TagSetFile::MOST_BYTES, strlen($atLimit));

        $sent = str_replace("\n", "\r\n", $atLimit);
        self::assertTrue(self::read($sent)->isSuccess(), self::read($sent)->getMessage());
        self::assertSame('The tag set is 2.00 MB, and a tag set takes at most 2.00 MB.', self::read($sent . ' ')->getMessage());
    }

    public function testTextThatIsNoJsonIsRefused(): void
    {
        self::assertSame('The tag set could not be read. Its text is not valid JSON.', self::read('{')->getMessage());
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function broken(): iterable
    {
        yield 'another kind' => [['preset_type' => 'filter'], 'This file is not a tag set.'];
        yield 'a later shape' => [['version' => 2], 'The tag set is in format 2, and this version reads up to format 1.'];
        yield 'a version written with a point' => [['version' => 1.0], 'The version of a tag set is written as a whole number, 1, not as 1.0.'];
        yield 'a version written as text' => [['version' => '1'], 'The version of a tag set is written as a whole number, 1, not as the text “1”.'];
        yield 'a version that is no whole number' => [['version' => 1.5], '“1.5” is not the version of a tag set.'];
        yield 'a later shape of a later release' => [['version' => 2, 'made_with' => '99.0.0'], 'The preset was made with a later version, Tabularr 99.0.0. The tag set is in format 2, and this version reads up to format 1.'];
        yield 'no name' => [['name' => ' '], 'The tag set has no name.'];
        yield 'no tags' => [['config.tags' => [], 'config.rules' => []], 'The tag set holds no tags.'];
        yield 'a rule on a tag it lacks' => [['config.rules.0.tags' => ['nope']], 'Rule 1 gives the tag “nope”, which the set does not hold.'];
        yield 'a rule with no tag' => [['config.rules.0.tags' => []], 'Rule 1 gives no tag.'];
        yield 'a tag in a group it lacks' => [['config.tags.0.group' => 'audio'], 'Tag 1 is in the group “audio”, which the set does not hold.'];
        yield 'two tags of one label' => [['config.tags.1.label' => 'dolby VISION'], 'Tag 2 has the label of tag 1.'];
        yield 'two tags of one key' => [['config.tags.1.key' => 'dv'], 'Tag 2 has the key of tag 1.'];
        yield 'two rules of one name' => [['config.rules.1.name' => 'Dolby vision'], 'Rule 2 has the name of rule 1.'];
        yield 'a color Tabularr does not have' => [['config.tags.0.color' => 'url(x)'], 'Tag 1 has a color Tabularr does not take.'];
        yield 'an icon that is no icon' => [['config.groups.0.icon' => '<b>'], 'Group 1: Title tag icons must be Font Awesome solid classes such as fa-shield.'];
        yield 'a hidden character' => [['config.tags.0.label' => "Dolby\u{202E}Vision"], 'Tag 1 holds a character that does not show.'];
        yield 'a condition Tabularr cannot read' => [['config.rules.0.conditions.0.field' => 'nothing_here'], 'Rule 1: Condition row 1 has invalid field "video.nothing_here" for operator "contains".'];
        yield 'an unknown mode' => [['config.rules.0.file_match_mode' => 'some_file'], 'Rule 1 has a file match Tabularr does not have.'];
        yield 'a part this version does not know' => [['config.tags.0.sparkle' => true], 'Tag 1 holds “sparkle”, which a tag set does not have.'];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('broken')]
    public function testABrokenSetIsRefusedByName(array $changes, string $message): void
    {
        $read = self::read(self::changed($changes));

        self::assertTrue($read->isFailure());
        self::assertSame($message, $read->getMessage());
    }

    public function testTheWebsitesSourceIsTakenAndNothingElseOfIt(): void
    {
        $read = self::read(self::changed(['source' => ['id' => '0a1b2c3d', 'author' => 'kestrel', 'license' => 'CC0-1.0', 'number' => 3, 'changed' => false]]));

        self::assertTrue($read->isSuccess(), $read->getMessage());
        $source = $read->getValue()->source;
        self::assertSame(['0a1b2c3d', 'kestrel', 3], [$source?->id, $source?->author, $source?->number]);
    }
}
