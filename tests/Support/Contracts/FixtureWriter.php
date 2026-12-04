<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\Cast;

/**
 * Turns a live {@see RecordedExchange} into the committed {@see ContractFixture} by redacting,
 * then sampling, then writing. It is the only place that order is decided.
 *
 * Redaction runs before sampling, and the two are not interchangeable. Sampling drops list
 * elements, so a credential sitting in the 40th element of a list trimmed to 3 leaves a later
 * redaction nothing to do and reporting success, while the same secret is still in whatever the
 * sampler happened to keep on a different run. Redacting the whole payload first means the
 * guarantee does not depend on what the sampler chose.
 *
 * Files are written with `\n` endings and a trailing newline, pretty-printed with stable key
 * order, so re-recording an unchanged endpoint produces a diff of the two stamps alone. A diff
 * of anything else is shape drift worth reading.
 */
final class FixtureWriter
{
    /**
     * @param string|null $root the fixture root, {@see ContractFixtureLibrary::root()} when null
     */
    public function __construct(
        private readonly FixtureRedactor $redactor,
        private readonly FixtureSampler  $sampler,
        private readonly ?string         $root = null,
    ) {}

    /**
     * Builds the committable fixture for one exchange.
     *
     * @param string $productVersion the version the server reported during this run, the field
     *                               that makes a fixture diff legible as a shape change between
     *                               Sonarr 4.0.15 and 4.1.0
     */
    public function build(
        string           $product,
        string           $case,
        string           $productVersion,
        string           $why,
        RecordedExchange $exchange,
        string           $recordedAt,
    ): ContractFixture {
        $decoded = $exchange->decode();
        $sampled = $this->sampler->sample($this->redactor->redact($decoded->value));

        $trimmed = $sampled->trimmed;
        if ($decoded->truncated) {
            // A salvaged body's true length is unknown, because the transfer was abandoned, so
            // "this list held 25" would report the salvage cap as the endpoint's answer.
            // `response.truncated` says the count is unavailable. A number here would say it is
            // available and wrong, which is worse than saying nothing.
            unset($trimmed['/']);
        }

        // Only a search parameter's value is the user's data. `NameStartsWith=<artist>` and
        // `term=tvdb:<id>` are. `Fields=Path,MediaSources,Genres` is the client's own field
        // list, and rewriting a name inside it produces a request no server would understand.
        $query = [];
        foreach ($exchange->query() as $key => $value) {
            $name = Cast::toString($key);
            $redact = $this->redactor->carriesAName($name)
                ? fn(string $entry): string => $this->redactor->redactValue($entry)
                : fn(string $entry): string => $this->redactor->redactString($entry);
            $query[$name] = is_array($value) ? array_map($redact, $value) : $redact($value);
        }

        $headers = [];
        foreach ($exchange->responseHeaders as $name => $value) {
            $headers[Cast::toString($name)] = $this->redactor->redactString($value);
        }

        return new ContractFixture(
            product        : $product,
            case           : $case,
            productVersion : $productVersion,
            recordedAt     : $recordedAt,
            why            : $why,
            method         : $exchange->method,
            url            : $this->redactor->redactUrl($exchange->url),
            requestedQuery : $query,
            status         : $exchange->status,
            responseHeaders: $headers,
            body           : $sampled->value,
            truncated      : $decoded->truncated,
            trimmed        : $trimmed,
        );
    }

    /**
     * Writes the fixture to its canonical path under this writer's root.
     *
     * @return string|null the reason it could not be written, or null on success
     */
    public function write(ContractFixture $fixture): ?string
    {
        $directory = ContractFixtureLibrary::directory($fixture->product, $this->root);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return 'could not create ' . $directory;
        }

        $json = json_encode(
            $fixture->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if ($json === false) {
            return 'could not encode ' . $fixture->case . ': ' . json_last_error_msg();
        }

        $path = ContractFixtureLibrary::path($fixture->product, $fixture->case, $this->root);
        $written = file_put_contents($path, str_replace("\r\n", "\n", $json) . "\n");

        return $written === false ? 'could not write ' . $path : null;
    }

    /**
     * The redactor the recorder should use for a run, built from the live credentials and the
     * real base URLs the connections resolve to.
     *
     * It is kept here rather than in the tool so the substitution set is declared next to the
     * code that applies it. A secret this misses is a secret in the repository.
     *
     * @param list<string>           $secrets   API keys / tokens from `ConnectionRegistry`
     * @param array<string, string>  $hosts     real base URL => canonical fixture base URL
     * @param array<string, string>  $pathRoots real media/data root => placeholder root
     */
    public static function redactorFor(array $secrets, array $hosts, array $pathRoots): FixtureRedactor
    {
        // Hosts are a rewrite and secrets an erasure, but both are exact-string work and both
        // must respect one longest-first ordering. They share the substitution map rather than
        // running as two passes that could cut each other in half.
        $substitutions = FixtureRedactor::secrets($secrets);
        foreach ($hosts as $real => $canonical) {
            $trimmed = rtrim(trim($real), '/');
            if ($trimmed !== '') {
                $substitutions[$trimmed] = rtrim($canonical, '/');
            }
        }

        return new FixtureRedactor(
            $substitutions,
            ContractFixtureLibrary::SENSITIVE_KEYS,
            array_map(static fn(mixed $v): string => Cast::toString($v), $pathRoots),
        );
    }
}
