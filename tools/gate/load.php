<?php

declare(strict_types=1);

/**
 * Loads the merge gate's classes, with the memory its reports need. A test can load it.
 *
 * docs/MERGE_GATES.md describes the gate.
 */
ini_set('memory_limit', '2G');
foreach (['support', 'environment', 'process', 'queue', 'source', 'compiled', 'runner', 'tools', 'check', 'early', 'renumber', 'changelog', 'cost', 'progress', 'landing', 'code', 'checked', 'session', 'commands'] as $gate_file) {
    if (is_file(__DIR__ . '/' . $gate_file . '.php')) {
        require_once __DIR__ . '/' . $gate_file . '.php';
    }
}
unset($gate_file);
