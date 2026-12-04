<?php

declare(strict_types=1);

use Site\Api\RequestSamples;
use Site\Markdown\CodeSpan;
use Site\View\ApiOperationView;
use Site\View\Html;

/**
 * One operation of the API reference: what it takes and answers, and its examples beside it.
 *
 * @var ApiOperationView $view
 */
$operation = $view->operation;
$sections  = [
    'headers'    => ['Headers', $operation['headers']],
    'parameters' => ['Parameters', $operation['parameters']],
    'body'       => ['Body', $operation['body']['fields']],
];
?>
<div class="docs api">
<?php require __DIR__ . '/docs-nav.php'; ?>

    <article class="prose">
        <div class="crumbs"><a href="/api"><?= Html::e($view->sectionTitle()) ?></a><span>/</span><a href="<?= Html::e($view->group->page()->url()) ?>"><?= Html::e($view->group->title) ?></a></div>
        <h1><?= Html::e($operation['summary']) ?></h1>
        <div class="op-line"><span class="verb <?= Html::e(strtolower($operation['method'])) ?>"><?= Html::e($operation['method']) ?></span><span><span class="base">/api/v1</span><?= Html::e($operation['path']) ?></span></div>
        <div class="op-chips">
<?php if ($operation['open']): ?>
            <span class="op-chip">Open to anybody</span>
<?php else: ?>
            <span class="op-chip">Scope <?= CodeSpan::spanHtml($operation['scope']) ?></span>
<?php endif; ?>
<?php if ($operation['idempotent']): ?>
            <span class="op-chip">Takes <?= CodeSpan::spanHtml('Idempotency-Key') ?></span>
<?php endif; ?>
<?php if ($operation['success'] !== 0): ?>
            <span class="op-chip">Answers <?= CodeSpan::spanHtml((string) $operation['success']) ?></span>
<?php endif; ?>
        </div>
        <div class="spec-text"><?= $view->descriptionHtml() ?></div>

<?php foreach ($sections as $id => [$heading, $fields]): ?>
<?php if ($fields !== []): ?>
        <h2 id="<?= Html::e($id) ?>"><?= Html::e($heading) ?></h2>
<?php if ($view->sectionHtml($id) !== ''): ?>
        <div class="spec-text"><?= $view->sectionHtml($id) ?></div>
<?php endif; ?>
        <div class="params">
<?php foreach ($fields as $field): ?>
            <div class="param">
                <div><span class="param-name"><?= Html::e($field['name']) ?></span><span class="type"><?= Html::e($field['type']) ?></span><?php if ($field['required']): ?><span class="req">Required</span><?php endif; ?></div>
                <div>
                    <?= $view->fieldHtml($field) ?>
<?php if ($field['values'] !== []): ?>
                    <div class="def">One of <?php foreach ($field['values'] as $i => $value): ?><?php if ($i > 0): ?>, <?php endif; ?><?= CodeSpan::spanHtml($value) ?><?php endforeach; ?></div>
<?php endif; ?>
<?php if ($field['default'] !== null): ?>
                    <div class="def">Default <?= CodeSpan::spanHtml($field['default']) ?></div>
<?php endif; ?>
                </div>
            </div>
<?php endforeach; ?>
        </div>
<?php endif; ?>
<?php endforeach; ?>

        <h2 id="responses">Responses</h2>
        <div class="params">
<?php foreach ($operation['responses'] as $response): ?>
            <div class="resp">
                <b class="<?= Html::e($response['ok'] ? 'ok' : 'no') ?>"><?= Html::e($response['status']) ?></b>
                <div>
                    <?= $view->responseHtml($response) ?>
<?php if ($response['codes'] !== []): ?>
                    <div class="def">Code <?php foreach ($response['codes'] as $i => $code): ?><?php if ($i > 0): ?>, <?php endif; ?><a href="<?= Html::e($view->errorUrl($code)) ?>"><?= CodeSpan::spanHtml($code) ?></a><?php endforeach; ?></div>
<?php endif; ?>
                </div>
            </div>
<?php endforeach; ?>
        </div>

        <div class="pager">
<?php if ($view->previous !== null): ?>
            <a href="<?= Html::e($view->previous->url()) ?>"><small>Previous</small><b>&#8592; <?= Html::e($view->previous->title) ?></b></a>
<?php else: ?>
            <span></span>
<?php endif; ?>
<?php if ($view->next !== null): ?>
            <a class="next" href="<?= Html::e($view->next->url()) ?>"><small>Next</small><b><?= Html::e($view->next->title) ?> &#8594;</b></a>
<?php endif; ?>
        </div>
    </article>

    <aside class="examples" aria-label="Examples">
        <div class="code">
            <div class="label">Request
                <div class="tabs" role="tablist"><button type="button" role="tab" aria-selected="true" data-tab="curl">curl</button><button type="button" role="tab" aria-selected="false" data-tab="python">Python</button><button class="copy" type="button">Copy</button></div>
            </div>
<pre data-pane="curl" data-lang="shell"><?= $view->curlHtml() ?></pre>
<pre data-pane="python" data-lang="python" hidden><?= $view->pythonHtml() ?></pre>
        </div>
<?php foreach ($operation['examples'] as $example): ?>
        <div class="code">
            <div class="label"><span>Response<span class="st"><?= Html::e($example['label']) ?></span></span><span class="example-title"><?= Html::e($example['summary']) ?></span></div>
<pre data-lang="json"><?= $view->jsonHtml($example['json']) ?></pre>
        </div>
<?php endforeach; ?>
        <p class="examples-note">Every sample calls <?= CodeSpan::spanHtml(RequestSamples::BASE_URL) ?>, with your server's name or address in place of <?= CodeSpan::spanHtml(RequestSamples::HOST) ?>, and an API token in <?= CodeSpan::spanHtml('$TABULARR_TOKEN') ?>.</p>
    </aside>
</div>
