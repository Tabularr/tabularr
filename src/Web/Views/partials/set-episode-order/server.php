<?php

declare(strict_types=1);

use App\Connections\Registry\Connection;
use App\Web\Presenters\ComboField;

/**
 * The Media Server menu of Set Episode Order, which opens the dialog again on another media server
 * that holds the series. For one series it is the first cell of the strip over the list, which
 * `dialog.php` draws while the series is read and `series.php` once it is, so the menu works while
 * the read runs and after it fails. For several series it stands over the list, where it chooses
 * the server for all of them. It is drawn only where two or more media servers hold the series.
 *
 * @var list<Connection> $serverChoices The media servers that hold the series.
 * @var string $serverChosen The key of the connection shown.
 * @var bool $serverInStrip Whether it is a cell of the strip, for one series.
 */
$serverInStrip ??= false;
$serverField = ComboField::html(
    array_map(static fn(Connection $choice): array => ['value' => $choice->id, 'label' => $choice->name], $serverChoices),
    $serverChosen,
    ['className' => $serverInStrip ? 'combobox--sm' : 'combobox--fit', 'changeEvent' => true],
    ['id' => 'set-episode-order-connection', 'class' => $serverInStrip ? 'so-server' : null, 'data-action-change' => 'set-episode-order.connection'],
);
?>
<?php if ($serverInStrip): ?>
    <div class="so-plan__cell so-plan__server">
        <label class="so-plan__label" for="set-episode-order-connection-input">Media Server</label>
        <?= $serverField ?>
    </div>
<?php else: ?>
    <div class="field" data-set-order-on="choose">
        <label for="set-episode-order-connection-input">Media Server</label>
        <?= $serverField ?>
    </div>
<?php endif; ?>
