import {describe, expect, it} from "vitest";
import {
    analyzeSelector,
    canonicalSelector,
    describe as describeViolation,
    extractConsumerUsage,
    paintReport,
    validateOwnership,
    validateRepository,
} from "../../tools/css-class-ownership.mjs";

const LAYOUT = [[
    "src/Web/Views/layout.php",
    `<?php $cssLayers = [
            'tokens' => ['tokens'],
            'components' => ['switch', 'combobox'],
            'features' => ['edit-tracks', 'settings', 'settings-logs'],
            'states' => ['states'],
    ];
    ?>`,
]];

function manifest(overrides = {}) {
    return {
        files: {
            "tokens.css": {kind: "foundation", owns: []},
            "switch.css": {kind: "component", owns: ["switch"]},
            "combobox.css": {kind: "component", owns: ["combobox"]},
            "edit-tracks.css": {kind: "feature", feature: "edit-tracks", owns: ["et"]},
            "settings.css": {kind: "feature", feature: "settings", owns: ["settings"]},
            "settings-logs.css": {kind: "feature", feature: "settings-logs", owns: ["logs"]},
            "states.css": {kind: "state", owns: ["is-busy"]},
        },
        features: {
            "edit-tracks": {consumers: ["src/Views/edit-tracks.php"]},
            settings: {consumers: ["src/Views/settings-*.php"]},
            "settings-logs": {parent: "settings", consumers: ["src/Views/logs.php"]},
        },
        families: [],
        patterns: {},
        exceptions: [],
        bannedWords: [],
        state: ["is", "has"],
        vendor: ["fa"],
        ...overrides,
    };
}

const BASE_CSS = {
    "tokens.css": ":root { --x: 1px; }",
    "switch.css": ".switch { display: inline-flex; }",
    "combobox.css": ".combobox-input { height: 30px; }",
    "edit-tracks.css": ".et-modal { display: flex; }",
    "settings.css": ".settings-row { display: grid; }",
    "settings-logs.css": ".logs-line { color: red; }",
    "states.css": "body.is-busy .switch { cursor: wait; }",
};

const BASE_CONSUMERS = {
    "src/Views/edit-tracks.php": "<div class=\"et-modal\"><input class=\"combobox-input\"></div>",
    "src/Views/settings-general.php": "<div class=\"settings-row\"><label class=\"switch is-on\"></label></div>",
    "src/Views/logs.php": "<div class=\"logs-line settings-row\"></div>",
};

function run({css = {}, consumers = {}, manifestOverrides = {}} = {}) {
    return validateOwnership({
        manifest: manifest(manifestOverrides),
        cssEntries: Object.entries({...BASE_CSS, ...css}).map(([file, source]) => [`web/assets/css/app/${file}`, source]),
        consumerEntries: Object.entries({...BASE_CONSUMERS, ...consumers}),
        layoutEntries: LAYOUT,
    });
}

function rulesOf(result) {
    return result.violations.map(({rule, class: name, file, consumer}) => [rule, name, file, consumer].join(" ").trim());
}

function uses(file, source) {
    const usage = extractConsumerUsage(file, source);

    return {
        classes: [...usage.classes].sort(),
        prefixes: [...usage.prefixes].sort(),
        stems: [...usage.stems].sort(),
        weak: [...usage.weak].sort(),
    };
}

const PRESENTERS = {Badge: "badge", badgeHtml: "badge", "ModalChrome::close": "modal-close"};

function listsOf(file, source) {
    return extractConsumerUsage(file, source, PRESENTERS).lists;
}

function validateRepositoryLike(result) {
    return result.violations.map((violation) => describeViolation(violation, manifest()));
}

function errorsOf(overrides, options = {}) {
    return run({...options, manifestOverrides: overrides}).errors.join("\n");
}

// The repository check reads every stylesheet and consumer file, about 2.5 s alone and more than
// 30 s while two whole suites run on every core. The file reads it here, as it loads, where reading
// has no time limit, and the test checks what it found.
const REPOSITORY_VIOLATIONS = validateRepository(process.cwd());

describe("CSS class ownership: the repository", () => {
    it("has no violation, with a manifest that validates", () => {
        expect(REPOSITORY_VIOLATIONS).toEqual([]);
    });
});

describe("CSS class ownership: class extraction", () => {
    it("reads PHP class attributes and marks an echoed suffix as a dynamic prefix", () => {
        const found = uses("a.php", "<div class=\"row row--<?= $state ?> <?php if ($x): ?>extra<?php endif; ?>\"></div>");

        expect(found.classes).toEqual(["extra", "row"]);
        expect(found.prefixes).toEqual(["row--"]);
    });

    it("follows a class attribute through PHP string concatenation", () => {
        const found = uses("a.php", "<?php echo '<i class=\"icon icon-' . $kind . ' big\">'; ?>");

        expect(found.classes).toEqual(["big", "icon"]);
        expect(found.prefixes).toEqual(["icon-"]);
    });

    it("reads PHP class arrays, class variables and sprintf placeholders", () => {
        const found = uses("a.php", `<?php
            $rowClass = 'alpha beta';
            $classes[] = 'gamma';
            $attrs = ['class' => 'delta', 'title' => 'not-a-class'];
            $html = sprintf('<span class="badge badge--%s">', $tone);
            $plain = 'ordinary text';
        `);

        expect(found.classes).toEqual(["alpha", "badge", "beta", "delta", "gamma"]);
        expect(found.prefixes).toEqual(["badge--"]);
    });

    it("ignores class names in PHP comments and docblocks", () => {
        const found = uses("a.php", `<?php
            /** Renders <div class="doc-only">. */
            // <span class="line-only">
            # <b class="hash-only">
            $a = 1;
        `);

        expect(found.classes).toEqual([]);
    });

    it("reads markup inside a PHP heredoc", () => {
        const found = uses("a.php", "<?php\n$h = <<<HTML\n<p class=\"from-heredoc {$x}-tail\"></p>\nHTML;\n");

        expect(found.classes).toContain("from-heredoc");
    });

    it("reads a class a script takes from a data attribute", () => {
        const found = uses("a.php", "<button data-action=\"toggle\" data-reveal-class=\"show-extra\">More</button>");

        expect(found.classes).toEqual(["show-extra"]);
    });

    it("reads JS className, classList calls and setAttribute", () => {
        const found = uses("a.js", `
            el.className = "one two";
            el.classList.add("three", "four");
            el.classList.toggle("five", open);
            el.setAttribute("class", "six");
            const node = h("div", {className: "seven"});
        `);

        expect(found.classes).toEqual(["five", "four", "one", "seven", "six", "three", "two"]);
    });

    it("tells a template-built family from an additive conditional class", () => {
        const found = uses("a.js", `
            el.className = \`base base--\${state}\`;
            row.innerHTML = \`<div class="item\${isNew ? " item--new" : ""}"></div>\`;
        `);

        expect(found.classes).toEqual(["base", "item", "item--new"]);
        expect(found.prefixes).toEqual(["base--"]);
        expect(found.stems).toEqual([]);
    });

    it("reports a stem ending in a letter or digit before an interpolation", () => {
        const php = uses("a.php", "<b class=\"cov cov--level<?= (int) $n ?>\"></b><i class=\"pos<?= $i ?> big\"></i>");

        expect(php.stems).toEqual(["cov--level", "pos"]);
        expect(php.prefixes).toEqual([]);

        const js = uses("a.js", "el.className = `tone${level}`; row.innerHTML = `<p class=\"step${n}\"></p>`;");

        expect(js.stems).toEqual(["step", "tone"]);
    });

    it("reads a conditional literal that starts with a space as an added class, not a stem", () => {
        const php = uses("a.php", "<div class=\"row<?= $on ? ' row--on' : '' ?>\"></div>");

        expect(php.classes).toEqual(["row", "row--on"]);
        expect(php.stems).toEqual([]);

        const js = uses("a.js", "el.className = `item${on ? \" item--on\" : \"\"}`;");

        expect(js.classes).toEqual(["item", "item--on"]);
        expect(js.stems).toEqual([]);
    });

    it("leaves a compared literal out of a class value", () => {
        const found = uses("a.php", "<?php $h = '<span class=\"pill' . ($s === 'created' ? ' pill--new' : '') . '\">'; ?>");

        expect(found.classes).toEqual(["pill", "pill--new"]);
        expect(found.stems).toEqual([]);
    });

    it("reads a class passed to a computed classList method", () => {
        const found = uses("a.js", "el.classList[on ? \"add\" : \"remove\"](\"is-on\", \"row-lit\"); el.dataset[key](\"not-a-class\");");

        expect(found.classes).toEqual(["is-on", "row-lit"]);
    });

    it("reads a class assigned to a PHP array's class key", () => {
        const found = uses("a.php", "<?php $attrs['class'] = 'alpha'; $attrs['class'] .= ' beta'; $attrs['title'] = 'gamma'; ?>");

        expect(found.classes).toEqual(["alpha", "beta"]);
    });

    it("reads class selectors from JS strings", () => {
        const found = uses("a.js", `
            root.querySelector(".panel .panel-body > .row");
            button.closest(".menu");
            const url = "/assets/app.css";
        `);

        expect(found.classes).toEqual(["menu", "panel", "panel-body", "row"]);
    });

    it("counts an element id only as a weak use", () => {
        const found = uses("a.js", "document.getElementById(\"path-nav-input\");");

        expect(found.classes).toEqual([]);
        expect(found.weak).toEqual(["path-nav-input"]);
    });

    it("ignores JS comments and survives a regular expression holding a quote", () => {
        const found = uses("a.js", `
            // el.className = "commented";
            /* <div class="blocked"> */
            const quote = /'/g;
            el.className = "after-regex";
        `);

        expect(found.classes).toEqual(["after-regex"]);
    });
});

describe("CSS class ownership: selectors", () => {
    it("separates the subject compound from its context and from negations", () => {
        const parsed = analyzeSelector(".et-modal .combobox-input:not(.is-open):has(.x)");

        expect(parsed.all).toEqual(["et-modal", "combobox-input", "is-open", "x"]);
        expect(parsed.anchors).toEqual(["et-modal", "combobox-input", "x"]);
        expect(parsed.subject).toEqual(["combobox-input"]);
    });
});

describe("CSS class ownership: rules", () => {
    it("accepts a tree that follows every rule", () => {
        const result = run();

        expect(result.errors).toEqual([]);
        expect(rulesOf(result)).toEqual([]);
    });

    it("CO1: a styled class with no owner", () => {
        const result = run({css: {"switch.css": ".switch.highlighted { display: inline-flex; }"}});

        expect(rulesOf(result)).toEqual(["CO1 highlighted switch.css"]);
    });

    it("CO2: a foreign class styled without one of the file's own classes", () => {
        const result = run({css: {"edit-tracks.css": ".et-modal { display: flex; } .combobox-input { width: 1px; }"}});

        expect(rulesOf(result)).toContain("CO2 combobox-input edit-tracks.css");
        expect(rulesOf(run({css: {"edit-tracks.css": ".et-modal .combobox-input { width: 1px; }"}}))).toEqual([]);
    });

    it("CO3: a shared stylesheet naming a feature class", () => {
        const result = run({css: {"switch.css": ".switch, :is(.switch, .et-modal) .switch { display: inline-flex; }"}});

        expect(rulesOf(result)).toEqual(["CO3 et-modal switch.css"]);
    });

    it("CO4: a feature class used outside the feature", () => {
        const result = run({consumers: {"src/Views/shared.php": "<div class=\"et-modal\"></div>"}});

        expect(rulesOf(result)).toEqual(["CO4 et-modal edit-tracks.css src/Views/shared.php"]);
    });

    it("CO4: a child feature may use its parent's classes and not the reverse", () => {
        expect(rulesOf(run())).toEqual([]);

        const result = run({consumers: {"src/Views/settings-other.php": "<div class=\"logs-line\"></div>"}});

        expect(rulesOf(result)).toEqual(["CO4 logs-line settings-logs.css src/Views/settings-other.php"]);
    });

    it("CO5: a consumer claimed by two features is a manifest error", () => {
        const result = run({manifestOverrides: {features: {
            "edit-tracks": {consumers: ["src/Views/edit-tracks.php", "src/Views/logs.php"]},
            settings: {consumers: ["src/Views/settings-*.php"]},
            "settings-logs": {parent: "settings", consumers: ["src/Views/logs.php"]},
        }}});

        expect(result.errors.join("\n")).toContain("CO5 src/Views/logs.php is a consumer of edit-tracks and settings-logs");
    });

    it("CO6: a component prefix starting with a feature word", () => {
        const result = run({manifestOverrides: {files: {...manifest().files, "switch.css": {kind: "component", owns: ["switch", "settings-toggle"]}}}});

        expect(rulesOf(result)).toContain("CO6 settings-toggle switch.css");
    });

    it("CO7: a styled class no consumer uses, and an undeclared dynamic family", () => {
        const result = run({
            css: {"settings-logs.css": ".logs-line { color: red; } .logs-line--error { color: red; } .logs-dead { color: red; }"},
            consumers: {"src/Views/logs.php": "<div class=\"logs-line logs-line--<?= $level ?> settings-row\"></div>"},
        });

        expect(rulesOf(result)).toEqual([
            "CO7 logs-dead settings-logs.css",
            "CO7 logs-line--* settings-logs.css src/Views/logs.php",
            "CO7 logs-line--error settings-logs.css",
        ]);

        const declared = run({
            css: {"settings-logs.css": ".logs-line { color: red; } .logs-line--error { color: red; }"},
            consumers: {"src/Views/logs.php": "<div class=\"logs-line logs-line--<?= $level ?> settings-row\"></div>"},
            manifestOverrides: {families: ["logs-line--"]},
        });

        expect(rulesOf(declared)).toEqual([]);
    });

    it("CO8: a stylesheet missing from the manifest, and a kind that disagrees with its layer", () => {
        const missing = run({css: {"extra.css": ".extra { color: red; }"}});

        expect(missing.errors.join("\n")).toContain("CO8 extra.css is not in tools/css-ownership.json");

        const files = {...manifest().files, "edit-tracks.css": {kind: "component", owns: ["et"]}};
        const wrongKind = run({manifestOverrides: {files}});

        expect(rulesOf(wrongKind)).toContain("CO8  edit-tracks.css src/Web/Views/layout.php");
    });

    it("CO9: a feature class named for a pattern that has a component", () => {
        const patterns = {switch: {component: "switch.css", nouns: ["switch"]}};
        const result = run({
            css: {"edit-tracks.css": ".et-modal { display: flex; } .et-switch--sm { height: 2px; }"},
            consumers: {"src/Views/edit-tracks.php": "<div class=\"et-modal et-switch--sm\"><input class=\"combobox-input\"></div>"},
            manifestOverrides: {patterns},
        });

        expect(rulesOf(result)).toEqual(["CO9 et-switch--sm edit-tracks.css"]);

        const hook = run({
            css: {"edit-tracks.css": ".et-modal { display: flex; } .et-switch--sm { width: 2px; margin: 0; }"},
            consumers: {"src/Views/edit-tracks.php": "<div class=\"et-modal et-switch--sm\"><input class=\"combobox-input\"></div>"},
            manifestOverrides: {patterns},
        });

        expect(rulesOf(hook)).toEqual([]);

        const excepted = run({
            css: {"edit-tracks.css": ".et-modal { display: flex; } .et-switch--sm { height: 2px; }"},
            consumers: {"src/Views/edit-tracks.php": "<div class=\"et-modal et-switch--sm\"><input class=\"combobox-input\"></div>"},
            manifestOverrides: {patterns, exceptions: [{rule: "CO9", class: "et-switch--sm", reason: "A fixture that needs its own track."}]},
        });

        expect(rulesOf(excepted)).toEqual([]);
    });

    it("CO9: a hook that lays out a container's content is not a copy", () => {
        const patterns = {switch: {component: "switch.css", nouns: ["switch"]}};
        const css = {"edit-tracks.css": ".et-modal { display: flex; } .et-switch { display: grid; gap: 4px; }"};
        const consumers = {"src/Views/edit-tracks.php": "<div class=\"et-modal\"><div class=\"switch et-switch\"></div><input class=\"combobox-input\"></div>"};

        expect(rulesOf(run({css, consumers, manifestOverrides: {patterns, containers: ["switch"]}}))).toEqual([]);
        expect(rulesOf(run({css, consumers, manifestOverrides: {patterns}})))
            .toEqual(["CO10 et-switch edit-tracks.css", "CO9 et-switch edit-tracks.css"]);
    });

    it("CO10: a feature rule that restyles a component beyond placement", () => {
        const placement = run({css: {"edit-tracks.css": ".et-modal .combobox-input { margin-left: 4px; width: 10rem; display: none; }"}});

        expect(rulesOf(placement)).toEqual([]);

        const restyle = run({css: {"edit-tracks.css": ".et-modal .combobox-input { height: 26px; }"}});

        expect(rulesOf(restyle)).toEqual(["CO10 combobox-input edit-tracks.css"]);
    });

    it("CO10: a classless element inside a component is part of the component", () => {
        const inside = run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-modal .combobox-input span > i { color: red; }"}});

        expect(rulesOf(inside)).toEqual(["CO10 combobox-input edit-tracks.css"]);
        expect(inside.violations[0].selector).toBe(".et-modal .combobox-input span > i");

        for (const selector of [
            ".et-modal .combobox-input span",
            ".et-modal .combobox-input + span",
            ".et-modal input:not(.combobox-input)",
            ".combobox-input .et-modal span",
        ]) {
            const css = `.et-modal { display: flex; } ${selector} { margin: 0; }`;

            expect(rulesOf(run({css: {"edit-tracks.css": css}}))).toEqual([]);
            expect(rulesOf(run({css: {"edit-tracks.css": css.replace("margin: 0", "color: red")}})).filter((rule) => rule.startsWith("CO10")))
                .toEqual(selector === ".et-modal .combobox-input span" ? ["CO10 combobox-input edit-tracks.css"] : []);
        }
    });

    it("rejects an exception without a reason and an exception that matches nothing", () => {
        const noReason = run({manifestOverrides: {exceptions: [{rule: "CO9", class: "et-x"}]}});

        expect(noReason.errors.join("\n")).toContain("every exception needs a rule id, a class and a reason");

        const unused = run({manifestOverrides: {exceptions: [{rule: "CO9", class: "et-x", reason: "Stale."}]}});

        expect(unused.errors.join("\n")).toContain("exception CO9 et-x matches no violation");
    });

    it("rejects one prefix listed by two stylesheets", () => {
        const files = {...manifest().files, "switch.css": {kind: "component", owns: ["switch", "combobox"]}};

        expect(run({manifestOverrides: {files}}).errors.join("\n")).toContain("\"combobox\" is owned by both");
    });
});

describe("CSS class ownership: manifest errors", () => {
    const features = manifest().features;

    it("rejects a consumer glob that matches no file", () => {
        expect(errorsOf({features: {...features, "edit-tracks": {consumers: ["src/Views/edit-tracks.php", "src/Views/gone-*.php"]}}}))
            .toContain("feature \"edit-tracks\" lists consumer \"src/Views/gone-*.php\", which matches no file");
    });

    it("rejects a parent cycle and an undeclared parent", () => {
        const cycle = {...features, settings: {parent: "settings-logs", consumers: ["src/Views/settings-*.php"]}};

        expect(errorsOf({features: cycle})).toContain("feature \"settings-logs\" has a parent cycle through \"settings-logs\"");

        const orphan = {...features, "settings-logs": {parent: "settings-app", consumers: ["src/Views/logs.php"]}};

        expect(errorsOf({features: orphan})).toContain("feature \"settings-logs\" has parent \"settings-app\", which is not declared");
    });

    it("rejects a stylesheet naming an undeclared feature, and an unknown kind", () => {
        const undeclared = {...manifest().files, "edit-tracks.css": {kind: "feature", feature: "edit-trax", owns: ["et"]}};

        expect(errorsOf({files: undeclared})).toContain("edit-tracks.css names feature \"edit-trax\", which is not declared");

        const invalid = {...manifest().files, "switch.css": {kind: "widget", owns: ["switch"]}};

        expect(errorsOf({files: invalid})).toContain("switch.css has kind \"widget\", which is not one of");
    });

    it("accepts a family some consumer builds and a documented letter stem", () => {
        const result = run({
            css: {"settings-logs.css": ".logs-line { color: red; } .logs-line--error { color: red; } .logs-level1 { color: red; }"},
            consumers: {"src/Views/logs.php": "<div class=\"logs-line logs-line--<?= $level ?> logs-level<?= $n ?> settings-row\"></div>"},
            manifestOverrides: {families: ["logs-line--", {stem: "logs-level", reason: "The level number follows level."}]},
        });

        expect(result.errors).toEqual([]);
        expect(rulesOf(result)).toEqual([]);
    });

    it("reports an undeclared letter stem as a dynamic prefix", () => {
        const result = run({
            css: {"settings-logs.css": ".logs-line { color: red; } .logs-level1 { color: red; }"},
            consumers: {"src/Views/logs.php": "<div class=\"logs-line logs-level<?= $n ?> settings-row\"></div>"},
        });

        expect(rulesOf(result)).toEqual(["CO7 logs-level* settings-logs.css src/Views/logs.php", "CO7 logs-level1 settings-logs.css"]);
    });

    it("rejects a family that is not a class-name prefix, too broad, unbuilt or an undocumented letter stem", () => {
        const withBuild = {consumers: {"src/Views/logs.php": "<div class=\"logs-line logs-line--<?= $level ?> settings-row\"></div>"}};

        expect(errorsOf({families: ["logs line--"]}, withBuild)).toContain("family \"logs line--\" is not a class-name prefix");
        expect(errorsOf({families: ["lo-"]}, withBuild)).toContain("family \"lo-\" is too broad");
        expect(errorsOf({families: ["logs-"]}, withBuild)).toContain("family \"logs-\" is too broad");
        expect(errorsOf({families: ["logs-line--"]}, withBuild)).toBe("");
        expect(errorsOf({families: ["logs-tone--"]}, withBuild)).toContain("family \"logs-tone--\" is built by no consumer");
        expect(errorsOf({families: ["logs-line--x"]}, withBuild)).toContain("family \"logs-line--x\" ends in a letter or digit");
        expect(errorsOf({families: [{stem: "logs-line--", reason: "x"}]}, withBuild)).toContain("needs a stem ending in a letter or digit and a reason");
        expect(errorsOf({families: [{stem: "logs-line--x"}]}, withBuild)).toContain("needs a stem ending in a letter or digit and a reason");
    });

    it("rejects a state or vendor entry that is not a class-name prefix", () => {
        expect(errorsOf({state: ["is", "has-"]})).toContain("state entry \"has-\" is not a class-name prefix");
        expect(errorsOf({vendor: ["fa", "font awesome"]})).toContain("vendor entry \"font awesome\" is not a class-name prefix");
    });
});

describe("CSS class ownership: the classes on one element", () => {
    it("reads one list per class attribute, class name assignment and class key", () => {
        expect(listsOf("a.php", "<div class=\"btn btn--sm et-reject <?= $x ?>\"><i class=\"fa\"></i></div>"))
            .toEqual([["btn", "btn--sm", "et-reject"], ["fa"]]);
        expect(listsOf("a.js", "el.className = \"switch et-toggle\"; const html = `<p class=\"a ${b}\">`;"))
            .toEqual([["switch", "et-toggle"], ["a"]]);
        expect(listsOf("a.php", "<?php $attrs = ['class' => 'switch et-toggle']; ?>")).toEqual([["switch", "et-toggle"]]);
    });

    it("joins the extra classes of a presenter or factory call to the component it draws", () => {
        expect(listsOf("a.php", "<?= Badge::html('On', BadgeTone::Accent, extra: 'et-mark et-hook') ?>"))
            .toEqual([["badge", "et-mark", "et-hook"]]);
        expect(listsOf("a.php", "<?= \\App\\Web\\Presenters\\Badge::open(attributes: ['id' => sprintf('%d', $n)], extra: 'et-mark') ?>"))
            .toEqual([["badge", "et-mark"]]);
        expect(listsOf("a.php", "<?= ModalChrome::close(extra: 'et-close') ?><?= ModalChrome::title('T', extra: 'et-title') ?>"))
            .toEqual([["modal-close", "et-close"]]);
        expect(listsOf("a.js", "const h = badgeHtml(\"\", {tone: \"warning\", extra: \"et-runtime\"});"))
            .toEqual([["badge", "et-runtime"]]);
        expect(listsOf("a.js", "const h = other(\"\", {extra: \"et-runtime\"});")).toEqual([]);
    });

    it("counts a presenter's extra class as a use for CO4", () => {
        const result = run({
            manifestOverrides: {presenters: {Badge: "switch"}},
            consumers: {"src/Views/settings-general.php": "<div class=\"settings-row\"><?= Badge::html('x', extra: 'et-modal') ?></div>"},
        });

        expect(rulesOf(result).filter((rule) => rule.startsWith("CO4"))).toEqual(["CO4 et-modal edit-tracks.css src/Views/settings-general.php"]);
    });

    it("rejects a presenter that names no code or draws no component class", () => {
        const code = {consumers: {
            "src/Web/Presenters/Badge.php": "<?php final readonly class Badge { public static function html(): string { return ''; } }",
            "web/assets/js/app/badge.js": "export function badgeHtml(text) { return text; }",
        }};

        expect(errorsOf({presenters: {Badge: "switch", "Badge::html": "switch", badgeHtml: "switch"}}, code)).toBe("");
        expect(errorsOf({presenters: {Badge: "et-modal"}}, code)).toContain("presenter \"Badge\" draws \"et-modal\", which no component stylesheet owns");
        expect(errorsOf({presenters: {"Badge html": "switch"}}, code)).toContain("presenter \"Badge html\" is not a function");
        expect(errorsOf({presenters: {"Badge::open": "switch"}}, code)).toContain("presenter \"Badge::open\" names no presenter class or method");
        expect(errorsOf({presenters: {Spinner: "switch"}}, code)).toContain("presenter \"Spinner\" names no presenter class or method");
        expect(errorsOf({presenters: {badgeClass: "switch"}}, code)).toContain("presenter \"badgeClass\" names no presenter class or method");
    });
});

describe("CSS class ownership: a feature class on a component's element", () => {
    const beside = {"src/Views/edit-tracks.php": "<div class=\"et-modal\"><label class=\"switch et-toggle\"></label><input class=\"combobox-input\"></div>"};
    const ruleOn = (css) => run({css: {"edit-tracks.css": `.et-modal { display: flex; } ${css}`}, consumers: beside});

    it("holds the feature rule to placement, as CO10 holds a rule on the component class", () => {
        expect(rulesOf(ruleOn(".et-toggle { margin-left: 4px; width: 10rem; align-self: end; display: none; }"))).toEqual([]);
        expect(rulesOf(ruleOn(".et-toggle { color: red; }"))).toEqual(["CO10 et-toggle edit-tracks.css"]);
        expect(rulesOf(ruleOn(".et-modal .et-toggle[aria-pressed=\"true\"] { background: red; }"))).toEqual(["CO10 et-toggle edit-tracks.css"]);
        expect(rulesOf(ruleOn(".et-toggle > span { padding: 0; }"))).toEqual(["CO10 et-toggle edit-tracks.css"]);
    });

    it("names the component, the feature class and what the rule sets", () => {
        const [message] = validateRepositoryLike(ruleOn(".et-toggle { color: red; height: 20px; }"));

        expect(message).toContain("CO10 edit-tracks.css restyles switch through et-toggle in \".et-toggle\"");
        expect(message).toContain("It sets color, height.");
    });

    it("reports a rule whose subject also names the component once, as the component", () => {
        expect(rulesOf(ruleOn(".switch.et-toggle { color: red; }"))).toEqual(["CO10 switch edit-tracks.css"]);
    });

    it("lets a feature set a custom property of its own, and not one of the component's", () => {
        expect(rulesOf(ruleOn(".et-toggle { --et-gap: 4px; }"))).toEqual([]);
        expect(rulesOf(ruleOn(".et-toggle { --switch-track: red; }"))).toEqual(["CO10 et-toggle edit-tracks.css"]);
    });

    it("allows placement, position, overflow and the box's height range, and not the text's look", () => {
        expect(rulesOf(ruleOn(".et-toggle { position: absolute; inset: 0; z-index: 2; overflow: hidden; min-height: 2rem; max-height: 50vh; }"))).toEqual([]);
        for (const declaration of ["white-space: nowrap", "text-align: right", "overflow-wrap: anywhere", "height: 20px"]) {
            expect(rulesOf(ruleOn(`.et-toggle { ${declaration}; }`))).toEqual(["CO10 et-toggle edit-tracks.css"]);
        }
    });

    it("lets a feature lay out the content of a container, and not the parts of another component", () => {
        const consumers = {"src/Views/edit-tracks.php": "<div class=\"et-modal\"><div class=\"switch et-toggle\"></div><div class=\"combobox et-box\"><input class=\"combobox-input\"></div></div>"};
        const css = (rule) => ({"edit-tracks.css": `.et-modal { display: flex; } ${rule}`});
        const layout = "display: grid; grid-template-columns: 1fr auto; gap: 4px; align-items: center";

        expect(rulesOf(run({css: css(`.et-box { ${layout}; }`), consumers, manifestOverrides: {containers: ["combobox"]}}))).toEqual([]);
        expect(rulesOf(run({css: css(`.et-box { ${layout}; padding: 0; }`), consumers, manifestOverrides: {containers: ["combobox"]}})))
            .toEqual(["CO10 et-box edit-tracks.css"]);
        expect(rulesOf(run({css: css(`.et-toggle { ${layout}; }`), consumers, manifestOverrides: {containers: ["combobox"]}})))
            .toEqual(["CO10 et-toggle edit-tracks.css"]);
        expect(rulesOf(run({css: css(`.et-modal .combobox { ${layout}; }`), consumers, manifestOverrides: {containers: ["combobox"]}}))).toEqual([]);
        expect(errorsOf({containers: ["et-modal"]})).toContain("container \"et-modal\" is not a class a component stylesheet owns");
    });

    it("lets a feature set an input a component lists, and only a component lists one", () => {
        const files = (inputs) => ({...manifest().files, "switch.css": {kind: "component", owns: ["switch"], inputs}});

        expect(rulesOf(run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-toggle { --switch-track: red; }"}, consumers: beside, manifestOverrides: {files: files(["--switch-track"])}})))
            .toEqual([]);
        expect(rulesOf(run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-modal .switch { --switch-track: red; }"}, consumers: beside, manifestOverrides: {files: files(["--switch-track"])}})))
            .toEqual([]);
        expect(errorsOf({files: {...files([]), "edit-tracks.css": {kind: "feature", feature: "edit-tracks", owns: ["et"], inputs: ["--et-x"]}}}))
            .toContain("lists input \"--et-x\", and only a component lists inputs");
        expect(errorsOf({files: files(["switch-track"])})).toContain("lists input \"switch-track\"");
    });

    it("leaves a feature class that shares no element with a component alone", () => {
        expect(rulesOf(ruleOn(".et-modal { color: red; }"))).toEqual([]);
    });
});

describe("CSS class ownership: control heights", () => {
    const controls = {controls: ["switch", "combobox-input"]};
    const tokenCombobox = {"combobox.css": ".combobox-input { height: var(--ctl-height); }"};

    it("CO12: a feature draws a pill or a circle on its own class", () => {
        const consumers = {"src/Views/edit-tracks.php": "<div class=\"et-modal\"><input class=\"combobox-input\"><span class=\"et-pill et-dot\"></span></div>"};
        const pill = run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-pill { border-radius: var(--radius-pill); background: var(--tint); }"}, consumers});
        const circle = run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-pill { border-radius: 50%; border: 1px solid var(--line); }"}, consumers});
        const glyph = run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-dot::before { border-radius: 50%; background: red; }"}, consumers});
        const box = run({css: {"edit-tracks.css": ".et-modal { display: flex; } .et-pill { border-radius: var(--radius-sm); background: var(--tint); }"}, consumers});

        expect(rulesOf(pill)).toEqual(["CO12 et-pill edit-tracks.css"]);
        expect(rulesOf(circle)).toEqual(["CO12 et-pill edit-tracks.css"]);
        expect(rulesOf(glyph)).toEqual([]);
        expect(rulesOf(box)).toEqual([]);
    });

    it("CO11: a control takes its height from the control height tokens", () => {
        for (const value of ["var(--ctl-height)", "var(--ctl-height-sm)", "var(--ctl-height-xs)", "calc(var(--ctl-height) - 2px)", "auto", "100%"]) {
            expect(rulesOf(run({css: {...tokenCombobox, "switch.css": `.switch { height: ${value}; }`}, manifestOverrides: controls}))).toEqual([]);
        }
        expect(rulesOf(run({css: {...tokenCombobox, "switch.css": ".switch { height: 30px; }"}, manifestOverrides: controls}))).toEqual(["CO11 switch switch.css"]);
        expect(rulesOf(run({css: {...tokenCombobox, "switch.css": ".switch { display: inline-flex; } .switch--sm { min-height: 26px; }"}, manifestOverrides: controls})).filter((rule) => rule.startsWith("CO11")))
            .toEqual(["CO11 switch--sm switch.css"]);
    });

    it("CO11: a feature's rule on a control is held to the tokens too, and a textarea is not a row's control", () => {
        expect(rulesOf(run({css: {...tokenCombobox, "edit-tracks.css": ".et-modal { display: flex; } .et-modal .combobox-input { max-height: var(--ctl-height-sm); }"}, manifestOverrides: controls})))
            .toEqual([]);
        expect(rulesOf(run({css: {...tokenCombobox, "edit-tracks.css": ".et-modal { display: flex; } .et-modal .combobox-input { max-height: 32px; }"}, manifestOverrides: controls})))
            .toEqual(["CO11 combobox-input edit-tracks.css"]);
        expect(rulesOf(run({css: {"combobox.css": ".combobox-input { height: 30px; } textarea.combobox-input { min-height: 80px; }"}, manifestOverrides: controls})))
            .toEqual(["CO11 combobox-input combobox.css"]);
    });

    it("rejects a control that no component owns", () => {
        expect(errorsOf({controls: ["et-modal"]})).toContain("control \"et-modal\" is not a class a component stylesheet owns");
    });
});

describe("CSS class ownership: violation keys", () => {
    it("reports each stylesheet rule that restyles a component as its own violation", () => {
        const {violations} = run({css: {"edit-tracks.css": ".et-modal .combobox-input { height: 26px; } .et-new .combobox-input { color: red; }"}});

        expect(violations.filter((entry) => entry.rule === "CO10").map((entry) => entry.selector))
            .toEqual([".et-modal .combobox-input", ".et-new .combobox-input"]);
    });

    it("names a reformatted selector the same way", () => {
        const plain = run({css: {"edit-tracks.css": ".et-modal > .combobox-input:not(.a, .b) { height: 26px; }"}}).violations;
        const reformatted = run({css: {"edit-tracks.css": ".et-modal>.combobox-input:not( .a,.b ) { height: 26px; }"}}).violations;

        expect(reformatted.map((entry) => entry.selector)).toEqual(plain.map((entry) => entry.selector));
        expect(canonicalSelector(".a\n    .b>.c ~ [data-x=\"a  b\"] :is( .d ,.e )")).toBe(".a .b > .c ~ [data-x=\"a  b\"] :is(.d, .e)");
    });

    it("names the consumer file of a consumer-side violation", () => {
        const {violations} = run({consumers: {"src/Views/shared.php": "<div class=\"et-modal\"><p class=\"et-modal\"></p></div>"}});

        expect(violations.map(({rule, class: name, file, consumer}) => ({rule, class: name, file, consumer}))).toEqual([
            {rule: "CO4", class: "et-modal", file: "edit-tracks.css", consumer: "src/Views/shared.php"},
        ]);
    });
});

describe("CSS class ownership: paint report", () => {
    function sections(css, options = {}) {
        const cssEntries = Object.entries({...BASE_CSS, ...css}).map(([file, source]) => [`web/assets/css/app/${file}`, source]);

        return Object.fromEntries(paintReport({manifest: manifest(), cssEntries}, options).map(({channel, groups}) => [
            channel,
            groups.map((group) => ({key: group.key, selectors: group.marks.map((mark) => `${mark.file} ${mark.selector}`)})),
        ]));
    }

    it("groups one look drawn on two features' own classes", () => {
        const report = sections({
            "edit-tracks.css": ".et-mark { background: var(--tint); color: var(--tint-text); padding: 0 2px; }",
            "settings.css": ".settings-mark { background:  var(--tint); color: var(--tint-text); border-radius: 3px; }",
        });

        expect(report.look).toEqual([{
            key: "fill var(--tint) | edge - | ink var(--tint-text) | shadow -",
            selectors: ["edit-tracks.css .et-mark", "settings.css .settings-mark"],
        }]);
    });

    it("reads a border shorthand and a border color as one edge, and a one-sided border by its side", () => {
        const report = sections({
            "edit-tracks.css": ".et-a { border: 1px solid var(--line); } .et-b { border-bottom: 1px solid var(--line); }",
            "settings.css": ".settings-a { border: 1px dashed transparent; border-color: var(--line); } .settings-b { border-bottom: 2px solid var(--line); }",
        });

        expect(report.edge.map((group) => [group.key, group.selectors.length])).toEqual([["bottom var(--line)", 2], ["var(--line)", 2]]);
    });

    it("leaves out text color alone, a component's element and a look one feature repeats", () => {
        const report = sections({
            "edit-tracks.css": ".et-a { color: var(--muted); } .et-modal .switch { background: red; } .et-b, .et-c { background: blue; }",
            "settings.css": ".settings-a { color: var(--muted); }",
        });

        expect(report.look).toEqual([]);
        expect(sections({"edit-tracks.css": ".et-b, .et-c { background: blue; }"}, {all: true}).look.map((group) => group.selectors.length)).toEqual([2]);
    });

    it("lists one state class drawn two ways", () => {
        const report = sections({
            "edit-tracks.css": ".et-item.is-active { background: var(--selected); }",
            "settings.css": ".settings-item.is-active { box-shadow: inset 3px 0 0 var(--accent); }",
        });

        expect(report.state.map((group) => [group.key, group.selectors.length])).toEqual([["is-active", 2]]);
    });

    it("lists every small mark by its radius, even one only one feature draws", () => {
        const report = sections({
            "edit-tracks.css": ".et-pill { height: 17px; border-radius: var(--radius-pill); background: var(--tint); font-size: var(--text-micro); }",
        });

        expect(report.mark).toEqual([{key: "var(--radius-pill)", selectors: ["edit-tracks.css .et-pill"]}]);
    });
});
