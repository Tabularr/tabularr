<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ViewEscape;

/** @var array<string,mixed> $plan */
$plan = $plan ?? [];
/** @var list<array<string,mixed>> $issues */
$issues = $issues ?? [];
/** @var array<int,string> $regions */
$regions = $regions ?? [];
$error = Cast::toString($error ?? '');
?>
<section class="et-preview-fragment__content"<?= $error !== '' ? ' data-preview-error="' . ViewEscape::escape($error) . '"' : '' ?>>
<?php if ($error !== ''): ?>
    <?= InlineStatus::error($error) ?>
<?php else: ?>
    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-preview-payload><?= ViewEscape::jsonElement([
        'plan' => $plan, 'issues' => $issues, 'regions' => $regions,
        'match_counts' => $matchCounts ?? [], 'skipped' => $skipped ?? [],
    ]) ?></script>
<?php endif; ?>
</section>
