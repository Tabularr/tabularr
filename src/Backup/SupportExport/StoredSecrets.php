<?php

declare(strict_types=1);

namespace App\Backup\SupportExport;

use App\Config\Deployment\ClaimCodeFile;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Json;

/**
 * The values of the secrets Tabularr stores, so that a support export replaces each one wherever it
 * stands in text, as a second barrier behind the redaction of credentials by their shape.
 *
 * {@see UrlRedactor::redactText()} finds a credential by what stands around it, such as an
 * `X-Api-Key:` header or an `apikey=` parameter, but a key quoted bare in a service's answer has no
 * such shape, and the 32 hexadecimal characters of a Sonarr, Bazarr, or Jellyfin key look like any
 * other hash. A log line or an Events row that repeats such a key is therefore found only by the
 * key's value, which this class holds: every connection's API key and any password a person wrote
 * into one of its addresses, every API token with the triggers' tokens among them, and every value a
 * notification target stores as a secret, which
 * {@see self::readFrom()} reads from the database, and the secrets the data root keeps in files, which
 * {@see self::readFiles()} reads: the Mercure keys and every other secret-named value of config.json,
 * the secret and the signing key of the Plex provider's key file, and a claim code that still waits.
 *
 * A key that was replaced and is no longer stored anywhere is not known, so text from before the
 * replacement keeps it unless its shape gives it away, as docs/SECURITY.md says.
 *
 * A value shorter than {@see self::SHORTEST} characters is left out, because a value that short
 * also turns up in ordinary text by chance, and replacing it there would change the file paths,
 * titles, and numbers the export is sent for. A notification address such as a Discord webhook
 * holds its token in its path, so the parts of an address are added too, but only when they are at
 * least {@see self::SHORTEST_PART} characters long, because an address also holds ordinary words
 * such as `webhooks` and `notify`.
 *
 * Each value is replaced in every form Tabularr's writers give it, which {@see self::ENCODERS} lists:
 * as it is, URL-encoded, escaped for JSON with each set of flags the code uses, and escaped for HTML,
 * and each of those once more, because a log line quotes a request's address, the database keeps
 * many messages inside JSON documents, and a JSON document is sometimes kept as a string inside
 * another one. A writer that cuts a text short and marks the cut with "..." or "…", as a log line
 * cut at 140 characters or a stack trace that shows the first 15 characters of an argument, keeps
 * the start of a value, so that start is replaced too once it is {@see self::SHORTEST} characters
 * long. The values never leave this object: it has no method that returns one, and a dump of it
 * shows only how many it holds.
 */
final class StoredSecrets
{
    /** The shortest value that is replaced, in characters. */
    public const int SHORTEST = 8;

    /** The shortest part of a stored address that is replaced on its own, in characters. */
    public const int SHORTEST_PART = 16;

    /**
     * The table and the column of each stored secret. `metadataprovider_tokens` is in runtime.db, so
     * it is read from the `runtime` schema of the live database or from a copy of runtime.db.
     */
    private const array SOURCES = [
        'connections'             => 'api_key',
        'api_tokens'              => 'token',
        'notification_targets'    => 'secrets_json',
        'metadataprovider_tokens' => 'token',
    ];

    /**
     * The columns of a table that hold an address, in which a person may have written a user name and a
     * password, such as `http://admin:password@host` as a connection's web address. That password is a
     * stored secret too, so {@see self::addAddressPasswords()} reads it out of each of them. A column an
     * older database lacks is skipped.
     */
    private const array ADDRESS_SOURCES = [
        'connections' => ['address', 'base_url', 'web_url', 'properties_json'],
    ];

    /**
     * Each way Tabularr's writers encode a text, as the name of a {@see self::encode()} case: the
     * two URL encodings, JSON with each set of flags the code passes to `json_encode()`, and HTML
     * with and without the HTML5 entity for an apostrophe.
     */
    private const array ENCODERS = [
        'url-raw', 'url-form',
        'json', 'json-slashes', 'json-unicode', 'json-slashes-unicode', 'json-slashes-hex', 'json-hex',
        'html', 'html5',
    ];

    /** The marks a writer puts where it cut a text short. */
    private const array CUT_MARKS = ['...', '…'];

    /**
     * How far past {@see self::SHORTEST} the start of a value is followed, which keeps the nesting of
     * the pattern for a long address inside what PCRE allows.
     */
    private const int LONGEST_CUT = 120;

    /**
     * A config.json key whose value is a secret: the Mercure keys, the hub's token, and an `api_key`,
     * `password`, or `token` that an older layout kept in the file. No setting that is not a secret
     * has such a name, so a folder or an address in config.json is never replaced.
     */
    private const string SECRET_SETTING_NAME = '/(?:key|token|secret|password|jwt)$/i';

    /** How many forms one search pattern holds, which keeps a pattern well inside PCRE's size limit. */
    private const int FORMS_PER_PATTERN = 200;

    /** @var array<string, true> */
    private array $values = [];

    /** @var array<string, string>|null Each form of each value, mapped to the placeholder, built once. */
    private ?array $replacements = null;

    /** @var list<string>|null The patterns that find any form, built once. */
    private ?array $patterns = null;

    /** @var list<string>|null The patterns that find the start of a value before a cut mark, built once. */
    private ?array $cutPatterns = null;

    /** Adds one stored value, when it is long enough to be told apart from ordinary text. */
    public function add(#[\SensitiveParameter] string $value): void
    {
        $value = trim($value);
        if (strlen($value) < self::SHORTEST || isset($this->values[$value])) {
            return;
        }
        $this->values[$value] = true;
        $this->replacements = null;
        $this->patterns = null;
        $this->cutPatterns = null;
    }

    /**
     * Adds every value of a notification target's stored secrets: its address and the long parts
     * of it, its token, its signing secret, and the value of each header it sends, together with
     * the credential after the scheme of an `Authorization` value such as `Bearer`.
     */
    public function addNotificationSecrets(#[\SensitiveParameter] string $secretsJson): void
    {
        $leaves = [];
        $secrets = Json::decodeObjectOrEmpty($secretsJson);
        array_walk_recursive(
            $secrets,
            static function (mixed $leaf) use (&$leaves): void {
                if (is_string($leaf)) {
                    $leaves[] = $leaf;
                }
            },
        );

        foreach ($leaves as $leaf) {
            $this->add($leaf);
            if (preg_match('/^[A-Za-z]+\s+(\S+)$/', trim($leaf), $match) === 1) {
                $this->add($match[1]);
            }
            if (preg_match('~^[a-z][a-z0-9+.-]*://~i', trim($leaf)) === 1) {
                foreach (self::addressParts(trim($leaf)) as $part) {
                    if (strlen($part) >= self::SHORTEST_PART) {
                        $this->add($part);
                    }
                }
            }
        }
    }

    /**
     * Reads the stored secrets of the live database: the library's tables, and the login tokens in
     * runtime.db when it is attached, as it is to every connection the app opens.
     *
     * @return bool false when a table could not be read, as {@see self::readFrom()} says
     */
    public function readFromLiveDatabase(SqliteConnection $db, LoggerInterface $logger): bool
    {
        $read = $this->readFrom($db, $logger);
        if ($db->querySingle("SELECT 1 FROM pragma_database_list WHERE name = 'runtime'") === null) {
            return $read;
        }

        return $this->readFrom($db, $logger, 'runtime') && $read;
    }

    /**
     * Reads the stored secrets from the tables of one schema of an open database, and skips a table
     * that an older database does not have yet.
     *
     * @return bool false when a table could not be read, so the caller knows that the values this
     *              holds may not be all the stored ones
     */
    public function readFrom(SqliteConnection $db, LoggerInterface $logger, string $schema = 'main'): bool
    {
        $runner = (new SqliteRunnerFactory())->createStatementRunner($db, $logger);
        $category = LogCategory::forClass(self::class);
        $quotedSchema = SqlIdentifier::quote($schema);
        $read = true;
        foreach (self::SOURCES as $table => $column) {
            /* sql-identifier: the schema passes through SqlIdentifier::quote, and the table name is bound */
            $exists = $runner->exists("SELECT 1 FROM $quotedSchema.sqlite_master WHERE type = 'table' AND name = :name", [':name' => [$table, SQLITE3_TEXT]], 'Stored secret table probe', $category);
            if ($exists->isFailure()) {
                $read = false;
                continue;
            }
            if ($exists->getValue() !== true) {
                continue;
            }
            /* sql-identifier: the schema passes through SqlIdentifier::quote, and the table and the column come from SOURCES */
            $rows = $runner->fetchAll("SELECT $column AS value FROM $quotedSchema.$table WHERE typeof($column) = 'text' AND $column <> ''", [], 'Stored secret read', $category);
            if ($rows->isFailure()) {
                $read = false;
                continue;
            }
            foreach ($rows->getValue() as $row) {
                $value = is_string($row['value'] ?? null) ? $row['value'] : '';
                $table === 'notification_targets' ? $this->addNotificationSecrets($value) : $this->add($value);
            }
        }
        foreach (self::ADDRESS_SOURCES as $table => $columns) {
            $present = $runner->fetchAll('SELECT name FROM pragma_table_info(:name, :schema)', [':name' => [$table, SQLITE3_TEXT], ':schema' => [$schema, SQLITE3_TEXT]], 'Stored address column probe', $category);
            if ($present->isFailure()) {
                $read = false;
                continue;
            }
            $names = array_map(static fn(array $row): string => is_string($row['name'] ?? null) ? $row['name'] : '', $present->getValue());
            foreach (array_intersect($columns, $names) as $column) {
                /* sql-identifier: the schema passes through SqlIdentifier::quote, and the table and the column come from ADDRESS_SOURCES */
                $rows = $runner->fetchAll("SELECT $column AS value FROM $quotedSchema.$table WHERE typeof($column) = 'text' AND instr($column, '@') > 0", [], 'Stored address read', $category);
                if ($rows->isFailure()) {
                    $read = false;
                    continue;
                }
                foreach ($rows->getValue() as $row) {
                    $this->addAddressPasswords(is_string($row['value'] ?? null) ? $row['value'] : '');
                }
            }
        }

        return $read;
    }

    /**
     * Adds the password of each address in the text that carries a user name and a password before
     * its host, such as `http://admin:password@host`, as it is written and decoded, and an address a
     * JSON document keeps with escaped slashes too. A user name without a password is no secret.
     */
    private function addAddressPasswords(#[\SensitiveParameter] string $text): void
    {
        if (preg_match_all('~[a-z][a-z0-9+.-]*://([^\s/?#@"\'\\\\]*)@~i', str_replace('\\/', '/', $text), $matches) < 1) {
            return;
        }
        foreach ($matches[1] as $userInfo) {
            $colon = strpos($userInfo, ':');
            if ($colon === false) {
                continue;
            }
            $password = substr($userInfo, $colon + 1);
            $this->add($password);
            $this->add(rawurldecode($password));
        }
    }

    /**
     * Reads the secrets the data root keeps in files rather than in the database: every value of
     * config.json whose key names a secret, the secret and the signing key of the Plex provider's
     * key file, and the claim code of an install that still waits to be claimed. A file that is not
     * there holds nothing, because a fresh install has no key file and a claimed one no claim code.
     *
     * @return bool false when a file is there and could not be read, so the caller knows that the
     *              values this holds may not be all the stored ones
     */
    public function readFiles(string $configJsonPath, string $plexProviderKeyPath, string $claimCodePath): bool
    {
        $read = true;
        foreach ([$configJsonPath => true, $plexProviderKeyPath => false] as $path => $byName) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            $document = is_string($raw) ? Json::decodeValue($raw, $error) : null;
            if (!is_array($document)) {
                $read = false;
                continue;
            }
            $byName ? $this->addSecretNamedValues($document) : $this->addProviderKey($document);
        }
        $claim = new ClaimCodeFile($claimCodePath);
        if ($claim->isPending()) {
            $code = $claim->read();
            if ($code->isSuccess()) {
                $this->add($code->getValue());
                $this->add(ClaimCodeFile::normalize($code->getValue()));
            } else {
                $read = false;
            }
        }

        return $read;
    }

    /**
     * Adds every string of a decoded config.json whose key names a secret, at any depth.
     *
     * @param array<array-key, mixed> $document
     */
    private function addSecretNamedValues(#[\SensitiveParameter] array $document): void
    {
        foreach ($document as $key => $value) {
            if (is_array($value)) {
                $this->addSecretNamedValues($value);
            } elseif (is_string($value) && is_string($key) && preg_match(self::SECRET_SETTING_NAME, $key) === 1) {
                $this->add($value);
            }
        }
    }

    /**
     * Adds the secret part of the provider's address and the key that signs what Plex keeps. The
     * hashes of replaced addresses are left, because a hash gives no address back.
     *
     * @param array<array-key, mixed> $document
     */
    private function addProviderKey(#[\SensitiveParameter] array $document): void
    {
        foreach (['secret', 'signing_key'] as $field) {
            if (is_string($document[$field] ?? null)) {
                $this->add($document[$field]);
            }
        }
    }

    /** Whether no value is held, so a pass over the text has nothing to replace. */
    public function isEmpty(): bool
    {
        return $this->values === [];
    }

    /** How many values are held, which is all a log line may say about them. */
    public function count(): int
    {
        return count($this->values);
    }

    /** The text with every form of every held value replaced by {@see UrlRedactor::PLACEHOLDER}. */
    public function redact(string $text): string
    {
        if ($this->values === [] || $text === '') {
            return $text;
        }
        $text = strtr($text, $this->replacements ??= $this->buildReplacements());
        if (!self::hasCutMark($text)) {
            return $text;
        }
        foreach ($this->cutPatterns ??= $this->buildCutPatterns() as $pattern) {
            $text = preg_replace($pattern, UrlRedactor::PLACEHOLDER, $text) ?? $text;
        }

        return $text;
    }

    /**
     * Whether the text holds any form of any held value, which is when {@see self::redact()} changes it.
     *
     * It searches with patterns rather than by replacing, because a library copy asks this of tens of
     * millions of values and a pattern answers sooner. A pattern that fails to run is answered by a
     * replacement, so a failure never answers no.
     */
    public function holds(string $text): bool
    {
        if ($this->values === [] || $text === '') {
            return false;
        }
        foreach ($this->patterns ??= $this->buildPatterns() as $pattern) {
            $found = preg_match($pattern, $text);
            if ($found === 1) {
                return true;
            }
            if ($found === false) {
                return $this->redact($text) !== $text;
            }
        }
        if (!self::hasCutMark($text)) {
            return false;
        }
        foreach ($this->cutPatterns ??= $this->buildCutPatterns() as $pattern) {
            $found = preg_match($pattern, $text);
            if ($found !== 0) {
                return $found === 1 || $this->redact($text) !== $text;
            }
        }

        return false;
    }

    /** Whether the text holds one of {@see self::CUT_MARKS}, asked of every value of a library copy, so it is two plain searches. */
    private static function hasCutMark(string $text): bool
    {
        return str_contains($text, '...') || str_contains($text, '…');
    }

    /** @return array{values: int} */
    public function __debugInfo(): array
    {
        return ['values' => count($this->values)];
    }

    /** @return array<string, string> */
    private function buildReplacements(): array
    {
        $replacements = [];
        foreach (array_keys($this->values) as $value) {
            foreach (self::formsOf((string) $value) as $form) {
                $replacements[$form] = UrlRedactor::PLACEHOLDER;
            }
        }

        return $replacements;
    }

    /**
     * The value and each form two writers in a row can give it, such as a JSON document kept as a
     * string in another, without repeats. A value of letters and digits has one form.
     *
     * @return list<string>
     */
    private static function formsOf(#[\SensitiveParameter] string $value): array
    {
        $forms = [$value => true];
        foreach (self::ENCODERS as $encoder) {
            $forms[self::encode($value, $encoder)] = true;
        }
        foreach (array_keys($forms) as $once) {
            foreach (self::ENCODERS as $encoder) {
                $forms[self::encode((string) $once, $encoder)] = true;
            }
        }
        unset($forms['']);

        return array_map('strval', array_keys($forms));
    }

    /** The text as one of {@see self::ENCODERS} writes it, without the quotes JSON puts around it. */
    private static function encode(#[\SensitiveParameter] string $text, string $encoder): string
    {
        $hex = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $json = match ($encoder) {
            'json' => 0,
            'json-slashes' => JSON_UNESCAPED_SLASHES,
            'json-unicode' => JSON_UNESCAPED_UNICODE,
            'json-slashes-unicode' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            'json-slashes-hex' => JSON_UNESCAPED_SLASHES | $hex,
            'json-hex' => $hex,
            default => null,
        };
        if ($json !== null) {
            $encoded = Json::encodeValue($text, $json);

            return $encoded === null ? '' : substr($encoded, 1, -1);
        }

        return match ($encoder) {
            'url-raw' => rawurlencode($text),
            'url-form' => urlencode($text),
            'html' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE),
            'html5' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5),
            default => '',
        };
    }

    /**
     * The patterns that find the start of a value, at least {@see self::SHORTEST} characters of it,
     * standing right before a cut mark. Each value's starts are one group of nested optional
     * characters, so the pattern grows with the value's length and not with its square.
     *
     * @return list<string>
     */
    private function buildCutPatterns(): array
    {
        $starts = [];
        foreach (array_keys($this->values) as $value) {
            foreach (self::formsOf((string) $value) as $form) {
                if (strlen($form) > self::SHORTEST) {
                    $starts[self::startsOf($form)] = true;
                }
            }
        }
        $marks = implode('|', array_map(static fn(string $mark): string => preg_quote($mark, '~'), self::CUT_MARKS));

        return array_map(
            static fn(array $group): string => '~(?:' . implode('|', $group) . ')(?=' . $marks . ')~',
            array_chunk(array_map('strval', array_keys($starts)), self::FORMS_PER_PATTERN),
        );
    }

    /** A pattern for every start of the form that is at least {@see self::SHORTEST} bytes long. */
    private static function startsOf(#[\SensitiveParameter] string $form): string
    {
        $rest = substr($form, self::SHORTEST, self::LONGEST_CUT);
        $tail = '';
        for ($at = strlen($rest) - 1; $at >= 0; $at--) {
            $tail = '(?:' . preg_quote($rest[$at], '~') . $tail . ')?';
        }

        return preg_quote(substr($form, 0, self::SHORTEST), '~') . $tail;
    }

    /** @return list<string> */
    private function buildPatterns(): array
    {
        $quoted = array_map(
            static fn(string $form): string => preg_quote($form, '~'),
            array_map('strval', array_keys($this->replacements ??= $this->buildReplacements())),
        );

        return array_map(
            static fn(array $forms): string => '~' . implode('|', $forms) . '~',
            array_chunk($quoted, self::FORMS_PER_PATTERN),
        );
    }

    /**
     * The password, the path segments, and the query values of an address, any of which can be
     * the secret part of it.
     *
     * @return list<string>
     */
    private static function addressParts(#[\SensitiveParameter] string $address): array
    {
        $parts = parse_url($address);
        if (!is_array($parts)) {
            return [];
        }

        $found = [];
        if (isset($parts['pass'])) {
            $found[] = rawurldecode($parts['pass']);
        }
        foreach (explode('/', $parts['path'] ?? '') as $segment) {
            $found[] = rawurldecode($segment);
        }
        parse_str($parts['query'] ?? '', $query);
        array_walk_recursive($query, static function (mixed $value) use (&$found): void {
            if (is_string($value)) {
                $found[] = $value;
            }
        });

        return $found;
    }
}
