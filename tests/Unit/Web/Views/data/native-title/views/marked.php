<?php
// Fixture for CheckedViewRendererTest: a clipped value through ValueTitle, help in a tooltip,
// and an SVG title element, none of which is refused.
use App\Web\Presenters\ValueTitle;
?>
<!DOCTYPE html>
<html lang="en"><head><title>Page</title></head><body>
<span class="name"<?= ValueTitle::attribute('A long file name.mkv') ?>>A long…</span>
<button type="button" data-tooltip="Retries the run." aria-label="Retry">R</button>
<svg viewBox="0 0 1 1"><title>Close</title></svg>
</body></html>
