<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\MissingConnection;
use App\Connections\Registry\MissingConnections;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\ResultHandler;
use App\Web\Presenters\ConnectionDataText;
use Override;

/**
 * Reports the connections that went missing from config.json, with what the app still holds of
 * each.
 *
 * It reads the counts the sync stored, because counting a media server's data takes seconds and a
 * check runs behind the topbar badge. It is sticky: adding a connection again or choosing Clear
 * Data answers it.
 */
final readonly class MissingConnectionsHealthCheck implements HealthCheck
{
    public const string KEY = 'connections.missing_from_config';

    public function __construct(
        private MissingConnections $missingConnections,
        private ResultHandler $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $listed = $this->missingConnections->list()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check for connections missing from config.json', 'the connections in its database', 'it keeps data of a connection that is missing from config.json')];
        }
        if ($listed->getValue() === []) {
            return [];
        }
        $missing = $listed->getValue();
        $one = count($missing) === 1;

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: $one ? 'A connection is missing from config.json' : count($missing) . ' connections are missing from config.json',
                message: sprintf(
                    'Tabularr does not use %s and keeps %s data: %s. Add %s again to use that data, or choose Clear Data on the Connections page.',
                    $one ? 'it' : 'them',
                    $one ? 'its' : 'their',
                    implode('; ', array_map(self::described(...), $missing)),
                    $one ? 'it' : 'each',
                ),
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
            ),
        ];
    }

    private static function described(MissingConnection $missing): string
    {
        $text = new ConnectionDataText($missing->connection, $missing->counts);
        $holds = $text->details() !== '' ? $text->details() : $text->holds();
        $label = ConnectionTypeCatalog::label($missing->connection->type);
        $name = $missing->connection->name;

        return $name . ($name === $label ? '' : ' (' . $label . ')') . ($holds === '' ? '' : ' with ' . $holds);
    }
}
