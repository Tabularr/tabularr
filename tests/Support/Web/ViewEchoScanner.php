<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads every `echo` in the server-rendered views and says, for each one, whether what
 * reaches the browser was escaped, is documented pre-built HTML, or is neither.
 *
 * Infection generates no mutants for `src/Web/Views`. Every statement in a template is top
 * level, and `ExcludeNonMutableCodeVisitor` marks any node that is not inside a function or
 * method as ineligible, so 138 files produce nothing to grade at any settings
 * (docs/TESTING.md "Mutation testing traps", trap 25). Sampling reads a few of the roughly 2,000
 * echoes, and the one unescaped value a sample looks for is what hides in the part nobody read.
 * This walks all of them.
 *
 * A pattern is taught to the scanner only when it is safe by construction, and never by
 * exempting a call site:
 *
 *  - a literal, a number or a class constant, written by an author rather than by a request;
 *  - `htmlspecialchars()` and `htmlentities()`, and the handful of functions whose output
 *    cannot carry markup;
 *  - a cast to a number or a bool, including `Cast::toInt()` and its siblings;
 *  - `json_encode()` with all four `JSON_HEX_*` flags, which is what makes its output inert in
 *    HTML. Without them it is not accepted, because `"`, `&`, `'` and `<` all survive;
 *  - a closure defined in the same file whose body is itself safe by these rules, resolved by
 *    reading the closure rather than by trusting its name. This covers `$esc`, and the same
 *    machinery covers a view's own `$escJs`, `$rv` or `$toggle` helpers with no per-file list
 *    anywhere;
 *  - a variable assigned in the same file from an expression that is safe by these rules, taken
 *    as the worst of all its assignments.
 *
 * Both resolutions run to a fixed point, so a helper built out of another helper is proved
 * through the chain rather than guessed at.
 *
 * Some values are pre-built HTML and must not be escaped, such as a rendered page body handed
 * to a layout or a presenter's already-escaped fragment. Those follow this repository's
 * convention: the name ends in `Html`, and the view documents it in its own `@var` block. The
 * scanner requires both, a name that says it and a docblock that describes it, and reports the
 * value as `documented-raw` rather than as proved. A name ending in `Html` with no `@var` line
 * is not exempt, it is unexplained like anything else.
 *
 * That is the only exemption, it is per-parameter, and it lands in a diff next to the code it
 * excuses. There is no directory allowlist and no list of known safe files, because both grow
 * unreviewed.
 */
final class ViewEchoScanner
{
    public const string ESCAPED        = 'escaped';
    public const string DOCUMENTED_RAW = 'documented-raw';
    public const string UNEXPLAINED    = 'unexplained';

    /**
     * Calls whose result cannot carry markup.
     *
     * The list is fixed and small. Widening it is how a checker like this one stops meaning
     * anything.
     *
     * @var list<string>
     */
    private const array NON_MARKUP_CALLS = [
        'htmlspecialchars',
        'htmlentities',
        'urlencode',
        'rawurlencode',
        'number_format',
        'count',
        'strlen',
        'intdiv',
        'round',
        'floor',
        'ceil',
        'abs',
        'max',
        'min',
    ];

    /**
     * `Cast::toInt()` and friends, the repository's own numeric coercions.
     *
     * `Cast::toString()` is not here, which is why these are listed by name. It coerces without
     * escaping, so it changes a value's type and nothing about its safety, and
     * {@see self::STRING_COERCIONS} handles it as a transparent wrapper.
     *
     * @var list<string>
     */
    private const array NUMERIC_CASTS = ['toInt', 'toFloat', 'toBool'];

    /**
     * Coercions that hand back the same string with a different declared type.
     *
     * Neither escapes and neither can add markup, so the verdict is the verdict of what was
     * handed in. Reading them any other way loses the answer rather than finding a problem. A
     * layout's `Cast::toString($content ?? '')` reads as unexplained while `$content` one line
     * up is documented pre-built HTML, which says nothing about the page and everything about
     * the wrapper.
     *
     * @var list<string>
     */
    private const array STRING_COERCIONS = ['toString'];

    /**
     * Calls that hand back output this scan has already classified.
     *
     * A view that renders a section into a buffer and echoes it later is echoing its own echoes.
     * `$aboutSectionHtml = Cast::toString(ob_get_clean())` on the Status page is one. Every echo
     * into the buffer was read on its way in and carries its own row in this scan, so the buffer
     * cannot be less safe than the file that filled it.
     *
     * @var list<string>
     */
    private const array OWN_OUTPUT_CALLS = ['ob_get_clean', 'ob_get_contents'];

    /**
     * The `json_encode()` flags that together make its output inert inside HTML.
     *
     * All four are required. `JSON_HEX_TAG` alone still emits `"` and `&`, which is enough
     * to break out of an attribute.
     *
     * @var list<string>
     */
    private const array JSON_HTML_SAFE_FLAGS = ['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'];

    /**
     * Classes whose whole job is to hand a view author-controlled markup.
     *
     * There is one, and it earns its place by construction. {@see \App\Web\Config\Icon} is an
     * enum, so `Icon::Close->classes()` can only return two of its own constants and `->html()`
     * wraps them in a fixed `<i>`. Its `$extra` argument can be anything, so a call is accepted
     * only when its arguments are themselves safe.
     *
     * @var list<string>
     */
    private const array CONSTANT_MARKUP_PRODUCERS = ['Icon'];

    /**
     * Members whose value is markup the declaring class builds, escaping every variable part of
     * it, so a read of one is safe whatever it was handed.
     *
     * Each one was read rather than assumed. `DateFormatter::eventHtml()` and
     * `DateFormatter::weekdayDateHtml()` build their element through one private helper that runs
     * `htmlspecialchars()` over the visible text, the title and the fallback, and the only
     * unescaped part is a `gmdate()` of an integer. `SettingsDefaultHint` escapes every
     * interpolation in its constructor. `Icon::classes()` returns two of the enum's own
     * constants.
     *
     * A name is matched, because a view holds `$dateFormatter` and not its class. That is the
     * weak spot, and it is pinned.
     * {@see \Tests\Unit\Web\Views\ViewEchoScannerTrustedMembersTest} fails the build if any of
     * these names stops being declared once, in the class named here, which catches a second
     * and unescaping `eventHtml()` the day somebody writes it.
     *
     * @var array<string, class-string>
     */
    private const array ESCAPED_MARKUP_MEMBERS = [
        'eventHtml'             => \App\Core\Utils\DateFormatter::class,
        'weekdayDateHtml'       => \App\Core\Utils\DateFormatter::class,
        'hintHtml'              => \App\Web\Presenters\SettingsDefaultHint::class,
        'inputAttributesHtml'   => \App\Web\Presenters\SettingsDefaultHint::class,
        'wrapperAttributesHtml' => \App\Web\Presenters\SettingsDefaultHint::class,
        'classes'               => \App\Web\Config\Icon::class,
        // Dashboard badges escape their titles, and run links interpolate only integer ids.
        'catchUpBadge'          => \App\Web\Presenters\TaskDashboardRowPresenter::class,
        'dryRunBadge'           => \App\Web\Presenters\TaskDashboardRowPresenter::class,
        'reviewedBadge'         => \App\Web\Presenters\TaskDashboardRowPresenter::class,
        'runLink'               => \App\Web\Presenters\TaskDashboardRowPresenter::class,
        // A control's help and the reason an option is off escape their words, and the rest is
        // the help icon and a random hex id.
        'hoverAttributeHtml'    => \App\Web\Presenters\ControlHelp::class,
        'helpIconHtml'          => \App\Web\Presenters\ControlHelp::class,
        'controlAttributesHtml' => \App\Web\Presenters\OptionReason::class,
        'reasonHtml'            => \App\Web\Presenters\OptionReason::class,
        // A help tip escapes its key, title and every paragraph, and its button is fixed.
        'tipHtml'               => \App\Web\Presenters\HelpTipCallout::class,
        // A bar list escapes its title, every label and every href, and the rest is counts,
        // shares and the progress and spinner presenters.
        'setHtml'               => \App\Web\Presenters\LibraryBandSets::class,
        // A growth chart escapes every label, tip, and href, and the rest is figures and a
        // fixed SVG of computed coordinates.
        'addedChartHtml'        => \App\Web\Presenters\LibraryGrowth::class,
        'historyChartHtml'      => \App\Web\Presenters\LibraryGrowth::class,
        // The claim command escapes the whole command and then writes each carriage return as
        // `&#13;`, which a copy keeps and HTML would otherwise read as a line break.
        'commandHtml'           => \App\Web\Presenters\ClaimCodePlace::class,
        // A feature's lead is drawn by `Feature::wordsHtml()`, which escapes the whole lead and
        // then marks the escaped page names and links the escaped name of the presets website.
        'leadHtml'              => \App\Web\Config\Feature::class,
        // An area's link escapes the area's address and its name, and the rest is fixed.
        'linkHtml'              => \App\Web\Presenters\MatchesArea::class,
        // These sentences are fixed words around the names they mark through OptionName::html(),
        // which escapes each name, and the renumbered note also escapes the server and the count.
        'purposeHtml'             => \App\Web\Presenters\MatchesArea::class,
        'areaPurposeHtml'         => \App\Web\Presenters\ReviewMatchesQuery::class,
        'matchesNoteHtml'         => \App\Web\Presenters\MatchesNote::class,
        // Reorder Files' line under its list is fixed words around a count and Auto Match by Title, which OptionName::html() marks.
        'nothingMovesHtml'        => \App\Web\Presenters\ReorderFilesDialog::class,
        // A sentence that names episode orders escapes each part, and wraps each name in a fixed span.
        'namedHtml'               => \App\Web\Presenters\OrderNamedText::class,
        'renumberedNoteHtml'      => \App\Web\Presenters\RenumberedNote::class,
        'shortcutDescriptionHtml' => \App\Web\Config\KeyboardShortcut::class,
        'emptyLineHtml'           => \App\Web\Setup\FirstScanEstimate::class,
        'stepLeadHtml'            => \App\Web\Setup\SetupStep::class,
        // The line above a list of each task's value writes only counts it escapes and the
        // words On and Off, and the rest is fixed.
        'countsHtml'              => \App\Web\Presenters\TaskOptionValues::class,
        // The heading of the column of what Tabularr knows of a title escapes its text and its tooltip.
        'headingHtml'             => \App\Web\Presenters\InTabularrHeading::class,
        // An app's icon in Used By escapes its logo key and its tooltip, and its classes, the
        // spinner, and the failure's mark are fixed.
        'appIconHtml'             => \App\Web\Presenters\EpisodeOrderUser::class,
        // The same icon in a span, or in a link to the series in that app, escapes the link's
        // address and its tooltip, and its classes and its target are fixed.
        'usedByHtml'              => \App\Web\Presenters\EpisodeOrderUser::class,
        'elsewhereHtml'           => \App\Web\Presenters\EpisodeOrderUser::class,
        // The check box of a file or a unit a finished dry run found escapes the name in its
        // label and its row as a JSON attribute, and the run's number is an integer.
        'fileBoxHtml'             => \App\Web\Presenters\FoundFilesChoice::class,
        'unitBoxHtml'             => \App\Web\Presenters\FoundFilesChoice::class,
    ];

    /**
     * Static calls that escape every argument they are given.
     *
     * The same footing as {@see self::CONSTANT_MARKUP_PRODUCERS}, one step stricter. These do
     * not merely produce constant markup. They run `htmlspecialchars()` over the one value they
     * take, so a call site needs no argument check. The same test pins them as the members
     * above.
     *
     * @var array<string, class-string>
     */
    private const array ESCAPING_STATIC_CALLS = [
        'ViewEscape::escape' => \App\Web\Presenters\ViewEscape::class,
        // A row's heading escapes the row's name, and its tooltip is a fixed sentence.
        'InTabularrHeading::rowHeading' => \App\Web\Presenters\InTabularrHeading::class,
        'ViewEscape::path' => \App\Web\Presenters\ViewEscape::class,
        // A name, a list of names, and a shown path escape each value inside fixed isolating
        // `<bdi>` tags, and a list joins them with fixed words.
        'ViewEscape::name' => \App\Web\Presenters\ViewEscape::class,
        'ViewEscape::nameList' => \App\Web\Presenters\ViewEscape::class,
        'ViewEscape::shownPath' => \App\Web\Presenters\ViewEscape::class,
        // A name in an element of text alone escapes the name with the isolating marks around it.
        'ViewEscape::textName' => \App\Web\Presenters\ViewEscape::class,
        'ViewEscape::jsonAttribute' => \App\Web\Presenters\ViewEscape::class,
        // A choice's effect and a permission's sentence are fixed words around the names they
        // mark through OptionName::html(), and their one argument is an enum case.
        'OpeningRuleText::choiceEffectHtml' => \App\Web\Presenters\OpeningRuleText::class,
        'ConnectionChangeHelp::sentenceHtml' => \App\Web\Presenters\ConnectionChangeHelp::class,
        'SettingsUnitChip::html' => \App\Web\Presenters\SettingsUnitChip::class,
        // A chip whose 0 means something of its own escapes its unit, that meaning, and the one it shows.
        'SettingsUnitChip::withZeroLabel' => \App\Web\Presenters\SettingsUnitChip::class,
        // A view's icon escapes the classes of the one view it is given inside a fixed tag.
        'MediaViewIcon::html' => \App\Web\Presenters\MediaViewIcon::class,
        // A name's mark escapes the one name it is given inside a fixed span.
        'OptionName::html' => \App\Web\Presenters\OptionName::class,
        // A list of names marks and isolates each name as ViewEscape::name() does, joined by fixed words.
        'OptionName::names' => \App\Web\Presenters\OptionName::class,
        // A text's marks escape the text around each mark and the name inside it.
        'OptionName::keepMarks' => \App\Web\Presenters\OptionName::class,
        // A flag's image escapes its glyph as the alt text, its source, and its title.
        'FlagIcon::renderFlagImg' => \App\Web\Presenters\FlagIcon::class,
        // An extension field's host escapes its id, its class, its suggested value and the
        // JSON that carries its name, values and label.
        'ExtensionListField::html' => \App\Web\Presenters\ExtensionListField::class,
        // A language field's host escapes its id and its class, and carries everything else in
        // the JSON that ViewEscape::jsonAttribute() escapes.
        'LanguageListField::html' => \App\Web\Presenters\LanguageListField::class,
        // The OR line escapes the name and the value of every attribute it is given, and the
        // rest is fixed.
        'OrDivider::html' => \App\Web\Presenters\OrDivider::class,
        // The Metadata line escapes each source's name and tooltip, draws a linked name through
        // ProviderCredit::link(), which escapes its words and its address, and the rest is fixed.
        'MetadataSourcesLine::partsHtml' => \App\Web\Presenters\MetadataSourcesLine::class,
        // A growth chart's switch escapes its label, its group, and each choice and its name.
        'GrowthChart::switchHtml' => \App\Web\Presenters\GrowthChart::class,
        'StyleCascade::importRule' => \App\Web\Presenters\StyleCascade::class,
        'ViewEscape::jsonElement' => \App\Web\Presenters\ViewEscape::class,
        'ViewEscape::jsonScript' => \App\Web\Presenters\ViewEscape::class,
        // It takes words rather than markup, one string or one per line, and escapes each of
        // them plus the heading.
        'HelpIcon::popover' => \App\Web\Presenters\HelpIcon::class,
        'HelpIcon::shortName' => \App\Web\Presenters\HelpIcon::class,
        // A file name escapes each part it may break between, and its extension.
        'FileNameText::html' => \App\Web\Presenters\FileNameText::class,
        'FileNameText::name' => \App\Web\Presenters\FileNameText::class,
        // A name cut in the middle escapes both of its parts.
        'MiddleCut::html' => \App\Web\Presenters\MiddleCut::class,
        // The parts of a line escape each part inside a fixed span, and a space joins them.
        'LineParts::html' => \App\Web\Presenters\LineParts::class,
        // A clipped value's title escapes the value, and the mark after it is fixed.
        'ValueTitle::attribute' => \App\Web\Presenters\ValueTitle::class,
        // Only `render()`. Its sibling `plain()` takes two already-rendered-markup
        // parameters, so its call sites document what they pass instead.
        'TitleTagChip::render' => \App\Web\Presenters\TitleTagChip::class,
        // The brand mark escapes the one type it is given, and draws its logo through Logo.
        'ServiceMark::html' => \App\Web\Presenters\ServiceMark::class,
        // A tag row's attributes escape each name and value, and its menu escapes its id and
        // kind and carries its options in the JSON that ViewEscape::jsonAttribute() escapes.
        'TagRowMenu::attributeHtml' => \App\Web\Presenters\TagRowMenu::class,
        'TagRowMenu::html' => \App\Web\Presenters\TagRowMenu::class,
        // A connection's tag name escapes the one name it is given, in its value title and its
        // fixed token.
        'TagRemoteName::html' => \App\Web\Presenters\TagRemoteName::class,
        // A library's Default View escapes each id, name, value, and label, and draws each
        // view's icon through MediaViewIcon.
        'LibraryDefaultViewControl::html' => \App\Web\Presenters\LibraryDefaultViewControl::class,
        // A sentence of Metadata Matches escapes the whole sentence, then links each escaped area
        // name after "under" through the area's own link, which escapes its address and name.
        'MatchesArea::sentenceHtml' => \App\Web\Presenters\MatchesArea::class,
        // An Undo button whose values come from a JSON object, which the class escapes.
        'FirstSourceUndo::html' => \App\Web\Presenters\FirstSourceUndo::class,
        // A notification target's mark escapes its kind's initial and its group's icon
        // classes, and draws its logo through Logo.
        'NotificationTargetMark::html' => \App\Web\Presenters\NotificationTargetMark::class,
        // A logo escapes its key, its accessible label and its classes, and draws nothing
        // for a key with no logo.
        'Logo::html' => \App\Web\Presenters\Logo::class,
        // Tabularr's own logo escapes its class and names itself, and its favicon links
        // escape every URL they draw, so neither takes markup.
        'Brand::logoHtml' => \App\Web\Presenters\Brand::class,
        'Brand::faviconHtml' => \App\Web\Presenters\Brand::class,
        // A file's icon reads only the extension of the name it is given, and escapes the
        // glyph, the color and the icon URL its spec resolves to.
        'FileIcon::forFile' => \App\Web\Presenters\FileIcon::class,
        // A track flag's toggle escapes its classes, its tooltip and every checkbox
        // attribute, and its glyph and name are the enum case's own.
        'TrackFlag::toggle' => \App\Web\Presenters\TrackFlag::class,
        // App references escape their URL, visible label and accessible label.
        'AppLink::html' => \App\Web\Presenters\AppLink::class,
        // Read NFO Files' description for new paths is a fixed sentence around AppLink::html().
        'NewPathNfoChoice::descriptionHtml' => \App\Web\Presenters\NewPathNfoChoice::class,
        // The last line of Metadata Choices is a fixed sentence around AppLink::html().
        'MetadataChoicesDialog::defaultsNoteHtml' => \App\Web\Presenters\MetadataChoicesDialog::class,
        // A settings menu link escapes its label and its address.
        'SettingsNavLink::html' => \App\Web\Presenters\SettingsNavLink::class,
        // A Library Access link is `AppLink::html()` to the switch, and its notice escapes the
        // consequence and draws it in a callout whose tone and icon are enum cases.
        'LibraryAccessLink::html' => \App\Web\Presenters\LibraryAccessLink::class,
        'LibraryAccessLink::callout' => \App\Web\Presenters\LibraryAccessLink::class,
        // A row menu's attributes escape the list's name, the row's name, the URL, and the
        // paths' JSON, which RowMenuTest pins.
        'RowMenu::row' => \App\Web\Presenters\RowMenu::class,
        'RowMenu::paths' => \App\Web\Presenters\RowMenu::class,
        'RowMenu::pathsUrl' => \App\Web\Presenters\RowMenu::class,
        // The Posters view's footer escapes the counts and nouns it is given.
        'PostersSummary::html' => \App\Web\Presenters\PostersSummary::class,
        // The message is escaped before its page is linked, which HeldLibrariesLinkTest pins.
        'HeldLibrariesLink::html' => \App\Web\Presenters\HeldLibrariesLink::class,
        // The held answers' sentence marks the two button names through OptionName::html() and
        // escapes the words of each case, which HeldLibrariesSayWhichAnswerIsForWhatTest pins.
        'HeldLibrariesPanel::choiceHtml' => \App\Web\Presenters\HeldLibrariesPanel::class,
        // A settings choice escapes its name, label, every value, choice name and effect, and
        // the rest is fixed radio, label and span markup.
        'SettingsChoice::html' => \App\Web\Presenters\SettingsChoice::class,
        // The folder naming hint takes no argument, and escapes the app name and every guide's
        // name and URL it draws.
        'FolderNamingHint::html' => \App\Web\Presenters\FolderNamingHint::class,
        // A filter's words are constants and its one value is escaped or a formatted count.
        'TagFilterText::html' => \App\Web\Presenters\TagFilterText::class,
        // The tag sync dialog's switch and post-back escape every name, value and target
        // they take, and the post-back's values pass through `ViewEscape::jsonAttribute()` first.
        'TagSyncDialogPresenter::toggleHtml' => \App\Web\Presenters\TagSyncDialogPresenter::class,
        'TagSyncDialogPresenter::postBackAttributes' => \App\Web\Presenters\TagSyncDialogPresenter::class,
        // A dialog's title, icon badge and close button escape the words, id, classes, label
        // and attributes they take. The title's icon is an enum case or a class list, and a
        // class list is escaped into the attribute.
        'ModalChrome::title' => \App\Web\Presenters\ModalChrome::class,
        'ModalChrome::titleIcon' => \App\Web\Presenters\ModalChrome::class,
        'ModalChrome::close' => \App\Web\Presenters\ModalChrome::class,
        // The help button escapes its topic and draws a fixed label and glyph, in a dialog's
        // header and in a page's.
        'ModalChrome::help' => \App\Web\Presenters\ModalChrome::class,
        'HelpButton::topbar' => \App\Web\Presenters\HelpButton::class,
        // Learn More escapes its topic and draws a fixed label.
        'LearnMore::html' => \App\Web\Presenters\LearnMore::class,
        // A combobox host escapes its options, its value, its configuration, and every attribute
        // name and value it takes into the `data-combo` JSON and the host's attributes. The one
        // markup argument is attributes a builder wrote through its own escaping helper.
        'ComboField::html' => \App\Web\Presenters\ComboField::class,
        // A date or time field escapes its value, its limits, its classes, and every attribute
        // name and value it takes, and its button draws a fixed glyph.
        'DateField::html' => \App\Web\Presenters\DateField::class,
        // A switch escapes its caption, its classes and every attribute name and value it
        // takes, and has no parameter that is markup.
        'ToggleSwitch::html' => \App\Web\Presenters\ToggleSwitch::class,
        'ToggleSwitch::setting' => \App\Web\Presenters\ToggleSwitch::class,
        // A search field's box escapes its classes and every attribute name and value it
        // takes, and its end is a fixed closing tag.
        'SearchField::open' => \App\Web\Presenters\SearchField::class,
        'SearchField::close' => \App\Web\Presenters\SearchField::class,
        // A badge escapes its label, element, classes and every attribute name and value it
        // takes, and its tone and icon are enum cases. Its end is a closing tag of the
        // escaped element.
        'Badge::html' => \App\Web\Presenters\Badge::class,
        'Badge::open' => \App\Web\Presenters\Badge::class,
        'Badge::close' => \App\Web\Presenters\Badge::class,
        // Several badges as a line of parts, each drawn through `Badge::html()`.
        'Badge::parts' => \App\Web\Presenters\Badge::class,
        // An alert chip is a badge drawn through `Badge::html()`, whose label, tooltip and
        // attributes it escapes, and its tone and icon are enum cases. `action()` draws a button
        // and escapes its label, its tooltip, and every attribute itself.
        'AlertChip::state' => \App\Web\Presenters\AlertChip::class,
        'AlertChip::note' => \App\Web\Presenters\AlertChip::class,
        'AlertChip::action' => \App\Web\Presenters\AlertChip::class,
        // An ID escapes the ID, its shortened text and its band part inside a fixed span.
        'IdNumber::html' => \App\Web\Presenters\IdNumber::class,
        // A callout's start escapes its element, classes and every attribute name and value it
        // takes, and its tone and icon are enum cases. Its end joins the words the view wrote
        // between the two, which the scanner proves on their own, and escapes the element.
        'Callout::open' => \App\Web\Presenters\Callout::class,
        'Callout::close' => \App\Web\Presenters\Callout::class,
        // The Script badge is fixed words drawn through `Badge::html()`.
        'ScriptTaskBadge::html' => \App\Web\Presenters\ScriptTaskBadge::class,
        // The Experimental notice is a fixed badge drawn through `Badge::html()`, and a callout
        // started and ended through `Callout::open()` and `Callout::close()` with fixed classes.
        'ExperimentalNotice::badge' => \App\Web\Presenters\ExperimentalNotice::class,
        // A metadata provider's credit escapes its words, its label, its mark's file and its
        // classes, and a source's link escapes its name, its web address and its tooltip.
        'ProviderCredit::html' => \App\Web\Presenters\ProviderCredit::class,
        'ProviderCredit::link' => \App\Web\Presenters\ProviderCredit::class,
        // A provider's mark in a table heading escapes the provider's name and its logo's file.
        'ProviderMark::html' => \App\Web\Presenters\ProviderMark::class,
        // An ID with its site escapes the site's name, the ID, and the web address, and the rest
        // of its link is fixed markup. An ID under its site's heading escapes the ID, the site's
        // name, and the web address, and its button's icon is an enum case. A site's name alone as
        // the link escapes the site's name, the ID, and the web address too. An ID with its copy
        // slot adds the escaped mark, its escaped hover, and the slot, whose copy text and label
        // CopySlot escapes.
        'SiteIdLink::html' => \App\Web\Presenters\SiteIdLink::class,
        'SiteIdLink::withCopy' => \App\Web\Presenters\SiteIdLink::class,
        'SiteIdLink::siteOnly' => \App\Web\Presenters\SiteIdLink::class,
        'SiteIdLink::idThenButton' => \App\Web\Presenters\SiteIdLink::class,
        // A state dot escapes its label, and its tone is an enum case.
        'StateDot::html' => \App\Web\Presenters\StateDot::class,
        // Key caps escape every key and the none text, and the rest is fixed markup.
        'KeyCaps::html' => \App\Web\Presenters\KeyCaps::class,
        // An empty state escapes its title, hint, line, element, classes and every attribute
        // name and value it takes, and its icon is an enum case. Its end is a closing tag of
        // the escaped element.
        'EmptyState::html' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::line' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::loading' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::busyTitle' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::open' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::close' => \App\Web\Presenters\EmptyState::class,
        // The heading and the line under it escape both, and the group's start and end are fixed tags.
        'EmptyState::text' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::textOpen' => \App\Web\Presenters\EmptyState::class,
        'EmptyState::textClose' => \App\Web\Presenters\EmptyState::class,
        // A hidden line escapes every attribute name and value it takes, and the rest of its
        // start and end is fixed markup.
        'HiddenLine::open' => \App\Web\Presenters\HiddenLine::class,
        'HiddenLine::close' => \App\Web\Presenters\HiddenLine::class,
        // Option lines escape the lead, every name and every effect, and their markup is
        // fixed spans and a button around them. A plain list escapes its lead, every item
        // and the sentence after it the same way.
        'OptionLines::html' => \App\Web\Presenters\OptionLines::class,
        'OptionLines::listHtml' => \App\Web\Presenters\OptionLines::class,
        // The Details to Keep choices are fixed words drawn through `OptionLines::html()`.
        'DetailsKeptWords::choicesHtml' => \App\Web\Presenters\DetailsKeptWords::class,
        // What Detailed adds escapes its title, the class it is given, and its sentence, and its
        // markup is a fixed details element around them.
        'DetailsKeptWords::addsHtml' => \App\Web\Presenters\DetailsKeptWords::class,
        // A text of the Features step escapes the whole text, and then puts the escaped name of
        // each feature's page in `OptionName::html()` and links the escaped name of the presets
        // website, whose address is a constant.
        'Feature::wordsHtml' => \App\Web\Config\Feature::class,
        // A rule's line escapes each choice, browser choice and app name, and its markup is
        // fixed words and spans around them.
        'OpeningRuleText::sentenceHtml' => \App\Web\Presenters\OpeningRuleText::class,
        // A spinner escapes its classes and takes nothing else.
        'Spinner::html' => \App\Web\Presenters\Spinner::class,
        // A status line escapes its message, classes and every attribute name and value it
        // takes, and its tone and icon are enum cases.
        'InlineStatus::html' => \App\Web\Presenters\InlineStatus::class,
        'InlineStatus::error' => \App\Web\Presenters\InlineStatus::class,
        'InlineStatus::markupHtml' => \App\Web\Presenters\InlineStatus::class,
        // An install instruction escapes its lead, each command, its other sentence and each
        // note, and its markup is fixed `<code>` tags around the escaped commands.
        'InstallInstructionPresenter::html' => \App\Web\Presenters\InstallInstructionPresenter::class,
        // A progress bar writes its share as a clamped number, escapes its classes, every
        // attribute name and value and a segment's color, and its tone is an enum case.
        'Progress::html' => \App\Web\Presenters\Progress::class,
        'Progress::segments' => \App\Web\Presenters\Progress::class,
        // A sortable head escapes its label, classes and every attribute name and value it
        // takes, and its arrow is an enum case.
        'DataTable::sortHead' => \App\Web\Presenters\DataTable::class,
        // A column's reserve escapes each text it holds, and a reserve of badges draws each
        // label through `Badge::html()`, so neither takes markup.
        'DataTable::reserve' => \App\Web\Presenters\DataTable::class,
        'DataTable::reserveBadges' => \App\Web\Presenters\DataTable::class,
        // An open-log button's request takes three integer ids, escapes the URL they build
        // and names one of two fixed anchors.
        'TaskLogLink::attributes' => \App\Web\Presenters\TaskLogLink::class,
    ];

    /**
     * Static calls that escape everything except their first argument, which is markup.
     *
     * The call is as safe as that argument, so the scanner classifies the argument in its
     * place. `ModalChrome::titleHtml()` wraps a title that leads with a tag chip or a service
     * mark, and the view builds that markup from calls this scanner already proves.
     * `Callout::html()` wraps a body the view escaped, and only joins its words.
     * `NoBreakText::html()` joins the words of markup the view escaped and adds nothing else.
     *
     * @var array<string, class-string>
     */
    private const array MARKUP_ARGUMENT_STATIC_CALLS = [
        'ModalChrome::titleHtml' => \App\Web\Presenters\ModalChrome::class,
        'Callout::html' => \App\Web\Presenters\Callout::class,
        'NoBreakText::html' => \App\Web\Presenters\NoBreakText::class,
    ];

    /**
     * `$name => [the flag constants it was built from]`, for the file being classified.
     *
     * @var array<string, list<string>>
     */
    private static array $flagSymbols = [];

    /**
     * Scan a directory of views.
     *
     * @return list<array{file: string, line: int, expression: string, verdict: string}>
     */
    public static function scan(string $viewsDir): array
    {
        $rows  = [];
        $files = self::files($viewsDir);

        // A partial does not define the helpers it uses. `partials/settings/media-table/
        // section-*.php` are included from a page that has already built `$esc`, `$val`, `$adv`
        // and `$toggle`, so read on their own they look like calls to nothing. The helpers are
        // resolved across the whole view tree first, and a name defined in more than one file
        // takes the worst of those definitions, so an inherited helper is never assumed safer
        // than some other file's version of it.
        //
        // Two passes, because the pass that collects the inherited helpers also needs them. A
        // page assigns `$csrfEsc = $esc($csrfToken)` using an `$esc` that another file defines.
        // Read with no inherited map, that page contributes an unexplained `$csrfEsc` to the
        // shared map, and the worst-definition rule spreads it to every partial that only uses
        // the name. The first round resolves the helpers, the second re-reads every file with
        // them in hand.
        $inherited = [];
        for ($pass = 0; $pass < 2; $pass++) {
            $seed      = $inherited;
            $inherited = [];
            foreach ($files as $file) {
                $code              = (string) file_get_contents($file->getPathname());
                self::$flagSymbols = self::flagSymbolsIn($code);
                $resolved          = self::resolveSymbols($code, self::documentedRawNames($code), $seed);
                foreach ($resolved as $name => $verdict) {
                    $inherited[$name] = isset($inherited[$name])
                        ? self::worst($inherited[$name], $verdict)
                        : $verdict;
                }
            }
        }

        foreach ($files as $file) {
            $code     = (string) file_get_contents($file->getPathname());
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($viewsDir) + 1));

            self::$flagSymbols = self::flagSymbolsIn($code);

            $rawNames = self::documentedRawNames($code);

            // Seeded with the inherited helpers rather than merged with them afterwards. A
            // partial that assigns `$csrfEsc = $esc($csrfToken)` is using an `$esc` some page
            // above it defined. Resolved without that, its own `$csrfToken` comes out
            // unexplained, and `+ $inherited` then keeps the local answer because `+` favors
            // the left operand. Nine echoes across four files are reported for a value that was
            // escaped two lines up.
            $symbols = self::resolveSymbols($code, $rawNames, $inherited) + $inherited;

            foreach (self::echoesIn($code) as $echo) {
                $rows[] = [
                    'file'       => $relative,
                    'line'       => $echo['line'],
                    'expression' => $echo['text'],
                    'verdict'    => $echo['misplacedJsonAttribute']
                        ? self::UNEXPLAINED
                        : self::classify($echo['tokens'], $symbols, $rawNames),
                ];
            }
        }

        return $rows;
    }

    /**
     * The flag constants each variable in this file was built from, as in
     * `$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | …`, so `json_encode($x, $jsonFlags)` is judged
     * on what the variable holds rather than on it being a variable.
     *
     * Only bare constant names joined by `|` are read. Anything else resolves to no flags,
     * which fails the check rather than passing it.
     *
     * @return array<string, list<string>>
     */
    private static function flagSymbolsIn(string $code): array
    {
        $flags = [];

        foreach (self::assignmentsIn($code) as $name => $expressions) {
            foreach ($expressions as $expression) {
                $names = [];
                $ok    = true;

                foreach ($expression['tokens'] as [$id, $text]) {
                    if ($id === T_STRING) {
                        $names[] = $text;

                        continue;
                    }
                    if ($id !== '|') {
                        $ok = false;

                        break;
                    }
                }

                if ($ok && $names !== []) {
                    $flags[$name] = $names;
                }
            }
        }

        return $flags;
    }

    /** @return list<SplFileInfo> */
    private static function files(string $dir): array
    {
        $found = [];
        /** @var iterable<SplFileInfo> $it */
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = $file;
            }
        }

        usort($found, static fn(SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()));

        return $found;
    }

    /**
     * The names this file documents as pre-built HTML.
     *
     * Both halves are required. The name has to end in `Html`, the repository's convention for
     * a value that is already markup, and the file has to describe it in a `@var` or `@param`
     * line. Either alone is a name or a comment. Together they are a decision somebody wrote
     * down.
     *
     * `@param` counts because that is where most of these live. A view's pre-rendered inputs are
     * declared in the header block the controller fills, as in `@param string
     * $healthSectionHtml pre-rendered partials/settings/status/health.php`, and a view's own block helper
     * documents at the parameter the one argument it prints raw. Reading only `@var` reports a
     * value documented in the place the repository documents it, which teaches authors to add a
     * second, redundant `@var` line.
     *
     * @return list<string> names without the leading `$`, so array keys match too
     */
    public static function documentedRawNames(string $code): array
    {
        $documented = [];

        // The whole docblock is read, not one line of it. A view's `@var` for a section list
        // runs to a dozen lines and names `beforeHtml`, `noticeHtml` and `statusHtml` deep
        // inside an array shape. Reading only the `@var` line finds two names in 138 files.
        foreach (token_get_all($code) as $token) {
            if (!is_array($token) || $token[0] !== T_DOC_COMMENT) {
                continue;
            }
            if (!str_contains($token[1], '@var') && !str_contains($token[1], '@param')) {
                continue;
            }

            if (preg_match_all('/\$?([A-Za-z_][A-Za-z0-9_]*Html)\b/', $token[1], $names) !== false) {
                foreach ($names[1] as $name) {
                    $documented[$name] = true;
                }
            }
        }

        return array_keys($documented);
    }

    /**
     * Every echo in the file, as its expression tokens.
     *
     * Tokenized rather than matched with a regex. An `echo` inside a string literal or a
     * comment is not an echo, and `?>` inside a string does not end one.
     *
     * @return list<array{line: int, text: string, tokens: list<array{0: int|string, 1: string}>, misplacedJsonAttribute: bool}>
     */
    private static function echoesIn(string $code): array
    {
        $tokens = token_get_all($code);
        $count  = count($tokens);
        $echoes = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || ($token[0] !== T_OPEN_TAG_WITH_ECHO && $token[0] !== T_ECHO)) {
                continue;
            }

            [$expression, $text, $end] = self::readExpression($tokens, $i + 1);

            if ($expression !== []) {
                $echoes[] = [
                    'line' => $token[2],
                    'text' => trim($text),
                    'tokens' => $expression,
                    'misplacedJsonAttribute' => self::misplacedJsonAttribute($tokens, $i, $expression),
                ];
            }

            $i = $end;
        }

        return $echoes;
    }

    /**
     * Checks direct JSON attribute echoes against the adjacent literal markup.
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param list<array{0: int|string, 1: string}> $expression
     */
    private static function misplacedJsonAttribute(array $tokens, int $echoIndex, array $expression): bool
    {
        if (count(self::emittedOperands($expression)) !== 1) {
            // Concatenated markup leaves the quote context unknown.
            return false;
        }

        $hasCall = false;
        foreach ($expression as $index => [$id, $text]) {
            if (self::isName($id) && in_array(ltrim($text, '\\'), ['ViewEscape', \App\Web\Presenters\ViewEscape::class], true)
                && ($expression[$index + 1][0] ?? null) === T_DOUBLE_COLON
                && strcasecmp($expression[$index + 2][1] ?? '', 'jsonAttribute') === 0
                && ($expression[$index + 3][0] ?? null) === '(') {
                $hasCall = true;
                break;
            }
        }
        if (!$hasCall) {
            return false;
        }

        for ($index = $echoIndex - 1; $index >= 0; $index--) {
            $token = $tokens[$index];
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_ECHO || $token[0] === T_OPEN_TAG_WITH_ECHO) {
                // A preceding dynamic echo may open or close an attribute.
                return false;
            }
            if ($token[0] === T_INLINE_HTML) {
                $quote = self::attributeQuote($token[1]);
                return $quote !== null && $quote !== '"';
            }
        }

        return true;
    }

    /** Returns the open attribute quote, an empty string outside an attribute, or null for an incomplete fragment. */
    private static function attributeQuote(string $html): ?string
    {
        $context = null;
        foreach (str_split($html) as $character) {
            if ($context === '"' || $context === "'") {
                if ($character === $context) {
                    $context = 'tag';
                }
                continue;
            }
            if ($character === '<') {
                $context = 'tag';
            } elseif ($character === '>') {
                $context = 'text';
            } elseif ($context === 'tag' && ($character === '"' || $character === "'")) {
                $context = $character;
            }
        }

        return match ($context) {
            'tag', 'text' => '',
            default => $context,
        };
    }

    /**
     * Read one statement's tokens, stopping at `;` or a closing tag.
     *
     * @param  list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: list<array{0: int|string, 1: string}>, 1: string, 2: int}
     */
    private static function readExpression(array $tokens, int $from): array
    {
        $expression = [];
        $text       = '';
        $count      = count($tokens);
        $index      = $from;
        $depth      = 0;

        for (; $index < $count; $index++) {
            $next = $tokens[$index];

            if (is_string($next)) {
                // Only a `;` at depth zero ends the statement. A closure assigned to a helper,
                // as in `$toggle = static function (…) { $n = …; return …; };`, is full of
                // them, and stopping at the first one truncates the assignment before its
                // `return`, so the helper resolves to nothing and every call to it is reported.
                // Braces, brackets and parens all nest here for that reason.
                if ($next === ';' && $depth === 0) {
                    break;
                }

                if ($next === '(' || $next === '[' || $next === '{') {
                    $depth++;
                } elseif ($next === ')' || $next === ']' || $next === '}') {
                    $depth--;
                }

                $expression[] = [$next, $next];
                $text        .= $next;

                continue;
            }

            // `#[Attr]` is one token for the opening bracket and a plain `]` for the close, so
            // a helper with an attributed parameter, such as the Security page's
            // `#[\SensitiveParameter] ApiToken $token`, drives the depth negative, and the
            // first `;` inside the closure body then ends the assignment. The helper is dropped
            // and both of its call sites reported.
            if ($next[0] === T_CURLY_OPEN || $next[0] === T_DOLLAR_OPEN_CURLY_BRACES || $next[0] === T_ATTRIBUTE) {
                $depth++;
            }

            // Only at depth zero. A view's block helper drops out of PHP, writes its markup as
            // template text, comes back in and returns the buffer. Stopping at that first
            // closing tag truncates the assignment before its `return`, so the helper is never
            // recorded and every call to it is reported. The Security page has two such
            // helpers.
            //
            // Spelling the tag out here would end this file's PHP block from inside a comment.
            if ($next[0] === T_CLOSE_TAG) {
                if ($depth === 0) {
                    break;
                }

                continue;
            }
            if ($next[0] === T_OPEN_TAG || $next[0] === T_OPEN_TAG_WITH_ECHO) {
                continue;
            }
            if ($next[0] === T_COMMENT || $next[0] === T_DOC_COMMENT) {
                continue;
            }
            if ($next[0] === T_WHITESPACE) {
                $text .= ' ';

                continue;
            }

            $expression[] = [$next[0], $next[1]];
            $text        .= $next[1];
        }

        return [$expression, $text, $index];
    }

    /**
     * Classify every `$name = …` in the file, to a fixed point.
     *
     * A view builds its helpers at the top and uses them below, and a helper is often built out
     * of another one, as in `$escPick($showPath($p))`. One pass would judge the inner helper
     * before it had been resolved, so this repeats until nothing changes. The round count is
     * bounded so a cycle cannot spin.
     *
     * The file's documented pre-built-HTML names are visible here, not only at the echoes. A
     * view's block helper takes markup somebody else already escaped, such as `$row($label,
     * $desc, $valueHtml)` on the Status page. Without this, its body classifies that parameter
     * as unexplained, every call to the helper is reported, and the documentation at the
     * parameter means nothing.
     *
     * @param  list<string>          $rawNames names this file documents as pre-built HTML
     * @param  array<string, string>  $seed     helpers inherited from the rest of the tree
     * @return array<string, string> name (with `$`) => verdict
     */
    private static function resolveSymbols(string $code, array $rawNames, array $seed = []): array
    {
        $assignments = self::assignmentsIn($code);
        $symbols     = $seed;

        // Every name this file assigns starts proved, and the rounds below lower it. Starting
        // each one unknown, which classifies as unexplained, makes a name built partly out of
        // itself permanently unexplained. `$lbl` in the library panel is escaped, then wrapped
        // in a link that contains `$lbl`, and read pessimistically the first round reports the
        // wrapping and every later round reports the report. A direct unsafe operand still
        // lowers a name on the first round, so nothing is hidden, and only a cycle that is safe
        // apart from itself settles as safe.
        foreach (array_keys($assignments) as $name) {
            $symbols[$name] = self::ESCAPED;
        }

        for ($round = 0; $round < 8; $round++) {
            $changed = false;

            foreach ($assignments as $name => $expressions) {
                $verdict = self::ESCAPED;
                foreach ($expressions as $expression) {
                    // A helper's parameters are bound unsafe while its body is judged, which is
                    // what makes `$esc($anything)` provable. If the body still classifies as
                    // escaped when every parameter holds the worst possible value, the helper
                    // escapes whatever it is handed, so its call sites need no argument check.
                    // A helper that concatenates a parameter into markup fails here, and every
                    // call to it is reported.
                    $bound = $symbols;
                    foreach ($expression['params'] as $parameter) {
                        // A parameter the helper documents as pre-built HTML is the exception.
                        // A block helper exists to wrap markup somebody else escaped, and
                        // `@param string $valueHtml` at the parameter is the same decision, in
                        // the same place, as the `@var` a view puts on a value its controller
                        // pre-rendered. It lands as documented-raw rather than as proved. The
                        // helper is trusted for that one argument and still has to escape every
                        // other parameter, which the binding here keeps enforcing.
                        $bound[$parameter] = in_array(substr($parameter, 1), $rawNames, true)
                            ? self::DOCUMENTED_RAW
                            : self::UNEXPLAINED;
                    }

                    $verdict = self::worst($verdict, self::classify($expression['tokens'], $bound, $rawNames));
                }

                if (($symbols[$name] ?? null) !== $verdict) {
                    $symbols[$name] = $verdict;
                    $changed        = true;
                }
            }

            if (!$changed) {
                break;
            }
        }

        // Only what this file assigns. The seed goes back in at the call site, where a
        // locally assigned name is meant to win over an inherited one of the same name.
        return array_intersect_key($symbols, $assignments);
    }

    /**
     * Every top-level `$name = <expression>;` in the file, keyed by name.
     *
     * A closure assignment is reduced to what it returns, which is the arrow-function body or
     * every `return` in a block body, because that is what reaches the page when the helper is
     * called. A compound assignment with `.=` is read the same way, and the receiving name ends
     * up as the worst of everything written into it.
     *
     * @return array<string, list<array{tokens: list<array{0: int|string, 1: string}>, params: list<string>}>>
     */
    private static function assignmentsIn(string $code): array
    {
        $tokens      = token_get_all($code);
        $count       = count($tokens);
        $assignments = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (!is_array($token) || $token[0] !== T_VARIABLE) {
                continue;
            }

            $next = self::nextMeaningful($tokens, $i + 1);
            if ($next === null) {
                continue;
            }

            [$nextIndex, $nextToken] = $next;
            $isAssign = $nextToken === '=' || (is_array($nextToken) && $nextToken[0] === T_CONCAT_EQUAL);
            if (!$isAssign) {
                continue;
            }

            [$expression, , $end] = self::readExpression($tokens, $nextIndex + 1);

            foreach (self::returnedExpressions($expression) as $returned) {
                $assignments[$token[1]][] = $returned;
            }

            // The walk does not skip to $end. A helper's body carries its own assignments, as
            // in `$toggle = static function (…) { $n = htmlspecialchars(…); … }`, and those
            // locals are what its heredoc interpolates, so the walk continues into the
            // statement it just recorded rather than over it.
            unset($end);
        }

        return $assignments;
    }

    /**
     * What an assigned expression yields when it reaches the page.
     *
     * For a plain value it is the expression itself. For `fn(…) => X` it is `X`. For
     * `function (…) { … return A; … return B; }` it is every returned expression, so a helper
     * with an early return is judged on both arms.
     *
     * @param  list<array{0: int|string, 1: string}> $expression
     * @return list<array{tokens: list<array{0: int|string, 1: string}>, params: list<string>}>
     */
    private static function returnedExpressions(array $expression): array
    {
        $first  = $expression[0][0] ?? null;
        $params = self::parameterNames($expression);

        if ($first === T_FN || ($first === T_STATIC && ($expression[1][0] ?? null) === T_FN)) {
            foreach ($expression as $index => [$id]) {
                if ($id === T_DOUBLE_ARROW) {
                    return [['tokens' => array_slice($expression, $index + 1), 'params' => $params]];
                }
            }

            return [];
        }

        if ($first === T_FUNCTION || ($first === T_STATIC && ($expression[1][0] ?? null) === T_FUNCTION)) {
            $returns = [];
            $count   = count($expression);

            for ($i = 0; $i < $count; $i++) {
                if ($expression[$i][0] !== T_RETURN) {
                    continue;
                }

                $body  = [];
                $depth = 0;
                for ($j = $i + 1; $j < $count; $j++) {
                    [$id] = $expression[$j];
                    if ($id === '(' || $id === '[' || $id === '{'
                || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES || $id === T_ATTRIBUTE) {
                        $depth++;
                    } elseif ($id === ')' || $id === ']') {
                        $depth--;
                    } elseif ($id === '}') {
                        if ($depth === 0) {
                            break;
                        }
                        $depth--;
                    } elseif ($id === ';' && $depth === 0) {
                        // The statement ends here. Carrying the `;` into the body makes
                        // `return $html;` a two-token operand, which is not the single
                        // variable the plain-variable rule looks for, so a block helper that
                        // returns one accumulated string, `$renderDiff`, `$renderAttributes`
                        // or `$renderTooltipTable`, resolves to unexplained whatever its body
                        // does.
                        break;
                    }
                    $body[] = $expression[$j];
                }

                if ($body !== []) {
                    $returns[] = ['tokens' => $body, 'params' => $params];
                }
            }

            return $returns;
        }

        return [['tokens' => $expression, 'params' => []]];
    }

    /**
     * The parameter names of a closure expression, meaning every variable inside its first
     * parenthesis.
     *
     * Only the names are read. Defaults, types and by-reference markers do not change which
     * names the body may treat as hostile.
     *
     * @param  list<array{0: int|string, 1: string}> $expression
     * @return list<string>
     */
    private static function parameterNames(array $expression): array
    {
        $names = [];
        $depth = 0;

        foreach ($expression as [$id, $text]) {
            if ($id === '(') {
                $depth++;

                continue;
            }
            if ($id === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }

                continue;
            }

            if ($depth >= 1 && $id === T_VARIABLE) {
                $names[] = $text;
            }
        }

        return $names;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: array{0: int, 1: string, 2: int}|string}|null
     */
    private static function nextMeaningful(array $tokens, int $from): ?array
    {
        $count = count($tokens);

        for ($i = $from; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return [$i, $token];
        }

        return null;
    }

    /**
     * The verdict for one expression, which is the worst of the parts that reach the page.
     *
     * A ternary's condition is not one of them. `$active ? 'is-active' : ''` emits one of two
     * literals, and `$active` itself is never printed. Reading the expression as a flat list of
     * concatenation operands instead reports 1,180 unexplained echoes, most of them ternary
     * conditions.
     *
     * Coalesce is the opposite case and is not a ternary. Both sides of `??` can reach the page,
     * so both are classified.
     *
     * @param list<array{0: int|string, 1: string}> $tokens
     * @param array<string, string>                 $symbols
     * @param list<string>                          $rawNames
     */
    private static function classify(array $tokens, array $symbols, array $rawNames): string
    {
        $ternary = self::splitTernary($tokens);
        if ($ternary !== null) {
            [$then, $else] = $ternary;

            return self::worst(
                self::classify($then, $symbols, $rawNames),
                self::classify($else, $symbols, $rawNames),
            );
        }

        $verdict = self::ESCAPED;
        foreach (self::emittedOperands($tokens) as $operand) {
            $verdict = self::worst($verdict, self::classifyOperand($operand, $symbols, $rawNames));
        }

        return $verdict;
    }

    private static function worst(string $a, string $b): string
    {
        foreach ([self::UNEXPLAINED, self::DOCUMENTED_RAW] as $rank) {
            if ($a === $rank || $b === $rank) {
                return $rank;
            }
        }

        return self::ESCAPED;
    }

    /**
     * Split a top-level ternary into its two emitted branches, or null if there is none.
     *
     * Nested ternaries are handled by counting. Every `?` opens one and every `:` closes the
     * innermost still open, so the `:` belonging to the outer `?` is the one found at count
     * zero. The elvis form `?:` emits its condition when truthy, so the "then" branch is the
     * condition itself.
     *
     * @param  list<array{0: int|string, 1: string}> $tokens
     * @return array{0: list<array{0: int|string, 1: string}>, 1: list<array{0: int|string, 1: string}>}|null
     */
    private static function splitTernary(array $tokens): ?array
    {
        $depth    = 0;
        $question = null;
        $colon    = null;
        $open     = 0;

        foreach ($tokens as $index => [$id]) {
            if ($id === '(' || $id === '[' || $id === '{'
                || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES || $id === T_ATTRIBUTE) {
                $depth++;

                continue;
            }
            if ($id === ')' || $id === ']' || $id === '}') {
                $depth--;

                continue;
            }
            if ($depth !== 0) {
                continue;
            }

            if ($id === '?') {
                if ($question === null) {
                    $question = $index;
                } else {
                    $open++;
                }

                continue;
            }

            if ($id === ':' && $question !== null) {
                if ($open === 0) {
                    $colon = $index;

                    break;
                }
                $open--;
            }
        }

        if ($question === null || $colon === null) {
            return null;
        }

        $condition = array_slice($tokens, 0, $question);
        $then      = array_slice($tokens, $question + 1, $colon - $question - 1);
        $else      = array_slice($tokens, $colon + 1);

        return [$then === [] ? $condition : $then, $else];
    }

    /**
     * The operands of a concatenation or coalesce chain, every one of which is printed.
     *
     * @param  list<array{0: int|string, 1: string}> $tokens
     * @return list<list<array{0: int|string, 1: string}>>
     */
    private static function emittedOperands(array $tokens): array
    {
        $operands = [];
        $current  = [];
        $depth    = 0;

        foreach ($tokens as $token) {
            [$id] = $token;

            if ($id === '(' || $id === '[' || $id === '{'
                || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES || $id === T_ATTRIBUTE) {
                $depth++;
            } elseif ($id === ')' || $id === ']' || $id === '}') {
                $depth--;
            }

            if ($depth === 0 && ($id === '.' || $id === ',' || $id === T_COALESCE)) {
                if ($current !== []) {
                    $operands[] = $current;
                }
                $current = [];

                continue;
            }

            $current[] = $token;
        }

        if ($current !== []) {
            $operands[] = $current;
        }

        return $operands;
    }

    /**
     * @param list<array{0: int|string, 1: string}> $operand
     * @param array<string, string>                 $symbols
     * @param list<string>                          $rawNames
     */
    private static function classifyOperand(array $operand, array $symbols, array $rawNames): string
    {
        while ($operand !== [] && in_array($operand[0][0], ['!', '-', '+', '@'], true)) {
            array_shift($operand);
        }

        if ($operand === []) {
            return self::ESCAPED;
        }

        [$id, $text] = $operand[0];

        if (in_array($id, [T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST], true)) {
            return self::ESCAPED;
        }

        if ($id === '(' && count($operand) >= 2) {
            return self::classify(array_slice($operand, 1, -1), $symbols, $rawNames);
        }

        if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_LNUMBER || $id === T_DNUMBER) {
            return self::ESCAPED;
        }

        // The template's own text, between a closing tag and the next opening one. It reaches a
        // classifier only from inside a block helper's body, and it is a literal in the way a
        // quoted string is, because the author typed it.
        if ($id === T_INLINE_HTML) {
            return self::ESCAPED;
        }

        // An interpolated string, double-quoted or a heredoc, is as safe as the values
        // interpolated into it. The literal halves are markup the author wrote, and each `{$x}`
        // is judged as if it had been echoed on its own.
        //
        // A view's block helpers are built out of these. `$toggle()` assembles a heredoc from
        // `$n = htmlspecialchars($name, …)` and two values that can only be `'1'` or `'0'`, so
        // the whole template is provable without an exemption. Reading the heredoc as an opaque
        // blob leaves 20 of its call sites unexplained.
        if ($id === '"' || $id === T_START_HEREDOC) {
            $verdict = self::ESCAPED;

            foreach ($operand as [$innerId, $innerText]) {
                if ($innerId !== T_VARIABLE) {
                    continue;
                }

                $verdict = self::worst(
                    $verdict,
                    isset($symbols[$innerText]) ? $symbols[$innerText] : self::UNEXPLAINED,
                );
            }

            return $verdict;
        }

        // `Foo::BAR` is a constant, written by an author rather than by a request.
        if (self::isClassConstant($operand)) {
            return self::ESCAPED;
        }

        // `match ($x) { 'a' => 'one', default => 'two' }` is a ternary with more arms and is
        // read the same way. The subject is compared, never printed, so only the arm bodies are
        // classified.
        if ($id === T_MATCH) {
            return self::classifyMatchArms($operand, $symbols, $rawNames);
        }

        // `Icon::Close->html()` is constant markup, as long as its arguments are safe too.
        $producerArguments = self::constantMarkupProducerArguments($operand);
        if ($producerArguments !== null) {
            return $producerArguments === []
                ? self::ESCAPED
                : self::classify($producerArguments, $symbols, $rawNames);
        }

        // `SettingsUnitChip::html($unit)` escapes what it is given.
        if (self::isEscapingStaticCall($operand)) {
            return self::ESCAPED;
        }

        // `LineParts::htmlOf([...])` only wraps each part in a span, so it is as safe as the
        // least safe element of its array, each classified on its own.
        $parts = self::partsArgument($operand);
        if ($parts !== null) {
            $verdict = self::ESCAPED;
            foreach ($parts as $element) {
                $verdict = self::worst($verdict, self::classify($element, $symbols, $rawNames));
            }

            return $verdict;
        }

        // `ModalChrome::titleHtml($markup, ...)` is as safe as its markup.
        $markupArgument = self::markupArgument($operand);
        if ($markupArgument !== null) {
            return self::classify($markupArgument, $symbols, $rawNames);
        }

        // `$dateFormatter->eventHtml(…)` and `$hint->hintHtml` are members whose class builds
        // the markup and escapes every variable part of it.
        if ($id === T_VARIABLE
            && ($operand[1][0] ?? null) === T_OBJECT_OPERATOR
            && isset(self::ESCAPED_MARKUP_MEMBERS[$operand[2][1] ?? ''])) {
            return self::ESCAPED;
        }

        // `Cast::toInt(...)` and friends hand back a number, which cannot carry markup.
        if (self::isNumericCast($operand)) {
            return self::ESCAPED;
        }

        // `(string)$x` and `Cast::toString($x)` are the same value, differently typed. Read
        // through them rather than at them.
        if ($id === T_STRING_CAST) {
            return self::classify(array_slice($operand, 1), $symbols, $rawNames);
        }

        $coerced = self::stringCoercionArguments($operand);
        if ($coerced !== null) {
            return self::classify($coerced, $symbols, $rawNames);
        }

        // `ob_get_clean()` hands back this file's own output, already read on its way in.
        if ($id === T_STRING && self::isCall($operand) && in_array(strtolower($text), self::OWN_OUTPUT_CALLS, true)) {
            return self::ESCAPED;
        }

        // `json_encode($x, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)`.
        if ($id === T_STRING && strtolower($text) === 'json_encode' && self::isCall($operand)) {
            return self::hasHtmlSafeJsonFlags($operand, self::$flagSymbols) ? self::ESCAPED : self::UNEXPLAINED;
        }

        if ($id === T_STRING && self::isCall($operand) && in_array(strtolower($text), self::NON_MARKUP_CALLS, true)) {
            return self::ESCAPED;
        }

        // A helper this file defines, judged by what it returns. Its parameters are already
        // assumed hostile, so the arguments at this call site do not matter.
        if ($id === T_VARIABLE && self::isCall($operand) && isset($symbols[$text])) {
            return $symbols[$text];
        }

        // A plain variable this file assigned from something safe, unless the file also
        // documents it as pre-built HTML. Then the documentation is the answer, because
        // resolving such a variable as an assignment reports the `implode()` that assembled
        // it, which is not a finding about the echo.
        if ($id === T_VARIABLE && count($operand) === 1
            && isset($symbols[$text]) && !in_array(substr($text, 1), $rawNames, true)) {
            return $symbols[$text];
        }

        // A documented pre-built-HTML parameter, by name or as an array key.
        foreach ($operand as [$tokenId, $tokenText]) {
            $name = $tokenId === T_VARIABLE ? substr($tokenText, 1) : trim($tokenText, "'\"");
            if (in_array($name, $rawNames, true)) {
                return self::DOCUMENTED_RAW;
            }
        }

        return self::UNEXPLAINED;
    }

    /**
     * The worst verdict among a `match` expression's arm bodies.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     * @param array<string, string>                 $symbols
     * @param list<string>                          $rawNames
     */
    private static function classifyMatchArms(array $operand, array $symbols, array $rawNames): string
    {
        $body  = null;
        $depth = 0;

        foreach ($operand as $index => [$id]) {
            if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                if ($body === null) {
                    $body = $index + 1;
                }
            } elseif ($id === '}') {
                $depth--;
                if ($depth === 0) {
                    $operand = array_slice($operand, (int) $body, $index - (int) $body);

                    break;
                }
            }
        }

        if ($body === null) {
            return self::UNEXPLAINED;
        }

        $verdict = self::ESCAPED;
        $depth   = 0;
        $arm     = null;

        foreach ($operand as $index => [$id]) {
            if ($id === '(' || $id === '[' || $id === '{'
                || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES || $id === T_ATTRIBUTE) {
                $depth++;
            } elseif ($id === ')' || $id === ']' || $id === '}') {
                $depth--;
            } elseif ($depth === 0 && $id === T_DOUBLE_ARROW) {
                $arm = $index + 1;
            } elseif ($depth === 0 && $id === ',' && $arm !== null) {
                $verdict = self::worst(
                    $verdict,
                    self::classify(array_slice($operand, $arm, $index - $arm), $symbols, $rawNames),
                );
                $arm = null;
            }
        }

        if ($arm !== null) {
            $verdict = self::worst($verdict, self::classify(array_slice($operand, $arm), $symbols, $rawNames));
        }

        return $verdict;
    }

    /**
     * `SettingsUnitChip::html(…)`, a static call listed in {@see self::ESCAPING_STATIC_CALLS}.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     */
    private static function isEscapingStaticCall(array $operand): bool
    {
        if (count($operand) < 4
            || !self::isName($operand[0][0])
            || $operand[1][0] !== T_DOUBLE_COLON
            || $operand[2][0] !== T_STRING
            || $operand[3][0] !== '(') {
            return false;
        }

        $class = ltrim($operand[0][1], '\\');
        $short = str_contains($class, '\\') ? substr($class, (int) strrpos($class, '\\') + 1) : $class;

        return isset(self::ESCAPING_STATIC_CALLS[$short . '::' . $operand[2][1]]);
    }

    /**
     * `Foo::BAR`, qualified or not.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     */
    private static function isClassConstant(array $operand): bool
    {
        return count($operand) === 3
            && self::isName($operand[0][0])
            && $operand[1][0] === T_DOUBLE_COLON
            && $operand[2][0] === T_STRING;
    }

    /**
     * `Cast::toInt(...)`, a static call to one of the repository's numeric coercions.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     */
    private static function isNumericCast(array $operand): bool
    {
        return count($operand) >= 4
            && self::isName($operand[0][0])
            && $operand[1][0] === T_DOUBLE_COLON
            && $operand[2][0] === T_STRING
            && in_array($operand[2][1], self::NUMERIC_CASTS, true)
            && $operand[3][0] === '(';
    }

    /**
     * Whether a `json_encode()` call carries all four `JSON_HEX_*` flags.
     *
     * A flag argument is frequently a variable, as in `$jsonFlags = JSON_HEX_TAG | …` at the top
     * of the file. The constants that variable was built from count as if they had been written
     * at the call site.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     * @param array<string, list<string>>           $flagSymbols
     */
    private static function hasHtmlSafeJsonFlags(array $operand, array $flagSymbols): bool
    {
        $names = [];
        foreach ($operand as [$id, $text]) {
            if ($id === T_STRING) {
                $names[] = $text;
            }
            if ($id === T_VARIABLE && isset($flagSymbols[$text])) {
                $names = array_merge($names, $flagSymbols[$text]);
            }
        }

        foreach (self::JSON_HTML_SAFE_FLAGS as $flag) {
            if (!in_array($flag, $names, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The argument tokens of a `<Producer>::<CASE>-><method>(…)` call, or null.
     *
     * @param  list<array{0: int|string, 1: string}> $operand
     * @return list<array{0: int|string, 1: string}>|null
     */
    private static function constantMarkupProducerArguments(array $operand): ?array
    {
        if (count($operand) < 6 || !self::isName($operand[0][0])) {
            return null;
        }

        $class = ltrim($operand[0][1], '\\');
        $short = str_contains($class, '\\') ? substr($class, (int) strrpos($class, '\\') + 1) : $class;

        if (!in_array($short, self::CONSTANT_MARKUP_PRODUCERS, true)) {
            return null;
        }

        if ($operand[1][0] !== T_DOUBLE_COLON || $operand[2][0] !== T_STRING) {
            return null;
        }

        // `Icon::Close->html()` reads a case. `Icon::previewControl($playable)->classes()` calls
        // a static factory that can only return one, so its arguments choose a case and are
        // never printed. Step over that argument list when it is there.
        $at = 3;
        if ($operand[$at][0] === '(') {
            $depth = 0;
            for ($i = $at; $i < count($operand); $i++) {
                $id = $operand[$i][0];
                if ($id === '(' || $id === '[' || $id === '{') {
                    $depth++;
                } elseif ($id === ')' || $id === ']' || $id === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $at = $i + 1;

                        break;
                    }
                }
            }
        }

        if (($operand[$at][0] ?? null) !== T_OBJECT_OPERATOR
            || ($operand[$at + 1][0] ?? null) !== T_STRING
            || ($operand[$at + 2][0] ?? null) !== '(') {
            return null;
        }

        return array_slice($operand, $at + 3, -1);
    }

    /** @param int|string $id */
    private static function isName(mixed $id): bool
    {
        return in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true);
    }

    /**
     * The argument tokens of `Cast::toString(...)`, or null when this is not one.
     *
     * @param  list<array{0: int|string, 1: string}> $operand
     * @return list<array{0: int|string, 1: string}>|null
     */
    private static function stringCoercionArguments(array $operand): ?array
    {
        if (count($operand) < 5
            || !self::isName($operand[0][0])
            || $operand[1][0] !== T_DOUBLE_COLON
            || $operand[2][0] !== T_STRING
            || !in_array($operand[2][1], self::STRING_COERCIONS, true)
            || $operand[3][0] !== '(') {
            return null;
        }

        return array_slice($operand, 4, -1);
    }

    /**
     * The first argument of a call listed in {@see self::MARKUP_ARGUMENT_STATIC_CALLS}, or
     * null for any other operand.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     * @return list<array{0: int|string, 1: string}>|null
     */
    private static function markupArgument(array $operand): ?array
    {
        if (count($operand) < 5
            || !self::isName($operand[0][0])
            || $operand[1][0] !== T_DOUBLE_COLON
            || $operand[2][0] !== T_STRING
            || $operand[3][0] !== '(') {
            return null;
        }

        $class = ltrim($operand[0][1], '\\');
        $short = str_contains($class, '\\') ? substr($class, (int) strrpos($class, '\\') + 1) : $class;
        if (!isset(self::MARKUP_ARGUMENT_STATIC_CALLS[$short . '::' . $operand[2][1]])) {
            return null;
        }

        $argument = [];
        $depth = 0;
        foreach (array_slice($operand, 4) as $token) {
            if ($depth === 0 && ($token[0] === ',' || $token[0] === ')')) {
                break;
            }
            if ($token[0] === '(' || $token[0] === '[' || $token[0] === '{') {
                $depth++;
            } elseif ($token[0] === ')' || $token[0] === ']' || $token[0] === '}') {
                $depth--;
            }
            $argument[] = $token;
        }

        return $argument;
    }

    /**
     * The elements of the array literal `LineParts::htmlOf()` is called with, each without a
     * leading spread, or null for any other operand, which includes a call with a variable in
     * place of the literal.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     * @return list<list<array{0: int|string, 1: string}>>|null
     */
    private static function partsArgument(array $operand): ?array
    {
        if (count($operand) < 7
            || !self::isName($operand[0][0])
            || !str_ends_with(ltrim($operand[0][1], '\\'), 'LineParts')
            || $operand[1][0] !== T_DOUBLE_COLON
            || $operand[2][1] !== 'htmlOf'
            || $operand[3][0] !== '('
            || $operand[4][0] !== '['
            || $operand[count($operand) - 2][0] !== ']'
            || $operand[count($operand) - 1][0] !== ')') {
            return null;
        }

        $elements = [];
        $current = [];
        $depth = 0;
        foreach (array_slice($operand, 5, -2) as $token) {
            if ($token[0] === '(' || $token[0] === '[' || $token[0] === '{') {
                $depth++;
            } elseif ($token[0] === ')' || $token[0] === ']' || $token[0] === '}') {
                $depth--;
            }
            if ($depth === 0 && $token[0] === ',') {
                $elements[] = $current;
                $current = [];

                continue;
            }
            if (!($current === [] && $token[0] === T_ELLIPSIS)) {
                $current[] = $token;
            }
        }
        if ($current !== []) {
            $elements[] = $current;
        }

        return $depth === 0 ? $elements : null;
    }

    /**
     * Whether the operand is `name(...)`.
     *
     * @param list<array{0: int|string, 1: string}> $operand
     */
    private static function isCall(array $operand): bool
    {
        return isset($operand[1]) && $operand[1][0] === '(';
    }
}
