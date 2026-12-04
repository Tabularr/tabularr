<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Support/Http/mercure-curl-functions.php';
require_once dirname(__DIR__) . '/tools/cpu-priority.php';

// No test and no child process a test starts sends a request off this machine, and
// NoOutboundRequestsExtension sets the switch again before every test class and every test.
\Tests\Support\Outbound\OutboundRequestsOff::apply();

// A suite run keeps every core busy, so each PHPUnit process yields to the desktop, and a run
// that the merge gate did not start also yields to the gate's.
lower_cpu_priority(true);

// Bootstrap installs the connection types for the app. A unit test builds no container, so
// the suite installs them once here, from the same module list.
\App\Connections\Registry\ConnectionTypes::install(\App\Kernel\Definitions\ConnectionsDefinitions::MODULES);
