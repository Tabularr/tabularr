<?php

declare(strict_types=1);

/**
 * Lets a PHPUnit process the gate starts report to it, and does nothing in any other.
 *
 * The gate starts the process with this file as `auto_prepend_file`. `TABULARR_GATE_REPORT` names
 * the file {@see GateReport} writes.
 */
(static function (): void {
    $report = getenv('TABULARR_GATE_REPORT');
    if (is_string($report) && $report !== '') {
        // Only the test process reports, and what it starts does not.
        putenv('TABULARR_GATE_REPORT');
        define('GATE_REPORT_FILE', $report);
        spl_autoload_register(static function (string $class): void {
            if ($class === 'GateReport') {
                require __DIR__ . '/report.php';
            }
        });
    }
})();
