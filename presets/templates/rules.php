<?php

declare(strict_types=1);

use PresetSite\View\RulesView;
use Site\View\Html;

/**
 * What a preset on this website may hold.
 *
 * @var RulesView $view
 */
?>
<div class="wrap ps-narrow ps-account">
    <h1>Rules for presets</h1>
    <p>Anyone with an account can send a preset for Tabularr’s Media Table, or a tag set for its Title Tags page. Nothing is public until it is approved by hand.</p>

    <h2>What is refused by the checks</h2>
    <ul class="ps-points">
        <li>A file that Import in Tabularr does not take whole, or one above <?= Html::e($view->limit()) ?>.</li>
        <li>A tag set that holds a connection, a link or a send to an app, a safety policy, a rule that is on, or anything that names a library, such as a library or one of its folders.</li>
        <li>An icon that does not come with Tabularr, such as one from an online catalog or a logo set.</li>
        <li>A color that is not one of Tabularr’s own or a HEX value with three or six digits.</li>
        <li>An address or a link, a character that cannot be seen, and a word that mixes two alphabets, in any text of the preset.</li>
        <li>A name that says official, approved, or Tabularr, and one that is only a company’s or a project’s.</li>
    </ul>

    <h2>What is asked of you</h2>
    <ol class="ps-how">
        <li>Use no company’s logo, and no picture of one.</li>
        <li>A name may say what the preset is for, such as “Plex Watch Marks”. It may not read as from or approved by someone.</li>
        <li>Use no title, artist, studio, or person to draw attention. A rule’s value may hold a real word, because that is what it matches.</li>
        <li>Send your own work, or work whose license allows it, and then name its author in the description.</li>
        <li>Write the name and the description in English, and nothing that insults, deceives, or sells.</li>
    </ol>

    <h2>The license you choose</h2>
    <ul class="ps-points">
<?php foreach ($view->licenses() as $license): ?>
        <li><b><?= Html::e($license->label()) ?></b> <?= Html::e($license->sentence()) ?></li>
<?php endforeach; ?>
    </ul>
    <p>A license cannot be taken back from a copy someone already has.</p>

    <h2>What happens then</h2>
    <p>A person from the project looks at each preset by hand. They approve it, put a word right and approve it, or refuse it with a reason, which you read under Your presets. A public preset that breaks a rule is removed, and an account that breaks them again and again is blocked.</p>
    <p>Anyone can report a public preset, without an account. Three reports from different people hide it until someone has looked. If reports turn out to be right, the preset is removed, and an author whose third preset is removed this way is blocked.</p>
    <p>A new version of a public preset goes the same way. The public one stays until the new one is approved, and then stays as a download.</p>
    <h2>Ratings</h2>
    <p>You can give one to five stars to a preset you copied or downloaded while you were signed in, or one whose page you opened with Rate It in Tabularr and marked with I Use This in Tabularr, once your GitHub account is 30 days old. You can change your rating and take it back, and you cannot rate your own preset. A rating shows once there are five. Ratings made together to raise or lower a score do not count.</p>
    <h2>How many at a time</h2>
    <p>You can have 30 presets checked in an hour and send three in a day. Five can wait at once, new versions included, and one while your GitHub account is younger than 30 days. You can rate 60 presets and report five in a day.</p>
</div>
