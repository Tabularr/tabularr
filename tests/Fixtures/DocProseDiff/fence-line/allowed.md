# The gate

The gate records the test and static analysis results on both sides of a merge.

Capture the baseline after the merge too:

```bash
php tools/gate.php capture before --clear-phpstan-cache
php tools/gate.php compare before after
```

Exit 1 is a regression.
