<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Utils\Cast;
use PHPUnit\Framework\Assert;

/**
 * Reads the combobox hosts a rendered view holds, for a test that checks a list's options, its
 * picked value, or its posted name.
 *
 * A view draws a list a person picks from as a `ComboField` host, a `<div data-combo>` whose JSON
 * the browser builds into Tabularr's own dropdown, so a test reads that JSON where it once read a
 * `<select>` and its `<option>` tags.
 */
final class ComboHosts
{
    /**
     * Every host's configuration, in the order the view draws them, each with the host's own `id`
     * under `hostId` when it has one.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(string $html): array
    {
        preg_match_all('/<div\b([^>]*)\sdata-combo="([^"]*)"/', $html, $matches, PREG_SET_ORDER);
        $hosts = [];
        foreach ($matches as $match) {
            $config = json_decode(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5), true);
            Assert::assertIsArray($config, 'A combobox host carries JSON it cannot decode.');
            /** @var array<string, mixed> $config */
            if (preg_match('/\sid="([^"]*)"/', $match[1], $id) === 1) {
                $config['hostId'] = html_entity_decode($id[1], ENT_QUOTES | ENT_HTML5);
            }
            $hosts[] = $config;
        }

        return $hosts;
    }

    /**
     * The one host that posts `$name`, which fails the test when there is none or more than one.
     *
     * @return array<string, mixed>
     */
    public static function named(string $html, string $name): array
    {
        return self::only(array_values(array_filter(
            self::all($html),
            static fn(array $host): bool => ($host['name'] ?? null) === $name,
        )), "posting $name");
    }

    /**
     * The one host whose element has the id `$id`, which fails the test when there is none or
     * more than one.
     *
     * @return array<string, mixed>
     */
    public static function withId(string $html, string $id): array
    {
        return self::only(array_values(array_filter(
            self::all($html),
            static fn(array $host): bool => ($host['hostId'] ?? null) === $id,
        )), "with the id $id");
    }

    /**
     * A host's options as a value-to-label map, in its order.
     *
     * @param array<string, mixed> $host
     * @return array<string, string>
     */
    public static function labels(array $host): array
    {
        $labels = [];
        foreach (self::options($host) as $option) {
            $labels[Cast::toString($option['value'] ?? '')] = Cast::toString($option['label'] ?? '');
        }

        return $labels;
    }

    /**
     * A host's options as its JSON holds them.
     *
     * @param array<string, mixed> $host
     * @return list<array<string, mixed>>
     */
    public static function options(array $host): array
    {
        $options = $host['options'] ?? [];
        Assert::assertIsArray($options);
        /** @var list<array<string, mixed>> $options */
        return array_values($options);
    }

    /**
     * The label of the option a host starts on.
     *
     * @param array<string, mixed> $host
     */
    public static function pickedLabel(array $host): ?string
    {
        return self::labels($host)[Cast::toString($host['value'] ?? '')] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $hosts
     * @return array<string, mixed>
     */
    private static function only(array $hosts, string $what): array
    {
        Assert::assertCount(1, $hosts, "Expected one combobox host $what.");

        return $hosts[0];
    }
}
