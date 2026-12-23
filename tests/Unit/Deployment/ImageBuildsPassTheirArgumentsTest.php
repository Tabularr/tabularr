<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every workflow, script, and doc that builds an image names each build argument its recipe demands.
 *
 * A Dockerfile or Containerfile demands an argument when it declares it with no default and stops
 * once it is empty, as deploy/linux/desktop-build.Containerfile does with `RUST_TOOLCHAIN`. Nothing
 * on Windows builds these images, so a caller left without the argument is noticed only where it runs.
 */
final class ImageBuildsPassTheirArgumentsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** A command that builds an image, from the program to its end, once its lines are joined. */
    private const string BUILD = '/\b(?:docker|podman)\s+(?:buildx\s+)?build\s+(?=-)[^\n|;&]*(?:&&?[^\n|;&]*(?=<))?/';

    /** The recipe a build reads, from `-f`, from `--file`, or from standard input. */
    private const string RECIPE = '~(?:(?:-f|--file)[ =]|<\s*)["\']?(?:\$\{?\w+\}?/)?([\w./-]*(?:Dockerfile|Containerfile))~';

    public function testEveryBuildNamesTheArgumentsItsRecipeDemands(): void
    {
        $demanded = [];
        foreach ($this->tracked() as $file) {
            if (preg_match('/(?:Dockerfile|Containerfile)$/', $file) === 1) {
                $demanded[$file] = self::demanded($this->read($file));
            }
        }
        self::assertSame(['RUST_TOOLCHAIN'], $demanded['deploy/linux/desktop-build.Containerfile'] ?? null);
        self::assertSame(['BUILD_NUMBER', 'COMMIT_HASH'], $demanded['deploy/docker/Dockerfile'] ?? null);

        $built = [];
        foreach ($this->tracked() as $file) {
            if (preg_match('/\.(?:ya?ml|sh|ps1|md)$/', $file) !== 1 || $file === 'CHANGELOG.md') {
                continue;
            }
            $text = $this->read($file);
            foreach (self::builds($text) as $command) {
                if (preg_match(self::RECIPE, $command, $match) !== 1) {
                    self::fail("$file builds an image and names no recipe this test can read: $command");
                }
                $recipes = array_values(array_filter(array_keys($demanded), static fn(string $path): bool => str_ends_with('/' . $path, '/' . $match[1])));
                self::assertNotSame([], $recipes, "$file builds from $match[1], which is no recipe of the repository.");
                // The name alone may be shared, as `Dockerfile` is, and the one beside the script is meant.
                $recipe = array_values(array_filter($recipes, static fn(string $path): bool => dirname($path) === dirname($file)))[0] ?? $recipes[0];
                $built[$recipe] = true;
                self::assertSame([], self::missing($demanded[$recipe], $command, $text), "$file builds $recipe without a build argument it demands: $command");
            }
        }

        self::assertEqualsCanonicalizing(array_keys($demanded), array_keys($built), 'Each recipe of the repository is built by something this test reads.');
    }

    /** @param list<string> $missing */
    #[DataProvider('commands')]
    public function testABuildWithoutADemandedArgumentIsFound(string $text, array $missing): void
    {
        $commands = self::builds($text);

        self::assertCount(1, $commands);
        self::assertSame($missing, self::missing(['RUST_TOOLCHAIN'], $commands[0], $text));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function commands(): iterable
    {
        yield 'the workflow as it was' => ["        run: docker build --tag window-build - <deploy/linux/desktop-build.Containerfile\n", ['RUST_TOOLCHAIN']];
        yield 'an argument of another name' => ["podman build --build-arg RUST=1 \\\n    --file \"\$DIR/desktop-build.Containerfile\" .\n", ['RUST_TOOLCHAIN']];
        yield 'over two lines of a script' => ["podman build --quiet \\\n    --build-arg RUST_TOOLCHAIN=\"\$V\" \\\n    --file x.Containerfile .\n", []];
        yield 'over two lines of a workflow' => ["        run: >-\n          docker build --build-arg RUST_TOOLCHAIN=\"\$V\"\n          - <x.Containerfile\n      - name: Next\n", []];
        yield 'through a variable' => ["\$buildArgs = \"--build-arg RUST_TOOLCHAIN='1'\"\ndocker build -f x/Dockerfile \$buildArgs .\n", []];
    }

    /**
     * The arguments a recipe declares with no default and refuses to build without.
     *
     * @return list<string>
     */
    private static function demanded(string $recipe): array
    {
        preg_match_all('/^ARG (\w+)$/m', $recipe, $declared);

        return array_values(array_filter(
            array_unique($declared[1]),
            static fn(string $name): bool => preg_match('/\[ -[nz] "\$\{' . $name . ':-\}" \]|\$\{' . $name . ':\?/', $recipe) === 1,
        ));
    }

    /**
     * @param list<string> $demanded
     * @return list<string> the demanded arguments that neither the command nor a variable it holds names
     */
    private static function missing(array $demanded, string $command, string $text): array
    {
        preg_match_all('/\$\{?(\w+)\}?/', $command, $variables);
        foreach (array_unique($variables[1]) as $variable) {
            preg_match_all('/^\s*\$?' . $variable . '\s*\+?=\s*(.*)$/m', $text, $values);
            $command .= ' ' . implode(' ', $values[1]);
        }

        return array_values(array_filter($demanded, static fn(string $name): bool => !str_contains($command, '--build-arg ' . $name . '=')));
    }

    /**
     * Each build command of a text on one line, comments left out.
     *
     * @return list<string>
     */
    private static function builds(string $text): array
    {
        // A folded block of a workflow ends where the indentation falls, and its lines are one command.
        $text = (string) preg_replace_callback(
            '/^( *)(- )?run: >-?\n((?:\1 +\S.*\n?)+)/m',
            static fn(array $block): string => (string) preg_replace('/\s*\n\s*/', ' ', $block[3]) . "\n",
            $text,
        );
        $text = (string) preg_replace('/^\s*#.*$/m', '', $text);
        $text = (string) preg_replace('/\\\\\n\s*/', ' ', $text);
        preg_match_all(self::BUILD, $text, $matches);

        return array_values(array_map(trim(...), $matches[0]));
    }

    private function read(string $path): string
    {
        $text = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($text, $path . ' is readable.');

        return str_replace("\r\n", "\n", $text);
    }

    /** @return list<string> */
    private function tracked(): array
    {
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg((string) realpath(self::ROOT)) . ' ls-files 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return $output;
    }
}
