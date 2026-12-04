<?php

declare(strict_types=1);

/** The gate's own code, unpacked from a commit. */
final class GateCode
{
    /**
     * The folder of the target branch's gate when this code is another version of it, or null.
     *
     * Code of a checkout, which `--here` runs, stays what it is.
     */
    public static function newer(GateRepository $repository): ?string
    {
        if (realpath(dirname(__DIR__)) !== realpath($repository->state('code'))) {
            return null;
        }
        $folder = self::unpacked($repository->checkout ?? $repository->main);

        return $folder === null || basename($folder) === basename(__DIR__) ? null : $folder;
    }

    /**
     * The checkout this code is in, with the commit it is on, or null when it is the target branch's, unpacked.
     */
    public static function checkout(GateRepository $repository): ?string
    {
        if (realpath(dirname(__DIR__)) === realpath($repository->state('code'))) {
            return null;
        }
        $tree = str_replace('\\', '/', dirname(__DIR__, 2));
        $commit = trim(GateGit::run($tree, ['rev-parse', '--short=9', 'HEAD'])['out']);
        $edited = trim(GateGit::run($tree, ['status', '--porcelain', '--', 'tools/gate', 'tools/gate.php'])['out']) !== '';

        return $tree . ($commit === '' ? '' : ' at ' . $commit) . ($edited ? ' with edits' : '');
    }

    /**
     * The folder that holds the gate as the target branch has it, or null when it has none.
     */
    public static function unpacked(string $tree): ?string
    {
        $repository = GateRepository::of($tree);
        $found = GateGit::run($repository->common, ['rev-parse', '--verify', '-q', 'refs/heads/' . $repository->target . ':tools/gate']);
        $object = trim($found['out']);
        if ($found['exit'] !== 0 || $object === '') {
            return null;
        }
        $folder = $repository->state('code') . '/' . $object;
        if (is_file($folder . '/main.php')) {
            return $folder;
        }
        $part = $folder . '.' . getmypid();
        @mkdir($part, 0777, true);
        $index = ['GIT_INDEX_FILE' => $part . '.index'];
        GateGit::out($tree, ['read-tree', $object], $index);
        GateGit::out($tree, ['checkout-index', '-a', '--prefix=' . $part . '/'], $index);
        @unlink($part . '.index');
        if (!@rename($part, $folder)) {
            // Another command unpacked it meanwhile.
            GateFile::removeTree($part);
        }
        if (!is_file($folder . '/main.php')) {
            throw new GateRefusal('the gate of ' . $repository->target . ' could not be unpacked into ' . $folder . '.');
        }

        return $folder;
    }
}
