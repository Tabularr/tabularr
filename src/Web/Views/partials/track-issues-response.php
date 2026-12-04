<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/** @var array<string,mixed> $issuePayload */
$issuePayload = $issuePayload ?? [];
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-issue-payload><?= ViewEscape::jsonElement($issuePayload) ?></script>
