# Scanning the library

A scan discovers files and fills in what it discovered. This document is the reference for
the settings that decide how far the walk goes, and it is read before any work is added to
the scan path.

## What a scan walks

The walk starts at every library root. It skips the hidden `.tmp/` directory, because a
task's output lives there until it is installed.

| Setting | What it decides |
|---|---|
| `scan.depth` | How deep the walk goes below a root. |
| `scan.follow_links` | Whether a symbolic link is walked. |

Run it from the command line:

```bash
php bin/run.php --run system-library-scan
```

See [the task engine](TASK_ENGINE.md) for what happens after the walk.
