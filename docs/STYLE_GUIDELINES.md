---
covers:
  - web/assets/css
  - tools/css-ownership.json
  - tools/css-class-ownership.mjs
  - tools/css-color-roles.mjs
  - tools/css-tone-contrast.mjs
  - tools/css-token-contract.mjs
  - tools/css-module-contract.mjs
  - tools/css-style-fingerprint.mjs
  - tools/generate-icons-js.php
  - src/Web/Config/Icon.php
  - src/Web/Presenters
  - src/Web/Views/layout.php
  - src/Core/ValueCatalog.php
  - src/Web/ValueCatalogs
  - src/Web/Controllers/ValueCatalogController.php
  - web/assets/js/app/icons.js
  - web/assets/js/app/toast.js
  - web/assets/js/app/tooltip.js
  - web/assets/js/app/context-menus.js
  - web/assets/js/app/token-field.js
  - web/assets/js/app/value-catalogs.js
  - tests/Unit/Tools/CssContractsTest.php
  - tests/Unit/Web/Config/IconCatalogConsistencyTest.php
  - tests/Unit/Web/Views/UiOptionLabelsAreNamesTest.php
  - tests/Unit/Web/Views/DialogActionRowsTest.php
---

# Style Guidelines

This document holds the rules for how the app's web UI looks, and it is read before any
styling change. The same situation always looks the same, and everything is
driven by CSS custom properties organized in three tiers
(see [CSS Architecture](#0-css-architecture) and [Theming](#10-theming)): per-theme
primitives in `web/assets/css/themes/*.css`, derived scales and role or intent tokens in
`web/assets/css/app/tokens.css`, and components that consume only those tokens.

When auditing code, flag anything that hard-codes a value that has a token, uses the wrong
token for a situation, or diverges from the radius, spacing, and component rules below. A
list of known anti-patterns to grep for is in
[Auditing Checklist](#auditing-checklist).

---

## 0. CSS Architecture

CSS lives under `web/assets/css/app/` as focused component and feature files (mirroring the JS modules in `web/assets/js/app/`). `src/Web/Views/layout.php` assigns every stylesheet to an explicit cascade layer through a cache-busted
`@import`; file order only resolves conflicts inside the same layer.

The low-to-high normal-priority order is `vendor`, `tokens`, `base`, `components`, `features`, `states`, `overrides`. Third-party CSS must stay in `vendor`; transient class/data-attribute rules belong in `states`; `overrides` is reserved for
small, deliberate integration boundaries rather than general feature styling. Never add unlayered application CSS.

Theme files live separately under `web/assets/css/themes/` (`dark.css`, `light.css`,
`auto.css`, `navy.css`, …), are auto-discovered, and join the `tokens` layer. `light.css`
uses `:root`, the always-on fallback, named themes use `[data-theme="<key>"]`, and
`auto.css` uses `@media (prefers-color-scheme: dark) [data-theme="auto"]`. The `data-theme`
attribute is set on `<html>`, so `:root` and the theme selector resolve on the same element,
which is what lets derived tokens recolor. See [Theming](#10-theming).

The three token tiers are:

1. Primitives and tuned overrides, in `themes/*.css`. Themes own their palette, contrast colors, semantic statuses, task scope, style-decoration colors, application chrome, and any component states that require hand-tuned contrast. `light.css` is the fallback, and `dark.css` and `auto.css` may override different subsets.
2. Role tokens, in `tokens.css` `:root`. Each is computed once from the primitives and named for its use case, as [Color Tokens](#2-color-tokens) sets out, such as a tone's wash, border, or icon.
3. Roles and intents, where `tokens.css` `:root` provides shared defaults such as the control recipe layer (`--ctl-*`). Components reference this tier for control colors, and a theme may override a role when the shared recipe does not preserve the intended appearance.

Rules:

- Layer order is the primary cascade contract. Reordering a file inside a layer still requires checking same-layer conflicts.
- Selectors must remain within Stylelint's `0,4,1` specificity budget. Use a component class or `:where()` to lower context weight; do not add an ID selector for styling.
- No selector uses `:has()`, and Stylelint refuses it. Its cost depends on each engine's
  invalidation, and one `:has()` rule over the media table made the Linux window 10 to 20
  times slower than a browser. A state an input holds styles the elements after it, as
  `input:checked ~ .x__face`, and the markup puts the input first. Content fixed when the page
  renders is a class or attribute the server writes. Anything else is a class or attribute set
  by the script that changes the state, in the same statement.
- `!important` is rejected by default. A necessary browser, injected inline-style, or third-party boundary requires a focused Stylelint disable comment explaining the reason.
- One concern per file (e.g. `table.css`, `modals.css`, `preview.css`,
  `settings-libraries.css`).
- A rule lives in exactly one file, and a selector is never duplicated across files.
- Shared component files must depend on shared structural classes, not feature wrapper names. When
  several features need the same variant, add an explicit shared modifier class and let each feature
  opt into it from markup or component configuration.
- Large copied declaration blocks are treated as missing shared structure. The module contract uses
  a stricter threshold inside the settings, [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md), and media-panel ownership families, where
  boundaries are expected to be especially cohesive.
- Split large feature files only at a stable markup owner. Which stylesheet owns which classes,
  and which files form one feature, is recorded in `tools/css-ownership.json`. See
  [Class ownership and naming](#class-ownership-and-naming).
- A new primitive token goes in every `themes/*.css`. A new derived or role token goes once in `tokens.css`. See [Theming](#10-theming).
- Run `npm run lint:css` after CSS changes. It checks token resolution and placement, theme parity,
  duplicate selector contexts, copied structural recipes, shared-module namespaces, class
  ownership, and Stylelint.
  The JavaScript suite also validates both repository contracts for CI.

### Class ownership and naming

Every class has one owning stylesheet, and a class named for a feature is used only by that
feature. A meaning has one look: the next feature that needs a meaning a component draws uses
that component, and [One recipe per meaning](#one-recipe-per-meaning) lists them.
`tools/css-ownership.json` is the single record of ownership, and
`tools/css-class-ownership.mjs` enforces it. The rules below are what the checker prints with
each violation.

Every stylesheet in `web/assets/css/app/` has one kind, and the kind matches the layer
`layout.php` imports it into.

| Kind | Layer | Examples | Who may use its classes |
|---|---|---|---|
| foundation | `tokens`, `base` | `tokens.css`, `base.css` | Anyone |
| component | `components` | `buttons.css`, `modals.css`, `combobox.css`, `tooltip.css` | Anyone |
| feature | `features` | `edit-tracks.css`, `settings-connections.css`, `task-monitor.css` | Only that feature's consumer files |
| state | `states` | `row-status.css`, `interaction-states.css` | Anyone |

| ID | Rule |
|---|---|
| CO1 | Every class in a selector resolves to one owning file through the manifest, or is a state class, a vendor class, or a member of a declared dynamic family. |
| CO2 | A rule in file F names at least one class F owns. A class owned by another file appears in F only inside a selector that also names an F-owned class. `.et-modal .combobox-input` in `edit-tracks.css` is allowed, and a bare `.combobox-input` there is not. |
| CO3 | A component, foundation, or state file never names a class owned by a feature file, including inside `:is()`, `:where()` and `:not()`. |
| CO4 | A feature-owned class appears only in that feature's consumer files. A class a second feature needs moves to a component file and takes a neutral name. |
| CO5 | A consumer file belongs to at most one feature. A partial that two features render is a component and uses component classes. |
| CO6 | A component's owned prefixes name what the component is. They never start with a feature's name or prefix. |
| CO7 | An owned class with no consumer and no dynamic family is deleted. A class built at run time from a prefix, such as `'tm-outcome--' . $tab` or the letter stem in `sp-cov--level<?= $n ?>`, belongs to a family declared in the manifest. |
| CO8 | Every stylesheet appears in the manifest, and its kind matches its layer. |
| CO9 | A feature file never defines a class for a UI pattern that has a canonical component. The manifest's `patterns` map names each pattern's nouns and its component. A class whose rules set only the placement CO10 lists is a hook on a component's element rather than a copy, whatever its name. |
| CO10 | A feature rule on a component's element sets placement only: margin, alignment, order, flex and grid placement, width, min and max height, position, inset, z-index, overflow, and `display: none`, a custom property named with the feature's prefix, and an input a component lists. The element is the rule's subject when it names a component class, and also when it names a feature class that markup puts on the same element as a component class, as `class="btn sf-reject"` does. A subject with no class of its own inside a component, as `.x .option-row-value input`, counts as that component. On a container the manifest lists, the feature may also lay out the content: `display`, `gap`, grid templates, and flex direction and wrap. A context that needs a different size or look uses a variant from the component's file. |
| CO11 | A control is as tall as `--ctl-height`, `--ctl-height-sm`, `--ctl-height-xs`, or `--ctl-height-lg`, and no other height, so a button, a dropdown, a field, a toggle, and a chip of one size line up in a row. The manifest's `controls` names the control classes. A textarea, a field of several lines, takes its own height. |
| CO12 | A feature never draws a pill or a circle on its own class, which is a radius of `--radius-pill`, `999px`, or `50%` with a fill or an edge. A label that reports is a [Badge](#badge) and a choice is a [Chip](#chip). A dot a pseudo-element draws inside an element is a glyph rather than a pill. |

State classes are `is-*` and `has-*`. They are shared vocabulary, and a rule styles one only
compounded with an owned class, as in `.sm-row.is-warn`. Vendor classes are the ones
third-party code emits, such as `fa-*`, `shaka-*`, and `htmx-*`, and CO2 treats them like any
foreign class.

The manifest has these parts.

- `files` gives each stylesheet its kind and the prefixes it owns. An `owns` entry `x` owns
  the class `x` and every class starting with `x-` or `x__`, the longest entry wins, and two
  files never list the same entry. A feature split across files lists its prefix once.
- `features` gives each feature its consumer files as globs. A feature with a `parent`, such
  as a settings page, may also use its parent's classes.
- `containers` names the components that draw only a box around the feature's own content,
  such as `card`, `modal-body`, and `popover`, so a feature may lay that content out. A
  component with parts of its own, such as a builder row or a table cell, is not one.
- A component file's `inputs` lists the custom properties it reads for a feature to set, such
  as `--badge-tone-bg` for a badge whose tone is data or `--shared-builder-columns` for a
  builder's column tracks. A feature sets an input and no other property of the component.
- `presenters` maps each presenter and script factory to the component class it draws, as
  `Badge` to `badge`. The classes a call passes in `extra:` are read as classes on that
  component's element, for CO4 and CO10. Every entry names a presenter class or method under
  `src/Web/Presenters` or an exported script function, and a component class.
- `controls` names the classes that are a control in a row, such as `btn`, `combobox`,
  `control`, `segmented-control`, `search-field`, and `chip`, for CO11.
- `patterns` names each pattern's nouns and the component or foundation stylesheet that
  draws it, as `callout` names `base.css`.
- `families`, `exceptions`, `bannedWords`, `state`, and `vendor` declare the rest.
  `bannedWords` adds page words, such as `library-panel`, to the feature names and prefixes a
  component prefix may not start with. An exception carries a reason a reviewer can judge.
- A family is the prefix one construction builds classes from, such as `tm-outcome--`. It ends
  in `-` or `_`, is at least five characters long, is narrower than the owned prefix it
  extends, and some consumer builds it. A stem that ends in a letter or digit is declared as
  `{"stem": "sp-cov--level", "reason": "..."}`, with what follows the stem as the reason. A
  `state` or `vendor` entry is a class-name prefix without a trailing separator. The checker
  fails on any other entry, because an entry switches rules off for every class it matches.

A class name says which stylesheet owns it.

- A feature class starts with the feature's registered prefix, such as `et-` for Edit Tracks
  or `sf-` for the staged files page. One prefix has one owner.
- A component class starts with the component's noun, such as `switch` or `dropdown-panel`.
  A component name never contains a page or feature word. A data-domain noun is allowed when
  the component shows that domain wherever it appears, as `title-tag-chip` does.
- Modifiers use `--` and elements may use `__`.
- Size variants use one vocabulary across every component: `--xs`, `--sm`, the unmodified
  default, and `--lg`. A component offers only the sizes some context uses. A control's height
  is the size's token: 34px by default, 28px small, 24px extra small, and 44px large. An icon
  button is a square of its size.

A class that a second feature needs is promoted in one commit: it moves to a component file,
it takes a neutral name, every reference in views, presenters, scripts, and tests follows, and
no alias keeps the old name. The manifest changes in the same commit.

The checker runs in `npm run lint:css`, in `tests/js/css-class-ownership.test.js`, in the
`pre-commit` hook on the staged files when a commit stages CSS, markup, a script, or the manifest, and in
`tests/Unit/Tools/CssContractsTest.php`, which puts all three CSS contracts in the merge gate.
The tree carries no violation, and any violation fails the check. A case the rules allow on
purpose is an `exceptions` entry in the manifest with its reason. A violation of CO1, CO2,
CO3, or CO10 names its selector, with the whitespace normalized, and a CO4 violation names the
consumer file. `node tools/css-class-ownership.mjs --report` prints every violation with its
fix. CO9 reads class names and CO12 reads one shape, so a meaning drawn on a class with
another name passes both. `node tools/css-class-ownership.mjs --paint-report` groups the
fills, borders, and shadows features draw on their own classes by token, which shows one
meaning drawn twice before a component exists. Read it before adding a feature rule that
draws a box, and when two features look alike. `tools/css-style-fingerprint.mjs` proves a
refactor changes no computed style, as [Proving a CSS refactor](#proving-a-css-refactor)
describes.

### Proving a CSS refactor

A CSS change meant to change no pixel proves it with a computed-style comparison,
`tools/css-style-fingerprint.mjs`, rather than with screenshots. The tool seeds the visual
suite's fixture, opens each surface in the light and dark themes, and records
`getComputedStyle` for every element and its `::before` and `::after`. Elements are keyed by
their DOM path of tag names and sibling indexes, never by class, so a pure rename produces an
identical fingerprint.

| Reading | What it covers |
|---|---|
| Rest | Every element at 1440px, with the pointer parked and nothing focused |
| Narrow widths | The surfaces marked `narrow` in `list`, again at 960px and 720px, the Compact and Narrow tiers of [§12](#12-responsive-behavior--minimum-window-size) |
| User action states | Each rule that names `:hover`, `:active`, `:focus`, `:focus-visible` or `:focus-within`, forced through CDP on its first rendered subject, with every element near it whose style changed |

1. Before editing, capture the branch point:
   `node tools/css-style-fingerprint.mjs capture before.json`.
2. After the change, capture again with `--targets-from=before.json`, so the same state
   targets are forced, and run `diff before.json after.json`. Any difference is a regression
   until explained.
3. A change meant to restyle one component passes its classes to `diff --class=<names>`, so
   only elements carrying them may change.
4. A change to a rule inside a width media query on a surface outside the narrow set captures
   that surface at every width, as `--surface=edit-tracks --width=1440,960,720`.
5. Run `npm run lint:css` and `npm test`.

The capture keeps `prefers-reduced-motion: reduce` and finished animations, because a moving
value differs in every run. Transitions, `@keyframes`, and states a script sets as a class,
such as an open menu's `is-open`, are therefore outside the proof.
`node tools/css-style-fingerprint.mjs overflow` reports every element whose box reaches past
its container at the supported widths, and `npm run lint:css` runs its quick form.

---

## 1. Rules for every change

- Never hard-code a color that has a token. Use `var(--token)`, with no raw hex (`#ffb6b6`) and no raw `rgba(...)` for theme colors.
- Use the role token for the use case, such as `--warning-bg` for a warning wash or `--danger-icon` for an error icon. A token says what a color is for, never how much of a color it holds.
- Never mix a theme color in a component stylesheet. A `color-mix()` or a relative color of a tone, a neutral role, or a background level belongs in `tokens.css`, as the definition of a role. A use that no role covers gets a new role there (see [Color Tokens](#2-color-tokens)).
- Every color comes from a token, so the light and auto themes work on their own. A literal hex does not re-theme and is a bug.
- Match the situation to its semantic color (see [Semantic Color Usage](#3-semantic-color-usage)). Do not invent new colors for an existing meaning.
- Use the radius scale rather than arbitrary values (see [Border Radius](#5-border-radius)).
- Use the spacing scale for padding, gap, and margin (see [Spacing](#6-spacing--sizing)).
- Do not style state from vanilla JS. Toggle classes or `data-*` attributes and let CSS react, which is the project's HTMX-first stance.
- A rule that reads a class an element gains and loses while the page works, such as HTMX's `htmx-request`, names a class, an attribute, or a tag in its last part, never a bare `*`, and keeps that class out of a `:where()` or `:is()` of its last part, because Chrome restyles every element below an element whose class changes when a rule gives it nothing narrower to look for, which on a list of 500 rows is 25,000 elements. A row that a live list draws first under its heading carries a class the view gives it, such as `sf-item--lead`, rather than a rule that reads its neighbor, such as `.sf-list-head + .sf-item`, because a row inserted at the top of the list then restyles every row after it. [Real-time with Mercure and HTMX](MERCURE_HTMX.md) has the measurements.
- A CSS feature newer than the browser floor is one whose absence only degrades the page, or it raises the floor. CODING_STANDARDS [The browser floor](CODING_STANDARDS.md#the-browser-floor) lists the floor and the features that set it.

---

## 2. Color Tokens

Every color token names what the color is for. A tone such as the warning offers a fixed set
of roles: a wash behind a row, a border, readable text at three prominences, an icon, a solid
fill, and its hover. The page's own ink and surfaces follow the same grammar with the tone
left out. Each role has one value per theme, set once in `tokens.css` or a theme file, so two
elements with the same use case look the same.

[The color roles checker](#the-color-roles-checker) fails on any token or local mix outside
these rules.

### Naming grammar

Tone tokens follow `--{tone}-{role}-{prominence}-{state}`. The page's own ink and surfaces
follow `--{role}-{level}-{state}`, which is the same grammar with the tone left out. Every
slot after the first is optional, and a slot left out means its default. A highlight tone is
two words, its base tone and `highlight`, and is the neon of that tone.

| Slot | Values | Left out means |
|---|---|---|
| tone | `accent`, `accent2`, `accent-highlight`, `success`, `info`, `warning`, `warning-highlight`, `danger`, `danger-highlight`, `running`, `canceled`, `changed`, `queued`, `neutral` | The page's own ink and surfaces |
| role | `bg`, `border`, `text`, `icon`, `content` | The solid tone, used as a fill, a gutter, a dot, or a chart mark |
| prominence | `muted`, `emphasis` | The default prominence for the role |
| level | `deeper`, `main`, `surface`, `elevated`, for `bg` without a tone | `--bg` is not a token. A background without a tone names its level or its state |
| state | `hover`, `active`, `selected`, `disabled` | At rest |

The rules for a name:

- A hyphen separates two slots and nothing else.
- A concept that needs two words gets one word. The role for text on a solid fill is
  `content`, never `on-primary`.
- A numbered sibling takes a digit, as `accent2` does.
- Underscores are not used. `stylelint.config.cjs` requires kebab case for every custom
  property.
- Two states appear in the order `selected` then `hover`, as `--bg-selected-hover`, and no
  other pair is allowed.
- `text` and `border` without a tone take the prominence words. `bg` without a tone takes a
  level, because surfaces stack on top of each other rather than standing out from one.
- `muted` makes a color blend toward the background and `emphasis` makes it stand out. The
  theme decides which direction that is.

| Token | Reads as |
|---|---|
| `--warning` | The solid warning color |
| `--warning-hover` | The solid warning color under the pointer |
| `--warning-bg` | The warning wash behind a row, a badge, or an icon |
| `--warning-text` | Warning text on a surface, such as the line that says why a check failed |
| `--danger-icon` | An error icon on a surface or on the danger wash |
| `--text-emphasis` | Neutral text that should be read first |
| `--border-muted` | A faint neutral separator |
| `--bg-selected` | The background of a selected item on any surface |

The grammar covers color tokens only. Component tokens such as `--ctl-primary-bg-hover`,
`--table-bg`, and `--topbar-text`, and scales such as `--space-10`, `--text-sm`, and
`--z-modal`, keep their own patterns.

### Tone roles

Each tone offers the roles below. A role is declared in `tokens.css` when its first use needs
it, and the checker fails on a declared role that nothing references.

| Token | Use case | Definition in `tokens.css` | Contrast |
|---|---|---|---|
| `--{tone}` | Solid fill, gutter, dot, chart mark | Theme primitive | None |
| `--{tone}-hover` | Solid fill under the pointer | Emphasis step of 0.05 lightness and 5% chroma | None |
| `--{tone}-content` | Text or icon on the solid fill | Per tone | 3 to 1 on `--{tone}` |
| `--{tone}-bg-muted` | Faint wash for a large area, such as a panel | 5% toward `transparent` | None |
| `--{tone}-bg` | Wash behind a row, a badge, or an icon | 10% toward `transparent` | None |
| `--{tone}-bg-hover` | Wash under the pointer | 15% toward `transparent` | None |
| `--{tone}-bg-emphasis` | Strong tint that is still not solid | 25% toward `transparent` | None |
| `--{tone}-border-muted` | Faint tinted border, such as a card edge | 25% toward `transparent` | None |
| `--{tone}-border` | Tinted border | 40% toward `transparent` | None |
| `--{tone}-text-emphasis` | Tone text to read first, such as a title or a count | `--{tone}-text` moved 0.08 further from the background, chroma up 10% | 4.5 to 1 |
| `--{tone}-text` | Ordinary tone text | Per theme | 4.5 to 1 |
| `--{tone}-text-muted` | Supporting tone text, such as a detail line | `--{tone}-text` moved 0.08 toward the background, chroma down 30% | None |
| `--{tone}-icon` | Icon on a surface or on `--{tone}-bg` | `--{tone}`, or a theme's own value where that falls short, and never `--{tone}-text` | 3 to 1 |

A role's value is tuned once in `tokens.css` or a theme, never per component. The accent, the
amber, and the red carry white text in every theme, so their solid fills stay dark enough to hold
it at 3 to 1. A fill bright enough to read as its tone cannot reach 4.5 to 1 with white, and
the amber sits at 3.0, so a filled control has a deeper fill of its own. Muted text reads
less than the text beside it, but the light theme holds it at 4.5 to 1 on a card and on the
page, because a list such as Templates and a chip's tooltip set whole sentences in it, which
`tests/js/muted-text-contrast.test.js` measures. An icon role can
stay brighter than the text role of the same tone, because WCAG asks 3 to 1 of an icon and
4.5 to 1 of text.

| Tones | Roles |
|---|---|
| `accent`, `success`, `info`, `warning`, `danger` | All of them, as uses need |
| `accent-highlight`, `accent2` | Solid, content, text, bg, and border, as uses need. Their placement rules in [Color roles](#color-roles) still apply |
| `warning-highlight`, `danger-highlight` | Solid and content. Their placement rules in [Color roles](#color-roles) still apply |
| `running`, `canceled`, `changed`, `queued`, `neutral` | Solid, text, icon, and the wash and border a status badge needs. Others only when a use appears |

| Tone | Meaning |
|---|---|
| `accent` | The brand and every control: focus, selection, links, primary buttons |
| `accent-highlight` | The reader's own marks, such as a value an edit changed or a filter narrowing a list, the steps of Edit Subtitles that fix the alerts of the subtitle Review opened, and the top bar's current page. Never any other control's own color |
| `accent2` | The second color where two are needed, such as a second chart series, the gold mark a selected item adds to its teal state, a rating's star, and a track's Forced flag beside the teal of its Default flag |
| `success` | Completed, succeeded, healthy |
| `info` | Help, which is the help button and a help tip. Outside a callout, an informational notice such as an info toast |
| `warning` | Caution, needs attention, non-fatal. It is amber, because a yellow wash cannot hold readable text |
| `danger` | Destructive actions, errors, failed states |
| `warning-highlight`, `danger-highlight` | The neon of a warning or an error that must catch the eye, such as the topbar health count |
| `running`, `queued`, `canceled` | The task lifecycle states |
| `changed` | A categorical color with no status meaning |
| `neutral` | Inactive, off, not applicable |

### Item states on a surface

These are backgrounds for an item that sits on any surface: a list row, a menu item, a nav
link, a table row, a chip. They carry no tone in their names, because they are the page's
own interaction states. Their tint comes from the accent, and a theme may tint them
differently.

| Token | Use case | Definition in `tokens.css` |
|---|---|---|
| `--bg-hover` | The item under the pointer, or under the keyboard cursor in a menu, a suggestion list, or a group of fields | Accent at 8% toward `transparent` |
| `--bg-active` | The item being pressed or dragged, or a drop target under a dragged item | Accent at 12% toward `transparent` |
| `--bg-selected` | A selected or checked item, the current page in a navigation list, or the item a pane is showing | Accent at 20% toward `--selected-ground`, and 10% in the dark theme |
| `--bg-selected-hover` | A selected item under the pointer | Accent at 26% toward `--selected-ground`, and 14% in the dark theme |
| `--text-selected` | The text of a selected item that sets its own ink, such as a section nav item | `--text-emphasis`, and the deep teal in the light theme |

They are translucent, so they work on every level without knowing which one is underneath.
The selected states mix toward `--selected-ground`, which is `transparent` in a dark theme
and the card white in the light theme. A tint over the light theme's gray levels reads as
muddy, so a selected item there paints the same clean tint on every level.
The dark theme halves the selected strengths, because 20% of the accent over a near-black
card reads as a saturated slab, and a list that starts mostly checked turns into a sea of it.
Its table tokens compose the same halved strengths.
There the selected wash sits about 3 of 255 levels from the hover wash, so a selected item
never relies on the wash alone. It carries a second cue its family already uses:

- A row or a side list entry takes the [gold mark](#the-gold-selected-mark).
- A choice card takes the `--accent-border` edge, and a quick pick or a task chip takes the
  `--accent` edge doubled by `box-shadow: inset 0 0 0 1px var(--accent)`. Under the pointer
  these take `--border-hover`, so the bright teal edge belongs to the selected item.
- A checkbox row shows its check mark, and a menu item with a check column shows its check.

Three cases paint them differently:

- An item with a fill of its own, such as a card, a tile, or a filled chip, keeps the fill and
  lays the state over it with
  `background-image: linear-gradient(var(--bg-hover), var(--bg-hover))`.
- An item nested in another item that paints a state stays clear, because two translucent
  states stack. A menu row paints the state and its menu item does not.
- An element that overlays scrolled content, such as a sticky table cell, cannot be
  translucent, because the content behind it would show through. Its component token
  composes the same strength over its own fill in `tokens.css`, mixed in srgb, which is how
  the browser paints the translucent state. `--table-bg-hover`, `--table-bg-active`,
  `--table-bg-selected`, and `--table-bg-selected-hover` do this over `--table-bg`,
  `--ctl-bg-hover` over `--bg-elevated`, and `--path-nav-chip-fill` over `--bg-surface`.

### Neutral ink and surfaces

| Token | Use case | Contrast |
|---|---|---|
| `--text-emphasis` | Text to read first: a title, a name, a headline figure | 4.5 to 1 |
| `--text` | Ordinary text: a message, a description, a field label, a value | 4.5 to 1 |
| `--text-muted` | Supporting text: a key, metadata, a note, a placeholder | None |
| `--text-disabled` | A disabled control's text | None, as WCAG exempts it |
| `--contrast` | The strongest text a theme has, black in the light theme and white in the dark one, which a style names as `contrast` for a number written across a bar's fill and the empty track behind it | 4.5 to 1 on both parts of the bar |
| `--border` | The edge of a panel, such as a card, a dialog, a menu box, or a toolbar band, a divider between sections, and a line between rows | None |
| `--edge` | The edge of a thing that must read as one, such as a field, a button, a chip, a pill, or a badge, and a separator inside a menu or under a table's head | None |
| `--border-muted` | A separator where the default is too strong | None |
| `--border-hover` | The border of an interactive surface under the pointer | None |
| `--border-emphasis` | A neutral edge that stands out from the default, such as a dashed edge for something empty, the outline of a brand mark, or a column's resize handle | None |
| `--bg-deeper` | An inset well inside a surface | None |
| `--bg-main` | The page canvas | None |
| `--bg-surface` | A card, a modal, a popover, the topbar | None |
| `--bg-elevated` | A control on a surface, such as an input or a table header | None |

The page is `--bg-main`, the card on it is `--bg-surface`, the control in the card is
`--bg-elevated`, and an inset detail in the control is `--bg-deeper`. A text contrast in the
table holds on `--bg-main`, `--bg-surface`, and `--bg-elevated`.

A panel's edge and a control's edge are two tokens, because a panel may look almost
borderless while a control, a chip, or a menu's separator needs an edge to read as one thing.
`--border` frames the panel and `--edge` outlines the control, and a panel's edge stays the
quieter of the two on every ground. The light theme leaves `--edge` at `--border`, which its
light grounds show well. The dark theme sets `--border` faint and `--edge` a step stronger:

| Dark edge | Token | Contrast on a card, `--bg-surface` | On a menu or a field, `--bg-elevated` |
|---|---|---|---|
| A panel's edge | `--border` | 1.33 to 1 | 1.19 to 1 |
| A control's edge or a separator | `--edge` | 1.65 to 1 | 1.47 to 1 |

The neutral control's `--ctl-border`, `--ctl-ghost-border`, and `--ctl-danger-border` take
`--edge` in every theme but the light one, whose fields keep a darker edge of their own.

A fifth background level is added when at least three places need a structural surface that
no level fits. The new level is one word, joins the level vocabulary, and gets a row here. A
level is never added for an interaction state, which the item states cover, or for one
component, which a component token covers.

### Neutral text by use case

Each kind of text the views render takes one level of the ladder, on every page. A rule that
colors text names its use case here and takes that level, whatever the text beside it does.

| Use case | Examples | Level |
|---|---|---|
| Page title | A page's `h1`, the sign-in title | `--text-emphasis` |
| Dialog or panel title | A modal's title, a side panel's title | `--text-emphasis` |
| Section heading | The heading over a group of rows, a card, or a region | `--text-emphasis` |
| Item name | The name of a row, a card, a file, a task, a setting, or a token | `--text-emphasis` |
| Choice in a menu or a list | A menu item, a combobox option, a suggestion, a picker row | `--text-emphasis` |
| Headline figure | A stat's value, a progress percent, a total | `--text-emphasis` |
| Value in a control | Text typed or picked in an input, through `--ctl-text` | `--text-emphasis` |
| Inherited text | The color the page, a dialog, a menu, a tooltip, a toast, a callout, or a table sets for text with no rule of its own | `--text` |
| Message and description | A dialog's message, a toast, a sentence that says what an item, a setting, or a choice does | `--text` |
| Field label | The label that names an input, a switch, or a check. A flat combobox's title, such as Styles or Filters, takes `--accent-text` | `--text` |
| Value of a fact | The value beside a key, a table cell | `--text` |
| Path | A file or folder path, a breadcrumb | `--text` |
| Verbatim content | A log line, code, a command's output. A lower log level takes `--text-muted` | `--text` |
| Navigation item and tab | A sidebar link, a settings rail link, a tab, a nav list item. It takes `--text-emphasis` under the pointer and when current | `--text` |
| Icon button | A close, clear, search, or help button with no label. It takes `--text-emphasis` under the pointer | `--text` |
| Row action | An add, edit, duplicate, or pin button in a row, a chip, or a path bar. It takes `--accent-text` under the pointer, and a remove or delete action `--danger-icon` | `--text` |
| Key of a fact | A `dt`, a body row's `th`, the label before a value | `--text-muted` |
| Metadata | A size, a duration, an ID, a version, a codec, a detail line under a name | `--text-muted` |
| Count | A number beside a name | `--text-muted` |
| Timestamp | A date, a time, an elapsed, or a relative time | `--text-muted` |
| Group label | The small heading over a group of menu items, nav links, suggestions, or options, and an uppercase banner such as the sidebar's Settings | `--text-muted` |
| Column header | The header row of a table or a list | `--text-muted` |
| Note and hint | A value hint, a caveat, a footnote, a caption, fine print | `--text-muted` |
| Placeholder | The hint in an empty field | `--text-muted` |
| Empty value | "None" or a dash where a value would be | `--text-muted` |
| Separator and chevron | A `/` between crumbs, an arrow between two values, a disclosure chevron | `--text-muted` |
| Off or excluded item | An excluded row, a pending stage, an unknown flag | `--text-muted` |
| Disabled control | A disabled control's text, and an icon toggle that is off, which reads far below one that is on | `--text-disabled` |

A setting's name in a described row, such as a Settings row or a task option, is an item
name, and the field label of a compact form is a field label. A description is a sentence
about what a thing does, and a note is an aside a reader may skip, so a description takes
`--text` and a note `--text-muted`. A neutral icon takes the level of the text beside it, and
a state dot for something inactive takes `--neutral-icon`. A rating's star on a card, the
sheet, or a table cell takes `--accent2-icon`. A light theme takes it to the deepest gold that
still reads as gold, which holds 3 to 1 on a card and on a white row, and a dark theme keeps the
gold itself. On the light theme's gray page the gold reads at 2.75 to 1, which `ACCEPTED` in
`tools/css-tone-contrast.mjs` records, because a star marks the score beside it.

A count or a note in the footer of Edit Subtitles, such as the strip's "2 of 5 still wait" and
the note beside Back to New Subtitles, takes `--text`, because a person reads it to decide what
Checked does next, and `--text-muted` reads at 4.1 to 1 on a dialog in the dark theme and 3.4 to 1
in the light one, under the 4.5 to 1 that small text needs.
`tests/js/edit-subtitles-footer-contrast.test.js` measures both in every theme.

### Choosing a role

Choose the role from what the declaration does, never from the value it has today.

| Declaration | Role |
|---|---|
| `color` on text that sits on a solid tone fill | `--{tone}-content` |
| `color` on text | `--{tone}-text`, `-text-muted`, or `-text-emphasis`, or the neutral `--text` ladder |
| `color` on an icon, an `svg`, or a `::before` that draws an icon glyph | `--{tone}-icon`. An icon beside tone text needs its own rule, because it otherwise inherits the text's color. A neutral icon takes the text level of the text beside it |
| A solid `background` | `--{tone}` |
| A solid `background` under `:hover` | `--{tone}-hover` |
| A translucent `background` | `--{tone}-bg`, or `-bg-muted` or `-bg-emphasis` |
| A translucent `background` under `:hover` | `--{tone}-bg-hover` |
| The `background` of a hovered, highlighted, pressed, or selected item | `--bg-hover`, `--bg-active`, `--bg-selected`, or `--bg-selected-hover` |
| `border-color`, `outline-color`, or a ring drawn with `box-shadow` | `--{tone}-border` or `-border-muted`, or the neutral `--border` |
| A decorative mark, such as an inset `box-shadow` gutter, a swatch, or a chart's cut line | `--{tone}` |
| A state dot, which names a state on its own | `--{tone}-icon`, so it holds 3 to 1 as an icon does |
| A focus ring | `--ctl-focus-ring` and `--ctl-focus-shadow` |
| `fill` or `stroke` in a chart | `--{tone}` or `--series-*` |

Choose the text prominence by how important the text is to read. The thing's own name or
title is emphasis. Ordinary content is the default. A key, a detail line, or a timestamp is
muted. [Neutral text by use case](#neutral-text-by-use-case) gives every use case its level.

A use that fits no role gets a new role. Add it to this catalog and to `tokens.css`, then use
it. A local mix written to get past a missing role fails the checker.

A mix in `tokens.css` between two opaque colors uses oklab. In oklch the mix takes the
shorter way round the hue wheel, so a warning mixed into the dark panel turns violet. A mix
toward `transparent` uses oklab too, because Safari 17 turns its hue in oklch. An item state
composed over a fill uses srgb, so it equals the translucent state the browser composites over
the same fill. A mix in oklab or srgb reads a ground by its `-mix` token, such as
`--elevated-bg-mix`, whose hue is a number where the ground's own is `none`. CODING_STANDARDS
"The browser floor" has the faults behind both, and `browser-floor.test.js` enforces them.

### The color roles checker

`tools/css-color-roles.mjs` reads every stylesheet under `web/assets/css` and applies four
rules. It runs in `npm run lint:css`, in `tests/js/css-color-roles.test.js` and in
`tests/Unit/Tools/CssContractsTest.php`, which puts it in the merge gate.

| ID | Rule |
|---|---|
| CR1 | A color token declared in `tokens.css` or a theme whose first segment is a tone, a prominence word, `text`, `border`, or `bg` follows the grammar. A token that holds a size or a number, such as `--text-sm`, is not a color token |
| CR2 | A `var()` outside `tokens.css` and the theme files, in a stylesheet, a view, or a script, names no color token outside the grammar |
| CR3 | A `color-mix()` or a relative color outside `tokens.css` and the theme files mixes no color token those files declare, including one in a `var()` fallback and one a stylesheet passes through a custom property of its own |
| CR4 | A color token declared in `tokens.css` is referenced by a stylesheet, a view, or a script. A theme primitive is not held to it, because the token contract owns the primitives |

CR3 allows a custom property that a view or a script sets, such as the user-chosen
`--title-tag-color`, because a color known only at run time cannot have a role token. Such a
color may be the origin of a relative color, as a title tag chip derives its Colorful fill
from its tag color. The style decoration palette, `--style-*`, and the file type colors,
`--file-*`, are outside the grammar, so a stylesheet may mix them. A custom property a
stylesheet sets to a theme color carries that color into a mix, so a feature hands a component
role tokens, as `--badge-tone-bg` takes `--success-bg`, rather than a tone to mix.

Every violation fails, and no baseline or exception list exists. `--report` also prints the
violations grouped by rule and file, with a total for each rule.

`tools/css-tone-contrast.mjs` measures every text and icon role that has a floor, in every
theme that defines it, and checks every role token against the sRGB gamut.

### Style palette

The twenty colors a person picks for a style or a title tag are theme tokens, so a saved
`style-red` is each theme's own red. Every theme file sets thirteen tokens per color, and `auto.css`
holds the dark theme's values.

| Token | Use |
|---|---|
| `--style-{color}` | An icon, a border, a bar, stars, or a meter on a row, and a title tag's icon or dot |
| `--style-{color}-text` | Text on a row, and a number colored on a scale |
| `--style-{color}-text-hover`, `-selected`, `-selected-hover` | The same text on a row under the pointer, selected, and both |
| `--style-{color}-text-highlight`, `-highlight-hover`, `-highlight-selected`, `-highlight-selected-hover` | The same text in a highlighted column, in each state of its row |
| `--style-{color}-fill` | A Soft pill, under `--text-emphasis` |
| `--title-tag-{color}-fill` | A Colorful title tag, under `--text-emphasis` |
| `--style-{color}-solid` | A Solid pill |
| `--style-{color}-content` | The Automatic text and icon of a Solid pill |

- A color bright enough to read in a bar is too faint in a thin letter on white, so the light theme's
  `-text` is a deeper shade of each color's hue, inside sRGB and apart from the other nineteen. The
  dark theme's `-text` is the color itself. `StoredColor::textCss()` and `textCssValue()` draw it,
  the text color picker shows it, and the text of a filled pill never takes it.
- A row's states tint it, so the light theme's text goes deeper with them, from `-text` to `-hover`,
  `-selected`, and `-selected-hover`. White leaves no room for a state color light enough to read the
  resting shade on. The dark theme's states are its `-text`.
- A highlighted column tints its cells further, so it has the four `-highlight` shades. In the light theme
  each is the next state's, and in the dark theme the colors that fall below 4.5 to 1 there are lighter.
  A task's result column is a fainter tint, and its text takes the next state's shade.
- A saved style names `-text` alone, and `textState()` in `app/grid-cells` picks the state as the canvas
  draws.
- Every Solid palette fill of the light theme has white text, so a color white cannot be read on has a
  deeper `-solid` than the color itself. The dark theme's `-solid` is the color itself, except black's.
- Soft takes a HEX value or a CSS name too. Its fill is then the color at `--style-soft-fill-l`
  and at most `--style-soft-fill-c`.
- A Colorful title tag has fills of its own, paler than a Soft pill's, because the color of a tag
  is a hint and its label is what a person reads, while the color of a pill is the value. A HEX
  value or a CSS name takes `--title-tag-fill-l` and at most `--title-tag-fill-c`. In the light
  theme a yellow, a lime, or an amber looks olive or brown at the lightness of the others, so those
  three fills are lighter, and `--title-tag-yellow-l-step` and `--title-tag-yellow-c-step` lift a
  HEX value near yellow the same way. The fill has no contrast floor against the page behind it,
  and `tools/css-tone-contrast.mjs` holds the label at 4.5 to 1 and the icon at 3 to 1 on it.
- A tag on the details panel's header is a step deeper in the light theme than a tag anywhere else,
  because a pale fill on the dark band looks paler than the same fill on a white page, so the two
  look the same only when they differ. The one rule is `.title-tag-lane > .title-tag-chip` in
  `tag-chip.css`, with `--title-tag-band-l-step` and `--title-tag-band-c-scale`. The panel of the
  header's +N chip opens on the page's own ground, so its tags keep the fill of every other tag, and
  in the dark theme the step changes nothing. Never make the two equal.
- The text and the icon of a filled pill are Automatic, White, Black, or a HEX value. The adaptive
  white and the adaptive black are tuned to read on a row, so `--style-white-on-fill` and
  `--style-black-on-fill` are what a saved style that names them draws on its pill.
- A saved style can name a theme token of `StoredColor::THEME_TOKENS` as well, such as `contrast`,
  `warning-icon`, or `info`, which the picker shows as its name in the Color field. The light theme's
  orange, amber, yellow, lime, teal, and cyan read below 3 to 1 as an icon on a white row, so a mark
  in a shipped template that needs one of those hues takes `warning-icon`, `info`, or `accent`, which
  `tests/js/style-template-colors.test.js` measures for every template.
- The light theme's `--style-teal` is as light and vivid as the green and the cyan beside it, so it
  sits with them in the set, and it is not the fill of the primary buttons, `--ctl-primary-bg`, which
  is darker and duller because white text sits on it. Its text shade, `--style-teal-text`, sits as deep
  as theirs, at the 4.5 to 1 a row's text needs. `tests/js/tabularr-default-colors.test.js` holds the
  teal near its neighbors.
- A style's icon on a selected row is drawn in its color's `-icon-selected` shade:
  `--style-{color}-icon-selected` for a palette color, and `--{tone}-icon-selected` for a theme
  color of that tone, so `warning` and `warning-icon` share `--warning-icon-selected`. The light
  theme's selected wash is a teal deep enough that a pale icon fades into it, so there each color
  that stands out at less than 3 to 1 on it takes the lightest shade of its hue that does, and every
  other color is its own shade. A theme that defines no shade for a color draws the color itself,
  which `app/grid-cells` writes as the fallback of `var()`. Stars and the lit segments of a meter
  take the same shade of each color they mix, because they are marks too. An icon on a filled pill
  keeps its color, because it is read against the fill, and so does a bar.
- `fillCssValue()` and `fillInkCssValue()` in `app/color-picker` draw what
  `StyleDecoration` draws, and both read `tests/Fixtures/style-fill-parity.json`.
- The picker, `color-picker.css`, shows two grids of `color-swatch`, Adapts to the Theme and
  Same in Every Theme, each under a `color-group-label`. The Soft fills list gray alone, because
  white, gray, and black share one, and no fixed colors. A filled pill's text and icon take
  `color-choice` rows in place of the grids.

`tools/css-tone-contrast.mjs` holds these floors in every theme, so a color change cannot break
one.

| Measured | Floor |
|---|---|
| `-content` on `-solid`, both at the 8 bits a channel the page paints | 4.5 to 1. In the light theme 3.1 to 1 on orange, amber, yellow, lime, teal, cyan, and white, where a deeper fill stops reading as the color |
| `--text-emphasis` on `-fill`, and on a Soft fill of any hue | 4.5 to 1 |
| `-text` on a row at rest, under the pointer, selected, and both, in a tinted column too, and along every scale a template colors a number with | 4.5 to 1, and the dark theme's black as it is, 3 to 1 in a highlighted column |
| `--style-white` and `--style-black` on a row | 3 to 1 |
| Every palette and theme color as an icon on a selected row, at rest and under the pointer, in its `-icon-selected` shade | 3 to 1, and the dark theme's black and the light theme's muted gray as they are |

### Control roles (intent layer)

Interactive controls reference the `--ctl-*` role tokens defined in `tokens.css`, never a tone
or a neutral role directly. Each intent provides a full idle and hover quartet, and the hover
background is a single-layer color that transitions cleanly, with no gradient layers:

- `--ctl-bg`, `--ctl-text`, and `--ctl-border`, with `--ctl-bg-hover`, `--ctl-text-hover`, and `--ctl-border-hover`, are the neutral control.
- `--ctl-primary-*`, `--ctl-ghost-*`, `--ctl-danger-*`, and `--ctl-active-*` are the other intents.
- Hover backgrounds have shared defaults in `tokens.css`. A theme may override the relevant `--ctl-*-hover` role to preserve tuned contrast or a different interaction treatment.
- A filled control's label is white on its fill at 4.5 to 1, at rest and under the pointer, which `tools/css-tone-contrast.mjs` measures. So `--ctl-primary-*` and `--ctl-active-*` are a teal a step deeper than the light theme's accent in every theme, `--ctl-primary-warning-*` an amber deeper than `--warning`, and each hover steps darker. A pressed or a focused button keeps its fill.
- A selected item drawn as a solid fill, such as an active chip, the current nav link, or the current page number, takes `--ctl-active-*`, never `--accent` with `--accent-content`. The current nav link and the current page number also take the [gold mark](#the-gold-selected-mark).

Buttons consume these through the `.btn` system (see [Buttons](#buttons)), and variants only remap the shared role tokens.

### Field and geometry tokens

Typeable controls, meaning text inputs, selects, textareas, and anything a user types a value
into or picks from inside a form, are part of the same `--ctl-*` layer rather than a separate
one. Their idle colors come from the neutral `--ctl-bg`, `--ctl-text`, and `--ctl-border`
above, and the tokens below cover the states and geometry a plain button does not have.
Never reference a background level, a neutral border, or the accent directly.

- `--ctl-placeholder` is the placeholder text.
- `--ctl-focus-border` and `--ctl-focus-ring` are the mandatory focus state, a border and a 2px ring.
- `--ctl-focus-border-warning` and `--ctl-focus-border-danger` are a toned button's focus outline, and `--ctl-focus-border-neutral` is every other control's in a warning or danger confirm. Each holds 3 to 1 on every background level.
- `--ctl-invalid-border` and `--ctl-invalid-ring` are the invalid state, applied by remapping the idle tokens to these locally, in the same pattern as `.btn--primary` remapping `--ctl-*`.
- `--ctl-disabled-opacity` is the opacity a disabled field or menu row takes, plus `cursor: not-allowed`.
- `--ctl-disabled-bg`, `--ctl-disabled-fill`, and `--ctl-disabled-text` are a disabled control's wash, its on state, and its text, as [Disabled controls](#disabled-controls) says.
- `--ctl-check-accent` and `--ctl-check-size` are the accent-color and box size of a native `<input type="checkbox|radio">`.

The geometry tokens define the canonical field box, so every field renders at the same height and radius without hand-coded values:

- `--ctl-height` (`34px`) and `--ctl-height-sm` (`28px`) are the standard and compact, meaning toolbar, field heights.
- `--ctl-height-xs` (`24px`) is the `.btn--xs` button in a dense panel header, tree toolbar, or row, and the `combobox--xs` that stands with such buttons. No other field uses it.
- `--ctl-padding-x` (`10px`) and `--ctl-padding-x-compact` (`6px`) are the horizontal padding of a standard field and of a compact one.
- `--ctl-radius` (`--radius-sm`, `4px`) is every form field's corner radius.
- `--ctl-font-size` (`--text-base`) / `--ctl-font-size-compact` (`--text-sm`).

The label and help-text tokens keep the field's accompanying text consistent:

- `--ctl-label-color` / `--ctl-label-size` (`--text-label`).
- `--ctl-help-color` / `--ctl-help-size` (`--text-caption`).
- `--ctl-gap` (`8px`) is the gap between a field and its label or help text.

Fields and buttons are the same intent layer because they read on the same surfaces, and the
field-only tokens above do not apply to a plain button. A field's invalid and focus states
are composed by remapping its idle `--ctl-*` tokens locally, as `.btn--primary` remaps them,
with no parallel namespace.

All `--ctl-*` tokens derive from per-theme primitives and role tokens, so adding a new theme
requires no `--ctl-*` edit. They recolor on their own.

### Component tokens

`--ctl-*`, `--table-*`, `--topbar-*`, `--task-status-*`, `--task-result-*`, `--modified*`, and
`--series-*` keep their names and point at role tokens. A component that needs a color no
role offers gets a component token in `tokens.css`, never a mix in its own stylesheet.

- `--modified`, `--modified-text`, and `--modified-bg` mark a value an edit changed and nothing
  has saved. They are the highlight, so a mark never reads as the teal of a selected or
  focused control. `--modified-bg` is the tint behind a changed text field's value, mixed in
  oklab so it stays mint over the dark panel. The path bar's Clear Filters button carries the
  same mark, an edge, a tint, and mint text, because it shows only while the reader's own
  filters narrow the view. The media toolbar's Filters and Libraries dropdowns take the edge
  alone while their value narrows the list, and keep their value text and fill. Styles and
  Columns never take it, because they hide no rows. The edge is a 1px highlight line with no
  word beside it, a deliberate exception to the rule below, because the shorter list under it
  carries the meaning.
- `--reencoded` colors the diagonal lines over what Exact Cuts re-encodes on the strip of Adjust Cuts,
  Choose Where to Cut, and Trim at the Joins, and their sample in the legend. It is the purple of the
  series, because the strip's cut is yellow, its playhead blue, its chapter marks pink, its keyframes
  gray, and the keyframe a part starts on teal.
- `--chapter-mark` colors the chapter marks and the join lines on the strips of the same dialogs, and
  their samples in the legend. It is a bright pink of its own, the same in every theme, so a thin line of
  it is told from the blue playhead, the purple lines, and the red edge of a stretch cut out.
- `--playhead`, `--playhead-bg`, and `--playhead-content` mark where the video is in Edit Subtitles:
  the line on the waveform of Edit Cues with the number and the box of the cue being spoken, the row
  of the cue being spoken in the preview panel, and the line of Sync to Audio the video plays from.
  They take the information blue, because teal is the selection there and red says that something is
  wrong. A mark that moves while the video plays changes colors alone, never a size or a weight of the
  text, because a change of size lays out the whole table again, thousands of rows of it.
- A media table row a task completed or updated shows its status badge as the solid
  highlight with `--accent-highlight-content`, because the reader's own run changed it.
- `.filename-match` marks the top search's text terms in a media table filename, as a
  highlight wash behind the filename's own color, and as the solid highlight with
  `--accent-highlight-content` on a selected row. `App\Web\Presenters\SearchMatchHighlighter` writes
  every mark and escapes every slice around it.
- A 1px line or an icon in `--accent-highlight` reads below 3 to 1 on white, so it always sits beside
  a word, a badge, or a tint that carries the same meaning.
- `--bulk-bar-danger-text` and `--bulk-bar-danger-border` draw the danger button on the
  bulk-action bar. The bar inverts the page, with a `--text-emphasis` fill and `--bg-elevated`
  ink, so they mix the danger tone into that ink in oklab, for every destructive decision,
  such as Staged Files' Reject, whether its outputs go to the trash or are deleted. `--bulk-bar-text-muted` is the
  bar's supporting figure and `--bulk-bar-border` the edge of its outline buttons, each the
  ink faded toward the fill.
- `--overlay-loading` dims a pane while its content reloads, such as the media table and
  the media panel.
- `--path-nav-chip-danger-fill` is the opaque fill of a path or filter chip whose clear button
  is under the pointer or shows keyboard focus, which `path-nav.js` marks on the chip as
  `is-clearing`. The chip's revealed actions and their fade cover its label, so the fill
  cannot be the translucent `--danger-bg`. It composes that wash over `--bg-surface`.
- `--table-header-bg-pinned` is the header of a pinned media table column. The header is
  sticky, so it is `--accent-bg` composed over `--bg-elevated` in srgb.
- `--header-chip-bg` is black at 42% toward `transparent` in every theme, for a chip or a
  control that sits on artwork, such as `badge--overlay`, the detail band's connections, and
  Explore Library. The picture shows through it, it holds its text where the shade is
  lightest, and its text is `--header-text`. It is not the accent, because a header full of
  accent chips reads as a row of primary buttons, of which a view has one.
  `--header-chip-bg-hover` is the same black at 62%. `--header-badge-bg` is `--text-emphasis` at 14%, a faint tint of the ink for
  a fact on artwork, such as the detail band's type and year, since a tint of the accent on an
  accent header does not read as a chip. `--header-mark-border` is `--header-text` at 70%, the
  edge of what the header names, the detail band's episode code and library, which take no
  fill.
- `--header-shade` is a dark shade over artwork that stays dark in every theme, heaviest on the
  left where the words sit, for [modal art](#modal-art). Its words take `--header-text`, its
  muted line `--header-text-muted`, and both cast the `--header-text-shade` shadow.
- `--header-overlay` is the shade over the media panel's bands, dark in every theme, and the
  teal shows on it twice: as a glow from its top left corner and as a wash along the whole top
  edge of the band that fades to nothing at 70% of the band's height. The poster covers the
  corner and hides the glow's strongest part, so the wash carries the teal across the rest of
  the band, and no solid line runs along the top edge. The dark themes shade with the surface,
  under a glow of the accent at 35% and a wash at 28%. The light theme shades the Full band's
  122px with `--header-band-ground`, a slate halfway between `--frame` and `--text-emphasis`,
  and the sheet below it with the accent, so the sheet's `--sheet-veil` fades the artwork into
  the surface through the accent. Its glow is at 40% and its wash at 33%, five points stronger,
  because the teal stands out less beside a light page, and both take `--header-glow`, the dark
  theme's teal, because the light theme's own darker and grayer teal barely shows on the dark
  band. Everything else in the light theme, the sheet's shade included, keeps its own accent.
- `--header-tab-bg` is the opaque ground of the tabs along a header's bottom edge, the dark
  gray `oklch(0.21 0.004 250)` in the light theme and the darker `oklch(0.15 0.004 250)` in the
  dark themes, because their band lays `--bg-surface` over the artwork at 92% beside the tabs,
  so over a dark picture it is about as light as the light theme's gray and the tabs would
  blend into it. Both grays are as neutral as `--bg-deeper`, because the band's blue would add
  a color of its own under the tabs, and in the light theme the gray replaces a near black
  that read as black among the theme's softer colors. `--header-tab-bg-hover` lifts it toward `--header-text`, and
  `--header-tab-text` is that text a little dimmed. The open tab takes `--sheet-tab-ground`,
  the sheet's veil in the dark themes and its top color opaque in the light theme, where the
  tab lies on the slate rather than over the accent.
- `--scrollbar-thumb` is the same strength of the accent, for a scrollbar thumb at rest. The
  thumb takes the solid `--accent` under the pointer.
- `--task-result-changed` and `--task-result-would-change` are shades of the accent, 0.10
  further from the background and 0.20 toward it, so a change, a dry run's change, and a
  success stay apart in one bar. `--task-result-none` is half the unchanged gray, the whole
  bar of a finished run that processed no file.
- `--task-status-*-bg` and `--task-status-*-border` are the wash and edge of each run state,
  for the task card's status badge.
- `--task-picker-recent-bg` and `--task-picker-recent-border` are the ground and edge of a task
  row on the Run Task dialog's Recently Used tray: the tray's own 5% accent wash over the card
  and the tray's faint accent edge, in every theme, so the tray and its rows read as one panel
  set apart from the category list. A row's hover lays `--bg-hover`, the accent at 8%, over
  that ground, so a hovered row stays a step stronger, and a disabled row keeps the ground and
  the edge under the pointer.
- `--header-control-bg-hover` and `--header-control-border-hover` are a control on artwork
  under the pointer or open, such as the details panel's title menu. The picture has no
  surface for an item state, so they lift the header text's color behind the glyph.
- `--ctl-primary-divider` is the edge between the two halves of a primary split button.
- `--state-dot-live-ring` is the halo around the live state dot.
- `--video-frame-top` and `--video-frame-shadow` draw the subtitle style preview's video
  frame and the subtitle's drop shadow. They stand for a picture, so they ignore the theme.
- `--video-note-bg` is the ground of a note over a player's picture, such as the one about a seek
  that landed elsewhere, with `--white` text on it in either theme.

### Task scope

- `--task-system` is for system-initiated tasks, in blue.
- `--task-user` is for user-initiated tasks, in green.
  Both are used for the left border and the scope dot on task cards. Keep this mapping fixed.

### Overlays, backdrop, shadow

- `--backdrop` is the standard dark scrim behind every modal. Never invent a per-modal `rgba(...)` backdrop.
- `--shadow` is the token fed into every `box-shadow`.
- `--shadow-text` is for text shadows over imagery, and it follows the theme: black in the dark theme and white in
  the light one. Two header words cast the same shadow in every theme instead, so each reads its own token from
  tokens.css. The library header's words take `--header-words-shadow`, a soft black, because they are light on the
  picture in both themes, and the title of a movie or show takes `--header-title-glow`, a soft white glow.

---

## 3. Semantic Color Usage

A meaning takes one tone on every page. The element decides the tone from this table, and
[Choosing a role](#choosing-a-role) then picks the role within that tone.

| Element | Tone | Typical roles |
|---|---|---|
| A primary button, an active view toggle, a switch that is on | `accent`, through a control intent | `--ctl-primary-*`, `--ctl-active-*` |
| A link, a focus ring, a selected edge | `accent` | `--accent-text`, `--ctl-focus-ring`, `--accent-border` |
| A hovered, pressed, or selected item | The item states, tinted from the accent | `--bg-hover`, `--bg-active`, `--bg-selected`, `--bg-selected-hover` |
| A delete button, an error, a failed row or task, and the Irreversible, Removes Tracks, Replaces Tracks, and Removes Files labels of a task in Run Task, which name the riskiest things a run does | `danger` | `--ctl-danger-*` or `--ctl-primary-danger-*` on a control, `--danger-text`, `--danger-icon`, `--danger-bg` |
| A completed task, a healthy check | `success` | `--success-text`, `--success-icon`, `--success-bg` |
| Something wrong, or something that needs care before acting: a non-fatal problem, a failed or refused check, a run completed with errors, an action that cannot be taken back, a mark such as Experimental, Deprecated, Lossy, or the Removes Tracks badge of a track preset | `warning` | `--warning-text`, `--warning-icon`, `--warning-bg` |
| News, a person's own choice, a limit, or an ordinary event: a newer release, an update of a tool, an override the person made, a feature the person turned off, a list cut at its limit, a file that moved or was renamed | `info` | `--info-text`, `--info-icon`, `--info-bg` |
| Help: a help tip | `info`, as [Help widgets](#help-widgets) sets | `--info-icon`, `--info-bg` |
| The help button and every other help question mark | Neither, the text color, as the top bar's help button has | `--ctl-ghost-text`, and `--ctl-ghost-text-hover` under the pointer and on focus |
| A help icon beside a control | Neither, the muted text gray | `--text-muted`, and `--text-emphasis` under the pointer and on focus |
| An informational notice outside a callout, such as an info toast | `info` | `--info-text`, `--info-icon`, `--info-bg` |
| A task that is running, queued, or canceled | `running`, `queued`, `canceled` | `--{tone}-text`, and the solid tone for a mark |
| Something inactive or not applicable, a neutral fill such as a progress track | `neutral` | `--neutral-text`, `--neutral-icon`, `--neutral-bg` |
| A value an edit changed, a search match, and the row of the order an Episode Matching card is open on | `accent-highlight`, under the placement rules in [Color roles](#color-roles) | `--accent-highlight-text`, `--accent-highlight-bg-emphasis`, and `--accent-highlight-bg` for a wash across a table row |
| A system task and a user task | Neither, a categorical pair outside the tones | `--task-system`, `--task-user` |
| A track kind or a library type, such as an audio track or a music library | `accent` | `--accent-icon` |
| A file | Neither, its extension's color, as [File and track icons](#file-and-track-icons) says | `FileIcon`, `--file-*` |

Every link takes `--accent-text` with no underline, visited or not, and `--accent-text-emphasis` on
hover, from the one rule in `base.css` that `:where()` keeps at no specificity, so a link drawn as a
button, a menu row, a badge, or a card keeps the look its own class gives it. A link that has focus
from the keyboard shows a `2px` ring in `--ctl-focus-border`. A link in a warning or an information
color underlines on hover, because its hover cannot be a color, and `links-take-the-accent.test.js`
lists every underline the stylesheets draw.

- A status tone marks its status and nothing else. A control is never amber for emphasis,
  and an error is never teal.
- The warning tone means that something is wrong or needs care before acting, so a person who
  sees amber looks for a fault or stops to think. News, a person's own choices, limits, and
  ordinary events take the info tone with the info icon or none, because drawing them in amber
  teaches a person to pass amber by. A newer release is the plainest case: it is news, so the
  top bar's reminder, the Status health list, and the Updates section all draw it in blue.
- A control takes its tone through its `--ctl-*` intent, as
  [Control roles](#control-roles-intent-layer) says, rather than naming a tone role.
- A disabled control drops its tone, as [Disabled controls](#disabled-controls) says. A field
  or a menu row, which has no tone, dims to `--ctl-disabled-opacity` and sets
  `cursor: not-allowed`.
- Text that reads as disabled with no dimmed control around it, such as an icon toggle that
  is off, takes `--text-disabled`.

### Disabled controls

A control that cannot be used never reads as one that can, in either theme. A disabled button
of any tone, a link styled as a button, a switch, a checkbox or a radio, a segmented control, a
chip, and a choice card drop their accent, warning, or danger color for the disabled tokens,
on or off and chosen or not. The stylesheet that owns each control sets them.

| Token | What it paints |
|---|---|
| `--ctl-disabled-bg` | The flat gray wash of a disabled button, segmented item, chip, or choice card, and a switch track that is off. It has no edge. |
| `--ctl-disabled-fill` | The stronger gray of a disabled control that is on: a switch track, a checked box, a chosen segmented item or a pressed chip under `--text-emphasis`, and the thumb of a switch that is off. |
| `--ctl-disabled-text` | Its text and its icon, `--text-muted`, a step under ordinary text so it stays readable. |

- Nothing fades a disabled control with opacity, which would fade its text with it.
- A link styled as a button and a quiet button keep no wash, and only their text turns gray.
- A rule that turns a control on in a tone is followed by a disabled rule that sets the same
  property, so the tone never shows through, such as the small switch's teal edge.
- A chosen segmented item and a pressed chip stay apart from the rest, so a disabled choice
  still shows which one is set.
- The pointer never lights a disabled control, the label of a disabled radio included.
- A button disabled by `aria-disabled` stays in the tab order so its tooltip says why, and it
  draws a focus ring of its own, because the disabled rule drops the edge and the shadow.
- A checkbox or a radio turns gray by remapping `--ctl-check-accent` on the box itself, so a
  component that draws one from a later layer draws it gray too.
- The current page of a pager is disabled to be inert and keeps its fill, because the fill
  says which page it is.
- `DisabledControlsDropTheirToneTest` holds these, and finds a feature's own class or ID on a
  button from the views and the scripts that write it.

### One recipe per meaning

A meaning is drawn one way on every page. The table names the recipe for each meaning more
than one feature draws, and a feature that needs one uses it rather than drawing its own.
The paint report in [Class ownership and naming](#class-ownership-and-naming) finds a
meaning drawn twice.

| Meaning | Recipe |
|---|---|
| The selected item in a side list | [Section nav](#section-nav), the `--bg-selected` wash and a 3px gold bar |
| A hovered row or item | `--bg-hover` |
| A selected row | `--bg-selected` |
| A checkbox or a radio drawn as a box, with its name and description | [Choice card](#choice-card) |
| A selected box | The `--accent-border` edge over the `--bg-selected` wash, as a checked choice card and a selected [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) row draw |
| A glyph in a tinted square that heads a section, a pane, or a player | [Icon tile](#icon-tile) |
| The column names over a list | The [data table](#data-table)'s head, or a [list head](#list-head) over a list whose rows are a grid |
| A figure with its name | [Stat tile](#stat-tile) |
| A total over time | [Growth chart](#growth-chart) |
| A name as another app or a pattern writes it | [Code token](#code-token) |
| Log lines a person reads or follows | [Log pane](#log-pane) |
| A file's format, such as its extension or its container | A small [badge](#badge) |
| A count, a state, or a fact in a pill | [Badge](#badge) |
| A choice among several, in a strip | [Chip](#chip) |
| A value an edit changed | The modified mark, a 1px `--modified` border over the `--modified-bg` tint, as `.control.is-modified` and `.lang-field.is-modified` draw, and the `--modified-bg` tint behind the changed part of a text. Buttons and track flags use the border alone because a fill reads as pressed. |
| A filter for each kind of row | A `chip--sm chip--wash` per kind, in a strip whose every chip is `chip--wash`, which leads with a [state dot](#state-dot) in the tone of that kind's rows and then the kind's icon where its rows carry one |
| What changed between an original and its output, a line per change | The [change list](#change-list), `partials/_change-list.php` |
| A file's name now over the name it gets | The [name change](#name-change), as Bulk Rename and Rename in Sonarr draw their file lists |
| What a change did, Before beside After | The diff in `diff-view.css`: a row per change, a tint on each side that holds content with one edge in its tone where the row's content starts, a striped side that has none, a note line under the row, which a track row draws as a callout of its own, and a fold over each unchanged run. A subtitle diff is `partials/_cue-diff.php` and the MediaInfo track map `partials/_track-diff.php`, whose rows open a `field-diff` table. An NFO file's tags are `nfo-diff__tag` cells of `partials/_nfo-diff.php`. In a dialog or a panel the diff is a bordered card inside its padding, as `compare.css` draws it |
| A text file shown read only, such as an NFO file a run wrote | `.compare-text` in `compare.css`, a `<pre>` inside `.compare-scroll` under the `compare-files` header, as `partials/written-file-modal.php` draws it |
| One choice of a few, such as what to do with a taken name | [Segmented control](#segmented-control) |
| A paragraph the reader must not skip | `.callout` with its tone |
| A field with buttons at its end | `control-join` in [Inputs](#inputs) |
| A button that adds a row to a list | `btn btn--sm btn--ghost` with the add icon |
| An action at the end of a row | `btn btn--xs btn--quiet`, with `btn--icon` for a glyph alone |
| A glyph button with no frame beside a field or a file, such as a remove × | `btn btn--icon btn--sm btn--quiet`, with `btn--active` while what it opens is open |
| A list or a form set in a box inside a dialog | A [card](#card), `card--flush` for a list and `card--sm` for a form |
| A list of saved or recent paths | [Jump list](#jump-list), inside a popover or a flush card |
| The rule between two groups of a side list | `section-nav-sep` in [Section nav](#section-nav) |
| A line that joins the steps of a timeline | A 2px `--border` line that the feature draws from node to node |
| The body of a page outside the app shell | `standalone-shell` in `base.css`, as [Page Layout](#11-page-layout) says |
| Where a dragged item lands | [Drop line](#drop-line) |
| A box that takes dropped files | [Drop zone](#drop-zone) |
| A row with a problem | The tone's wash with a leading edge in the tone, as Bulk Rename's blocked rows and the log viewer's warning lines draw |
| A divider between sections | `1px solid var(--border)`, for a head, a foot, or a band of a panel or a dialog |
| A separator between groups of a menu, or the rule under a table's head | `1px solid var(--edge)`, because it separates rows inside one box rather than framing the box |
| A divider between rows of one list | `1px solid var(--border-muted)`, because the panel's own border frames the set |

### Task status lane

A task's state on a file draws as a chip in the media table's status lane, on a Posters view
card, and on the card a click on the chip opens. Each state has one fill and one ink, the
`--lane-<state>-fill` and `--lane-<state>-ink` tokens in `tokens.css`, and every place that
draws a task state reads those two tokens and no other color.

| State | Fill | Ink |
|-------|------|-----|
| `queued` | `--queued` at mid-tone | `--white` |
| `running` | `--running` at mid-tone | `--white` |
| `updated` | `--success` at mid-tone | `--white` |
| `deferred` | `--warning` at mid-tone | `--white` |
| `failed` | `--danger` | `--white` |
| `blocked` | a warning tint of the elevated surface | `--warning-text` |
| `unchanged` | a neutral tint of the elevated surface | `--text` |

- A solid state is a white glyph on a fill of mid-tone lightness, as `failed` always was, and
  never the neon highlight, because a black glyph on a bright fill is hard on the eyes. A tinted
  state keeps its tint with ink that passes contrast against it.
- The glyph and the label text pass 4.5:1 against their fill in the light theme, the dark
  theme, and a dark system theme. `tests/js/task-status-lane-colors.test.js` measures each
  state in each theme and finds every stylesheet rule that draws a task state, so a rule with a
  color of its own fails it.
- The chip shows the run's own task icon in every state, and the state shows only in the fill
  and the hover text. A state's own glyph, such as `fa-circle-xmark` for `failed`, is drawn only
  while the page does not know the run's task. A chip never spins.
- A click on a chip opens the card of what the task did to that file, and the card's Open the
  Task Log link opens the log. The hover text says "Select to see what the task did."

### Task icons

Each task's `#[Task] icon:`, and each system task's icon in `TaskRegistry`, follows one rule:
the icon says what the task does to the file. Tasks of one kind, such as Rename or Subtitles,
share a family of glyphs and differ inside it, and no two tasks a person could run on the same
files share one icon, so a chip in the status lane names its task. A Get Latest or a sync task
that a connection type adds takes the glyph its `ConnectionTypeDescriptor` names.

- An icon is a glyph of the bundled Font Awesome Free solid set, which
  `font-awesome-solid-catalog.js` lists.
- The state of a run never changes a task's icon. It shows in the chip's fill and its hover
  text, as [Task status lane](#task-status-lane) says.
- `TaskIconRuleTest` fails when two tasks of one kind declare one icon, when two tasks a person
  can run declare one icon, or when a task declares an icon outside the set.

### File and track icons

A file and a track draw differently, so a subtitle file never reads as a subtitle track.

- A file takes its extension's icon and color from `SettingsRegistry::FILE_ICON_DEFAULT_MAP`.
  `App\Web\Presenters\FileIcon` renders it, as the media table's filename column, the Edit
  Tracks file heading, and the Edit Subtitles rows do.
- A file whose spec names no color takes the `--file-*` token of its kind: `--file-video`,
  `--file-audio`, `--file-subtitle`, `--file-image`, or `--file-text`, and a generic file takes
  `--text`. These tokens sit in `:root`, so no theme adjusts them.
- A track kind and a library type take `--accent-icon` on every page, and the glyph tells
  them apart. The glyphs are `Icon::TrackVideo`, `TrackAudio`, and `TrackText` for tracks, and
  `MovieType`, `SeriesType`, and `MusicLibraryType` for libraries.

---

## 4. Typography

The app draws its text in two faces it serves itself, so every computer shows the same
interface. Segoe UI exists only on Windows and cannot be bundled, and the system monospace
differed on every machine. `web/assets/css/app/fonts.css` declares both faces from the files
under `web/assets/fonts/ibm-plex/`, and `BundledFontsTest` holds the stylesheets to them.

- IBM Plex Sans is the interface font, token `--font-ui`, set on `body.app-shell` and
  `body.standalone-shell`. It is the variable build and draws every weight from 100 to 700.
- IBM Plex Mono is the monospace font, token `--font-mono`. It is drawn as Plex Sans's
  partner, so a path beside a label changes face gently. It draws 400, 500, 600, and 700
  upright and 400 italic.
- No component sets `font-family` except through the two tokens or `inherit`. The base
  layer hands `code`, `kbd`, `pre`, and `samp` the mono token and form controls the inherited
  family. Font Awesome and the subtitle convert preview, which draws a subtitle's own font,
  are the two exceptions.
- A filename is a name, not code, and is set in Plex Sans everywhere. So is a title, a tag,
  a language or format code, and an episode code.
- Plex Mono is for what a user reads or types exactly: a path, an address, a database table
  name, log and CLI output, JSON, a regex, a filter pattern, and a template token.
- A number is never set in monospace to line it up. It stays in Plex Sans, whose figures are
  tabular by default, and a column of numbers states `font-variant-numeric: tabular-nums`
  so the alignment survives a fallback face.
- Both stacks fall back to the system's fonts. Japanese, Chinese, and Korean are not bundled
  and fall back per character, to Yu Gothic or Meiryo on Windows, Hiragino on a Mac, and
  Noto Sans CJK on Linux. Plex Mono draws no Greek, which falls back the same way.
- The shells set `font-synthesis: none`, so the browser never fakes a bold or an italic. A
  weight or style the faces do not draw renders in the nearest one they do.
- The size tokens are below. Use them rather than hard-coding a `font-size`.

| Token            | Value      | Use for                                                                      |
|------------------|------------|------------------------------------------------------------------------------|
| `--text-micro`   | `0.68rem`  | Task-card status, micro chips.                                               |
| `--text-caption` | `0.75rem`  | Captions, badges.                                                            |
| `--text-xs`      | `0.78rem`  | Compact/dense fields, monospace previews, inline controls in dense toolbars. |
| `--text-label`   | `0.8rem`   | Labels, metadata, table headers.                                             |
| `--text-sm`      | `0.875rem` | Default controls / buttons.                                                  |
| `--text-base`    | `0.95rem`  | Body, inputs.                                                                |
| `--text-md`      | `1.1rem`   | Subsection headings and emphasized values.                                   |
| `--text-lg`      | `1.2rem`   | Modal titles.                                                                |
| `--text-xl`      | `2rem`     | Large page and hero headings.                                                |

Large symbolic glyphs that are visually sized rather than part of the text hierarchy use `--icon-lg` (`1.5rem`). Smaller icons inherit the surrounding text size.

Section headings use the `<h2>` and `<h3>` defaults. The legacy `0.62rem`, `0.82rem`, and
`0.9rem` values round to the nearest token when they are migrated.

- The weights are `400` for body, `500` for labels and emphasis, `600` for headers and strong, and `700` for uppercase section labels. The one `300` is the task monitor's large progress figure. A weight above `700` draws as `700`.
- Uppercase labels use `text-transform: uppercase; letter-spacing: 0.06em;` for sidebar and section banners, colored `--text-muted` as a group label is.

---

## 5. Border Radius

Use only these steps, matching the step to the element class:

| Token value | Use for                                                                                                      |
|-------------|--------------------------------------------------------------------------------------------------------------|
| `3px`       | Tiny media (poster thumbnails), micro chips, a legend swatch, a thin bar's ends.                             |
| `4px`       | Form fields: inputs, search fields, the per-page select, small wells.                                        |
| `6px`       | Standard controls: selects, dropdown triggers, toolbar selects, input wraps, the `.btn--xs` button.          |
| `8px`       | **Default for buttons, segmented controls, nav links, cards-as-controls, popovers/dropdown panels, topbar buttons.** |
| `10px`      | Large content cards: table card, path-filter bar, panel frames, library hero.                                |
| `12px`      | Large surface cards: the sign-in card, the task dashboard's cards.                                           |
| `999px`     | Badges, chips, and progress bars (fully rounded).                                                             |

`.btn`, every button variant but `.btn--xs`, and the segmented control use `--radius-lg` (`8px`),
and form inputs use `--radius-sm` (`4px`) or `--radius-md` (`6px`). A segmented control is a row
of buttons, so it takes the button's corner at both its sizes rather than a field's `--ctl-radius`. A radius is a token or `0`, `50%`, or
`inherit`, and Stylelint rejects a length written out.

The radius tokens are defined in `tokens.css`. Reference them rather than a literal:

| Token           | Value   |
|-----------------|---------|
| `--radius-xs`   | `3px`   |
| `--radius-sm`   | `4px`   |
| `--radius-md`   | `6px`   |
| `--radius-lg`   | `8px`   |
| `--radius-xl`   | `10px`  |
| `--radius-2xl`  | `12px`  |
| `--radius-pill` | `999px` |

---

## 6. Spacing & Sizing

Use one step scale for `padding`, `gap`, and `margin`: `3, 4, 6, 8, 10, 12, 14, 16, 20, 24px`. Avoid an odd value such as `7px` or `13px` unless it aligns to an icon box.

The spacing tokens are defined in `tokens.css` and adopted across all files: `--space-1: 2px`, `--space-2: 4px`, `--space-3: 6px`, `--space-4: 8px`, `--space-5: 10px`, `--space-6: 12px`, `--space-7: 14px`, `--space-8: 16px`, `--space-9: 20px`,
`--space-10: 24px`.

The canonical paddings are:

- Buttons: `8px 16px` standard, `7px 12px` compact toolbar or ghost, `5px 10px` small or topbar.
- Inputs and comboboxes: `8px 10px` in a form, `5px 8px` in a compact toolbar.
- Cards: `10–12px` for a control card, `16px` for a modal section.
- Modal header and footer: `12px 16px` in every dialog, and `16px` around the body.
- List and menu items: `7px 12px`.
- Nav links: `10px 12px`.

The layout constants are:

- Topbar height `56px`, sidebar width `220px`, brand min-width `204px`.
- Standard control height `34px`, for a dropdown trigger and the view-toggle buttons. Keep the controls on a row aligned to it.
- Gaps of `6–10px` between related controls, and `8px` as the default flex `gap`.

### List indent

Every list that shows bullets or numbers stands at one indent, `--list-indent: 2em` in
`tokens.css`, so the markers of a gate page, a dialog, a help page, and a settings note line up
the same way beside their text. base.css gives it to every `ul` and `ol` with
`:where(ul, ol) { padding-inline-start: var(--list-indent); }`, which has no specificity, so a
class still wins over it.

- A list with markers sets no `padding`, `padding-left`, `padding-inline`, or
  `padding-inline-start` of its own, whether its rule names its class or a bare `ul` or `ol`. Its
  margin, gap, and the padding of its items stay its own.
- A list drawn without markers, such as a list of rows, steps drawn as cards, or a picker, sets
  `list-style: none` and keeps the padding its class gives it.

`ListsWithMarkersShareOneIndentTest` reads every list class in the views, presenters, and
scripts, and fails when a stylesheet sets the start padding of one that shows its markers.

### Parts of a line

No text sets two parts apart with a middle dot, because a dot joins the parts it stands between
while a space sets them apart. The rule holds for every line, such as a size and a date, a
caption of counts, a dialog's subtitle, or the facts under a title.

- Parts that are separate elements on a line stand in a `parts` line, which base.css owns. Each
  part is a `<span>` of its own, written by `LineParts::html()` in a view and by `partsHtml()` or
  `setParts()` from app/core in a script, and the line sets the parts apart by `--space-6`, the
  one gap every line of parts uses. A space stands between two parts in the markup, which the
  flex line lays out as nothing and a screen reader reads, and an empty part is left out.
- `parts--inline` runs the line on inside a line of text, such as after a label or in a tab's
  summary, and `parts--cut` keeps it on one line and cuts the last part that does not fit with
  an ellipsis, for a row whose height stays even. A cut line carries its whole text, the parts
  joined by commas, in its tooltip.
- A line whose own rule already lays it out as a flex row, such as a statusbar or a dialog's
  note line, sets the same `--space-6` gap between its parts rather than drawing a dot.
- Where the parts sit inside one text that a person reads, such as a tooltip, a menu item, a
  combobox option, a chip, a log line, a scan's progress line, or a toast, a space cannot set
  them apart, so the parts become words: a comma, "and", a colon before a count, parentheses
  around a detail, or a sentence. Clauses that hold commas of their own, such as a task's result
  counts, are joined by semicolons.
- The name of a field with its group reads as one name, such as "Video Width" or "Audio Track 2
  Language", which `FieldName::of()` and `groupedFieldName()` write, and a word that ends one part
  and starts the next is said once, so File and File Size read "File Size".

`NoMiddleDotSeparatorsTest` reads the PHP under src, the scripts, and the stylesheets, the
website's PHP, templates, pages, script, and stylesheet, and the preset website's PHP and
templates, for a middle dot in any spelling, and
names the few that separate nothing, such as a character the symbol picker offers. The website and
the preset website set parts apart with a dash, a hyphen with a space on each side, such as the
browser tab title "Arch Linux - Tabularr" and the footer's line, where the author's name and the
years of the copyright stand on either side of a dash.

---

## 7. Components

This section is the component catalog. Each canonical component has an entry that names its
stylesheet, its classes, its size variants with the context each size is for, and its markup.
A feature places a component inside its own markup and sets only its placement (CO10). It
never builds a copy under its own prefix (CO9).

| Component | Stylesheet | Sizes |
|---|---|---|
| [Buttons](#buttons) | `buttons.css` | `btn--xs`, `btn--sm`, default; `btn--icon`, `btn--fold` |
| [Inputs](#inputs) | `forms.css` | `control--sm`, default; `control--mono`, `control--static`, `control--bare`, `control--fit`; `control-join` |
| [Combobox](#combobox) | `combobox.css` | `combobox--xs`, `combobox--sm`, default; `combobox--fit` |
| [Date field](#date-field) | `date-field.css` | `combobox--sm`, default |
| [Modals](#modals-canonical-structure) | `modals.css` | `modal-size--sm`, `--md`, `--lg`, `--standard`, `--builder`, `--wide`, `--elastic`; `modal-header--sm`, `modal-title--sm`; `modal-header--wrap`, `modal-header__main--wrap`, `modal-header--toolbar`, `modal-body--scrollable`, `modal-body--flush-block`, `modal-statusbar--strip`, `modal-form-grid--described`, `--balanced`, `modal-footer--split` |
| [Modal art](#modal-art) | `modal-art.css` | default |
| [Switch](#switch) | `switch.css` | `switch--sm`, default |
| [Search field](#search-field) | `search-field.css` | `search-field--sm`, default; `search-field--fill` |
| [Menu](#menu) | `menu.css` | `menu--sm`, default; `menu--end`, `menu--fixed`, `menu--wrap` |
| [Popover](#popover) | `popover.css` | `popover--sm`, default, `popover--flush`; `popover--end`, `popover--above`, `popover--fixed` |
| [Hidden line](#hidden-line) | `hidden-line.css` | `hidden-line--row`, `hidden-line--strip`, default, `hidden-line--place` |
| [Empty state](#empty-state) | `empty-state.css` | `empty-state--sm`, default, `empty-state--lg`, `empty-state--page`; `empty-state--plain`, `empty-state--fill`, `empty-state--error` |
| [Spinner](#spinner) | `spinner.css` | default, `spinner--lg` |
| [Reference disclosure](#reference-disclosure) | `reference-disclosure.css` | default |
| [Path mapping editor](#path-mapping-editor) | `path-mapping.css` | default, `path-mapping--row-aligned` |
| [Chip tooltip](#chip-tooltip) | `chip-tooltip.css` | default, `chip-tooltip--pinned`, `chip-tooltip-table--wrap`, `chip-tooltip-table--hug` |
| [Help tooltip](#help-tooltip) | `tooltip.css` | `tooltip`; `help-icon`, `help-popover` |
| [Toast](#toast) | `toast.css` | `toast--success`, `--error`, `--info`, `--warning`; `toast--anchored`, `toast--scoped` |
| [Callout](#callout) | `base.css` | `callout--sm`, default, `callout--prose`; `callout--info`, `--success`, `--warning`, `--danger`, `--guide`, `--break`, `--centered` |
| [Inline status](#inline-status) | `inline-status.css` | `inline-status--sm`, default; `inline-status--error`, `--success`, `--warning`, `--fade` |
| [Issue region](#issue-region) | `issue-region.css` | `issue-region-panel--error`, `issue-region-panel--warning` |
| [Badge](#badge) | `badge.css` | `badge--sm`, default; `badge--accent`, `--accent2`, `--info`, `--success`, `--warning`, `--danger`, `--accent-highlight`, `--muted`, `--tone`, `--mono`, `--wrap`, `--overlay` |
| [Experimental notice](#experimental-notice) | `experimental-notice.css` | `experimental-notice__badge` on a small warning badge |
| [State dot](#state-dot) | `state-dot.css` | default; `state-dot--accent`, `--accent-highlight`, `--info`, `--muted`, `--warning`, `--data` |
| [Provider credit](#provider-credit) | `provider-credit.css` | default |
| [Chip](#chip) | `chip.css` | default; `chip--muted`, `chip--sm` |
| [Alert chip](#alert-chip) | `badge.css` | default on a badge; `alert-chip-action` on a button |
| [Language field](#language-field) | `language-field.css` | default |
| [Track flag](#track-flag) | `track-flag.css` | default; `track-flag-group` |
| [Segmented control](#segmented-control) | `segmented-control.css` | `segmented-control--sm`, default; `segmented-control__item--warning` |
| [Tabs](#tabs) | `tabs.css` | default |
| [Progress](#progress) | `progress.css` | `progress--sm`, default; `progress--warning`, `--danger`, `--busy` |
| [Data table](#data-table) | `data-table.css` | `data-table--sm`, default, `data-table--lg`, the settings list, with `data-table--one-line` for rows of one line, `data-table--log`, a long log; `data-table--inset`, `--flush`, `--grouped`, `--share`, `--sticky`, `--fixed`, `--pin-actions`, `--top`, `--prose`, `--roomy`, `--hover`, `--select` |
| [List toolbar](#list-toolbar) | `list-toolbar.css` | default, `list-toolbar--inset`, `list-toolbar--dense`, `list-toolbar--pinned`, `list-toolbar--top` |
| [Card](#card) | `card.css` | `card--xs`, `card--sm`, default, `card--lg`; `card--flush`, `card--clip`, `card--raised`, `card--accent`, `card--danger`, `card--stripe` |
| [Breakdown](#breakdown) | `breakdown.css` | default |
| [Media panel](#media-panel) | `media-panel.css` | default; `media-panel-poster--square`, `media-panel-poster--empty` |
| [Option rows](#option-rows) | `option-row.css` | default, `option-rows--sm`, `option-rows--flush` |
| [Condition rows](#condition-rows) | `condition-rows.css` | default |
| [Columns picker](#columns-picker) | `columns-picker.css` | default |
| [Only When panel](#only-when-panel) | `style-when.css` | default |
| [Show As popover](#show-as-popover) | `style-display.css` | default |
| [Shared builder](#shared-builder) | `shared-builder.css` | default; `shared-builder-rows--grouped`, `shared-builder-row--group-alt` |
| [Token field](#token-field) | `token-field.css` | default; `token-field--disabled` |
| [Folder picker](#folder-picker) | `folder-picker.css` | default, `folder-picker--fill`; `folder-picker--flush` |
| [Jump list](#jump-list) | `jump-list.css` | default; `jump-list-row--grouped` |
| [Template input](#template-input) | `template-input.css` | default |
| [Section nav](#section-nav) | `section-nav.css` | `section-nav-item--sm`, default; `--strip`, `--strip-compact`, `--strip-narrow`; `section-nav-sep` |
| [Drop zone](#drop-zone) | `drop-zone.css` | `drop-zone--sm`, default |
| [Drop line](#drop-line) | `drop-line.css` | default, `drop-line--x` |
| [Choice card](#choice-card) | `choice-card.css` | default, `choice-card--roomy` |
| [Icon tile](#icon-tile) | `icon-tile.css` | `icon-tile--xs`, `icon-tile--sm`, default, `icon-tile--lg`; `icon-tile--neutral`, `--tone`, `--empty` |
| [Logo](#logo) | `logo.css` | default; `logo--mono` |
| [List head](#list-head) | `list-head.css` | `list-head--sm`, default |
| [Stat tile](#stat-tile) | `stat-tile.css` | default; `stat-tile--warning`, `stat-tile--mark`, `stat-tile--loading` |
| [Growth chart](#growth-chart) | `growth-chart.css` | columns; `growth-chart--line`, `growth-chart--lg` |
| [Code token](#code-token) | `code-token.css` | default; `code-token--clip`, `code-token--wrap` |
| [Log pane](#log-pane) | `log-pane.css` | default; `log-pane--fill`, `log-pane--framed`, `log-pane--no-times` |

Every component names its sizes in one vocabulary: `--xs`, `--sm`, the unmodified default,
and `--lg`, offering only the sizes some context uses.

### Icons

`App\Web\Config\Icon` is the one vocabulary for every icon that names a shared action,
dialog, status, or source. One case is one meaning, and `Icon.php` is the only place a Font
Awesome glyph is spelled out. Views print `Icon::ViewLog->html()` or `->classes()`, and scripts
import `iconHtml()`, `iconClasses()` or `iconGlyph()` from `app/icons`.

- Keys are meanings and glyphs are rendering. `ViewLog` and `CopyFilename` share
  `fa-file-lines`, and each can change without the other. A new meaning gets its own case even
  when its glyph matches an existing one.
- `classes()` returns the full class string with its style prefix, because `fa-regular` and
  `fa-solid` are part of an icon's identity.
- An icon the free set has no glyph for is `app-icon`, which base.css draws as a mask in the
  color and the size of the text. Its drawing is inline in the stylesheet, because a mask whose
  file has not loaded draws nothing. The help icon's ring is one.
- `web/assets/js/app/icons.js` is generated by `php tools/generate-icons-js.php`, with LF
  endings, and committed with the enum change.
- A case exists once two call sites, or PHP and JavaScript, share a meaning. A one-off glyph
  joins the catalog the day it gains a second site.
- Icons that are another domain's data stay out: the file-extension icon map in
  `SettingsRegistry` and the `table.css` rules that color it, each task's `#[Task] icon:`,
  and `FileTypeService`'s category icons.

`IconCatalogConsistencyTest` closes both directions. It regenerates `icons.js` in memory and
byte-compares it, and it fails on any raw occurrence of a cataloged glyph in `src/Web`,
`web/assets/js/app`, or `web/assets/css`, naming the case to use. A glyph is enforced from the
commit that adds its case, so adding a case means migrating every raw use of its glyph in the
same commit. Floors on the files scanned stop a gate that scans nothing from reporting clean,
and `EXEMPT_GLYPH_SITES` names each file that spells a cataloged glyph for another authority,
with the reason.

### Buttons

Stylesheet `buttons.css`. Markup `<button type="button" class="btn btn--ghost btn--sm">Save</button>`.

All buttons use the canonical `.btn` system in `buttons.css`. The base `.btn` reads the
neutral `--ctl-*` role tokens, and a variant only remaps those tokens, so one `:hover` rule
serves every intent and the danger and accent hovers cannot collide. Never hand-write a hover
gradient on a button.

| Class                     | Use                                                                                                                                             |
|---------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------|
| `.btn`                    | Neutral control. Fill `--ctl-bg` (`--bg-elevated`), text `--ctl-text`, border `--ctl-border`; hover via `--ctl-bg-hover`.                       |
| `.btn .btn--primary`      | Primary action. Fill `--ctl-primary-bg`, text `--ctl-primary-text`, hover `--ctl-primary-bg-hover`. One solid fill per action row, as [Dialog actions](#dialog-actions) sets out. |
| `.btn .btn--primary-warning` | A commit that warns, such as Dry Run & Monitor. A solid `--warning` fill that takes the primary button's place and never sits beside it.     |
| `.btn .btn--primary-danger` | The commit of a danger confirm, a solid `--danger` fill. Only the confirm dialog draws it. |
| `.btn .btn--ghost`        | Secondary / low-emphasis. Transparent idle, `--text`, border `--ctl-ghost-border`. Every dismiss, Back, and other action in a dialog's action row. |
| `.btn .btn--danger`       | Destructive. Outline danger idle; **danger-tinted** hover (never accent/green). Every destructive button except a danger confirm's commit, whether or not what it removes comes back, such as Move to Trash and Staged Files' Reject. |
| `.btn .btn--secondary`    | A secondary action or an alternative commit beside the primary one, such as Run Task beside Scan Libraries or Save beside Save & Close. The theme sets its look through `--ctl-secondary-*`: white with a `--frame` edge in the Light theme and a raised neutral fill with a light edge in the Dark theme. A lone action on a page is the primary button, not this one. |
| `.btn .btn--active`       | A toggle that is on: the `--bg-selected` wash of a selected row, deepening to `--bg-selected-hover` under the pointer, with the pressed accent edge and text. |
| `.btn .btn--holds-press`  | A button that stays as it looks while the request it sent runs, such as Search Match. While HTMX gives it `htmx-request` and disables it through `hx-disabled-elt`, it keeps its own color, edge, and place in place of the flat disabled wash, and its spinning icon and the busy cursor say that it works, so it reads as working rather than unavailable. |
| `.btn[data-recheck]`      | A Check Again, Refresh, or Try Again button that answers in place, with a rotate icon. `app/recheck-button` keeps it disabled and `aria-busy` until the answer arrives and for a second at the least, so a check that answers at once still shows that it ran, and while it is busy it keeps its own look, as `.btn--holds-press` does, and its rotate icon turns. The key names the button on its page, so an answer that draws it again keeps the new one busy. `RecheckButtonsShowTheirWorkTest` finds every such button. |
| `.btn .btn--danger-quiet` | Neutral at rest and danger on hover, for a destructive action on every row, such as Revoke or a history row's Delete.                          |
| `.btn .btn--quiet`        | No fill and no outline until hover, for a column of row actions, a chevron, or a copy glyph.                                                    |
| `.btn .btn--faint`        | Text and glyph in `--text-muted` at rest and `--text` on hover and focus, for an action that matters less than the name it follows, such as Edit on TMDB on Metadata Matches. |
| `.btn .btn--overlay`      | A quiet button on artwork, such as the media panel band's options button. The glyph takes `--header-text`, and hover and `aria-expanded="true"` take `--header-control-bg-hover` and `--header-control-border-hover`. |
| `.btn .btn--link`         | A button that reads as a link inside text: accent, no box, the surrounding type, the stronger accent on hover. Reset All, Create it, Clear.     |
| `.btn .btn--inline`       | A link button that wraps inside its sentence as text does, with `.btn--link`, such as a media server's line on an Episode Matching card. |
| `.btn--sm`                | Size 28px (`--ctl-height-sm`), for a dense row, a dialog's inner controls, or a card's actions.                                                  |
| `.btn--xs`                | Size 24px (`--ctl-height-xs`), for a panel header, a tree toolbar, a selection bar, or a preset bar. With `.btn--icon` it is a 24px square.      |
| `.btn--icon`              | A square for a glyph alone, as tall as its size: 34px, 28px with `.btn--sm`, and 24px with `.btn--xs`.                                          |
| `.btn--icon.btn--lg`      | A 44px square (`--ctl-height-lg`), the one control a player's transport leads with.                                                             |
| `.btn--fold.btn--sm`      | A button in a wide table that shows its icon and its name in `.btn__fold-label` from the Compact tier's 1,200px up, and below that only its icon, as square as `.btn--icon`. Its `title` and `aria-label` repeat its name. |
| `.btn--round`             | A round button, for a media player's transport.                                                                                                 |

The default 34px is for page actions and every dialog footer. A feature picks a size and a
variant and sets only placement on `.btn` (CO10), so no feature rule changes a button's
height, padding, type, colors, or border. A button never inherits a heading's capitals or
letter spacing.

Rules:

- Disabled: the flat `--ctl-disabled-bg` wash with no edge and `--ctl-disabled-text`, in every tone, with `cursor: not-allowed` and no hover, from the base `:disabled` rule. See [Disabled controls](#disabled-controls). A button disabled while its work runs sets `aria-busy="true"` and keeps the progress cursor.
- Pressed: a toggle sets `aria-pressed="true"` and takes the `.btn--active` look, the `--bg-selected` wash of a selected row, menu item, and pressed wash chip, because a toggle that is on is a selected state, so every on state reads alike and none reads as the primary button. `--ctl-pressed-bg` stays the fill of the secondary button, which is an action at rest rather than a state. `tools/css-tone-contrast.mjs` holds the toggle's `--ctl-pressed-text` at 4.5 to 1 on both washes over every background level. A page has one solid accent button.
- Modified: `.btn.is-modified` marks a button that holds an unsaved edit, such as an [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) row's title format, with the 1px `--modified` border `.control.is-modified` draws, without its tint.
- The settings search highlights the button it lands on with `is-search-target`.
- Focus: `.btn:focus-visible` applies the standard accent ring. The primary button and a toned
  button, `btn--primary-warning`, `btn--primary-danger`, or `btn--danger`, take a 2px outline
  2px clear of them, in `--ctl-focus-border` on the primary button and in the tone on a toned
  one, because a ring in the fill's own color is lost on the fill and a border in the tone is
  the hover of the danger outline. The outline stands on the page, where
  `tests/js/primary-focus-ring.test.js` holds it at 3 to 1 in every theme.
- Destructive buttons use danger role tokens for border/text/hover, never green/accent.
- Specialized controls that keep their own structural class (e.g. `.preset-dropdown__trigger`, `.view-toggle-btn`) must still source colors from `--ctl-*`, not raw tokens.

### Inputs

Stylesheet `forms.css`. `.control` is the one text field: a text, number, or password input,
or a textarea. A `.field` draws the same look on the controls inside it
without the class. The default 34px is for a settings row, the sign-in card, and a dialog's
fields. `control--sm`, 28px, is for a toolbar, a dense row, and the rule rows of Bulk Rename,
Edit Tracks, and Run Task. `control--mono` sets a path, an extension list, or a filename layout
in monospace, and a textarea `control control--mono` is the JSON a dialog shows, takes, or
exports, filling its row. `control--static` shows a value as text in the field's frame and
ends a long one in an ellipsis, as an API token in a `code` element does. `control--bare` drops the box and fills the height of a wrapper that draws the frame, as Edit
Tracks' language field shares one outline with its picker. `control--fit` sizes the field to
its value through `field-sizing`, as Edit Tracks' language code is so the language's name
reads beside it. A browser without `field-sizing` keeps the width the feature sets. A value
that differs from the saved one is `.control.is-modified`, a 1px border in `--modified`
with the `--modified-bg` tint behind the value.
No view or script draws a native select, because Tabularr draws its own menus: a list a person
picks from is the [Combobox](#combobox), and a date or a time is the [Date field](#date-field).
So no stylesheet styles a select, which `NoBrowserDrawnMenusTest` checks with the views and the
scripts.
A feature places a field under its own class, such as `.br-input` for a width, and never
restyles it.

`control-join` joins a field and the buttons at its end into one frame. Each button is
`btn btn--icon control-join__end`, as tall as the field and with its corner radius, and the
field gives up its end corners while the join carries `has-end`. The markup renders `has-end`
when an end shows, and a script that shows the first end adds it, as the directory picker
does for its Browse button. A directory field and its Browse button, an API key and its Show
button, and an API token with its Show and Copy buttons use it. In a settings row the field
inside a join gives up the 220px floor every settings field has, so the field narrows and its
buttons stay inside the value column.

```html
<div class="control-join has-end">
    <input type="password" class="control" id="connection-api-key" name="api_key">
    <button type="button" class="btn btn--icon control-join__end" aria-label="Show API key">…</button>
</div>
```

```html
<div class="field"><label for="name">Name</label><input type="text" id="name"></div>
<input type="number" class="control" name="events.retention_days">
<input type="text" class="control control--sm" placeholder="Preset name">
<input type="text" class="control control--mono" name="temp_dir">
```

States: `.control.is-modified` marks an unsaved edit with a 1px border in `--modified` and
the `--modified-bg` tint, `.btn.is-modified` shares the border alone, and
`.control.is-invalid` marks a value
the feature refuses with `--ctl-invalid-border` and `--ctl-invalid-ring`.

Form fields consume the `--ctl-*` role tokens (see
[Field and geometry tokens](#field-and-geometry-tokens)), and never `--bg-main` or
`--border` directly.

- Background `var(--ctl-bg)`, border `var(--ctl-border)`, text `var(--ctl-text)`, radius `var(--ctl-radius)`.
- Focus is mandatory and identical everywhere: `outline: none; border-color: var(--ctl-focus-border); box-shadow: 0 0 0 2px var(--ctl-focus-ring);`.
- Placeholder text `var(--ctl-placeholder)`.
- Disabled is `opacity: var(--ctl-disabled-opacity); cursor: not-allowed;`.
- An invalid field is `.control.is-invalid`, a resting ring with no animation. Do not invent new colors.
- A number field with a unit wraps the input and `SettingsUnitChip::html()` in `.control-affix`. The unit is plain uppercase text on the trailing edge.
- A value the app shows and does not let the user edit, such as a path set at install or the path in the Edit Title dialog, is `.control-affix--readonly` around a nameless `readonly` input and a `.control-affix__lock` holding the lock glyph in the last column. The value ellipsizes before the lock.
- Height and padding come from `--ctl-height` with `--ctl-padding-y` and `--ctl-padding-x` for a standard field, or `--ctl-height-sm` with `--ctl-padding-x-compact` for a compact one.
- A native `<input type="checkbox">` takes `accent-color: var(--ctl-check-accent); width/height: var(--ctl-check-size);` from the global rule in `base.css`. Do not hand-build a custom checkbox out of divs.

Compact fields, `control--sm`, use `--ctl-height-sm` (`28px`),
`--ctl-padding-x-compact` (`6px`) and `--ctl-font-size-compact` (`--text-sm`). Standard form
fields use `--ctl-height` (`34px`) and `--ctl-font-size` (`--text-base`). Do not pick an
arbitrary height.

### Forms & labeled fields

Forms are built from labeled-field rows and grouped into a field-group panel. Every field
consumes the `--ctl-*` tokens (see
[Field and geometry tokens](#field-and-geometry-tokens)), and no form authors bespoke input
styling.

A labeled-field row is a `<div class="field">`, or an equivalent, wrapping, in order:

1. A `<label>` with `font-size: var(--ctl-label-size)`,
   `color: var(--ctl-label-color)`, `font-weight: 600` and `text-transform: none`, because a
   label is written in title case, as CODING_STANDARDS "Prose — text the user reads" sets,
   rather than uppercased by CSS. In a stacked field the label sits above the
   control (`display: block; margin-bottom: var(--space-2)`). A Settings page row and a
   dialog form place it by the layouts in
   [Where a field's text goes](#where-a-fields-text-goes).
2. The control, an `input`, a `textarea`, or a [Combobox](#combobox), styled per
   [Inputs](#inputs). Its width is `100%` of the field unless the field is
   explicitly sized, as a number field is, and `style="width:NNpx"` is never hard-coded.
3. An optional `<div class="field-help">` or inline error, with
   `font-size: var(--ctl-help-size)` and `color: var(--ctl-help-color)`, which switches to
   `--danger` for an error. A value hint sits below the control and a description sits
   between the label and the control, as the next section sets out.

Stack multiple labeled-field rows with `gap: var(--ctl-gap)` (8px between rows). Do not invent per-form padding; wrap the rows in a container and let the modal/body padding handle the edges.

#### Where a field's text goes

A description sits under the field's label, and a value hint sits under the control. A form
picks one layout for all of its rows, from what those rows need.

A field carries two kinds of text, and they differ in what they talk about.
[Help widgets](#help-widgets) sets which help goes in a field's text and which goes elsewhere.

| Text | What it says | Example | Where it sits |
|---|---|---|---|
| Description | What the field does. What each option of a dropdown means is said in its open menu, under each option's name, and [Option lines](#option-lines) puts it on a line per option for a choice that is no dropdown. Its wording follows CODING_STANDARDS "Prose — text the user reads". | "Read only prevents file changes under this path." | Under the label |
| Value hint | Something about the value in the control: its format, its stored state, a limit on editing it, a live readout, or an error. | "A key is saved. Leave this blank to keep it." | Under the control |

A row may carry both, each in its own place. What a blank value does is part of the
description, because it says what the field does when left alone.

Five layouts exist, and each has one markup source.

| Layout | Markup | Description | Used for |
|---|---|---|---|
| Settings row | `.settings-row`, `.settings-row-key`, `.settings-row-desc` | Under the label, left of the control | Every row of a Settings page section |
| Described dialog form | `.modal-form-grid--described`, `.modal-form-key`, `.modal-form-desc` | Under the label, left of the control | A dialog whose rows change how something behaves |
| Option rows | `.option-rows`, `.option-row-desc` | Under the label, left of the control | A task's options, from `groupedFieldsHtml()` |
| Compact dialog form | `.modal-form-grid`, `.modal-form-row`, `.field-help` | None | A dialog whose rows carry value hints or nothing |
| Stacked field | `.field` holding a label, a `.field-help`, and the control | Under the label, above the control | A single field outside a form grid, such as the Task Picker's folder |

A dialog uses the described form as soon as one of its rows carries a description, because a
description never sits under its control. Otherwise it uses the compact form, whose label column
defaults to 118px and accepts `--modal-form-key-width` for longer labels. It has no room for a
sentence. `DescriptionsStandUnderTheLabelTest` lists every text under a dialog's control with what
it says about the value.

Every dialog form and the option rows share one row rhythm, which the Edit Connection
dialog sets.

- A row's label sits on its control's first line, lined up with the middle of an input.
  It never centers against a tall control or against its own description.
- Rows sit 6px apart. A description or a value hint keeps 6px below it before the next
  row.
- A label keeps at least 14px under a control that spans its column. The row under a full
  row, and every row once a window below 720px stacks them, takes a 10px top margin for it.
  `css-modal-label-room.test.js` adds up that room for every label offset any stylesheet
  sets, and only modals.css spaces the rows.
- A description takes the value hint's size and color.
- A row whose first control is shorter than an input sets `--modal-form-label-offset`, as
  the tag editor's Color and Icon rows do for their tiles. A row whose control opens with
  a checkbox or a switch carries `modal-form-row--check`, one that opens with a switch also
  `modal-form-row--switch`, and one that opens with a `.field-check` line
  `modal-form-row--field-check`. Each of those has its offset already.

A row whose control needs the whole width, such as a condition builder, a path mapping
table, or a JSON textarea, is a `.modal-form-row--full` in either dialog form. Its
`.modal-form-key` sits above the control and carries the label and the description, and
its value hints stay under the control.

Neither dialog form borrows `.settings-row`, which belongs to the Settings pages. A narrow
dialog of full-width controls is a described form whose rows are all
`.modal-form-row--full`. The New API Token dialog is wide instead, so its labels sit beside
its controls as a Settings page's do.

A value hint on a Settings page sits under its control in a `.settings-row-value--stack`, as
the version tag Prefix and the Password rows show. Task option format guidance stays
visible in the field description or a hint under its control.

Three shapes are not fields, and the rule leaves them as they are.

- A status row names a thing rather than editing a value, such as a managed tool, the
  recurring backup, or an available update. Its state sits under the name and its action sits
  on the right.
- An inline toolbar row, such as a Bulk Rename tab, has no description slot. A short hint
  follows its controls on the same line.
- A note that covers every field of a dialog, such as Release Info's rule for empty and mixed
  values, sits above the form as the dialog's description.

When several fields form a logical set, such as a "Rename rules" block or a "Filter" card, wrap them in a field-group panel:

- `background: var(--bg-surface)` (one step up from the `--bg-main` page / `--ctl-bg` controls inside it), `1px solid --border`, `border-radius: var(--radius-md)`, `padding: var(--space-4)` (`8px`), `gap: var(--space-2)` between rows.
- Add the `--bg-hover` item state on `:focus-within` to the row that currently contains focus, so the user can locate the active field in a dense group.

For grid alignment inside a group, where each row has a fixed-width label column and a
flexible controls column, use
`display: grid; grid-template-columns: <label-width> minmax(0, 1fr); align-items: center; gap: var(--space-4);`.
The `minmax(0, 1fr)` is required so controls can shrink and `text-overflow: ellipsis` works,
which a bare `1fr` does not.

A two-pane modal, meaning preview against controls or source against target, uses
`display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: var(--space-6)`
on the body, collapsing to a single column under a breakpoint such as
`@media (max-width: 760px)`. Both columns use `minmax(0, 1fr)` to prevent overflow.

The bulk-rename dialog (`ctx-dialog-bulk-rename.php` and the `.br-*` rules in
`bulk-rename.css`) is the worked example for labeled fields, a field-group panel, and a
two-pane modal body. Mirror its structure for a new form.

### Combobox

Every list a person picks from is the combobox, and no view, presenter, or script draws a
`<select>` or a `<datalist>`. The browser or the operating system draws the menu of each, so it
does not match the app, it looks different in each browser and in the desktop app, and it
cannot be styled or placed, so it opens over its control or off the edge of a dialog.
CODING_STANDARDS "Tabularr draws its own menus" states the rule, and `NoBrowserDrawnMenusTest`
fails the build on a select, a datalist, or an input whose picker the browser draws.

Stylesheet `combobox.css`, and one markup source, `createComboBox()` in
`web/assets/js/app/combobox.js`. Server markup declares a `data-combo` element with the
options as JSON, and `initComboboxAuto()` builds the combobox inside it. A view writes that
element with `ComboField::html()`, whose host `id` becomes the combobox's registry ID and its
text box's ID `<id>-input`, which a `<label for>` names. A combobox with a `name` posts its value
through a hidden input of that name, and `form` names a form it stands outside of, as a
`<select form>` did. One with no name and `changeEvent` fires `change` on its host, so a
`data-action-change` there answers a pick. An `autofocus` or an `aria-describedby` on the host
moves to the text box. The text in a closed combobox stops before the chevron's cell by the
field's own left padding, so it stands as far from the chevron as from the left edge, and
`combobox.css` works that gutter out from the cell's width and inset, which a variant changes
through `--combobox-toggle-width` and `--combobox-toggle-inset`. `combobox--fit` is as wide as
the longest option, plus the chevron and that gap, as a native list is, so no option is cut while
the row has room and the box keeps its width while a person picks. `combobox--flat`, the toolbar's
box, is as wide as the name it shows, plus the chevron and that gap, and takes a new width when
another name is picked, because a toolbar's boxes share one row and a short name beside a wide gap
cut the boxes next to it. Its open list is still as wide as its longest option. `combobox.js`
measures both, through the `--combobox-content-sized` and `--combobox-sized-to-value` markers in
`combobox.css`, and a box that cannot grow past its row cuts a long value before the gap.
`combobox--fit` suits a field such as Set Episode Order's Media Server, and keeps its width at the
start of a `.field`. Suggestions under a text field are a combobox with `allowFreeText`, as
the local folder of a path mapping is. The default size is
a standard form field. `combobox--sm` is the toolbar and dense-row size, at
`--ctl-height-sm`, and sits beside `control--sm` fields in Edit Tracks and Bulk Rename.
`combobox--xs` stands with `btn--xs` buttons, at their `--ctl-height-xs` and text size, as the Audio
menu below the video of Edit Subtitles does. A feature passes the size as the `className` option
rather than resizing the input or the chevron. A closed box that cuts its value shows it whole in a
native title, or, with `clippedTooltip`, in the app's own tooltip, which shows an option's `title`
where its label is short of the whole text.
A `neutralValue` option names the value that leaves a list whole, and any other value puts
`is-active` on the wrapper and `data-combo-narrowing` on the host element, so the host's
siblings can follow it. `combobox--flat` draws `is-active` with a highlight edge, icon, and
chevron, as the media toolbar's Filters and Libraries and the task dashboard's history filter
do, and on the media toolbar the box's fill takes `--accent-highlight-wash` of the highlight
as well, the amount the top bar's current page takes. `setMark()` draws the same with a badge after the value, for a state no option names, as
the toolbar's Columns does while the preset has unsaved changes. An option's `badge` says what it is,
as Removes Tracks on a track preset, and its `mark` draws a state of the moment before it, as Modified
in Edit Tracks. A Settings dropdown passes `defaultValues`, which `SettingsDropdown` reads from
SettingsRegistry, and the option it names shows a Default badge in place of its own, because an
option shows one badge, so Recommended stays only on an option Tabularr recommends that is not the
default. Such a dropdown draws a described option's badge at the end of its name's line, in a
`combobox-option__name-line`, so the description under the name keeps the menu's whole width, while
every other menu keeps its badges at the end of the row. `searchable` gives the list a
search box, and `searchAbove` shows it only while the list holds more options than that, which
is 10 for a list of the user's presets. `openAt` names the option a list with no value opens at, near the
middle of its menu, as a blank list of Reorder Files opens at the episode the file is on: the first arrow
key lands on that option, and Enter does nothing before, because nobody chose it. An option's `group` puts it under a heading, as the
builders' lists put hidden presets under Hidden, and `outsideAll` keeps a multi-select that
holds the option from consolidating to `allValue`. The list is a [Menu](#menu). The icon menus are `combobox--icon-menu`, `--icon-menu-nav`,
and `--icon-menu-quiet`, and `combobox--sm` on one is the 28px kebab of a table row or the
path bar. A quiet kebab in a table row lights with its row. The icon follows the input in the
markup and `order: -1` draws it first, so a rule lights it from the input as
`.combobox-input:hover ~ .combobox-icon`. `combobox--flat` drops the field
chrome, and its title takes `--accent-text`, which parts the control's name from its value.
A control drawn over artwork is a `btn--overlay` button, not a combobox.

A `footerButton` stays below the scrolling options. The options use `menu-scroll`, and
the menu shell clips its overflow to keep the footer visible.

```html
<div data-combo='{"name": "sort", "value": "name", "options": [{"value": "name", "label": "Name"}]}'></div>
```

### Date field

Stylesheet `date-field.css`, and `app/date-field`, with one markup source on each side:
`DateField::html()` in a view and `dateFieldHtml()` in a script. A date, a time, or a date and a
time is a text box in the combobox's frame, never an `<input>` of type `date`, `time`,
`datetime-local`, `month`, `week`, or `color`, whose picker the browser or the operating system
draws. The text box carries the field's name, ID, and attributes and posts what a native field
posts, `2026-12-31`, `15:30`, or `2026-12-31T15:30`, with the seconds when its step is under a
minute. A person types into it or presses its button, which opens a [Menu](#menu) with a
calendar for a date, a list of times every 30 minutes for a time, and both for a date and a
time. The menu opens below the field, above it where the room below is short, and toward the
start where the room at the end is short. The frame carries the limits, `data-min`, `data-max`,
and `data-step`. A day outside them is drawn disabled, and a typed value outside them, or one it
cannot read, marks the field invalid with a sentence that says what it takes. `combobox--sm` is
the size of a toolbar or a dense row, as the filter builder's date is. Down Arrow opens the menu
and moves into it, the arrow keys move by a day or a week in the calendar and by a time in the
list, Enter picks, and Escape closes the menu back to the text box.

```html
<div class="combobox date-field" data-date-field="date" data-min="2026-01-01" data-max="2026-12-31">
    <input type="text" class="combobox-input date-field__input" name="date" value="2026-12-03" placeholder="YYYY-MM-DD">
    <button type="button" class="combobox-toggle date-field__toggle" tabindex="-1" aria-label="Show the Calendar"></button>
</div>
```

### Modals (canonical structure)

Stylesheet `modals.css`. Sizes come from `modal-size--sm`, `--md`, `--lg`, `--standard`,
`--builder`, `--wide`, and `--elastic` on `.modal-content`. `modal-size--tall` adds a fixed
height of 86vh within the shell's ceiling, for a dialog whose content grows and empties, such
as the task monitor, the task picker, a task's log, the log viewer, and Edit subtitles. A
dialog whose content stops short sets `--modal-tall-max` to stop growing there: the task
picker and the Tracks Preset Builder stop at 1240px, their height on a 1440p screen.
`modal-size--fill-narrow` gives a dialog that is a list, the task monitor, the whole height the
backdrop leaves in the Narrow tier.
`modal-body--flush` drops the body's padding, for content that draws its own panes edge to
edge.

All modals share this anatomy. Reuse `.modal-backdrop`, `.modal-content`, `.modal-header`, `.modal-body`, and `.modal-footer` rather than a bespoke variant wherever possible. There is one modal shell, and the context-menu dialogs (move, copy, rename, bulk-rename, and edit-tracks, rendered into `#ctx-dialog-anchor`) use it too, so there is no separate `.ctx-dialog` box shell. The `.ctx-dialog-*` classes that remain style only the fields inside those dialogs' bodies rather than the shell. A `<form>` that spans the modal's full height, with the header above it, the body scrolling, and the footer pinned, gets `.modal-form` and wraps `.modal-body` and `.modal-footer`.

- The backdrop is `position: fixed; inset: 0; background: var(--backdrop);`, flex-centered, and always `--backdrop`.
  While a closed list inside the dialog opens, such as What Detailed Adds, `app/modal-hold` holds
  the dialog's top edge where centering put it, with `is-top-held` on the backdrop, so the dialog
  grows downward and the controls beside the list stay in place. The hold ends when every list in
  the dialog is closed again or the dialog closes.
- The dialog is `--bg-surface`, `1px solid --border`, radius `8px` in every dialog, and `box-shadow: 0 24px 64px var(--shadow), 0 0 0 1px var(--border);`.
- Sizing is `width: min(96vw, 1200px); max-height: 88vh;` with `display:flex; flex-direction:column; overflow:hidden;`, so the header and footer are fixed and the body scrolls. Use the `--modal-*` width tokens (`--modal-sm` 480px, `--modal-md` 640px,
  `--modal-lg` 900px, `--modal-standard` 1200px, `--modal-builder` 1300px) rather than a hard-coded px value: `width: min(92vw, var(--modal-lg))`. The `.modal-size--sm/md/lg/standard` utilities in `modals.css` apply these to `.modal-content`.
- Every dialog has one header, one title, and one close button. `App\Web\Presenters\ModalChrome`
  draws the title and the close button in a view, and `app/modal-chrome` in a dialog a script
  builds. A dialog never writes its own title element or close glyph.
- Every dialog draws `ModalChrome::help()` or `modalHelpHtml()` right before its close button.
  It draws the [help button](#help-panel) only once a help page claims the dialog.
- `.modal-header` is padded `12px 16px` with a `border-bottom`. `.modal-header__main` holds
  the title and what sits beside it, such as a count badge or a Back button, and
  `.modal-header__actions` holds the buttons before the close button. `modal-header--wrap`
  lets a header that carries a toolbar, as Edit Tracks and the Log Viewer do, wrap under
  the title. `modal-header--toolbar` holds fields between the title and the buttons in a
  `.modal-header__toolbar`, as the Tracks Preset Builder's Preset picker and Name do. The
  fields give way to the title, which keeps its full width, and below 960px they take a row
  of their own under the title and its buttons. `modal-header__main--wrap` keeps a long title
  on its own line when a line of text sits beside it, as the Run Task dialog's task name and
  its sentence do, so the text moves below the title as a whole rather than wrapping into it.
  Save as Preset and the preset collection dialog use it too. The history dialog's title keeps
  its width instead, because the folder path beside it can end in an ellipsis.
  `modal-header--sm` is the full-screen viewers' tighter header, padded `10px 14px`.
- The empty part of a large dialog's header drags it: the header itself and its
  `__main`, `__actions`, and `__toolbar` boxes where their contents leave room, and an art
  header's picture and `.modal-art__id` box. The title and
  the other words in the header take the text cursor and select as text, and a control keeps
  its own pointer.
- A dialog's text is one column, and it starts in the body. The header holds the title, what
  sits beside it, and at most one `modal-header__subtitle` line, such as the title a dialog is
  about. A sentence that says what the dialog does is the body's first `.modal-description`, so
  it takes the body's width and lines up with what follows. `DialogTextColumnTest` fails a
  header that holds any other paragraph, `css-dialog-text-column.test.js` fails a rule that
  centers or narrows text inside a dialog, and the visual suite's `dialogs.spec.js` measures
  each dialog state with `expectOneTextColumn()`.
- A numbered list of steps in a dialog body is an `ol.modal-steps`. It takes the size of the
  body's text, which `.modal-description` sets, and gives each number `--space-3` of room before
  its text and each step `--space-3` above it, as the gate pages' steps have.
- `.modal-title` is an `h2` at `1.2rem`, weight 600, with its icon in `--accent-icon`.
  `modal-title--sm` is the viewers' one-line title at `--text-sm`, cut with an ellipsis. The video
  and audio players' title carries its whole file name as a `data-tooltip` and is a Tab stop, through
  `modalTitleHtml()`'s `tooltip`, because a portrait video makes the player narrower than most names.
  `.modal-title-icon` is the 32px accent badge that leads a title, as in the task monitor,
  Edit Subtitles, and the title tag dialogs, and `.modal-header__main--icon` puts a subtitle
  under a title that has one.
- `.modal-close` is a 34px ghost icon button with the app's close icon.
- Below Narrow, `--wide` and `--builder` dialogs take the window's height but a 10px gutter, and
  their header and footer pad 8px.
- A dialog that takes another's place leaves it in the page with `is-replaced` and `inert` on its
  backdrop, so nothing in it is lost, and closes back to it. The Tracks Preset Builder does this
  over Edit Tracks. `hidden` would reset its scroll positions.
- Every dialog, confirm, and drawer that covers the page says `aria-modal="true"`, on its
  `.modal-content` or its backdrop, and `app/modal-focus` does the rest for all of them. Tab and
  Shift+Tab stay inside the topmost one, and the page behind it is `inert`, the dialogs under it
  included. A dialog takes the focus on itself as it opens, or on a control that says
  `autofocus`, and gives it back to where it was as it closes.
  When that control has gone, a control drawn in its place takes it, and when it was a row of a
  menu that has closed, the button that opens the menu takes it. A dialog that a swap
  replaces keeps the place and the opener of the one before. The help panel is not modal and
  stays live beside a dialog. A script that moves the focus right after it closes a dialog calls
  `syncModalFocus()` first, as `closeModal()` and Escape do, because an inert control takes no
  focus. `DialogsSayAriaModalTest` fails a dialog without the attribute.
- A sticky head in a dialog meets the top edge of the box that scrolls it. A sticky element stops
  inside its box's padding, so a box with top padding sets `--sticky-top` to that padding taken
  away, and `.data-table--sticky` and the diff view's head read it. `.modal-body` and
  `.compare-scroll` set it, and a box that scrolls inside a dialog body without top padding sets
  it to `0px`, as `.breakdown-scroll` and `.sm-step-scroll` do.
- `.modal-footer` is padded `12px 16px` with a `border-top`, and holds its items centered
  and at the end. `modal-footer--split` puts a leading group at the start, such as a
  builder's Delete Preset, and `.modal-footer__actions` holds the end group, which grows into
  the rest of the row with its buttons at the end.
  [Dialog actions](#dialog-actions) sets the order and the look of every button it holds.
  A dialog that only shows something, such as the task monitor or an error, has no Close
  button in its footer, because its close button and Escape close it. A dialog with other footer
  actions keeps its buttons. `ViewOnlyDialogsCloseFromTheHeaderTest` fails a footer that holds
  only a Close button.
- `.modal-statusbar` is a dialog's running status line, such as how many names a rename
  changes, leading the footer row. It takes the row's free width ahead of the end group. In a
  split footer it keeps the width of its line, and in a plain one it wraps its text as feedback
  does. `is-error` and `is-ok` color it. `modal-statusbar--strip`
  gives it a row of its own above the footer, for a footer that is already full, and a
  [callout](#callout) inside it takes the width the line leaves. The script that shows the callout puts `has-callout`
  on the status bar, which then aligns its items to the top.
- A described form that follows another one continues it, so its first section keeps its
  rule. The tag editor's linked app tags follow its form this way.
- `modal-form-grid--balanced` gives descriptions and controls equal width in a described
  form. Below 720 px, each control sits beneath its description.
- `--modal-form-key-width` is the described form's label column, and an input a feature may
  set. It is 33% of the row, at least 140 px and at most 220 px, so a small dialog such as
  Setup's Add Library keeps room for its fields, and a large dialog keeps 220 px. The Tracks Preset Builder narrows it, because its form shares the dialog
  with a menu and a result panel.

```php
<div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="move-title">
    <div class="modal-header">
        <div class="modal-header__main">
            <?= ModalChrome::title('Move to Folder…', Icon::MoveTo, 'move-title') ?>
            <span class="badge badge--accent">3 files</span>
        </div>
        <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
    </div>
    <div class="modal-body">…</div>
    <div class="modal-footer">
        <div class="modal-statusbar">3 files move</div>
        <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
        <button type="submit" class="btn btn--primary">Move</button>
    </div>
</div>
```

- The open animation is `animation: modal-slide-in 0.18s ease;`, a fade with a small translate and scale. Reuse that keyframe rather than authoring new ones.
- The z-index is `200` for an app modal's backdrop and dialog, and `9200` for a full-screen preview. See [Z-index](#9-z-index).
- Confirm dialogs: narrow (`min(420px, calc(100vw - 32px))`), body text `--text`.
  A confirm draws no badge and no header, and puts its title in the body. Its body is one text
  column: the art or the label, the title, the message, the detail, the list, the options, and
  the input each start at the column's left edge, take its full width, and align left, and the
  footer's buttons end at its right edge with no rule above them. A list sits in a well with
  its label, `listLabel`, inside it. The two layouts differ only in what leads the column. A
  warning or danger confirm with a robot is `confirm-dialog--alert`, led by the robot in a fixed
  230px box. Every other confirm, and a warning or danger one when Illustrations is off, is
  `confirm-dialog--plain`, led by a 4px rule in the variant's color and a Warning, Danger, or
  Info label for those variants. `confirm-dialog--md` widens a long question to 520px, and
  `confirm-dialog--wide` a list of items past 60 characters, such as file names, to 640px.
- A confirm's variant says what the action does. `danger`, red, is for every destructive
  action, whether or not it comes back: files deleted for good or moved to the trash, records,
  presets, rules, schedules, settings a person made, and shutting Tabularr down. `warning`,
  orange, is for every other action with a cost a person should weigh, such as a change the
  next scan makes that removing the rule undoes, a restart, or a setting that opens the app
  wider. Discarding unsaved edits in an
  open dialog is a warning. `primary` asks a plain question, and `info` reports.
  The commit of a warning or danger confirm is solid in the dialog's tone, `btn--primary-warning`
  or `btn--primary-danger`, and never the teal `btn--primary`, even when it is the safe choice.
  The robot is the only teal in either dialog. Cancel, the help button, and a text field take the
  neutral focus and hover, and a checked box takes the tone. `ButtonModifiersAreDefinedTest` keeps
  `btn--primary-danger` to the confirm dialog.
  A confirm with a help page draws its help button in the top right corner,
  `.confirm-dialog__help`. An option's help is a help popover after its label.
  A confirm focuses its OK button. One that opens without a click on what it asks about passes
  `initialFocus: "cancel"`, so a key meant for the page confirms nothing. Such a dialog goes on from
  its OK button alone, so Enter on a checked box confirms nothing either. An `hx-confirm` asks for it
  with `data-confirm-focus="cancel"`, and for a box that has to be checked with `data-confirm-check`.
  An `hx-confirm` whose request changes the region its button sits in, as Run for Real does when it
  stops a dry run, carries `data-confirm-hold`, so no refresh of that region removes the button
  before its answer arrives.
  Every confirmation is a `confirmAsk()`, and no view or script draws one of its own.
  `ConfirmsGoThroughTheConfirmScriptTest` fails a dialog whose red or amber button submits it,
  unless it lists the dialog with the reason it is not a yes-or-no question.
  A wide confirm grows up to the padded viewport height, with its body scrolling when the list
  is longer.
- A dialog's message line is an [inline status](#inline-status), which `setModalMessageEl()` in
  `app/settings-editor-core` writes. Footer feedback sits just before the action buttons on their row.

### Modal art

Stylesheet `modal-art.css`. A dialog about one title draws its header on the title's artwork
when the title has any. That is Edit Title, Edit Title Tags, Metadata Choices, Set Episode Order in Media Servers,
Compare Episodes, and Delete, Move, Copy, and Rename of exactly one title. `App\Web\Presenters\ModalArt`
holds the art, `App\Web\Services\TitleModalArt` reads it for a title or its folder, and
`partials/modal-art-header.php` draws the header. The header stays a `.modal-header` with `.modal-art`, so its drag and help hooks work
as in any dialog.

- The dialog's name, help, and close keep the top row, where every dialog has them. Below them
  sit the poster, the title's name at `--text-title`, and one line of facts in
  `--header-text-muted`, such as the year and the connection.
- The backdrop is the title's fanart, else its banner, else its poster, under `--header-shade`,
  which stays dark in every theme. Its words take `--header-text` and the `--header-text-shade`
  shadow. Help and close stand on `--header-chip-bg`, and both glyphs take `--header-text`.
- The poster stands in the `media-panel-poster` frame of the [media panel](#media-panel),
  56 px wide, which sets the header's height, so a name of one line and one of two give the
  same header. The name shows two lines at most.
- Every art header draws the frame, so one dialog has one header whether its pictures load or
  not. A title with no poster draws the empty frame with its glyph, and `app/modal-art` hides a
  poster that never loads, which leaves the glyph under it in the frame.
- A title with no artwork keeps the plain header.

### Dialog actions

A dialog's action row holds one solid button, and that button is the commit, last on the
right. Everything before it is lighter. The rules cover every `.modal-footer`, the confirm
dialog's footer, and any row of buttons that finishes a dialog view from inside its body.

Each button in a row has one role, and the role decides its class and its place.

| Role | Class | Place | Examples |
|---|---|---|---|
| Commit | `btn--primary` | Last in the end group | Save, Move, Save & Close, Run & Monitor |
| Commit that warns | `btn--primary-warning` | Last in the end group | Dry run & Monitor |
| Destructive commit | `btn--danger`, or `btn--primary-danger` in a confirm | Last in the end group | Delete, Move to Trash, Trash 5 Folders (66 Files), Merge and delete, Delete and Remove from Sonarr |
| Alternative commit | `btn--secondary` | Before the commit | Save and Apply beside Save & Close, Run beside Run & Monitor |
| Other action | `btn--ghost` | Before the alternative commits | Copy to Clipboard, Test Connection, Preview |
| Dismiss | `btn--ghost` | First in the end group | Cancel, Close |
| Backward navigation | `btn--ghost` | First in the footer, bottom left | Back, Back to Tracks |
| Record action | `btn--danger` for a delete, and `btn--ghost` for any other, such as an archive, which comes back | Leading group | Delete Preset, Delete Tag…, Archive, Merge Into… |
| Edit history | `btn--ghost` or `btn--link`, and it commits nothing | Leading group | Undo, Reset, Reset All |
| Status line or caption | `modal-statusbar` or `field-help` | Leading group | How many names a rename changes |
| Action feedback | An inline status | First in the end group, its text at the left | Preset saved |

The looks:

- A row holds at most one solid fill, `btn--primary`, `btn--primary-warning`, or
  `btn--primary-danger`.
- A destructive commit takes the solid button's place with the `btn--danger` outline, and in a
  confirm it is the solid `btn--primary-danger`. A row may hold two destructive commits, and
  only a confirm's last one is solid.
- Red marks every destructive action, whether or not it comes back, so a move to the trash is
  red too. Each Trash button of the Delete dialog, such as Trash 15 Files, is `btn--danger`.
  Red also marks a commit that reaches files the person cannot see, so the Folders button of
  Move to Folder and Copy to Folder, which takes the files the table's filters hide, is
  `btn--danger`. Orange stays for a commit that destroys nothing but has a cost to weigh, such
  as a dry run.
- A bare `.btn` with no variant does not appear in an action row. It stays for controls
  inside a dialog's body.
- Two buttons that replace each other, such as a wizard's Next and Done, count as one.
- A dialog that only reports has one button. It is a primary Done when closing does
  something, such as reloading the page, and a ghost Close when it does not.
- Close is never primary while the row offers another action.
- The task monitor keeps its ghost Close last, at the bottom right across run states.
  Its other actions affect a task rather than committing a dialog edit.

The order and the alignment:

- The end group reads dismiss, other actions, alternative commits, then the commit.
- The end group sits at the right. A plain `.modal-footer` puts its children there, and a
  `modal-footer--split` footer puts them in `.modal-footer__actions`. No feature wrapper or
  spacer rebuilds that group.
- Only backward navigation, record actions, edit history, and a status line or caption lead,
  through `modal-footer--split`.
- Backward navigation is the first button of the footer, at the bottom left, in every dialog
  and every step of one. A left arrow means a way back, so it appears only there, and a
  sub-view's Done that returns to its dialog takes that place with the arrow. A Back in a
  dialog's header or body moves to its footer. `DialogActionRowsTest` fails a way back that is
  not the first button and a left arrow outside a footer, unless it names the view with the
  reason, such as the page's own history Back.
- A leading item is a direct child of the `modal-footer--split` footer. Related leading
  actions may share a direct child with `role="group"` and an `aria-label` naming the group.
  Every button in that group keeps the leading role rules. Unnamed feature wrappers are not allowed.
- Action feedback is the first child of `.modal-footer__actions` in a split footer.
  It stays with the buttons when the footer wraps. A plain footer places feedback before its buttons.
  Its text starts at the left of the width the buttons leave, so it follows Back in the same
  row, and keeps the left of a footer with no Back.
  A long message wraps in the width the buttons leave and never moves a button. A dialog sets no
  width or flex of its own on its feedback. `DialogActionRowsTest` holds the placement, and
  `FooterFeedbackWrapsTest` the rules in `modals.css` that size it.
- A row of buttons inside a dialog's body that finishes a view becomes that view's
  `.modal-footer`, pinned and right-aligned like any other.
- An inline create row in a toolbar, a name field followed by its buttons, uses the same order:
  Cancel, then Create. Its commit is `btn--secondary` when the dialog's footer already holds
  the solid button.
- Centered actions belong only to a card that is not a dialog footer, such as the playback
  consent card, and to the warning and danger confirm alert, whose body is centered under its
  robot. Its commit is still last on the right.

A commit that saves an edit waits for one. A dialog opened on a stored record, a settings
page, and a preset builder showing a saved preset keep the commit disabled until a field
differs from what they opened with, so an enabled Save says there is something to save. A
dialog that creates a record leaves its commit enabled, because an empty form has nothing to
compare against and its commit reports the missing field. So does a dialog the server
renders again with the values a refused save sent. `app/dialog-commit` holds the commit,
through `data-commit-when-changed` on a form the server renders filled or `gateFormCommit()`
from the script that fills one. `DialogCommitWaitsForChangeTest` lists every Save and Apply
with the line that gates it.

The confirm dialog follows the same table. Its alternative button is an alternative commit,
so `confirmAsk()` draws `altOk` as `btn--secondary`, the `secondary` variant, by default. The
only other variant is `danger`, for a second destructive commit, so the confirm dialog never
shows two solid buttons.

`DialogActionRowsTest` reads every `.modal-footer` in the views against these rules, and
Edit Subtitles' step footers with them. A row that breaks a rule fails the build, unless its
`EXCEPTIONS` list names it with the reason the scan cannot tell it from a break. A row a
script builds, such as the confirm dialog's, is pinned in that script's Vitest file.

A button's label follows CODING_STANDARDS "Prose — text the user reads". It is a verb of one
or two words in title case, such as `Save` or `Delete Preset`.

A form for one record closes on Save. Editing a notification target, a connection, or a library
path ends with Cancel and Save, and a stored save closes the dialog. A refused save keeps it
open with the reason in its status line. An action that saves on the way to something else,
such as Send Test, saves and stays.

A builder has Save and Save & Close.

- A builder is a dialog a person works in across several saves, such as the column, filter,
  and style preset builders and the tracks preset builder. It has Close, Save, and Save & Close.
- Save stores the preset, makes it the current one, and leaves the builder open, and the
  footer's status line says the preset was saved. It is an alternative commit.
- Save & Close is the commit. It saves the same way and closes the builder once the save goes
  through. Inside Edit Tracks it goes back to the tracks. A save that fails or is refused
  leaves the builder open with the reason in its status line.
- Ctrl+S runs Save and Ctrl+Enter runs Save & Close, even from a field. `app/builder-keys`
  clicks the button of the builder in front, so a held button holds its key. Each button's
  tooltip ends with the key bound to it, which Settings → Keyboard changes.
- Save and Save & Close wait for an edit together, as any commit that saves an edit does.

The status line is an inline status immediately before Close in the right-hand action group.
It uses the footer's available space without adding a row or moving the buttons after a save.
An empty status takes no room. In other dialogs, feedback sits before the leftmost action button.
Close leaves the builder, and the preset picker, New Preset, and Duplicate replace the preset
it shows. Each of the four asks first when an edit is unsaved, and the question states what
the action discards, such as "Starting a new preset discards your unsaved filter preset
changes." Apply uses the edited rules without saving them and closes the builder, and it
never saves. While a new preset is drafted, Delete Preset becomes a ghost Discard
Draft, a record action that drops the draft and reopens the preset shown before it.

The Templates view imports the highlighted template with the primary Import Template button.
Customize opens that template as an unsaved draft and precedes Import Template as a ghost
button in the end group. Add to Preset stands between them as a secondary button, disabled until
the person chooses a template. The Select Multiple toggle sits directly below Categories in the
same controls area. It shows import checkboxes, a selection count, and the primary Import
selected button. Customize is hidden during multiple selection. Turning the toggle off
clears the checks and returns to importing the highlighted template.
Category labels align with the row checkboxes. Each row's hover, preview, and checked
backgrounds include its checkbox. Templates are checked individually without Select All.
Successful import returns to the preset builder and confirms the save beside its preset
picker. Importing updates preset options without selecting imported presets on the media
table. The earlier builder buffer is restored on success or Back.

Included and Online stand above the search as a segmented control. Online's primary button is Import…, which opens a review in
place of the preview, and the review's is Save. Back leaves the review for the preview. A preset's read-only rows scroll inside
their frame, with an arrow at each edge they scroll to.
Failed imports stay in Templates with remaining selections checked. Import progress and
errors appear directly below the import button, aligned to its right edge.

```html
<div class="modal-footer modal-footer--split">
    <div class="inline-status inline-status--sm" role="status"><span class="inline-status__text">Preset saved.</span></div>
    <button type="button" class="btn btn--danger">Delete Preset</button>
    <div class="modal-footer__actions">
        <button type="button" class="btn btn--ghost">Close</button>
        <button type="button" class="btn btn--secondary">Apply</button>
        <button type="button" class="btn btn--secondary">Save</button>
        <button type="button" class="btn btn--primary">Save &amp; Close</button>
    </div>
</div>
```

### Dividers in dialogs

A dialog draws a divider only where a section starts. Rows inside a dialog draw none, so a
form, a run of task options, or a list of steps reads as one block under its heading.

| Element | Divider |
|---|---|
| A row of a dialog form, `.modal-form-row` | None |
| A task option, `.option-row` | None |
| A step of a numbered list | None |
| A section, `.modal-form-section` | A rule above, with an optional heading |
| A group of task options, `.option-group-label` | A rule beside the group title |
| A row of a list of records, such as a folder, a file, or a linked app tag | Its row line, as a table row has |
| The header and the footer | Their own border, from the modal shell |

`.modal-form-section` in `modals.css` is the one section break of a dialog form. It holds an
uppercase heading and an optional `.modal-form-section-note`. An empty one draws the rule
alone, for a break that needs no name, as the tag editor's break before Color does. The
first section of a described form draws no rule, because the dialog header's border sits
above it. `.modal-form-section--tight` is the same break in a narrow column whose own gap sets its
sections apart, such as the groups of buttons beside the video in Edit Cues.

A section is real when its rows answer a different question from the rows before it, such
as Sync and Which tags in a tag sync dialog. A dialog with one kind of row, such as Add Path
or Edit Connection, has no section and no divider. The line with OR in its middle is no
section divider, because it stands between two ways to do one thing, such as the sign-in and
the API key of a connection in its dialog and in Setup, and `OrDivider::html()` draws it.

A Settings page keeps a divider under every `.settings-row`, because one card there lists
unrelated settings. A dialog never borrows that look.

### Switch

Stylesheet `switch.css`. One markup source: `App\Web\Presenters\ToggleSwitch` in a view and
`toggleSwitchHtml()` in `app/toggle-switch` in a script, a `label.switch` around a checkbox with
`role="switch"`, the track, and an optional `.switch-label` caption after the track. A view
never writes the markup by hand.

- The default is 44 by 24 and sits alone in a dialog's form row, such as the schedule, title
  tag rule, and policy dialogs and the tag sync dialog. Its caption is `--text-sm` with a 10px
  gap.
- `switch--sm` is 36 by 20 with a 14px thumb and a bordered track. It sits wherever a switch
  is one control among many: settings rows and tables, option rows in Run Task and Edit
  Subtitles, the task monitor toolbar, the Edit Subtitles step bars, the subtitle preview, the
  memory panel, and Edit Tracks' format popover. Its caption is `--text-label` with a 6px gap.
- A settings row draws its switch with `ToggleSwitch::setting()`, which adds the hidden field
  the `settings.toggle` action mirrors, because an unchecked box posts nothing.
- Every switch has a name a screen reader announces, or it is announced by its value, such as
  "on" or "1". A caption names it, and so does a `<label for>`. A settings row's switch is named
  by the row's title: `ToggleSwitch::setting()` points `aria-labelledby` at
  `ToggleSwitch::titleId()` of its name, and the row's `<strong>` carries that ID, as
  `<strong id="setting-title-new-subtitles-enabled">`. A switch whose form posts it as `value`
  passes its own `aria-label`. `SwitchNamesTest` reads every switch of the Settings pages and of
  Setup's Features step as the browser names it.
- A caption never takes a heading's capitals or weight. `switch--caption-first` puts the
  caption before the track, where the switch leads a row of buttons, as Show Advanced does in
  the action bar.
- A disabled switch turns gray with `cursor: not-allowed`, as a disabled segmented control
  does: its track is `--ctl-disabled-fill` on and `--ctl-disabled-bg` off, with no edge, and
  off its thumb is gray too. A setting that does not apply stays on its page this way, under a
  callout that says why, rather than being hidden.

```php
<?= ToggleSwitch::html(false, ['data-action-change' => 'task-monitor.view-toggle'], 'Times', small: true) ?>
<?= ToggleSwitch::setting('ui.table_grid_lines', true) ?>
```

### Search field

Stylesheet `search-field.css`. Every field where typing finds or filters is one: top search,
the settings search popover, Run Task, the list toolbars of the settings pages, the task pages,
the staged files page, and the dialogs, and the popovers of the icon picker, the path bar, and
Edit Tracks. One markup source: `App\Web\Presenters\SearchField` in a view and
`searchFieldHtml()` in `app/search-field` in a script. The box is `.search-field`, holding
the `.search-field-icon` magnifier and the `input.search-field-input`, and a view writes the
input itself between `SearchField::open()` and `SearchField::close()`, so the guards that read
view source see its `hx-*` and `data-action-*` attributes.

- The box draws the border, the radius, and the focus ring, and the magnifier sits inside it
  at the left. The input fills the box and the magnifier lets clicks through, so a click
  anywhere in the box focuses the field. Colors, radius, focus, and disabled follow the
  control's role tokens.
- The default is 34px at `--ctl-font-size`. It goes where the field is the surface's main
  control or sits beside default-size controls: top search, the settings search popover,
  Run Task, the Developer page header, the icon picker, and the Edit Subtitles file tree.
- `search-field--sm` is 28px at `--ctl-font-size-compact`. It goes in every toolbar, panel,
  and popover where the field filters a list beside compact controls: Events, Trash, Logs,
  the log viewer, Libraries, the title tags pane, Set Group and sync preview, the task
  dashboard, the task monitor, the staged files page, the subtitle preview, Edit Tracks' file
  filter and language popover, Bulk Rename, and the filename token builder.
- The input is 240px wide. `search-field--fill` takes the width of its row. A feature places
  the box and may narrow it, as the Edit Subtitles file tree keeps it to 170px beside its
  kind toggles.
- `.search-field-addon` follows the input behind a divider and holds a filter that narrows
  the same search, such as the task dashboard's task kind and the staged files run filter.
  `.search-field-toggle` is a trigger that fills the addon and opens a [Menu](#menu) of
  filters, as the run filter's does.

```php
<?= SearchField::open(small: true) ?>
    <input id="events-filter-q" class="search-field-input" type="search" name="q"
           aria-label="Search events" hx-get="/settings/events/table" hx-trigger="input changed delay:400ms, search">
<?= SearchField::close() ?>
```

### Menu

Stylesheet `menu.css`. Every floating list of actions or choices is one: the combobox
dropdown, the right-click menu, and its submenus, the table options, the system menu, the
builders' menus, the Edit Subtitles and Edit Tracks menus, the staged files run filter, Run
Task's Add Filter, the title tags Set Group popup, and the suggestions of the template input,
the track preset token picker, the token field, and the extension group field. The box is `.menu`, and its
rows are `.menu-item`. A floating panel of other content, such as a color picker or a form,
is not a menu.

- One menu or popover is open at a time. Each opens through `openMenu()` in
  `app/menu-controller`, which closes the one already open, unless the new one opens from
  inside it, as a combobox in a popover does. A click outside it and its button closes it, and
  so does Escape, which returns focus to the button.
- A menu opens under its button and flips above it when there is more room there, except a
  menu whose flip would cover the page's header in a short window, such as the media table's
  options menu, which `createOptionsMenu({below: true})` opens under its bar or its pointer
  always, and which scrolls inside itself when it is taller than the room there.

- The box is `--bg-elevated` with a `1px` `--border` border, radius `8px`,
  `box-shadow: 0 8px 24px var(--shadow)`, `4px` of vertical padding, and `--text-sm` type. It
  is 200 to 320px wide and 320px tall at most, and a longer list scrolls inside it.
  `menu--fixed` is as tall as the window allows instead, so a right-click menu and its
  submenus show every row. A menu's and a popover's scrollbar is the one base.css draws through
  `::-webkit-scrollbar`, because the system's own fades out on macOS, on a touch screen, and in
  a browser that shows a page as a phone would, where a menu cut at its edge then looks whole.
- A row is flush with the box, padded `6px 12px`, with an `8px` gap. Hover, keyboard focus,
  and `is-highlighted` take `--bg-hover`, and `is-selected` takes `--bg-selected` and colors
  it accent. A disabled row, `:disabled`, `is-disabled`, or
  `aria-disabled="true"`, takes the control's disabled opacity and no tint.
  `menu-item--danger` is red and tints red, for every destructive action, whether or not it
  comes back, such as Delete Preset, Move to Trash, Delete Title…, and Shut Down, as the Dialog
  actions table colors their commits. A row never turns its text accent on hover.
- A row leads with an icon, which a bare `<i>` or a `.menu-item-icon` gets a column for, or
  with `.menu-item-check`, the check mark of a checked or selected row. `.menu-item-label` takes the
  rest and ends in an ellipsis, `.menu-item-meta` puts a count or a token at the end edge,
  and `.menu-item-arrow` marks a row that opens a submenu. `menu-item-meta--value` is the
  value a row acts on, such as the text a Copy row copies, and gives way to the label: it
  takes half the row at most and ends in an ellipsis.
- A row that opens a submenu is a `.ctx-submenu-parent` that holds its `.ctx-submenu` list, so
  the pointer moving into the list never leaves the row. `app/submenus` opens the list beside
  the row on hover or from the keyboard, in the right-click menu and in the table options alike.
  The table options keep their actions on the first level and put the settings that change how
  the table looks in one Display submenu.
- `menu-item--described` is a row with a second line inside its label, a
  `.menu-item-description` at the caption size in `--text`, that says more about the choice, such
  as why it is off. The icon and the check stay on the first line. Edit Tracks' Move menu
  uses it. The description ends in an ellipsis when it is too long, but on a `menu--wrap` menu,
  which has a set width, it wraps under the label, as in the Direction menu of the Title Tags
  page.
- `.menu-row` holds a `.menu-item` and buttons of its own beside it, because a link may not
  hold a button, and the whole row lights as one. `is-selected` on the row marks the current
  entry. The path bar's Favorites, Tags, and Recent lists use it.
- `.menu-heading` names a group in `--text-muted` at `--text-label`, `.menu-sep` is a full-width
  `--edge` rule, as is the rule between two `.menu-group` boxes, and `.menu-note` is a line of
  help under the rows. A heading that follows a `.menu-sep` has more room above it, so a later group, such as the Hidden presets of a builder's Preset
  menu, reads as apart from the rows above the rule. `menu-heading--subject` names what
  every row acts on, in `--text-emphasis` at `--text-sm`, with a `.menu-item-meta` after it,
  as the title commands head their menu with the title and its counts. `menu-heading--category`
  heads one category of a long list, such as a source in a column picker. It has room above it
  and a line under it, and it starts where its rows start. A list whose rows start
  elsewhere sets `--menu-category-inset` to their inset. `.menu-search` holds a
  `search-field--sm` that filters the rows, and `.menu-scroll` holds the rows it filters, so
  the field stays in view while they scroll.
- `menu--sm` is the dense size, with rows padded `4px 10px` at `--text-label`. It goes under
  a field and inside a dense panel: the field autocompletes, the builders' value suggestions,
  Edit Tracks' language picker, and the Edit Subtitles and Edit Tracks menus.
- The box hangs under the start edge of its positioned parent. `menu--end` hangs it under the
  end edge, and `menu--fixed` puts it in the viewport, where a script writes its top and
  left. A feature sets only the width, as the run filter's
  380px does.
- A combobox draws its list as a `menu` spanning the field. An icon-only combobox is the
  kebab that opens a menu, and a row's kebab is `combobox--icon-menu-quiet combobox--sm`,
  which lights with its table row.
- A menu of commands that opens from a button, rather than a list of choices, is built with
  the right-click menu's builder and shown by its presenter, `presentContextMenu()` in
  `app/context-menus`, with the button as its anchor: a second click on the button closes
  it, Esc returns focus to it, and the button's `aria-expanded` follows. A button at the
  window's end edge passes `submenusStart`, so its submenus open toward the start. The band's
  title commands are the one such menu. They keep the order, the words, and the submenus of a
  title folder's right-click menu, and share its row builders, so a row added there is added
  here too. Move Title… and Delete Title… stand in for Move to Folder… and Move to Trash, and
  Select All Files is the band's alone. `title-tag-panel.test.js` compares the two menus.
- A menu whose rows send their own HTMX requests is drawn by its view instead, as a hidden
  `menu menu--fixed` after the content it serves, which its button names through `aria-controls`
  with `aria-haspopup="menu"`, so a table cell holds only the button. The script opens it through
  `openMenu()`, pins it to the button with `pinPopoverToAnchor()`, and closes it once a row that is
  not disabled is chosen. A row that cannot be chosen is a `menu-item--described` div with
  `aria-disabled="true"` and its reason as the description, so no button holds a second line.

```php
<div class="menu menu--end" role="menu" hidden>
    <button type="button" class="menu-item" role="menuitem" data-action="…"><i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i>New Preset</button>
    <div class="menu-sep" role="presentation"></div>
    <button type="button" class="menu-item menu-item--danger" role="menuitem" data-action="…"><i class="<?= Icon::DeleteItem->classes() ?>" aria-hidden="true"></i>Delete Preset</button>
</div>
```

#### Context menu rows

The media table's right-click menus, built in `app/context-menus`, follow these rules, and a
new row is placed by them.

| Rule | Says |
|---|---|
| A parent does nothing | A row with an arrow opens its list, and clicking its label does nothing else |
| The default comes first | The first row of a file menu is what a double-click does |
| A submenu is named for its set | Its picker is its last item, as Open With ends in Another App… |
| One child collapses | A submenu with one child becomes a plain row named for the child |
| Nouns only to tell rows apart | The header names the object, so a row reads Move to Folder…, not Move Files To… |
| Destruction is last | [Move to Trash](../site/content/manual/manage-tasks/move-to-trash.md) sits alone under its own separator, in the warning style, because the trash gives the files back |
| Separators group | A submenu's groups are parted by separators. Copy alone heads a group, where its rows repeat another group's names: the client's paths under Client and the browser's system, then Title, MusicBrainz, and Table |
| An ellipsis opens a dialog | Rename… opens a dialog, and Move to Trash, which asks first but is the action, has none |
| Desktop rows follow the same rules | They are placed by meaning, gated by `canOpenOnThisMachine()` for the operating system rows and by `isDesktopShell()` for what only the shell can do |
| One submenu builder | `ctxSubmenu()` builds every submenu, and no row carries both `data-action` and `.ctx-submenu` |
| A submenu's rows drop its verb | Copy's rows name what they copy, as Folder Path and Title, never Copy Folder Path. The server's paths sit with the name rows and name no system |
| File holds what changes the file | Download, Upload or Import, Move to Folder…, Copy to Folder…, and Rename sit under File, and History, Title History, and Open Task Log under View. A folder above the titles has History alone, which is a plain row |
| Edit ends with the title's commands | The rows that act on the whole title sit under a divider after the file editors of Edit: Title Metadata Choices…, Title Tags…, and Title in each connection, then Set Episode Order in Media Servers… and Pin to TheTVDB… for the series a media server holds. A row that acts on the title alone, from a file or a season folder as much as from the title folder, carries Title in its name |
| A header menu is its column's | A right-click on a column header, built in `app/header-columns`, opens the column's own rows first, then Column Builder… and Table Options… |
| A row is its folder | A right-click anywhere on a folder row, its crumbs included, opens the menu of the folder the row shows. A click on a crumb still opens that crumb's folder |
| The keys move through it | Up and Down step through a level, Right or Enter opens a submenu at its first row, Left returns, and Escape closes the menu and gives the focus back |

#### Row menus of other lists

A row of any other list opens its actions on a right-click through `app/row-menus`, with the
same component and the same rules. A list joins with one `declareRowMenu()` call in
`app/row-menu-lists`, and its rows carry `RowMenu::row()`, which names the list in
`data-row-menu` and the row in `data-row-name`, the menu's heading.

| Rule | Says |
|---|---|
| Nothing lives in a menu alone | Each item is a control the row shows, marked `data-row-action`, and the menu runs it by clicking that control. A row that lacks the control lacks the item |
| Off is off in both | A disabled, `aria-disabled` or inert control gives a grayed item with the control's title as its reason |
| A three-dot row offers its menu | A row whose actions are a combobox declares `combo`, and its menu lists the combobox's options with their groups, icons and reasons |
| Copy is the one exception | A row that names paths with `RowMenu::paths()` or `RowMenu::pathsUrl()` gains Copy Full Path and Copy Folder Path, which no button carries, as rows of the menu itself rather than a Copy submenu, because the menu holds only a few other items. With client mounts set, both follow again under the client heading. A row whose `RowMenu::paths()` are all folders, as each row of Metadata Matches is, gains Copy Folder Path alone, because Copy Full Path of a folder copies the same text, and a row whose paths come from `RowMenu::pathsUrl()` keeps both, because they can be files |
| The browser keeps its menu | A right-click on a link, a field or selected text, or with Shift, and a long press on a touch screen, open the browser's menu |
| A path can be its own row | A path shown on its own line, as each path under a file of the Task Monitor, carries `RowMenu::row()` and `RowMenu::paths()` itself and takes the focus with `tabindex="0"`, so its menu holds only the copy rows and the Row Menu key opens it once the path has the focus. Such a path carries no copy button |
| A menu opens over its dialog | The Row Menu key opens a row's menu while a dialog is open when the row is inside the dialog in front, as a right-click does. A dialog that sits above the menu's own layer, as the Task Monitor does, carries `data-row-menus-raised`, and a menu opened from one of its rows takes `menu--raised` |
| A name that changes rides on the control | A control whose name or icon follows its state carries `data-row-label` and `data-row-icon` |

### Popover

Stylesheet `popover.css`. Every floating panel of other content is one: the color picker,
Edit Tracks' title format popover and its Custom editor, the settings search, the memory panel, the task chip popup,
the task monitor's Files panel, the path bar's four jump lists, the Bulk Rename Save as form,
the icon search, and the settings directory picker. It opens and closes as a [Menu](#menu) does,
one at a time. The box is `.popover`. A list of actions or choices inside it is a
[Menu](#menu), or its rows are `menu-item` and `menu-row` where the panel also holds a header
or a form. A hover card over a chip is a [Chip tooltip](#chip-tooltip), and a help button's
card is the pinned help tooltip in `tooltip.css`. Help never opens in a popover of its own, and
[Help widgets](#help-widgets) names the widget each piece of help takes.

- The box is `--bg-elevated` with a `1px` `--border` border, radius `8px`, and
  `box-shadow: 0 8px 24px var(--shadow)`, padded `12px 14px`. It sets no width and no type,
  because its content is the feature's. A feature sets its width.
- `popover--sm` pads `8px`, for a small panel whose content sets its own rhythm: the color
  picker, the settings search, and the Save as form.
- `popover--flush` has no padding and clips to its corners, for a panel of sections that
  carry their own padding and rules, and rows that reach its edges: the jump lists, the task
  chip popup, the Files panel, and the icon search.
- The box hangs under the start edge of its positioned parent at `--z-popover`.
  `popover--end` hangs it under the end edge, `popover--above` over the parent, and
  `popover--fixed` puts it in the viewport over a dialog, at `--z-ctx-submenu`, where a
  script writes the edges it places by, as `app/popover-anchor` does.
- A popover that is a dialog takes the dialog header, `modal-header modal-header--sm` with
  `modal-title--sm` and `modal-close` from `app/modal-chrome`. The settings directory picker
  is one, and below 960px `app/settings-directory-picker` swaps its classes for
  `modal-backdrop` and `modal-content modal-size--md`, so the same header serves both forms.

```php
<div class="tmr-files">
    <button type="button" class="btn btn--sm btn--quiet" aria-haspopup="true" aria-expanded="false">Files</button>
    <div class="popover popover--flush popover--end tmr-files-panel" role="menu" hidden>
        <div class="tmr-files-head">Files from this run</div>
        <div class="menu-item" role="menuitem"><i class="fa-solid fa-file" aria-hidden="true"></i><span class="menu-item-label">Output</span></div>
    </div>
</div>
```

### Hidden line

Stylesheet `hidden-line.css`. A list whose filters hide rows says how many and why, in one
sentence with *Show All* beside it: "6 subtitles are hidden: Image-based is off." Edit Subtitles,
Edit Tracks, the compares, File History, and Bulk Rename carry one. `App\Web\Presenters\HiddenLine`
draws it, and the view writes the Show All button between `open()` and `close()`. `app/hidden-line`
words the sentence with `hiddenSentence()` and shows it with `paintHiddenLine()`.

- The default sits in a bar, takes the bar's free width, and wraps to a row of its own.
- `hidden-line--row` takes the end of a row of its own inside a bar, after everything else in it,
  where the line would move a field or a switch. Edit Tracks and the compares use it.
- `hidden-line--strip` is a padded row under a bar.
- `hidden-line--place` stands where the rows would be while every one of them is hidden, with the
  same sentence. `paintHiddenNote()` writes it.
- While nothing is hidden, its empty text stays where a screen reader finds it, so the first
  sentence is announced. Show All leaves with the line, and the focus goes to the control before it.
- An action takes the rows that show. One that covers hidden rows says it in the line, as in
  "2 files are hidden and left out" or "3 cues are hidden with changes that still apply".

```php
<?= HiddenLine::open(row: true, attributes: ['id' => 'et-hidden-line']) ?>
    <button type="button" class="btn btn--xs btn--ghost" data-action="track-editor.show-all">Show All</button>
<?= HiddenLine::close() ?>
```

### Empty state

Stylesheet `empty-state.css`. Every place a list, a panel, or a page says it has nothing to show,
or that its content is loading, is one: the media table overlay, the task monitor's file list,
the Libraries page, the staged files page, the title tag editor, the History dialog, and the
lines in lists, pickers, popovers, and builders. One markup source: `App\Web\Presenters\EmptyState`
in a view and `app/empty-state` in a script, which `ComponentMarkupComesFromItsPresenterTest`
enforces. An empty state whose content is markup, such as a button with a `data-action`, opens
with `EmptyState::open()` and ends with `close()`, and the view writes the content between
them, so the guards that read view source still find its attributes. A script that builds the
element itself takes its classes from `emptyLineClass()`.

- The default is a dashed box, padded `32px 16px` with radius `8px`, holding an optional
  `.empty-state__icon` over a `.empty-state__title` at `--text-base` and 600 and a
  `.empty-state__hint` at `--text-sm`. It goes in an empty section of a page or a dialog.
  `EmptyState::html()` draws it. The buttons that start what is missing, such as the Auto
  Tagging view's New Rule, sit in an `.empty-state__actions` row under the hint, written
  between `open()` and `close()`.
- `empty-state--lg` is a whole panel with nothing in it: the media table overlay, the task
  monitor's file list, and the Shared tab of a preset browser that nobody has shared to. Its
  title is `--text-xl` at 500 in `--text-emphasis`, its hint `--text-lg`, and it carries an
  `.empty-state__art` holding an `.empty-state__illustration`, a 5 by 3 box clamped to 150px
  tall, near the 138px of a confirm dialog's robot. It is always `--plain`. The Media Table's
  empty table also takes `empty-state--page`, because it fills a whole page rather than a
  dialog, so its robot may grow to 180px tall.
  While the panel is busy its title is an `.empty-state__busy`, a `spinner--lg` beside the
  title at `12px`, the brand's clear space, on the title's first line.
  `EmptyState::busyTitle()` and `busyTitleHtml()` draw it, and the hint stays under both.
- `empty-state--sm` is one centered line at `--text-sm`, padded `16px 12px` with no border,
  with an icon or a spinner before the text and a button after it when the line offers one. It
  goes where a list would be, in a list, a picker, a popover, a table cell, or a builder, and it
  is the loading state. `EmptyState::line()` and `emptyLineHtml()` draw a line, and
  `EmptyState::loading()` and `loadingStateHtml()` draw the loading state, a `role="status"`
  line led by the spinner. A line that mixes text and links wraps them in one `<span>`.
- `empty-state--plain` drops the box. `empty-state--fill` takes the free space of a flex parent,
  so the box sits in its middle, as a dialog's or a player's only content does while it loads.
  `empty-state--error` is the tone of a list that failed to load. `empty-state--overlay` lays
  a loading line over a video, dimming it while the stream prepares and taking no pointer
  events.
- A feature places the box, as the task monitor keeps it to 520px. A cell that shows a dash for
  a missing value is a value rather than an empty state.

```php
<?= EmptyState::html('No files are waiting for approval.', icon: Icon::StagedFiles) ?>
<?= EmptyState::line('No staged file matches this filter.') ?>
<?= EmptyState::loading('Comparing with the original…') ?>
```

### A picture that does not load

No picture in Tabularr shows the browser's broken picture icon or its alt text. A picture whose
load fails, whatever it is and wherever it sits, gets `is-picture-failed` from
`app/picture-failure`, which listens for `error` on `document` in the capture phase, and
`interaction-states.css` draws it with `opacity: 0` until another address loads at the image.
Its frame then keeps the look it has while a picture loads, and a screen reader still hears a
name its alt text gives. A picture that has its own way back still takes it first, because the
class only hides the image: `app/picture-retry` asks again for a picture the server was too busy
to send, and a `data-action-error` action such as `detail-panel.poster-fallback` moves it to
another address or gives its frame the empty look a title with no picture has. A poster frame
that names `data-empty-icon` takes that icon as its empty look, which a Metadata Matches candidate
does. `PicturesFailQuietlyTest` fails when an `<img>` a view or a script writes has no `src`, an
inline handler, or a page without main.js around it, or when a stylesheet shows a picture with
`!important`.

Give a picture `alt=""` when the text beside it names what it shows, as a poster beside its
title does, and an alt text when the picture is the only thing that names it, as a provider's
logo or a country's flag is.

### Spinner

Stylesheet `spinner.css`. Every busy glyph that turns while work is in flight is one: the
loading states, the buttons that show they are busy, and the status lines that say work has
started. One markup source: `App\Web\Presenters\Spinner` in a view and `spinnerHtml()` in
`app/spinner` in a script, the busy icon with `fa-spin`, and `.spinner`, hidden from assistive
technology because the text beside it says what is busy.

- The default takes the size and the color of the text around it.
- `spinner--lg` leads the title of a busy `empty-state--lg` and is the logo instead of the
  icon: the 3 by 3 grid in the theme's ink, accent, and gold, 32px square, with the gold cell
  walking clockwise around the edge as the tray icon does while a task runs. With reduced
  motion it is the logo at rest.
- The mark also leads a wait outside a panel: the title of the database update page, which the
  gate shell loads `spinner.css` for, and the overlay that waits for a restart or a stop.
- An icon that turns to show a row's or a stage's state is that state's icon.

```php
<?= Spinner::html() ?>
```

### Reference disclosure

Stylesheet `reference-disclosure.css`. A `<details>` whose summary opens a lookup table in the
flow, such as the style builder's icon prefix reference and the friendly format labels on
General. Expanding it pushes the content below it down. The table is a
[data table](#data-table) at `--sm --flush`.

```html
<details class="reference-disclosure">
    <summary>Icon Prefix Reference</summary>
    <table class="data-table data-table--sm data-table--flush">…</table>
</details>
```

`reference-disclosure--prose` holds prose rather than a table, as a help page's fold does. Its
label reads as a link at `--text-base`, its text takes the size around it, and a printed page shows
it open.

### Path mapping editor

Stylesheet `path-mapping.css`. Rows of a server path, an arrow, a local path, and a remove
button, used by the connection dialog, the API token dialog, and the Media Table page's path
translation. `path-mapping--row-aligned` snaps the columns to the tracks of the settings rows
above it.

```html
<div class="path-mapping-columns"><span>Server path</span><span></span><span>Client root</span></div>
<div class="path-mapping-row">
    <input type="text" name="server_path[]" aria-label="Server path">
    <span class="path-mapping-arrow" aria-hidden="true"><?= Icon::PathMapping->html() ?></span>
    <input type="text" name="client_prefix[]" aria-label="Client root">
    <button type="button" class="btn btn--ghost path-mapping-remove" aria-label="Remove mapping">…</button>
</div>
```

### Chip tooltip

Stylesheet `chip-tooltip.css`. A chip that opens a hover panel below itself, used by the
detail panel's statistic tables and the title tag strip. `app/tooltip-edge` pins the panel open with
`.is-open` on a tap and keeps it inside the viewport. The panel holds a title row and tables
of labels and figures. `chip-tooltip-table--wrap` lets labels and values wrap, for a narrow
column of long values, and `chip-tooltip-table--hug` with it starts each value right after the
longest label, for facts set in a row of narrow columns such as Overview's title details.
`.chip-tooltip-icon` is the accent icon that marks a chip as
hoverable. `chip-tooltip--pinned` is a panel a script opens with `hidden` and pins as a fixed
layer, rather than one a host's hover reveals, for a chip inside a band that clips its
overflow: the title tag hover card. A chip tooltip table is a grid of labels and figures in
a hover panel, not a [data table](#data-table). Its column tracks are the input
`--chip-tooltip-table-columns`, and `chip-tooltip--wrap` wraps a panel that holds
sentences.

`chip-tooltip--fit` sizes the panel to its contents. `chip-tooltip-table--pairs` uses two
columns sized to their text, with left-aligned values and a small trailing gutter.

```html
<span class="chip-tooltip-host">
    <i class="fa-solid fa-file chip-tooltip-icon" aria-hidden="true"></i> 1,204 files
    <span class="chip-tooltip" aria-hidden="true">
        <div class="chip-tooltip-title-row">
            <span class="chip-tooltip-title">Files</span>
            <span class="chip-tooltip-caption">96 folders</span>
        </div>
        <table class="chip-tooltip-table">
            <thead><tr><th colspan="3">Video</th></tr></thead>
            <tbody><tr><td class="chip-tooltip-label">MKV</td><td class="chip-tooltip-num">1,180</td></tr></tbody>
        </table>
    </span>
</span>
```

### Help widgets

Each piece of help has one widget, chosen by how long it is and by when the reader needs it.
The text is written first, with the words its reader needs to understand it on first reading,
as CODING_STANDARDS "Prose — text the user reads" sets out, and the widget follows from its
length. The lengths in the table are guides to that choice, so a text never loses words to fit
a widget. A text too long for its widget moves to the next one down.
What a control does is a hover on the control, and what a reader must know to use it stands in
visible text. The info blue marks the help tip and an informational notice. A help question mark,
the help button's or one in a sentence, takes the text color, as the top bar's help button does. A
callout in the info tone is help or a limit the reader needs to know, such as Edit Subtitles' note
that it lists only its first videos, so a status note that says how an action went never takes it.

| Widget | Carries | Usual length | Markup source |
|---|---|---|---|
| Description | What a field does, under its label | One or two sentences, or more when the reader needs them | The layouts of [Where a field's text goes](#where-a-fields-text-goes) |
| Option description | What each option of a dropdown does, under its name in the open menu, on every option or on none | A short sentence that leads with the effect | An option's `description` in the combobox config |
| Option lines | What each option of a choice that is no dropdown does | A sentence per option | `OptionLines` |
| Value hint | Something about the value in the control | One or two sentences, or more when the reader needs them | The layouts of [Where a field's text goes](#where-a-fields-text-goes) |
| Placeholder | What to write in a field, or what a blank one does | A few words, or a sentence | `placeholder` |
| Control hover | What a control or one option of a menu does, where its row has no description slot | Up to `HelpIcon::MAX_HOVER_LENGTH`, 100 characters. A longer text becomes a help icon or visible text, with its words kept | `data-tooltip` on the label that holds the control, on the box around a label and its field, or on the option |
| Option reason | Why an option is off | One or two sentences, or more when the reader needs them | `OptionReason` |
| Help icon | Help that is longer than a hover holds, such as a list or a paragraph about one control | About five lines. Longer help goes to a help page | `HelpIcon::popover()` |
| Help tip | Orientation for a page the first time it is opened, with a Learn More link and the X of every tip | About three paragraphs. More goes to the help page it links to | `HelpTipCallout` |
| Help page | The full explanation of a dialog, a page, or a feature | A page | A guide or manual page under `site/content/` |

- An explanation is written once. A help tip, a control hover, or a help icon that shortens a
  help page links to it rather than restating it. A help tip and a group heading draw the link
  with `LearnMore`, which names the page's help topic.
- A control hover covers the box and its label, or the label and its field, and no icon stands
  beside it. Text whose length the app knows only when it draws it goes through `ControlHelp`,
  which draws the hover, or a help icon when a hover cannot hold the text.
- A hover never carries what a reader must know. How to write a wildcard, what a blank field
  does, and what a deletion takes are visible text, and nothing that deletes or warns is only in
  a hover.
- A dialog shows at most two help icons at once, with its after options open.
  `HelpIconsPerDialogTest` draws each dialog in its most crowded states and counts them, and it
  fails a new view that draws an icon until its states are listed.
- An option that is off says why in a small muted line under it, which describes its control to
  a screen reader, and never in a hover or an icon. `OptionReason` draws it, `app/option-reason`
  shows and hides it as the option changes, and a confirm's `reason` is the same line. A button
  is not an option, and one that is off says why in its own hover or the status line beside it.
- An option of a combobox takes no hover of its own, and the combobox's hover sits on its label,
  with a combobox that has no label taking its name from `ariaLabel`. The one exception is a
  preset's description that Preset Descriptions in Menus hides, which becomes the option's hover
  and may run to the description's 400 characters, because it is the description itself rather
  than help. Its menu sits in the browser's top layer, so `app/tooltip` opens the tooltip as a
  popover over an option inside an open popover, which draws it above the menu.
- A tooltip that repeats the name of an icon-only button is that button's label and not help,
  and its text equals the button's `aria-label`.
- A native `title` carries a value a reader cannot see whole, and never help.
- A note on a value in a table cell is a short muted line under the value, with the whole
  sentence as its hover and a `tabindex` of 0. Longer help on a value is a help icon. The problem
  line of a settings list is such a note. The `data-table__line` itself takes the hover and the
  `tabindex`, because it cuts off the focus outline of anything inside it.
- A callout that is not a help tip reports a state and takes a tone of its state. A state
  with no tone of its own, such as a dry run or a resolved automatic value, takes the accent
  callout, and an instruction about the control beside it takes `callout--guide`.

### Help panel

Stylesheet `help-panel.css`, and one module, `app/help-panel`. A help page opens in a panel on
the right edge of the window, beside what it explains. docs/HELP_PAGES.md says what opens it
and which page it shows.

- The panel takes 45% of the window, between 480 and 720 px, and the full height, on `--bg-surface` with a `1px` `--border` left
  edge, at `--z-overlay`. `help-panel-grip` on that edge drags it to another width. It covers the window's right edge rather than pushing the page, and
  an open dialog moves left beside it as far as the window allows, one that opens later too.
  A confirm sits above it at `--z-confirm`. The panel opened from a confirm's own help
  button takes `help-panel--over-confirm`, at `--z-over-confirm`, so it shows above the
  confirm, and F1 over a confirm with no help button opens nothing.
- Its header is the dialog header a popover that is a dialog takes, `modal-header
  modal-header--sm` with `modal-title--sm`, holding Back, the page's title with the help glyph,
  All Help Pages, Open Full Page, and the close button. A `help-panel-label` leaves a panel under
  600px. Its body scrolls, and holds the page's lede,
  `help-panel-lede` in `--text`, then the body in the classes of a
  [help page](#help-page).
- The help button, `.help-button`, is a 34px ghost icon button like `.modal-close`, with
  `Icon::Help` in `--ctl-ghost-text`, the text color the top bar's help button has, and
  `--ctl-ghost-text-hover` under the pointer and on focus. The panel title's help glyph takes
  the title's color.
  Its accessible name and hover are Help. In a dialog it stands left of the close button. A
  page's is `topbar-help-btn`, an icon of the top bar left of the system menu, on every page.
- `HelpButton` draws it in a view and `app/help-topics` in a script, and both draw nothing for
  a topic no help page claims.

### Help page

Stylesheet `help-page.css`, a feature of the settings shell. A help page at `/help/` is one
column, 760px wide, on the settings page's grid: `help-page-head` holds its title and lede,
`settings-page-main help-body` holds its body, and `help-page-rail` beside them lists its `##`
headings. A page with no heading keeps the rail's track, so every page's column starts at the same
place. The title scrolls away with the text. `HelpPageMarkup` writes the body when the help is
built, so the page format's blocks arrive in the app's own components.

- Text is 17px at a line height of 1.6, and 16px in the panel. Text, tables, code, and boxes share
  both edges of the column, and a narrow shot alone is narrower, in the middle.
- Space has four steps, which `help-body` declares and the website's `.prose` repeats: 20px between
  paragraphs, 32px around a box, 48px above a subsection, and 88px above a section. A box is a
  callout, a code block, a shot, a table, tabs, or a page list.
- Reading text is `--text`, captions, file names, and what a console prints included, and a name or
  bold text `--text-emphasis`. Only a table's head and the rail's title are `--text-muted`.
- A `##` section is `help-section`, with no card. Its `help-section-head` holds the `<h2>`, and its
  `help-section-body` what follows. The text before the first heading is a section with no head.
- A section that is not a step opens as the website's `##` heading does, with a `1px` `--border`
  hairline under its head and a 3px `--accent` bar beside the heading.
- A step is a `help-section` item of the `help-steps` list. Its head leads with an
  `icon-tile icon-tile--sm` holding `help-step-number`, the step's number.
- A table is `data-table data-table--flush data-table--prose` in a `help-table-box`, which scrolls a
  table too wide for it. `help-table-box--kept` keeps a first column of short labels on one line
  on a page, and not in the panel. `help-body.js` gives a table too wide for its column
  `help-table-box--tight`, which lets its labels and code break between their words before the box
  scrolls. A callout is `callout--prose`.
- `help-tabs` holds a step's versions, one chip for each over the version it shows. A `help-fold` is
  a [reference disclosure](#reference-disclosure), and a run of them stands closer than paragraphs.
- A code span is a [code token](#code-token), and a linked reference is `reference-link`. A
  menu item's name is an `option-name`, and any other name and an unlinked reference are
  `help-name`, in the same medium weight. `help-name--outlined` draws a button's thin outline.
  A page writes each as `*Name*`, and `UiNamesAreMarkedTest` holds a page to marking every name
  of the list that `UiNameList` builds from the code, as it holds the app's own texts.
- A code block is `help-code`, a monospace `<pre>` on `--bg-surface` with a `1px` `--border` edge.
  A titled block has `help-code-head` over it, the title at `--text-label` and a
  `btn btn--sm btn--ghost` Copy button. `help-code--bare` has no title, and its Copy stands beside
  its first line. The highlighter's tokens take `help-code-key`, `-string`, `-number`, `-comment`,
  and `-prompt`.
- A placeholder the reader replaces is `help-code-placeholder`, in the warning tone with a
  dashed underline and no padding, so the columns stay aligned. Its block's head carries
  `help-code-note`, which says to replace the highlighted values.
- A shot is `help-figure` holding `help-shot`, a button with one image per theme, and a shot with no
  file draws nothing. It opens in `help-lightbox`, a viewer whose header names the picture, and a
  click or Escape closes it.
- In the panel the same body lays every list out in one column.
- A printed page shows the whole body with its folds open, dark on light, and leaves out the top
  bar, the menu, the rail, and Copy. The app scrolls inside `.app-layout`, which prints one sheet,
  so `layout.css` gives it its full height on a help page. Any other page prints one sheet.

`help-page-head` holds `help-crumbs`, where the page is, above the title, and `help-page-meta`, what
it covers, under the description, on a hairline. `help-pager` at the foot holds the pages before and
after it. The layout draws `topbar-skip` before the top bar, the first tab stop, which shows on focus.

In the settings menu, `sidebar-nav-alone` holds a page outside the groups, after them. Below 960px
every link is its glyph, and `data-icon-name` gives `app/icon-names` the name to show.

The help's menu is the sidebar's, in `sidebar.css`'s variants for a document's pages:
`sidebar-header-link` in the header, `sidebar-search`, `sidebar-pages`, which scrolls under them,
`sidebar-nav-heading`, `sidebar-nav-group--titles`, and `nav-link--sm` with `nav-link--child`.
`sidebar-foot` under it takes at most two fifths of the sidebar, and its `sidebar-task-stack`
scrolls, so the menu keeps the rest however many tasks run.

`help-finder` stands above a help page in a window under 960px, where the help's menu leaves, and
stays at the top: a `btn btn--sm` All Help Pages and a small search field. `help-index-top`, the
Help page's own search, stays there the same way.

The Help page is `help-page help-page--index`, as wide as a page and its rail. `help-index-top`
holds the search field, `help-index-note` is the `callout--guide` naming the Open Help keys, and
`help-index-count` counts the matches of a search. A match is `help-list-item--hit`, with its place
in `help-list-place` and its words in bold.

- Start Here is `help-start` inside a flush card, two links to a row, each a `help-start-item`
  led by its group's `icon-tile icon-tile--sm`.
- Each group is a `settings-section help-index-group` whose head carries the group's icon and
  description. Its flush card holds `help-list`, one `help-list-item` per page with the title in
  a 220px column and the description after it, which wraps.
- A group of more than four pages shows three, and `help-list-more` holds a `btn btn--link`
  that shows the rest and moves the focus to the first of them.

### Help tooltip

Stylesheet `tooltip.css`, and one module, `app/tooltip`. It shows the help that says what a
control does. A value a reader sees clipped, such as a long file name in a cell, keeps its
native `title`, because that is a value rather than help, and it is the only native `title`
the app draws. The players' title is the exception, whose file name is a `data-tooltip`. A view writes it with `ValueTitle::attribute()`, and a script with
`setValueTitle()` or `valueTitleHtml()` from `app/value-title`, and both mark the element with
`data-title-value`. Every other native `title` is refused wherever it is set, whatever it says:
the `tabularr/no-native-title` lint rule reads the scripts, `NativeTitleGuardTest` reads the
views and the presenters, and CODING_STANDARDS "A native title is only for a clipped value"
lists the checks that run when a page is drawn.

- `data-tooltip` on any element is a hover, shown after 300 ms, at once on keyboard focus, and
  gone on leave, blur, or Escape. One `.tooltip` element on `body` serves every trigger, with
  `role="tooltip"`.
- A focus on a control finds its hover on the control, on a label of it, or on an element around
  it. On a text field only a Tab opens it, and typing closes it.
- The focused control is described by its hover through `aria-describedby`, whether or not the
  tooltip shows, and what already describes it stays. A help icon is described by its body.
- Help a hover cannot hold is a `.help-popover`, opened by a `[data-help]` button, the
  `.help-icon`. A hover opens it after 300 ms and leaving closes it, with 150 ms of grace for the
  pointer to cross into it. A keyboard focus opens it at once and moving on closes it. A click
  pins it open until a second click, an outside click, Escape, or its close button. A pinned one
  opens under `app/menu-controller`, so it is the one open menu or popover and it keeps its
  Escape. A hover or a focus only peeks, so it moves no focus, closes no menu, and passes Escape
  on. A click on a `data-tooltip` trigger pins nothing, because that click asked for the control.
- The `.help-icon` is `Icon::ControlHelp`, a thin ring in `--text-muted`, and `--text-emphasis`
  under the pointer, while its popover is open, and on focus.
- `HelpIcon::popover()` is its one markup source. `UiOptionLabelsAreNamesTest` holds every
  `title` and `data-tooltip` in the views and scripts to `HelpIcon::MAX_HOVER_LENGTH`, 100
  characters. Help over it is a help icon or the row's own description line.
- A `title` never shares a hover with a tooltip or a help popover button. The browser shows
  the `title` of any element under the pointer, so a `title` on a trigger, around it, or
  inside it shows a second hover beside the app's. A clipped value keeps its `title` on an
  element that holds no trigger.
  `HoverOverlapTest` reads the views, the PHP that builds markup, and the scripts for it.
- Both are placed through `app/popover-anchor`, so they escape a modal body's
  `overflow: auto`, and they flip and clamp at the viewport edges. A CSS `::after` tooltip
  would be clipped by that body and cannot flip.
- The tooltip is 280px wide at most, `--text-xs` on `--bg-elevated`, at `--z-overlay`, so it
  clears a modal, and `pointer-events: none`.
- A tooltip that runs past one line starts each sentence on a line of its own, and no line it ends
  with holds one word alone. `app/tooltip-lines` works the lines out before the tooltip shows, from
  a canvas measure in the tooltip's font: it widens the tooltip a pixel at a time up to 320px to
  take a lone word up, and past that moves words down, so the last line holds three words, or two.
  It puts the breaks in the text, which `white-space: pre-line` keeps, because WebKitGTK and older
  Safari, which draw the desktop windows, have no `text-wrap: pretty`. A chip tooltip's table
  cell cannot widen its column, so `app/tooltip-edge` holds the last two words of each of its
  texts together instead. A period ends a sentence only where it does not end an initial or a
  short form before a name, such as "U.S." or "Mr.", so a name stays on one line.
- The tooltip and the help popover close before HTMX keeps a copy of the page for Back and
  Forward, because both live in the page's `body`, and one open on the link that was followed
  would come back with the page.

### Toast

Stylesheet `toast.css`, and one module, `app/toast`, which exports `toast.success`,
`toast.error`, `toast.info`, and `toast.warning`. A toast reports without blocking and
dismisses itself.

A toast finds its own place from the element the reader last pressed or focused, so a caller
names nothing, because the answer to a click shows beside what was clicked, which is part 5 of
CODING_STANDARDS "The page stays where the person left it". A caller whose button left the page
names an anchor instead. It takes the first of these that applies.

| Place | When | Draws |
|---|---|---|
| Dialog strip | The origin is inside `.modal-content` or a `[data-toast-host]` that is visible | `toast--scoped`, full width above the host's footer, replacing an earlier strip there |
| Trigger anchor | The origin is still in the page, not hidden, and laid out with a height, which it is also when it is scrolled out of view | `toast--anchored`, above the trigger, flipped below when there is no room, and held inside the window on every side |
| Stack | No origin, or `{placement: "stack"}` | The shared stack in the corner |

- `{anchor: element}` pins a toast to an element, for a message whose subject is a field
  rather than the button that submitted it. An anchor that is hidden or gone sends the toast to
  the stack, and an anchored toast whose anchor is hidden or replaced while it shows moves to
  the stack, because an element that is not laid out has an all-zero rect that would put the toast at
  the window's top left. An anchor that only scrolls out of view, or that is hidden with
  `visibility`, keeps its rect, so its toast stays where it was placed until it leaves.
- `{placement: "stack"}` is for an event that answers no click, such as a Mercure event, for
  every toast that reports something ending after a wait, and for a message a surface opening at
  the same moment repeats, such as Run Task's "Task queued", which the task monitor names too. A
  wait's end answers no click either, because the reader has gone on to press other things by
  then, so the result of a task that `followJob()` or `followRestoreJob()` follows, and the toast
  of an event Mercure pushes, go to the stack rather than beside what was last pressed. Set
  Episode Order's result, a restore from the trash, the history, or the watch history, emptying the
  trash, and a moved library path or title folder are such toasts. A toast that answers a click at
  once, such as "is queued." right after the button, keeps its place by the button or in the
  dialog's strip. `toast-after-wait-guard.test.js` finds the toasts in the callbacks of
  `followJob()`, `followRestoreJob()`, `onMercureEvent()`, and every listener of a pushed event,
  and fails on one without the stack.
- `{action: {label, onClick}}` adds one button, such as Undo.
- `data-toast-host` marks a surface that has an action bar but is not a modal, such as the
  task dashboard's bulk bar and the Tracks Preset Builder. A settings row takes none, because
  the trigger anchor already lands its toast on the control.
- A strip whose footer or dialog is drawn again while it shows, as a working run's Task Monitor
  footer is with every update, moves into the footer the server sent in its place with its clock
  and its message, so the answer to a footer button stays on screen for its whole reading time.
- `data-page-head` marks a page's head, the element that holds its `<h1>` and its buttons, or the
  Media Table's toolbar. While the head is on screen the stack starts below it, and a toast that
  would rise above its trigger into it flips below the trigger, so no toast covers a button such
  as the Task Dashboard's Run Task. A toast answering a button in the head itself still sits just
  below that button. `PageHeadsKeepToastsClearTest` keeps every page heading inside a marked head.

A toast stays as long as its message takes to read, and never leaves while the reader is on
it. `readingTimeMs()` sets the time, and every place in the table above keeps it the same way.

| Part | Value | Why |
|---|---|---|
| Base | 1.5 s | Time to notice the toast and move the eyes to it |
| Per character | 60 ms | About 200 words a minute, slower than prose, because a toast arrives unannounced |
| Error | 2 s more | A failure needs time to take in what went wrong and decide what to do |
| Floor | 3 s | A confirmation of a few words without a button leaves quickly |
| Ceiling | 10 s | A longer stay sits in the way, and a reader who needs more holds the toast |
| With a button | at least 10 s | A reader has to read the toast, decide, and reach its button, such as Review or Undo |

- A pointer over a toast or focus inside it, such as on its action or close button, holds it
  on screen past its time. Its clock keeps running while it is held.
- Once nothing holds it, the toast leaves when its time is up, or 1.5 s after the pointer or
  focus left it when that is later.
- `{timeoutMs: n}` replaces the reading time, and `{timeoutMs: 0}` keeps the toast until it is
  dismissed. A toast with a button, such as Review on the toast of a Bazarr download, Undo in Edit
  Tracks, or the button a Library Access refusal adds by itself, stays at least 10 s whatever time
  it was given, because reading time alone let the toast of one Bazarr download leave after 5.8 s,
  before a reader could reach Review, and a reader who only sees the toast has no pointer on it
  yet to hold it. A toast that stays until dismissed keeps doing so.

### Inline status

Stylesheet `inline-status.css`. Every message that says how an action went, beside what it
reports on, is one: under a field, in a dialog body or footer, beside a Save button, and the
Media Table's actions line. One markup source: `App\Web\Presenters\InlineStatus` in a view or a
controller, and `inlineStatusHtml()` and `setInlineStatus()` in `app/inline-status` in a script,
which `ComponentMarkupComesFromItsPresenterTest` enforces. A holder a script fills later is a
line with an empty message, in the element its row needs, as
`InlineStatus::html('', attributes: ['id' => 'x', 'role' => 'status'], tag: 'span')`.

- The line is the tone's icon, then the message in `.inline-status__text`, at `--text-sm` in
  the secondary color. It draws no box. The icon box is one line tall, so the glyph centers on
  the first line however many lines the message wraps to.
- `inline-status--error`, `--success`, `--warning`, and `--info` color the line in the tone's
  strong color and lead it with `Icon::StatusError`, `StatusSuccess`, `StatusWarning`, or
  `StatusInfo`. An info line reports news, a person's own choice, or a limit, such as New
  Subtitles' line that says List New Subtitles is off. A neutral
  line draws no icon unless the caller passes one, such as the spinner while an action runs.
- A line on a ground that is not the page's takes that ground's colors through
  `--inline-status-text` and the `--inline-status-<tone>-text` and `--inline-status-<tone>-icon`
  properties, and its spinner takes the text's color. The media panel's band, `.media-detail__band`,
  sets them for the Media Table's actions line on the selection band, which is dark artwork in
  every theme: the neutral and busy line take `--header-text`, and each tone takes its
  `--header-<tone>-text`, the tone's hue light enough to read at 4.5 to 1 on the band's slate over
  a white picture too, where the light theme's own tone text is too dark to read.
  `tests/js/header-status-contrast.test.js` measures every tone there in every theme.
- A line that can cover other words takes the page's ground through `--inline-status-ground`, so its
  letters do not mix with theirs. Save's line in a Settings header does, because large text can
  leave it less room than it needs.
- `inline-status--sm` is the caption size, for the tag sync footer, the memory panel, and a
  field's own error. `inline-status--fade` fades a confirmation after 3.5 s, as the settings
  pages' Saved line does.
- An empty line takes no room, so a script empties it rather than hiding it, and
  `InlineStatus::html('')` draws an empty holder. `busy: true` leads the line with the app's turning busy
  icon, for a line that says work goes on, such as the run an Episode Matching card names. In a dialog body the line keeps 8px from the
  field above it. Footer feedback aligns to the right, immediately before the action buttons,
  and shares their row so a short confirmation does not change the footer's height. A long one
  wraps beside the buttons rather than push them onto a row of their own, as
  [Dialog actions](#dialog-actions) sets out.
- A message that stands alone in a page section or a panel is a [callout](#callout) with its
  tone.
- A notice inside a list row, such as a finished run's closing warning, is an
  `inline-status--sm` line in its tone rather than a callout, so the row draws no box.
- `InlineStatus::markupHtml()` takes a message as markup whose texts the caller escaped, for a
  warning that sets a few words apart in bold, as the warning of a gone ID on Metadata Matches
  does. A warning's color covers only the sentence that says what happened. What to do about it
  goes in `advice`, which the line draws as `inline-status__advice` after a space in the same
  paragraph and in the text color, so the advice wraps under the sentence's text rather than
  under the icon and reads as the next sentence rather than as more of the warning.
- A value that names a state, such as a row's status cell or a path check result, is not a
  status message.

```php
<?= InlineStatus::html($errorMessage, StatusTone::Error, attributes: ['role' => 'alert']) ?>
<?= InlineStatus::error('Choose a tag.') ?>
```

```js
setInlineStatus(document.getElementById("track-preset-builder-status"), "Name the preset.", {tone: "error"});
```

### Callout

Stylesheet `base.css`. Every message that stands alone in a page section, a panel, or a dialog
body is one, led by its tone's icon. One markup source: `App\Web\Presenters\Callout` in a
view, a controller, or a presenter, and `calloutHtml()`, `setCallout()` and `setCalloutText()` in
`app/callout` in a script, which `ComponentMarkupComesFromItsPresenterTest` enforces.
`StatusCallout` and `HelpTipCallout` draw theirs through it. A callout whose body is markup the
view writes, such as a list or a button, opens with `Callout::open()` and ends with `close()`.

- A message that stands alone in a page section or a panel is a `callout` with its tone,
  `callout--danger`, `--warning`, or `--success`, or the accent `callout` when its state has no
  tone. `callout--info` is a help tip, as [Help widgets](#help-widgets) sets. `callout--break` breaks a quoted
  path or another long value anywhere, so it never widens its row. A list or a panel that
  failed to load is the [empty state](#empty-state)'s `empty-state--sm empty-state--error`
  line.
- An instruction about the control beside it, such as the note that a selection was changed
  by hand, is a `callout--guide`. It is not a status, so it draws no fill and a dashed edge,
  and its text and its icon, `Icon::Guide`, take the secondary color. Beside a control it is
  `callout--guide callout--sm`.
- A callout holds one fact and shows only while that fact applies, as CODING_STANDARDS "Prose —
  text the user reads" says. A warning holds only the problem, the fix is a button in it or one
  short instruction, and the reason is the button's hover or a help topic. Two warnings never
  stack in one place, and every warning callout leads with its tone's icon, so they all look alike.
- Guide callouts explain gestures or rules a reader may miss. Field formats, defaults,
  routine descriptions, and action feedback keep their own styles. Use
  `callout--sm` beside controls. Keep one persistent guide per control group and avoid
  repeating it in each section.
- A callout that teaches how to use a dialog or a page is a tip, and it takes the `HelpTip`
  case that names it, as `tip:` of `Callout` or `tip` of `calloutHtml()`. A tip draws an X,
  `callout-hide`, after its icon and at the end of its first line, which hides it in every
  browser until Show Hidden Tips Again on Settings → General shows it again, and the view leaves
  out a tip that `HelpTipCallout::shows()` says was hidden. The X stands no taller than a small
  callout's line, so a tip and a callout without the X are as tall. A callout that warns,
  reports an error, or says something about the title or the file on screen is not a tip.
  Every guide callout is a tip unless it reports the state on screen, which
  `GuideTipsCarryTheHideButtonTest` lists with its reason, and two guides that take turns in one
  place, such as Edit Tracks' standing hint and its by-hand guide, are one tip, so hiding it
  leaves no line for the other to fill.
- `callout--sm` is the size beside a control, with caption type and `--space-3` vertical
  padding.
- `callout--centered` centers the row of a callout that holds a button, which makes it taller
  than a line, so its icon and its sentences stay on one line beside the button. Edit Subtitles'
  New Subtitles strip takes it while the dialog's note and Refresh join its callout.
- A filled callout, which is every tone but the guide, is as wide as the row it stands in, and
  its text runs to the edge. The component sets this, so a call site and a feature's stylesheet
  set no width and no self-alignment on a callout.
- `callout--prose` is the callout of a help page, in the size of the text around it with 14px and
  16px of padding.
- A filled callout usually stays within two lines on the widest settings page. A text that
  needs more is split into paragraphs or moves to a help page, and keeps its words.
- A guide is as wide as its text, up to `125ch`, so it stays with the control it is about. So is
  a callout in a value cell, such as the one under an Automatic number. `settings-row-value`,
  `modal-form-control`, and `option-row-value` set `--callout-width: fit-content`, and the
  callouts in them read it.
- A block sets no gap between the things it stacks, so a callout that stands among the text and
  the controls of one keeps `--space-4` from them. base.css gives that margin in a dialog's body
  and value cell, a card, and a wrapper with no class of its own, and a feature's own block, such
  as a setting's extra lines, places its callouts in the feature's stylesheet. Block
  margins collapse, so a neighbor's margin is not added to it. A flex or a grid container spaces
  its items with its gap and gives its callouts no margin. A callout in a flush card stands
  `--space-6` inside the card's edges. `CalloutsKeepTheirGapTest` reads every view and fails when
  a callout among other things in a block has no rule that spaces it.
- A card's padding is thin at the top and the bottom, because each settings row brings its own
  room and the arrival wash of a search is drawn on the row's own box, so card.css gives a callout
  or a status box a script fills, first or last in a card, the room from the card's edge that the
  card keeps at its sides, and `--space-4` from the rows beside it. That holds for a callout that
  a block standing first in the card opens with, and for a box after a status box that is still
  empty, which takes no room. A status box in a flush card stands `--space-6` inside its edges, as
  a callout does. A screen's own stylesheet never places a callout or a status box at a card's
  edge, and `CardEdgeRoomTest` fails when one does, or when a card's first child is a callout or a
  status box card.css does not place.
- In a footer or a status bar the row holds the buttons and their feedback too, so a filled
  callout grows into its share of the free width.
- A callout wraps with `text-wrap: pretty`, so each line fills the box and the last line keeps
  more than one word. `text-wrap: balance` is not used, because it shortens every line and
  leaves empty room at the right edge.
- A callout joins the words that read wrong when a line ends between them, with a no-break
  space in place of the space. A sentence's first word of five characters or fewer joins the
  word after it, and that word joins the next one in turn when it has two characters or fewer,
  so "A directory" or "To keep" never ends a line. A number joins the word after it, so
  "55.8 MB" and "32 CPU cores" keep their units. An icon, an `i`, `img`, or `svg` tag, counts as
  a word, so "The [icon] button" keeps both of its spaces. `App\Web\Presenters\NoBreakText` and
  `app/no-break-text` do the join, and both read the cases in
  `tests/Fixtures/no-break-text.json`. Tags, entities, and the text of `code` and `kbd` stay as
  they are, so a callout's text is written with plain spaces.

```php
<?= Callout::html(ViewEscape::escape($message), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
<?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, extra: 'et-like-guide') ?>
    <span>Replaces the selection. <kbd>Ctrl</kbd>+click adds to it.</span>
<?= Callout::close() ?>
```

```js
setCallout(target, message, {tone: "danger", icon: "error-alert"});
setCalloutText(document.querySelector("[data-et-blocker-text]"), errors[0]);
```

### Issue region

Stylesheet `issue-region.css`. The findings about one file or one selection, under its
heading: Edit Tracks' file cards and selection line, and the Tracks Preset Builder's result.
`partials/track-issues.php` and `partials/_track-issue.php` draw it, and
`app/track-editor-issues` rebuilds the same structure from those lines on each refresh.

- Errors sit in `issue-region-panel--error`, which is always open. One warning is an
  `issue-region-panel--warning` holding its line. Several are a `<details>` panel whose
  `issue-region-summary` names the count and the track labels and folds the list.
- A finding is an `issue-region-item`: the track badges in an `issue-region-show` button
  that reveals the row, the title and message, the preset that produced it in
  `issue-region-source`, and quiet `btn--xs` actions at the end. In a region narrower than
  520px the actions move under the text, so the message keeps the width.
- Each row a finding names carries `et-track-issue`, the severity icon, beside its label.
  The list says what is wrong; the marker says where.
- Preview opens `issue-region-preview` under the line, a card holding the subtitle preview
  in its split layout (`layout=split`). The line and the file card already name the track and
  the file, so the card has no heading. A small player and the coverage bar fill the left
  column and set the card's height. The cue tools, the Raw file, Download, and player actions,
  and the cues fill the right column, and the cues scroll inside it.
- Ignored Warnings fold into a muted `issue-region-ignored` disclosure. Subtitle content
  checks are one muted `issue-region-analysis` line with its action.
- The panel colors are the warning and danger roles. Icons and text carry the severity too,
  so color is never the only signal.

### Badge

Stylesheet `badge.css`. Every read-only label that names a state, a count, or a fact is one: a
connection's Enabled, a run's state, Dry run, a file count in a dialog header, a codec, a
step's result. One markup source: `App\Web\Presenters\Badge::html()` with a `BadgeTone` in a
view, and `badgeHtml()` and `badgeClass()` in `app/badge` in a script, which
`ComponentMarkupComesFromItsPresenterTest` enforces. A badge that is a link passes `tag: 'a'`
and its `href`. A label that is markup, such as an icon between two words, opens with
`Badge::open()` and ends with `close()`, and the view writes the label between them.

- The box is a pill with a hairline `--edge` edge on `--bg-elevated`, in sentence case at weight 600,
  in the secondary color. It holds the label, an optional leading icon, and an optional live
  [state dot](#state-dot), whose green is the state's and not the text's. A script's
  `badgeHtml()` takes `dotColor`, a color token's name such as `sonarr`, for a data dot in that
  service's color, as Run Task's connection labels show. A lone number reads as a circle,
  because the minimum width equals the height.
- The default is 20px at `--text-caption`, for a badge beside a title, in a table cell, in a
  footer, or on a card. `badge--sm` is 17px at `--text-micro`, for a dense row: the Edit
  subtitles results and file statuses, the API token scopes and paths, the settings section
  and sidebar tags, Bulk Rename's token notes, the title tags nav count, a menu row's badge,
  the tree's file counts, the audio player's facts, and the detail panel's source lists.
- `badge--accent`, `--info`, `--success`, `--warning`, and `--danger` tint the fill and the edge
  and set the text in the tone's readable shade, `--accent-text` to `--danger-text`. That
  shade reads at 4.5 to 1 or better on the tone's fill over a card in every theme, and
  `tools/css-tone-contrast.mjs` measures it in the merge gate. The same check fails a
  tone's fill or text that lies outside sRGB, because each monitor draws such a color
  differently. The light theme tunes it by hand
  where the strong shade falls short. Text in a tone
  anywhere else takes the same shade, except a word inside a box that carries its own scheme,
  such as a callout's body. Every badge in one element follows one scheme, so a warning badge
  never takes neutral text beside tinted ones. `badge--accent2` is the gold, for a badge that has
  to read apart from a teal one beside it, which is a track's Forced flag beside its Default flag
  on a title's Tracks tab, and `TrackFlag::badgeTone()` picks it. `badge--accent-highlight` marks the reader's own
  unsaved edits in `--modified-text` on the opaque `--modified-bg`, which keeps its tint on a
  selected row: the Modified badge of an Edit Tracks row and of an Edit subtitles Label row
  (`BadgeTone::AccentHighlight`), and the Edit Tracks footer's changed files and tracks while they
  are above zero. `badge--muted` dims the text, for a word that no longer
  applies. `badge--tone` reads its wash, edge, and text from `--badge-tone-bg`,
  `--badge-tone-border`, and `--badge-tone-text`, which a feature sets on an ancestor to a tone's
  roles when the tone is data: a task card's run state through `--task-status-*-bg` and
  `-border`, and a History version's status. Its wash is translucent, so a hovered or selected
  run row of the Tasks page sets `--badge-tone-fill` to the wash over `--badge-row-ground`. A dark
  theme sets that to the card, so the row's tint never takes the text below 4.5 to 1.
- A file's format, such as its extension in History or its container in Edit Tracks, is a
  small badge.
- A badge holds a short label or a value, never a sentence. A sentence that goes with a badge,
  such as what a run did or why a tool cannot run, is ordinary text beside or below the badge,
  which wraps at whole words, as the Result column of Episode Matching's Set in Media Servers
  view and a tool that cannot run on Settings → Media Tools show.
- `badge--mono` sets a codec, a language, or a path in the code font. `badge--wrap` is only for a
  long value, such as a pair of paths, a file name, or a track's title, which breaks onto a second
  line, and its corner is `--radius-md` rather than the pill's round end, because round ends suit
  one line and make two lines read as a misshapen bubble. `badge--fit` shrinks a badge in a row
  that runs out of room and ends its cut label with an ellipsis, so the badge also carries its
  whole label as a `title`, as an Edit Tracks track's fact pills do. A script asks for it with
  `fit: true` to `badgeHtml()` or `badgeClass()`. Those pills cut from the end,
  because edit-tracks.css gives each of the last three a flex-shrink 100,000 times the one before
  it. `badge--overlay` is the translucent
  `--header-chip-bg` fill for a badge on artwork, such as a shelf poster's age. A feature sets
  `--badge-overlay-bg` on an ancestor for a lighter tint where the badge is a fact, as the
  detail band's type and year take `--header-badge-bg`.
- A badge that is a link shows its edge in the text color on hover. A count fused into a
  button is the button's own `btn-count-badge`. Its box is `--ctl-count-shade`, a shade darker
  than the button, and its figure is the button's text color, so the number reads on a light
  button and on a dark or filled one in either theme. A count in an active toggle takes the same
  shade. It is as tall as a topbar icon and as wide as it is tall, so a single digit is a circle.
- A title tag is `title-tag-chip`, because a tag carries its own color and icon. A tag token
  in the tag picker is `title-tag-chip--removable`, whose trailing padding holds the ×. A long
  list of tags, such as the lists of the Title Tags page, sets the chip's
  `--title-tag-chip-ground` input to `--title-tag-quiet-fill`, which a light theme makes fainter
  than the neutral fill, so a column of tags does not read as a column of buttons. The wand of
  an automatic tag is the label's color at half strength on every tag, in both tag styles, so it
  never takes the tag's color. "Style palette" has the fills.

```php
<?= Badge::html('Enabled', BadgeTone::Accent, dot: true) ?>
<?= Badge::html('Dry run', BadgeTone::Info, icon: Icon::RunDry, attributes: ['title' => 'This run changed no file.']) ?>
<?= Badge::html('Decide', BadgeTone::Warning, small: true) ?>
```

```js
tags.append(el("span", badgeClass({small: true, tone: "muted"}), "Always blank"));
```

### Alert chip

Stylesheet `badge.css`. The chips and the buttons of the Alerts column of New Subtitles and of
the strip of Edit Subtitles that repeats a row's alerts, such as Ends 96 min late beside Basic
Sync. One markup source for a chip: `App\Web\Presenters\AlertChip`, which
`ComponentMarkupComesFromItsPresenterTest` enforces.

- A chip is a badge in its tone with `alert-chip`, and a button beside it is `btn alert-chip-action`.
  One rule sizes both, so each is as tall as `--ctl-height-xs`, with the inline padding
  `--space-4`, the `--text-caption` size, and one line height. A line of them is then as tall as
  each of them, and a cell that wraps them and centers its lines lines up a second line with the
  first. A chip is the element that carries its tooltip, never a badge inside a wrapper, because a
  wrapper sets the badge on its own line of text, lower than a chip beside it.
- A chip keeps the badge's pill and a button the `--radius-md` corner of a small button, so each
  reads as what it is.
- An alert that only reports is a badge. `AlertChip::state()` names a state, such as Checked, and
  `note()` holds its whole sentence in its tooltip, which a keyboard reaches, and takes no hover,
  such as Timing check waiting.
- An alert that does something when clicked is a button. In the Alerts column of New Subtitles
  and in the strip of Edit Subtitles it is `AlertChip::action()`, `btn alert-chip-action
  alert-chip-action--opens` with a tone modifier such as `alert-chip-action--warning`, so it takes
  the button's corner, hover, focus ring, and keyboard states, and keeps the wash, edge, and text of
  its tone, so it still reads as an alert. `NewSubtitleAlertCellIsOneComponentTest` refuses a click
  handler or a link on a badge of that column and of the strip.
- An alert button that leaves nothing to do adds `alert-chip-action--faded`, which draws its text
  in `--ctl-faded-text` and its edge in `--ctl-faded-border`, both lighter than a button's, so it
  does not read as the button beside it that has something to do. The row of New Subtitles fades
  a check against the speech that found nothing to change, such as No sync found, which would
  otherwise look like Sync to Audio. The fill, the pointer, the hover, and the focus ring stay a
  button's, so it never looks like an off button, and its text reads at 4.5 to 1 on the button in
  every theme, which `css-alert-chip.test.js` measures. The light theme's muted text does, and the
  dark themes set a text of their own, because their muted text reads at 3.7 to 1.
- A label wider than its column wraps inside its chip, which then stands on a line of its own.

```php
<?= AlertChip::note('Lines missing', $sentence, BadgeTone::Warning) ?>
<?= AlertChip::action('Ends 96 min late', $tooltip, BadgeTone::Warning, ['data-action' => 'new-subtitles.review', 'data-url' => $url]) ?>
<button type="button" class="btn alert-chip-action">Basic Sync</button>
```

### Experimental notice

Stylesheet `experimental-notice.css`. A feature that may change or fail for a reason outside
Tabularr, such as Plex's custom metadata providers, is marked in each place it is set up by a
small warning [badge](#badge) that says Experimental beside the title of its section or dialog.
What can go wrong and what the feature needs is said once, in whole sentences, in a dialog that
asks before the feature is turned on, so the page itself keeps no long warning. One markup
source: `App\Web\Presenters\ExperimentalNotice`, whose `badge()` draws the badge with
`experimental-notice__badge`.

- A settings section is marked by `'experimental' => true` in the page's `$shellSections`, which
  draws the badge after the title and its tag. A dialog passes `ExperimentalNotice::badge()` into
  `ModalChrome::titleHtml()` after its title.
- The dialog that asks before the feature is turned on opens when its switch is turned on, and
  Cancel turns the switch off again. It leads with what can go wrong, in a warning
  [callout](#callout) where a mistake costs the person something, and puts each further part under
  a `.modal-form-section` heading, such as Requirements, with its items in a `.modal-points` list
  or, for steps in order, a `.modal-steps` list.
- A need the install does not meet yet is said right after the item that names it, as the Plex
  Metadata Provider's dialog says that no Plex connection allows changing library agents.

```php
<?= ModalChrome::titleHtml('Turn On Tabularr Metadata Provider' . ExperimentalNotice::badge(), 'fa-solid fa-server', id: 'plex-provider-title') ?>
<h3 class="modal-form-section">Requirements</h3>
<ul class="modal-points"><li>Plex Media Server 1.43.0 or newer.</li></ul>
```

### State dot

Stylesheet `state-dot.css`. A small round mark whose color names a state, alone or leading a
badge. One markup source: `App\Web\Presenters\StateDot::html()` with a `StateDotTone`, which
`Badge::html(dot: true)` calls for the live dot.

- The dot is 7px. The default is live, `--green` with a soft halo, for something enabled,
  running, or up to date: a connection, a schedule, a library watched for changes, an API
  token, an app that is up to date, a backup schedule, and a title tag app syncing on its own.
- `state-dot--accent` marks news or a change from the saved or default value: the sidebar's
  update, the task picker's changed options, and an Edit subtitles step's changed options.
  `--accent-highlight` marks a place that holds the reader's own unsaved edits, such as an Edit
  Tracks file heading while one of its tracks is changed. `--info` waits on a person, `--muted` is off, `--warning` failed, or cannot be reached, and
  `--data` takes `--state-dot-color`, which a feature sets on an ancestor when the color is
  data, such as a dashboard row's run state. Only live has the halo.
- With a label the dot is an image that names its state through `title` and `aria-label`.
  Without one it is decoration beside a word that already does.

```php
<?= Badge::html('Enabled', BadgeTone::Accent, dot: true) ?>
<?= StateDot::html(StateDotTone::forTagSync($state), $stateName) ?>
<?= StateDot::html(StateDotTone::Warning, 'A path of this library cannot be opened right now', ['hidden' => true], 'settings-master-dot') ?>
```

### Provider credit

Stylesheet `provider-credit.css`. The credit a metadata provider's terms ask for where its data
shows: a muted noun phrase, then the provider's name or mark, linked to its site when its terms
ask for a link. A provider's images carry no credit of their own. One markup source:
`App\Web\Presenters\ProviderCredit::html()`, given what came from the provider, the name its
connection type declares as `attributionName` or else its label, and the mark it declares as
`attributionLogo`. `ProviderCredit::link()` writes a source's name linked to its page, which the
detail band's Metadata line uses for each source it names.

- The mark is the provider's square logo from `web/assets/img/logos`, 16px square, drawn by
  `Logo::html()` in the file for the theme. A provider with no mark is named in text.
- A link under the pointer or the keyboard takes the text color and an underline, never the
  accent, which disappears into a band over artwork. A ground whose text is not `--text` names its
  own in `--provider-credit-link-hover`, as the detail band does with `--header-text`.

```php
<?= ProviderCredit::html('Candidates', ConnectionTypeCatalog::attributionName($type) ?? '', ConnectionTypeCatalog::attributionLogo($type) ?? '', '', $url) ?>
```

The detail band's Metadata line, "Metadata from Radarr, TMDB, and Plex", sits at the band's
bottom right beside the tabs, at the caption size, and `App\Web\Presenters\MetadataSourcesLine`
draws it. It is secondary text that a person reads last, so it takes `--header-text-muted` and
casts no shadow, because the band's shade holds it well enough to read. Each name is a part that never wraps inside, the
first holding "Metadata from", so the line breaks only between names and every line ends at the
right edge. Beside the tabs it takes two lines at most, centered in the tab row, so it never
pushes the tabs, the IDs, or the path. Where it would take more, `app/media-panel-sheet` hides it
on the band and the sheet shows it under the tabs as one line, which a shut sheet sheds with the
band's other details. The word Metadata and each name carry the app's tooltip, with no underline
until a link is under the pointer.

### Chip

Stylesheet `chip.css`. A token a person clicks to filter a list or to toggle a choice: the task
dashboard's status filter, the task monitor's outcome filter, the staged files task filter, the
Bulk Rename token builder's categories, field groups, wraps, and truncations, Edit Tracks'
selector strip, and Edit Subtitles' kind filters. A label that only reports something is a
badge.

- The box is a 28px pill (`--ctl-height-sm`, so it lines up with the small controls beside it) with an `--edge` edge on `--bg-elevated` at `--text-caption`, a `<button>` or a `<label>`
  for the `.chip__input` radio right before it. Hover draws the accent edge, and a pressed
  chip takes the accent fill through `is-active`, `aria-pressed="true"`, or that radio being
  checked.
- `.chip__count` is the bold number after the label, and a leading `<i>` is the muted icon.
  A chip that keys a color, such as one of the task dashboard's status filters or a diff's
  kind filters, leads with the `--data` [state dot](#state-dot), whose color the feature sets
  in `--state-dot-color`, so the filter shows a status as the rows under it do. Every chip of
  that strip, All and Unchanged too, is `chip--wash`: pressed, it takes the `--bg-selected`
  wash of a selected row, menu item, or choice card, and `--bg-selected-hover` under the
  pointer, with the `--ctl-pressed-text` of a button that is on, rather than the accent fill,
  because no status color stands out on the fill. `tools/css-tone-contrast.mjs` holds that
  text at 4.5 to 1 on both washes over every background level. The dot has no ring in any state, because a dot in a
  ring on a pressed chip reads as a radio button. The task
  monitor leads each chip with its outcome's legend square instead.
- `chip--muted` dims a choice that would come to nothing, such as a token category whose every
  token comes out blank for the chosen files. It stays clickable, and a pressed one keeps its
  border and gives up the fill, as a kind filter of Edit Subtitles that covers nothing does.
- A disabled chip, pressed or not, takes the `--ctl-disabled-bg` wash and
  `--ctl-disabled-text` with `cursor: not-allowed`, as a kind with no rows does in Edit
  Subtitles. A dot it leads with keeps its color.
- `chip--sm` is the 24px pill (`--ctl-height-xs`) with 8px sides, for a strip that packs many
  chips into a few lines, as Edit Tracks' selector does.
- A row of chips shows each item's name and nothing under it, so every chip is one line and the
  rows of chips stand evenly apart, however much the item carries. A list that becomes a row of
  chips when its frame is narrow, as the library list of Settings → Libraries does below 1180
  pixels, hides each item's caption there, selected or not and All Libraries included, and only
  the list form shows the caption, such as the paths, the files, and the size of a library.
- Each filter row keeps its own markup in its partial, because the guards read its
  `data-action` and `hx-*` attributes in view source.

```php
<button type="button" class="chip" aria-pressed="true" data-action="staged.filter-task" data-task="">
    All <b class="chip__count">12</b>
</button>
```

### Language field

Stylesheet `language-field.css`, script `app/language-field`. A language code typed or picked,
with the language's name beside it: an Edit Tracks row and an Edit subtitles Label row.

- The box is `.lang-field`, as tall as a small control, holding the
  `control control--sm control--bare control--fit lang-field-input`, the `.lang-field-name`,
  and the `.lang-field-pick` caret. The box owns the border, so focus and the modified mark
  run unbroken across the seam, and a changed language takes the mark through `is-modified`.
- The caret opens one shared picker, a `menu` holding a filter and the buttons of the
  dialog's `<template data-lang-options>`. The names come from the dialog's
  `<script type="application/json" data-lang-names>`. A pick writes the input and fires
  `input` and `change` on it.

```php
<span class="lang-field">
    <input type="text" class="control control--sm control--bare control--fit lang-field-input" value="en" placeholder="None" aria-label="Language">
    <span class="lang-field-name" aria-hidden="true">English</span>
    <button type="button" class="lang-field-pick" tabindex="-1" aria-label="Pick language"><i class="fa-solid fa-caret-down" aria-hidden="true"></i></button>
</span>
```

### File name

`App\Web\Presenters\FileNameText::html()` draws a file name that wraps where it reads: after a dash
or an underscore and before a dot, with its extension whole. Its place sets
`overflow-wrap: anywhere`, so a word breaks only where nothing else fits, and never
`word-break: break-all`.

### Track flag

Stylesheet `track-flag.css`. One of a track's flags as a toggle that shows its glyph alone:
forced, default, SDH, commentary, AD, original, and enabled, in that order. One markup source:
`App\Web\Presenters\TrackFlag::toggle()`, which holds each flag's glyph and name.

- The box is a `label.track-flag` as tall as a small control, around a checkbox stretched
  across it with no appearance, which draws the focus ring. The label carries `is-on` while
  the box is checked. An idle flag is `--text-disabled`, and one that is on is the
  `--accent-icon` glyph with no fill, so the box stays free for the modified mark, which a
  changed flag takes through `is-modified`. Forced carries `track-flag--forced` and lights in
  `--accent2-icon`, the gold its badge takes, so it reads apart from Default. The Flags columns
  of Edit Subtitles and New Subtitles light every flag that is on in `--accent-icon`, except
  Forced, which `sm-flag--forced` lights in the gold, and draw a flag that is off in a gray
  fainter than `--text-disabled`, so the flags that are on stand out in a long list. A selected
  row takes the deeper `--accent-icon-selected` and `--accent2-icon-selected`. The Forced and
  Default icons of Edit Tracks' selector take the gold and the teal too. `is-unknown` marks a flag the file's metadata
  does not report, with a dashed edge and a question mark.
- `.track-flag-group` lays a row's flags out on one line.
- `--track-flag-size` is the box's side, which a list short of room sets on the group.

```php
<span class="track-flag-group">
    <?= TrackFlag::toggle(TrackFlag::Forced, true, ['data-field' => 'forced'], extra: 'is-modified') ?>
</span>
```

### Segmented control

Stylesheet `segmented-control.css`. One choice of a few names drawn as one field: the media
page's view, Bulk Rename's mode and token scope, Run task's Live and Dry Run and its folder
scope, the title tag pages' and dialogs' switches, a growth chart's switches, Edit subtitles'
step controls, the Desktop page's title bar, a library's media server mode and its Default View,
and the task dashboard's History range.

- The frame is as tall as a button, so it lines up with a button beside it. It draws its border
  on a layer above its items, and each item is at least the control height and stretches to the
  frame's, so the chosen item fills the frame from border to border at 125% and 150%, where a
  border of the frame's own would leave a hair of the frame's background showing, and in a frame
  a row makes taller. No stylesheet gives an item a fixed height, which
  `css-segmented-control-fill.test.js` checks. Each choice is a
  `.segmented-control__item`, a button that reads as chosen through `is-active`,
  `aria-pressed="true"`, or `aria-selected="true"`, or a label for the
  `.segmented-control__input` radio right before it, chosen while the radio is checked. A chosen item takes the accent fill. Items never
  wrap, and an icon sits 6px before the label.
- `segmented-control--fill` stretches across its row, its items sharing the width, as a title
  tag app's sync mode does across its card and the Safety section's Library Access, Tasks
  Outside Libraries, and Finished Output do on Settings, General.
- A control without `--fill` ends at its last choice, because the frame sets
  `width: fit-content`. A flex column or a grid stretches a child to its own width only while
  the child's width is auto, so no parent runs the frame on as an empty bar, and a parent needs
  no rule of its own to hold the control at the start. A width or a grow factor set on a plain
  control, by its own class or by `.parent > .segmented-control`, brings the bar back, so a
  width goes on the `--fill` control only. `SegmentedControlsHugTheirChoicesTest` checks both.
- The default is 34px for a page toolbar, a dialog footer, or a settings row.
  `segmented-control--sm` is 28px for a dense row or a dialog's inner controls: the token
  builder's Scope, a title tag link's direction, and Edit subtitles' step controls.
- The frame's corner is the button's, `--radius-lg`, at both sizes, as `.btn` and `.btn--sm`
  have, so a segmented control beside a button reads as the same kind of control.
- `segmented-control__item--warning` takes the warning fill when chosen, for a choice that
  runs without changing anything, such as Dry Run beside a launch button.
- `segmented-control__count` after an item's name sets its count apart in a smaller box of its
  own, a little away from the name: an off-white figure, `--ctl-count-text`, on the gray
  `--ctl-count-bg`, or on a chosen item a tint of its text. A name that ends in a number, such
  as Season 1, then does not run into the count, as the comparison's volumes and a folder's
  kind filter show. An item keeps 1px under its label, and the count 1px over its figure, so
  both baselines land on whole pixels and the two read as one line.
- A feature can fold an item away with `hidden`, as the media panel folds the volumes that do
  not fit its row.
- Each control keeps its markup in its view, because the guards read each item's
  `data-action` and `hx-*` attributes there. A feature sets the frame's placement and an
  item's flex share only.

```php
<div class="segmented-control segmented-control--sm" role="group" aria-label="Direction">
    <button type="button" class="segmented-control__item" aria-pressed="true">Pull</button>
    <button type="button" class="segmented-control__item" aria-pressed="false">Both ways</button>
</div>
<div class="segmented-control" role="radiogroup" aria-label="Title bar">
    <input type="radio" class="segmented-control__input" id="open-app" name="open" value="app" checked><label class="segmented-control__item" for="open-app">App</label>
    <input type="radio" class="segmented-control__input" id="open-system" name="open" value="system"><label class="segmented-control__item" for="open-system">System</label>
</div>
```

### Tabs

Stylesheet `tabs.css`. A strip of names, each showing its own panel under the strip: Bulk
Rename's rule families, the icon picker's sources, the style builder's pill colors, the folder
history's chart and events, and the two
kinds of options in Run Task and the preset editor. A row
of names that filters one list is a `chip` row, and a choice of a few is a segmented control.

- The strip is `.tabs` on a hairline. Each name is a `.tabs__tab` at `--text-caption` and 600
  in `--text`, which turns `--text-emphasis` under the pointer, and the chosen one, through
  `is-active` or `aria-selected="true"`, takes `--text-emphasis` over a 2px accent line.
  `.tabs__dot` marks a tab whose panel holds a setting.
- One size. The `role="tablist"` sits on the strip or on a group inside it, as in Bulk Rename,
  where the strip also holds the Include Extension toggle. A feature sets a tab's flex share,
  as the style builder does to split the width.
- `tabs--framed` is a strip inside a frame whose border it meets, as Run Task's options have.
  Its names start inside the frame while the hairline runs edge to edge, and they stand on it
  beside a taller control, such as the Live and Dry Run switch.
- `tabs--scroll` keeps the strip on one line and scrolls it sideways when its tabs do not fit, as
  the area and view tabs of Metadata Matches do below 960 pixels, so a long name never leaves one
  tab alone on a second line. It draws its hairline inside the strip, because a strip that scrolls
  clips what hangs below its edge.
- A `.tabs__summary` after a tab's name says what its panel holds. `tabs__summary--changed`
  counts what a person changed there in the accent color, as "2 changed".
- `tabs--header` runs the strip along the bottom edge of a header's artwork, as the media
  panel's detail band does. It draws no hairline, and each tab is a rounded top on the opaque
  `--header-tab-bg` in `--header-tab-text`, so the strip reads as one part of the header
  rather than as a line of the picture, and the pointer lifts a tab toward the header text.
  The chosen tab takes `--tabs-ground`, the ground of the panel it opens, which the feature
  sets, so the tab reads as that panel's top edge, and a 2px `--accent2` line along its top
  marks it as the one shown. Below 960px the strip slides sideways under `--tabs-end`, the room a
  feature keeps at its end. A `.tabs__count` after a tab's name says how many items its panel lists, and a
  `.tabs__summary` may follow it.

```html
<div class="tabs" role="tablist" aria-label="Rename rule families">
    <button type="button" class="tabs__tab is-active" role="tab" aria-selected="true">Replace<span class="tabs__dot" hidden></span></button>
    <button type="button" class="tabs__tab" role="tab" aria-selected="false">Add<span class="tabs__dot" hidden></span></button>
</div>
```

### Progress

Stylesheet `progress.css`. A track filled to a share: a run's progress on the task dashboard,
the task monitor, the stage monitor, the sidebar card, the task chip and its popup, the upload
panel, and the migration gate, and a meter's use on the Status page's storage table, the
staged files sizes, and the memory panel. One markup source: `App\Web\Presenters\Progress` in
a view and `progressHtml()` and `setProgress()` in `app/progress` in a script.

- The track is a pill in a tint of the text color, so it shows on a card, a page, and a
  popover alike. It holds one `.progress__fill`, or several `.progress__segment`s that split
  it into the parts of a whole.
- The default is 6px, for a bar that is the point of its section: the dashboard card, the
  task monitor, the stage monitor, the upload panel, the memory panel, and the gate.
  `progress--sm` is 4px for a row, a card, or a chip: the dashboard's rows and outcome
  breakdowns, the sidebar card, the task chip and its popup, the storage table, and the staged
  files sizes.
- A fill or segment is accent unless `--progress-color` gives a color that is data. The
  dashboard sets the run's state color, an outcome segment its outcome's color, and the memory
  stack each slice's swatch. `progress--warning` and `progress--danger` color a meter near its
  limit.
- `progress--busy` sweeps the track for a run that has not started, and a stated preference
  for less motion stops the sweep.

```php
<?= Progress::html((float) $percent, busy: $isQueued) ?>
<?= Progress::html((float) $share, small: true, tone: ProgressTone::Warning) ?>
<?= Progress::segments([['class' => 'td-breakdown-ok', 'percent' => 70.0], ['class' => 'td-breakdown-fail', 'percent' => 30.0]], small: true) ?>
```

```js
chip.insertAdjacentHTML("beforeend", progressHtml(pct, {small: true}));
setProgress(chip.querySelector(".progress"), pct);
```

### Data table

Stylesheet `data-table.css`. A table of like-for-like records or measurements: every table on
a settings page, the tag sync preview, the library statistics breakdown, a tag's titles,
History's folder chart and a file's tasks, Edit Subtitles' step tables, the subtitle preview's
cues, the import and restore reports, the memory panel's processes, and the reference
disclosures. The media table is its own component, because its canvas grid draws the rows,
and a chip tooltip's tables are a grid in a hover panel.

- The head is a 34px strip in uppercase micro type at 700 in the muted color on the surface
  tint, over an `--edge` rule. A row is 44px on subtle rules at `--text-label`, which fits two lines. A `th` in the
  body labels its row in `--text-muted`, as the key of a fact, and a table with no head starts
  without a rule.
- `data-table--sm` is 30px rows padded 4 by 8, for a dialog, a panel, and a popover whose cells
  hold one line each. A table whose cells can wrap, such as Compare Episodes with its two episode
  titles, keeps the default 44px rows, because a wrapped row then stands as tall as the others.
  `data-table--inset` pads the first and last cell by the card gutter, for a table that fills
  a flush card, which is every settings table. `data-table--flush` pads them by nothing and
  drops the strip, for a table inside a padded box such as a report or the memory panel.
- `data-table--pan` is a comparison of more columns than a narrow view holds. Below 960px its
  rows are one line of 26px at `--text-caption`, and it scrolls sideways under its first column.
  A column whose cells are all empty carries `data-table__empty` and is left out there, and a
  `data-table__wrap` column wraps before the table scrolls. `data-table__name` is a name that
  takes what the other columns leave, and `MiddleCut::html()` draws it so its middle gives way
  and its ending stays.
- `data-table--lg` is the settings list, and every table that lists things on a settings page
  is one. A row that holds one line is shorter than a row that holds two. A list whose rows hold
  two lines, such as a name over a note on Connections, has rows of `--list-row-height`, 76px,
  which also fit a service mark, a button, a pill, a switch, or a checkbox. A list whose rows hold
  one line, such as the paths on Libraries, adds `data-table--one-line` and has rows of
  `--list-row-height-one-line`, 60px, shorter than a row of two lines but with room around its
  line, with `--list-row-padding-one-line`, 4px, above and below. A cell of more lines
  grows its row and keeps the padding. Group rows and the total are 48px. A page never sets the
  height or the vertical padding of a row, a cell, or what a cell holds. A list drawn as a grid
  takes the tokens as its `min-height` and its padding: Metadata Priority, the Status page's
  health rows, and Default Apps and Your Apps on Settings, Desktop the two-line ones, and the
  sources of an open Field Order row the one-line ones. The Status page's health rows take
  twice `--list-row-padding` above and below, because a reminder or an alert is a sentence or two
  that a person reads in full. A grid list is inset by the card gutter as a table is. `SettingsListRowHeightTest` names the one-line lists and refuses
  `data-table__line` in them, and reads the stylesheets and scripts of the grid lists too.
- A cell of a settings list is laid out for two lines: a name over a note, or a value over its
  date. A third fact takes a column of its own, as Triggers' Source does, and why an item
  cannot run is one clipped line whose `title` holds all of it. A state that lasts until a
  person acts may add its own line, such as a connection whose server cannot be confirmed or a
  schedule that will not run, and an error a person has to read in full wraps. Three lines fit
  the height.
- These keep another height. `SettingsListRowHeightTest` names each view with its reason, and
  fails on a settings table that is neither listed there nor a `data-table--lg`.

| Table | Height | Why |
|---|---|---|
| A list, log, or preview in a dialog: a trigger's Activity, a target's deliveries, a path's title folder exceptions, a tag's titles, the tag sync preview, the accounts and the preview of the Watch History dialogs, and the series and the episodes of the Set Episode Order in Media Servers dialogs | 44px or `--sm` | The dialog shows few rows at a time |
| The import and restore reports, and the preset import's facts | 44px or `--sm` | A dialog that is read once |
| A reference folded under a setting | `--sm` | It explains one setting |
| A help page's table, `--prose` | The height of its words | It is text to read |
| Settings, Events and Settings, Logs | `--log`, 40px | Both are long logs |
| The matcher calibration page | `--sm` | Measurements for a developer |

- `data-table--log` is a long log, read down more than across. Its rows are one line at 40px with
  no padding above and below it, and its group strip is 32px. An open Events row is a `__detail`,
  as tall as its content.
- `--prose` is a table in running text: `--text-base`, rows as tall as their words with 14px above
  and below, and cells that read from the top.
- `--grouped` goes on every table with group rows. Its head is on the card rather than the tint, so
  the head, a group strip, and the rows under it alternate. The change of color stands in for a rule
  above a strip, and one rule closes it below. `SettingsListRowHeightTest` holds each view to it.
- `--sticky` keeps the head on top of the box that scrolls the rows. `--fixed` takes the
  column widths from the head row and lets a cell wrap, so one long value cannot widen the
  table. `--pin-actions` keeps the `__actions` column at the right edge of a box that scrolls a
  wide table sideways, over the cells that pass under it, so its buttons stay in reach, as
  Compare Providers' tables do. `--top` reads rows whose cells wrap from the top. `--hover` lights a row under the
  pointer, and `--select` makes a row a click target, with `is-selected` and `is-warning` rows.
  A selected row takes `--bg-selected` and a 4px gold bar on its first cell.
- The cells are `__fit`, which shrinks to its content, `__num`, a right-aligned tabular
  number, `__fill`, which takes what is left and clips, `__icon`, one centered glyph, `__mono`
  in the code font, `__muted` in `--text-muted`, `__none`, the muted dash of a missing
  value, and `__actions`, the right-aligned row buttons. `__group` is a group row, `__total` a
  closing row, and `__detail` the open state of the row above it, as tall as its content.
  `__detail--inline` reads as part of that row: it keeps the row's background, drops the rule
  between them, and leaves its first cell empty, so a rule's preview starts under its tags.
  `__control` is a cell whose control still works when its row `is-disabled`, such as a rule's
  Run Now, so it keeps its full strength while the row's other cells dim. A name
  in a cell is a [code token](#code-token). `data-table-caption` sits under or in place of a
  table, and `data-table-foot` holds the count and the pager under it.
- A table shares its spare width among its columns, so it looks relaxed, and is never squished at
  one end. Only a table with too few columns, two or three, stays at its columns' natural widths
  instead of spreading them a mile apart to fill the area. A table of four or more columns with a
  `__fill` column adds `data-table--share`: in a window of the Full tier, 1200px and wider, each
  `__fit` and `__num` column takes its content's width and a share of what is spare, and the fill
  column takes half of the table, or 60% when it is a `__mono` path or address, so no single
  column takes every spare pixel while the others crowd at the far edge. The share is a part of the
  table rather than of what the rows hold, so no column jumps when the rows change. A table's own
  stylesheet sets another share with `--data-table-fill-share`, as Trash gives its file column the
  share of a path. A checkbox, an icon, and the actions column stay as narrow as what they hold,
  and in a narrower window the fill column takes what the others leave, because there is no width
  to spare. `TablesShareTheirSpareWidthTest` holds every view that draws a fill column to the
  modifier, or names it with its reason: a table of three columns, a list in a dialog too narrow
  to have width to spare, a table whose columns take set widths, such as the paths on the Libraries
  page, and a comparison that scrolls sideways.
- A sortable head is a `data-table__sort` button that keeps the head's type and lights on
  hover. Its arrow shows only once the rows leave their default order, which `is-sorted`
  marks, and the cell's `aria-sort` says the order either way. One markup source:
  `App\Web\Presenters\DataTable::sortHead()` in a view, and `setSortState()` in
  `app/data-table` for a table a script sorts, whose default column carries
  `data-sort-default`.
- `__center` centers a column of short marks under its heading, as Connections' Update and
  Rank and the Libraries page's Servers do. `__wrap` lets a fill or actions cell wrap a value told apart by its whole text,
  such as a path or a verdict. `__line` is one value of several stacked in a cell,
  each on its own clipped line. A row whose item is switched off carries `is-disabled` and
  dims its content cells, its actions cell left at full strength.
- `--stack`, in a `.data-table-stack` box, is the one layout for a table whose columns do not fit.
  Where the box is under 720px wide each row is a block: the `__main` cell that names it, beside its
  `__select` checkbox and its `__actions` or `__end` cell, then a line of the other cells, each led by
  its `data-label`. `--stack-select` keeps the `__select` checkboxes in a column of their own. A `__whole` cell, such as an error, takes a line of its own and wraps. A cell with
  no value carries `__blank` and leaves. The head leaves too, but for the cells marked `__stack-head`,
  which are its sort buttons and the controls it holds. The box is measured, so a dialog and a pane
  stack by their own width. A row's warning tint fills its block, and a row a filter hides stays hidden.
- `data-table-stack--wide` stacks a table that fills a page below 960px
  rather than at the window's floor. `--lines`, in the same box, is a list that keeps its columns
  where each cell holds several lines: rows as tall as their lines, read from the top, and the
  checkbox in a column of its own on the line of the name. `MiddleCut::html()` draws a name that is
  cut in the middle, as `__cut`.
- A table whose rows can be edited together, as the paths on the Libraries page can, draws its
  `__select` cells with the `hidden` attribute, so the first visible cell keeps the gutter. A Select
  Multiple toggle with `aria-pressed` shows them, and turning it off clears the selection. A group
  row has a checkbox for the rows of its group, and the head has one for every row shown. Each of
  them shows the mixed state when only some of its rows are selected. A selection raises the bulk
  bar with the count, Clear, and the primary Edit, which opens the one-row dialog for every
  selected row, with the fields that belong to one row alone hidden. A field the selected rows
  share shows its value. A field they do not share shows Differs by Path, or the name of the row's
  kind of item, and a line under it says how many of the rows have the value. The field keeps each
  row's own value until the person changes it, and choosing Differs by Path again takes the change
  back. Save changes only the fields the person changed and says how many rows it saved.
- A feature places its columns with widths and hides a column at a width, as the settings
  shell's `settings-col-wide`, `-standard`, and `-depth` do. Alignment and wrapping come from
  the cell classes above, so a number column looks the same in every table.

```html
<div class="card card--flush">
    <table class="data-table data-table--log data-table--inset data-table--grouped">
        <thead><tr><th>Name</th><th class="data-table__num">Size</th><th class="data-table__actions"></th></tr></thead>
        <tbody>
            <tr class="data-table__group"><th scope="colgroup" colspan="3">Application</th></tr>
            <tr><td class="data-table__fill data-table__mono">app.log</td><td class="data-table__num">952 KB</td><td class="data-table__actions">…</td></tr>
        </tbody>
    </table>
</div>
```

```php
<?= DataTable::sortHead('Trashed', 'desc', $sortChanged, 'data-table__num', ['data-trash-sort' => 'trashed']) ?>
```

### List toolbar

Stylesheet `list-toolbar.css`. The strip of filters, searches, and actions over a list: the
Events, Log Files, and Trash tables, the staged files page, the task dashboard's history, the
task monitor, and the task log.

- A row of controls 8px apart over a rule, which wraps only once its controls are at their
  narrowest. No page stacks or widens the controls of its own toolbar. On a page it is padded 12px below its
  last control. `list-toolbar--inset` pads it inside a flush card at the card gutter, or at
  `--list-toolbar-inset` where the container's content keeps another gutter, as the task
  monitor's 16px and the task log's 20px do. In the Narrow tier `list-toolbar--dense` lets the
  end group's controls share the lines of the others, as the task monitor's switches and search do.
  `list-toolbar--top` lines the controls up at their tops for a row whose controls carry a line
  under them, as the Compare dropdowns of Metadata Matches do with their notes.
- A choice in the row is a `combobox--sm` of 170px that gives up width to 120px, and a search is
  `search-field--sm`, 242px down to 150px.
  `list-toolbar__end` pushes a group, usually the search, to the end of the row, and its
  controls keep their size.
- `list-toolbar--pinned` keeps the row under the top bar while its page scrolls a long list,
  on the page's own `--bg-main` and over the list that passes under it, as Metadata Matches,
  New Subtitles, and Staged Files do. On the Events, Logs, and Trash pages of Settings the row
  sits in a `card--flush card--clip` card and sticks under the bar that holds Save, at
  `--list-toolbar-pinned-top`, which Settings sets to `--settings-header-clearance`, and the
  list's `data-table--sticky` headings stick under the row, at the `--sticky-top` the card takes
  from the row's height, which the rail script measures. A list with no column headings, such as
  Trash's stacked blocks in a narrow window, keeps only the row pinned. A page whose list
  scrolls in a box of its own, such as the task dashboard's history, and a dialog leave the row
  unpinned. `PinnedListToolbarTest` lists the views that pin it. The Title Tags page's selection
  bar, `.ttag-bulk`, sticks at the same `--list-toolbar-pinned-top` in a `card--clip` card, and
  stands before the table's wrapper, because the wrapper scrolls sideways and a sticky row inside
  it would stay still. In a window narrower than 960 pixels it takes the search row's place
  instead, unpinned.
- A control that the keyboard moves the focus to just under a pinned row comes out from under it.
  The browser scrolls a focused control into view only when it is outside the scroll area, so
  `app/pinned-focus` scrolls the page back until the control shows just under the lowest row that
  sticks over it. It finds the rows by their sticky position rather than their class, so a page
  that pins a row of its own needs nothing more, and it leaves a control in a dialog or a menu
  where it is, because those draw over the pinned rows.
- Controls in a dialog header, such as the log viewer's file, level, and search, are the
  header's own row rather than a list toolbar.

```html
<div class="list-toolbar list-toolbar--inset">
    <div data-combo='…'></div>
    <div class="list-toolbar__end">
        <div class="search-field search-field--sm">…</div>
    </div>
</div>
```

### Card

Stylesheet `card.css`. The bordered surface that holds a page's or a dialog's content: every
settings section, the Media Table's panel and table, the task dashboard's runs and history,
the staged files list, the title tag apps and browser, the task monitor's Run Info blocks,
a file's tasks in the History dialog, the tag sync preview, the sidebar's task
activity, and the sign-in and migration pages.

- The default is the settings section card: the `--bg-elevated` fill, a 1px
  `--border` edge, and 10px corners, padded 2px by 24px for rows that pad themselves.
  Every size has the same fill, edge, and corners.
- `card--flush` drops the padding and clips the corners, for a table, a list, or a two-pane
  browser edge to edge. A list's head row inside it takes the `--bg-surface` tint, as the
  [data table](#data-table)'s head does, so it reads as a strip. `card--clip` beside it clips
  with `overflow: clip`, because a card that hides its overflow is a box that scrolls and holds a
  pinned list toolbar inside it still.
- `card--sm` pads 12px by 14px, for a small card in a grid or a side column: the title tag
  apps, the Libraries list, and the task monitor's side panel.
  `card--xs` pads 6px, for the sidebar's task activity. `card--lg` pads 24px, for the lone
  card of the sign-in and migration pages, which `card--raised` lifts with a shadow.
- `card--accent` sets apart the one card a page leads with, as the Safety section heads
  Settings, General: a `--accent-bg-muted` wash over the fill, an `--accent-border-muted` edge,
  and a 3px `--accent` bar on its leading edge. It is a choice the reader makes rather than a
  status, so it takes no status tone.
- `card--danger` tints the edge of a destructive card. `card--stripe` draws a 3px leading
  stripe in `--card-stripe`, a color that is data, which the dashboard's runs and the
  sidebar's tasks set from the task's scope.
- `card__head` is a title strip and `card__body` its body inside a flush card, for a card
  with no section header above it, as in the Libraries detail.
- A card never holds another card. A message alone inside a card is a `callout`, and a
  box inside a card's row loses its frame.
- `library-detail`, `connection-row`, `managed-tools-list`, and `api-token-item` are hooks and
  rows, not cards. A figure with its name is a [stat tile](#stat-tile). Floating
  boxes are modals, popovers, menus, tooltips, and toasts.
- A list or a form set in a box inside a dialog is a card too: Bulk Rename's files and the
  Move dialog's folders in `card--flush`, and the Tags page's link form in `card--sm`.

```html
<section class="settings-section" id="appearance">
    <header class="settings-section-head">…</header>
    <div class="card">
        <div class="settings-row">…</div>
    </div>
</section>

<div class="card card--flush">
    <div class="card__head"><strong>Danger zone</strong></div>
    <div class="card__body">…</div>
</div>
```

### Breakdown

Stylesheet `breakdown.css`. Every value of one field with its count and share, under a line
of totals, in a scroller that bleeds through the modal body's padding. The library
statistics' Show All dialog and the Tags page's title list render it. The table is a
[data table](#data-table) at `--sm --sticky`, and the statistics' count and share columns
take their widths from `breakdown-num` and `breakdown-pct` under `--fixed`.

```html
<div class="breakdown-body">
    <div class="breakdown-meta"><span>Studio</span><span>412 values</span></div>
    <div class="breakdown-scroll">
        <table class="data-table data-table--sm data-table--sticky data-table--fixed">
            <thead><tr><th>Value</th><th class="data-table__num breakdown-num">Count</th><th class="data-table__num breakdown-pct">Percent</th></tr></thead>
            <tbody><tr><td class="data-table__fill">HBO</td><td class="data-table__num data-table__mono">96</td><td class="data-table__num data-table__mono">8%</td></tr></tbody>
        </table>
    </div>
</div>
```

### Media panel

Stylesheet `media-panel.css`. The band above the media table, which shows one view at a time:
`media-panel-view--idle` for the library band, `media-panel-view--details` for a loaded title
or file, and `media-panel-view--selection` for the selection band. `app/panel-layout` writes the
view onto the frame as `data-view`. The frame's height is the band's, Full at 122px at every
width or Slim at 44px as the panel shell's `data-band` says, the same for all three views, so the table stays
where it is when the selection changes, and the slim library band is one line with the
library's name, its figures, its recent count, the band options button, and Explore Library, and
leaves out the recent count below the Narrow breakpoint. The
band options button opens the shell's one band options menu, which shows only Band and Sheet from
the library band. The 220px sheet adds to it
while the shell's `data-sheet` is `open`: the tabs' panes under the detail and selection bands
and the drawer under the library band, which a slim band keeps as its only sheet. The
sheet is one part with one height and one Pin Open pin, `ui.media_panel_sheet_keep_open`, so the
table moves only when the user opens or closes it, by one amount whichever band and tab it opens
at. `app/media-panel-sheet` holds whether it is open and announces each change as
`media-panel:sheet`. A row click closes it unless the pin is on, and with the pin it stays open
across every band, the library's drawer taking it from a band's tabs and the tabs taking it
back. The pin lasts across page loads too: each browser keeps whether the sheet is open, its last tab
and the drawer's last section in local storage, and with the pin on a page load reopens it as it
was left, the shell's `data-sheet-instant` holding the frame's animation so the table starts
where it stays. Without the pin, or without storage, a page starts closed.

The parts have one name each, in the code, the documents, and the interface alike. The **media
panel**, which the maintainer also calls the header panel, is the whole of it over the table. The **band** is its upper part, with the artwork:
the detail band of a title or file, the selection band, and the library band at rest. The
**sheet** is its lower part, under whichever band shows. A band's **tabs** open the sheet at
their **panes**, as the Tags tab opens the Tags pane, and under the library band the sheet holds
the **drawer**, which Explore Library opens at its **sections**. "The lower part", "the bottom
panel", and "the File section" are not names for any of these.

The frame is a `card`, and it is `box-sizing: content-box`, so its border sits outside the
band's and the sheet's heights and nothing along their bottom edges overhangs it. Escape
closes none of the panel: not the sheet, the drawer, or the detail itself, so a press meant for
a menu or a field never takes the panel away. A row click keeps the old band on screen until
the new one is ready, its poster and backdrop decoded for up to 250 ms, and the
`is-loading` veil fades in only after 300 ms, so a quick load swaps without a flash.

- `media-panel-poster` frames a poster in 2:3 on the deep fill, with 6px corners, and the
  view sets its width. `--square` frames an album cover, and `--empty` stands in for a title
  with no artwork with a glyph on the elevated fill. `Icon::ofNoPoster()` is that glyph, a disc
  for an album and the title icon for any other. The library band's shelf, its peek, the detail
  band, and the pairs of Metadata Matches each draw one. A frame that stays 2:3 for an album, as a
  pair's does, says so with `data-album`.
- `media-panel-options` is the band options menu, a `menu menu--end` in the panel shell, so a
  row click that replaces the band leaves it alone. Each row is a check or a radio in a 14px
  slot, and `--sub` indents a row under the one it belongs to. Every row is a database setting
  that `app/media-panel-sheet` saves and mirrors onto the shell's data attribute of the same
  name.
- `media-panel-options--columns` is the Columns menu, the same kind of menu, which the Columns
  button at the end of a comparison's row opens. It hangs under the button, its right edge on
  the button's, pinned by `app/popover-anchor` so it follows the pane's scroll, and it closes
  when the sheet changes tab. There is one per family, the episodes', the selection's, and a
  folder's Files', each over its own catalog. Its checks choose the
  columns, a setting of their own apart from the table's column preset, and a change fetches
  every loaded table again. Every chosen column shows, empty when no file of the
  comparison has a value for it, so a checked column always appears.

The detail view itself is `media-detail-panel.css`, the `media-detail` feature:

- `media-detail__band` is the band: the poster spanning its height, three lines beside it held
  together at the top, the title alone, its facts and then the location, the links, and the two
  tools on the right, and a `tabs--header` strip along its bottom edge. The facts are
  `badge--overlay`s on the faint `--header-badge-bg`. The episode code, `media-detail__code`,
  and the library are marked by a `--header-mark-border` edge with no fill, in the band's font
  with even digits, and the code takes no copy button, since a double click selects it. A title
  with alternate titles ends its line in `media-detail__aka`, a `chip-tooltip-host` that lists
  them on hover and pins them on a click or Enter. The title's copy slot is
  `media-detail__title-slot`, whose hover area runs from the title to that icon, or to the
  artist's name of an album, or across the room its hidden button keeps at the end of the line,
  so the pointer on the empty space where the button appears shows it. The artwork sits in `media-detail__clip`, drawn at the band plus
  the sheet's height, so opening the sheet uncovers more of the same picture.
- `media-detail__backdrop` draws the artwork, and `App\Web\Presenters\TitleBackdrop` orders the
  images it tries. An episode's still comes first, then the wide artwork the setting prefers and
  the other wide kind, then the poster, marked `data-backdrop="poster"` under a light blur that
  smooths the stretched poster's pixels and leaves the picture recognizable. The bundled placeholder comes last, marked `data-backdrop="placeholder"` and
  drawn sharp, and the None setting draws it alone for every title but an album. A hidden probe
  image walks the list, and each image that fails to load hands the backdrop to the next. The
  library band's backdrop and the shelf's peek card use the same probe and the same list.

#### Title header placeholder

The placeholder is `web/assets/img/title-header-placeholder.jpg`, a soft teal picture of 4000 by
800 pixels, 5:1, in a baseline JPEG of 96 KB. Every header band of the media panel that has no
picture of its own draws it: the detail band of a title or a file with no artwork, the library
band when no title of the library has artwork, the selection band, which has no title, and the
shelf's peek card. Every list `TitleBackdrop` builds ends on it, so a band whose every image
fails to load ends on the placeholder rather than the bare shade, and the None setting draws it
alone for every title but an album. The art header of a dialog about one title,
`partials/modal-art-header.php`, ends on it too when every picture of the title fails to load,
while a title with no artwork at all keeps the plain dialog header. `TitleBackdrop::PLACEHOLDER`
is the one place its path is written, and `TitleBackdrop::stamped()` adds the file's asset stamp,
so a replaced file keeps its name and reaches every browser.

The backdrop is the panel's width by 342 CSS pixels, the band plus the sheet, and it crops the
image to fill it, held at 30% from the top on the detail band and 35% on the library band. In a
1920 pixel window the panel is 1886 pixels wide, so the image is drawn at 47% of its size and
shows 91% of its height. In a 2560 pixel window the panel is 2526 pixels wide, so the image is
drawn at 63% of its size and shows two thirds of its height. On a 2x display those become 94% and
1.26 times its size, so the picture stays at or under the screen's own pixels on a 2x display up
to a window of about 2000 pixels, and a 4K screen at 1.5 times shows it at 95% in a full window.
The header's shade lies over the image's left half, so a dark image with low contrast keeps the
title readable.
- The connections and the ID chips sit on the translucent `--header-chip-bg`, which keeps the
  header text readable where the shade is lightest, and take an edge and the opaque
  `--header-chip-bg-hover` only under the pointer, which firms the chip over any picture where
  the control hover's faint wash would leave it all but gone. The peek's sources share it.
  A connection leads with a dot in its color that turns into the link-out glyph under the
  pointer. An ID chip names its site in text, `media-detail__id-site`, such as TVDB, since a
  logo is too small to read at the band's size. Only the name links; the number beside it,
  `media-detail__id-number`, is plain text, so a double click selects it to copy. The chip has
  no copy button, because one that appears under the pointer would push the link out from
  under it; the Links pane copies the IDs. A MusicBrainz chip is one link of the site's name
  and the entity it opens, such as Release, in place of an ID.
- Each part a band option hides carries `data-band-part`, and the shell's attribute hides it.
  The tools are the options button, the title commands, and then Back to the Library,
  outermost, where the selection band has Clear Selection, past a black `media-detail__tools-divider`
  in `--header-divider` that sets it apart from the tools, all
  `btn--overlay btn--sm btn--icon`, each on its own `--header-chip-bg` ground in a
  `media-detail__tool`, because a glyph's shadow alone fades over a pale picture. They stand
  apart rather than as one split control, since neither is the other's menu. The side's rows,
  the connections and tools over the ID chips, are `--space-2` apart, so they read as one group. The title commands button opens the title's menu, which
  `app/title-tag-panel` builds from the button's data attributes.
- `media-detail__sheet` is the sheet: one `media-detail__pane` at a time, on a ground that fades
  the artwork through `--sheet-veil` into the surface, with the Pin Open pin and Close in its
  corner. Below 960px the two hang over the sheet's top edge at the end of the tabs, as
  `media-panel-tools--hang`, and a pane starts at the band's edge, so it takes the panel's whole
  width.
  `app/media-panel-sheet` opens a pane from its tab, closes it on the open tab or the chevron,
  and keeps the last tab in session storage.
- The sheet is 220 pixels high, so a pane never gives one short note a whole row of its own when
  a row above it has room beside its buttons. The note goes into that room, right-aligned and only
  as wide as its words, as `media-detail__head-note` puts the Sources pane's "TVDB is this title's
  first source." with its Metadata Choices button to the left of Open in TVDB. A change to a pane is
  looked at for wasted room in screenshots of the pane with and without each note it can show, in
  dark and light.
- A pane whose body is costly to build holds a `data-pane-src` element, which the sheet fetches
  on the pane's first open: Cast, Tags, Order, and the comparison panes. Cast lists the whole
  cast and scrolls.
- Order is a series' tab alone: `media-detail__order`, which shows and changes nothing. Its
  `eo-block`s hold what the app's `.plexmatch` tells Plex and where the series stands in its
  episode orders, the season table of its card on Episode Matching drawn by the same partial
  with `$seasonInfo`, with no menu or button but the one that opens Metadata Matches.
- Overview, `media-detail__pane--pages`, is two `media-detail__page`s the pane snaps between:
  the episode or volume, the overview, and the ratings, then the title's details. Each is as tall
  as the pane, and the first leaves room at its foot for the details' heading,
  `media-detail__fold-head`, so the reader sees the second page is there and neither page rests
  with a row cut off at the pane's edge.
- A rating in Overview is a `stat-tile stat-tile--mark`: the site's [logo](#logo) at 20px on
  `media-detail__rating-ground`, a 28px square in the site's dark ground (`--plex-bg` and its
  siblings), beside the score, with the scale under the score, three to a row, so the nine a
  title can have fit the first page. The logo always shows its dark-theme file, because it
  stands on the same dark ground in either theme, so each logo looks the same in both. A scale whose logo the set does not hold, such as a media server
  with no logo key, shows the rating star in its place. The tiles take no heading, and
  `media-detail__block--ratings` keeps room for three tiles that name their scale in full.
- `media-detail__block--artist` is an album's artist beside its overview, from the artist's NFO
  file: the dates, the text cut as an overview is, and two lines of genres. The heading is
  Artist, and the band names them, so the block names them only where the album credits several.
  A part the file leaves out takes no room. `media-detail__columns--artist` keeps the two side by
  side, and below 1400px the ratings go over them, so they stay in sight, the artist takes a row
  under a track's or a disc's block, and the pane does not snap. A list with `data-fold-lines`
  folds past that many lines into a +N badge, `data-fold-more`, whose tooltip names the rest.
- `media-detail__artist-text` is each artist's whole text at the end of the title's details,
  under their name. `media-detail__summary--lines` and `--whole` keep a text's own line breaks.
- The title's details, `detail-source-grid`, are a row of narrow tables, each as wide as what it
  holds, and the fact tables are `chip-tooltip-table--hug`, so a value stands beside its label:
  About, Library, and the format and language counts. The row wraps on a narrow pane.
- A rating on the band is `media-detail__rating`: one `Icon::Rating` star, the score, and its
  source, as on the peek card, rather than a row of stars. The star is the gold `--accent2` on
  the band's shade, and `--accent2-icon` on a card or the sheet, which the light theme takes to
  the deepest gold that still reads as gold, so the star holds 3 to 1 on white.
- The location's short form names the library in its chip, then a chip for each folder between
  the library path's root and the title's folder, then the title's folder and those under it, a
  chevron between each: `Videos › Movies › Dune Part Two (2024)`.
- A `media-panel-poster__placeholder` glyph stands behind a poster until its image is there.
- A poster the artwork proxy cannot serve turns into the `--empty` frame through
  `detail-panel.poster-fallback`, on the band, the shelf, and the peek card alike.
- Links is `media-detail__link-lists`, up to three lists side by side: the media managers and
  servers, Sites with an ID of their own, and Lookups, the sites found by another site's ID,
  such as Trakt and MDBList, which say which ID found them and carry none to copy. A row leads
  with the site's [logo](#logo) at 20px, `media-detail__logo`.
- A comparison pane, Episodes or Tracklist, is marked `data-columns`, as a folder's Files is. Its
  `media-detail__comparison` holds a `media-detail__filters` row over a
  `data-table data-table--sm data-table--pan data-table--sticky`, which below 960px keeps each
  row on one line and scrolls sideways under its first column. The row has a `segmented-control` that
  fetches one volume when the files span several, each volume's count in a
  `segmented-control__count`, then the notes, and ends with the Columns button, as Tracks' row
  ends with Edit Tracks. The sheet's corner keeps only Keep Open and Close, so the table runs
  under the Columns button's old place. The row is always there and as tall as a row holding a
  control, so the table starts a gap under the tabs on the sheet's ground, and its sticky header
  pins over the row only once the pane scrolls. The row keeps to one line: the volume control,
  `media-detail__volumes`, takes the room left, and `app/strip-fold` hides the volumes that
  do not fit, from the last, behind a `+N` item at its end. The `+N` opens a
  `strip-fold-menu` of the folded volumes with their counts, and picking one fetches
  it as its own item would. The chosen volume is never folded, and the fold runs again as the
  row's width changes. The panel's own
  file is the `is-selected` row. In a compared column, a value unlike most rows takes
  `media-detail__odd`, and its title names the usual value. A folder's Tracks pane is the same
  table of totals: one row per track that the folder's files carry. A series' or album's
  folder shows the title's Episodes or Tracklist after Tracks, as a file of the title does, so
  every tab keeps its name and place between a title's folders and files. Episodes compares
  the title's files in its library and counts the title's episodes.
- A folder's Files pane lists the folder rather than comparing media: every file under it, of
  any type, its subtitles, artwork, and text included, under the columns of
  `MediaFolderFilesTable` and the `ui.media_panel_folder_files_columns` setting. Its row holds a
  `segmented-control` of the folder's own subfolders when the files span several, This Folder
  first, then a `media-detail__file-kinds` `segmented-control--sm` of kind filters, All first,
  each kind's count in a `segmented-control__count`, which write `data-file-filter` on the `media-detail__comparison`, so a fetched list starts at
  All. The name copies the full path through a `copy-slot`, and the row's title shows it.
  Folder, Type, Extension, Subtitle Files, Size, and Modified show by default; Added, Format,
  Size in Bytes, and Full Path wait in the Columns menu. An extension unlike most files of its
  kind, and a video's subtitle files unlike most videos', take `media-detail__odd`. The Files
  tab counts every file the pane lists.
- A comparison of a title's files adds `data-table--hover data-table--select`, and each row
  carries `data-action="media-panel.open-file"`, with its title a `media-detail__file-open`
  button for the keyboard. The row opens its file and the sheet stays at its tab. The
  selection's Files leave both off, because the selection band holds the panel.
- The Tags pane is `media-detail__tag-groups`, a grid of `media-detail__tag-group` sections, one
  per source. Each has a heading with its count, then its tags in a `media-detail__tag-list`, then
  a note on how they change. App tags are `TitleTagChip`s, and a connection's unmapped tags are
  plain `Badge`s. Only Your Tags carries Edit.
- The selection band is the same `media-detail` band and sheet, marked `media-selection`, in
  `#media-actions-panel`. It has no title of its own, so it draws the placeholder picture under the
  header shade. `media-selection__info` holds the count heading, the size, and
  `media-selection__tasks`: a thumbtack lead, the pinned task buttons, and Choose Task…, with
  `--space-2` of room above and below the row so its buttons touch neither the count nor the tabs.
  The pinned tasks sit inside that row and take no room of their own, so the row keeps its height
  when the first task is pinned. The pinned tasks that do not fit fold into a `+N`, as a
  comparison's volumes do. The count heading is text alone, since a checkbox glyph there would read
  as a box to uncheck. `media-selection__side` holds Clear Selection, which leaves the band for the
  library, as the detail band's Back to the Library does. Escape does the same on either band once
  nothing is open over it. Its Files and Totals panes hold a `data-pane-loader` element that the
  band fetches whenever the selection changes.

The library view is `library-stats-panel.css`, the `library-stats` feature:

- `library-stats-header` is the band at rest: `library-stats-backdrop` behind it, in a
  `library-stats-clip` that spans the whole panel as the detail view's clip does. The backdrop
  draws one title of the library's backdrop pool through `TitleBackdrop`, and the placeholder
  when no title has artwork. The pool holds titles with a wide image, and a music library's band
  tries an album's images in the order the album's own band does, the artist's fanart first whatever
  the setting says. A library with no wide image, as a music library whose albums have only covers,
  draws a cover or a poster from the shelf under the `data-backdrop="poster"` blur, and no band ever
  draws a cover or a poster sharp. A mask thins
  the backdrop's shade on the left to 78%, reaching full strength by the middle, since that side
  holds only the name and figures. The detail band keeps the full shade. Then come the scope,
  name, and `library-stats-figure`s on the left, and `library-stats-shelf` on the right. The
  Analyzing Libraries badge, while a statistics run is under way, sits beside the scope on
  `library-stats-scope-line`, clear of Explore Library. The
  shelf's head carries the eyebrow, the 30-day count with its Show in Table link, and Explore
  Library on the header chip ground. Below 960px the count drops its days, and its words give
  way before the link, which is never cut. Each `library-stats-shelf__item` is a button holding a
  `media-panel-poster`, `--album` for a square cover, with its age as an overlay `Badge`. The
  shelf holds up to 60 titles, enough for a row across a 4K screen, in a
  `library-stats-shelf__row` that scrolls sideways with no scrollbar: a wheel over it turns
  into a sideways scroll while it has further to go, and a trackpad or a touch swipes it. Its
  `library-stats-shelf__strip` carries `data-more-start` and `data-more-end` while there is
  more either way, which fade that end over 48px and show a `library-stats-shelf__step`
  there on hover, which holds a `btn--overlay btn--icon btn--sm` on the header chip ground
  as Explore Library's span does.
- `library-stats-peek` is a `popover popover--flush` that `app/library-band` places under the
  hovered poster: a hero with the sources, the poster and title beside it, the body, and a
  foot with Open in the Table and the site links.
- `library-stats-drawer` is the library band's sheet, 220px under the band.
  It has no heading, since the nav marks the section shown, and names each section for a
  screen reader with `aria-label`. The panel's Pin Open pin and Close float in
  `media-panel-tools` in the body's top right corner, the same cluster as the sheet's, in a
  gutter the body keeps. The header keeps the band's height while
  the frame grows, so opening it uncovers the drawer rather than squeezing the header. The
  artwork is drawn at the band plus the drawer's height, and the drawer's ground fades it into
  the surface over its first 120px, as the sheet's does.
  `library-stats-drawer__nav` holds `section-nav-item--sm` buttons, which below 960px are a
  strip over the body, `section-nav-item--strip-narrow`, that ends in the tools. The body holds a
  `library-stats-grid` of columns, each a stack of `library-stats-set`s that sits side by side
  in a column wide enough for two sets of 400px, as on a 4K screen. Below 1200px a column is
  never narrower than a set with all its figures, so the ones that do not fit wrap under the
  rest, and below 960px Overview's chart takes the whole width over them. A set's
  `library-stats-bars` grid is a label link, a small `Progress`, the count, and the share. Its
  head ends in `library-stats-set__all`: All with the count of values behind it, or Manage on
  a set edited in Settings.
- Overview and History each hold a [growth chart](#growth-chart), whose height fits the
  drawer's body without a scroll.

```html
<section id="media-panel-shell" class="media-panel-shell" data-band="full" data-sheet="closed" data-location="short">
    <div class="card card--flush media-panel-frame" data-view="details">
        <section class="media-detail">
            <div class="media-detail__clip" aria-hidden="true">…</div>
            <div class="media-detail__band">
                …
                <div class="tabs tabs--header media-detail__tabs" role="tablist">
                    <button type="button" role="tab" class="tabs__tab" data-action="media-panel.tab" data-tab="file">File
                        <span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><span>1.10 GB</span> <span>40m</span></span></span></button>
                </div>
            </div>
            <div class="media-detail__sheet" id="media-detail-sheet" hidden>…</div>
        </section>
    </div>
    <div class="menu menu--end media-panel-options" id="media-panel-options" role="dialog" hidden>…</div>
</section>
```

### Copy slot

Stylesheet `copy-slot.css`. A value with a button after it that copies it, through the
`clipboard.copy` action and its `data-copy-text`. The button shows when the pointer is over the
value, and always to the keyboard. It grows into its slot over 0.15s after a short rest of the
pointer and then fades in, so the text after it slides rather than jumps.
`prefers-reduced-motion` turns the motion off.

- A copy slot never sits inside a link, or beside one on a right-aligned row: the growing slot
  would push the link out from under the pointer. The band's ID chips copy nothing for that
  reason, and the Links pane copies the IDs.
- An ancestor's `data-copy-buttons="1"` shows every button, which is the band option Always
  show copy buttons.
- `--copy-slot-hover` is the button's ground under the pointer, which a feature sets on artwork
  to `--header-control-bg-hover`.
- `CopySlot::html()` is the one markup source, which the detail panel and Metadata Matches draw
  every copy button through. The slot is a flex box, which drops the spaces between inline
  pieces, so a value of several pieces, such as a site's name, an ID, and a mark, stands in a span
  of its own.
- `copy-slot--room` keeps the button's room after the value as padding, which the button takes
  over as it shows, so what follows the slot never moves and the pointer on that room shows the
  button too. That is how an ID whose site's name is a link carries a slot on Metadata Matches:
  the link stays where it is under the pointer. `copy-slot--line` makes the slot take the whole
  line it stands on, so the pointer anywhere on the line shows the button.

```html
<span class="copy-slot"><h2 class="media-detail__title">Severance</h2><button type="button" class="copy-slot__button"
    data-action="clipboard.copy" data-copy-text="Severance" title="Copy the title" aria-label="Copy the title"><i class="fa-regular fa-copy" aria-hidden="true"></i></button></span>
```

### Option rows

Stylesheet `option-row.css`. A task's options as rows of a bold name, a plain description,
and a control, under group titles, with the options most runs leave alone in a closed fold.
`groupedFieldsHtml()` in `app/task-picker-fields` is the one markup source. Run Task's
Task Options and Run Options panels use the default size, where a switch takes one of two columns. A switch with no other beside it,
in a block of other controls, is `option-row--alone` and takes their columns, and so is the only
option of a block when it is a switch, so the switch sits where other tasks' controls start.
A control is centered on its label and description, as a settings row's is. Every option row's switch is
`switch--sm`. Edit Subtitles' options
panels use `option-rows--sm`, one column with the control sized to itself, and the Convert
step adds `option-rows--flush`, because its panel already insets the rows. A host panel sets
`--option-rule` to tint the rules and `--option-control-width` for the control column. A list
option is a [Token field](#token-field) in a row marked `option-row--list`. At
`option-rows--sm` every control but a switch sits under the option's name and description,
because a number box beside them left the name a column one letter wide, and a switch stays
beside the name and lines up with its first line rather than with the middle of the name and
the description together. A group title whose options their master switches fold away is
`hidden` with them.

```html
<p class="option-group-label">Output</p>
<div class="option-rows">
    <div class="field option-row option-row--toggle">
        <div class="option-row-key">
            <span class="option-row-label"><label class="option-row-title" for="opt-a">Keep originals</label></span>
            <span class="option-row-desc">Moves the source to Trash instead of deleting it.</span>
        </div>
        <div class="option-row-value">…</div>
    </div>
</div>
<details class="option-fold" data-more>
    <summary class="option-fold-summary">…<span class="option-fold-title">Advanced</span></summary>
    <div class="option-fold-body">…</div>
</details>
```

An option's `warning` follows its description behind a `caveat-icon`, the mark a Settings row's
description uses before its one caveat. `base.css` owns the icon. Nothing but the space before it
parts it from the description, and no space parts it from its caveat.

```html
<span class="option-row-desc">Audio filenames begin with a dot. <i class="fa-solid fa-triangle-exclamation caveat-icon" aria-hidden="true"></i>The files are left out of the Media Table.</span>
```

### Option lines

Stylesheet `option-lines.css`, and one markup source, `App\Web\Presenters\OptionLines`. A
description that explains two or more options of a choice that is no dropdown, such as a
segmented control or a group of radio buttons, gives each option a bullet, under an optional lead
sentence that says what the field does. A dropdown on a Settings page or in the connection dialog
says what each option does in its open menu instead, under the option's name, because a person then
reads it at the moment of choosing. A bullet opens with the
option's name, an `option-name`, and the bullet sets the name to the right of the row's bold
title, so the two are told apart. It sits inside a `settings-row-desc`, a `modal-form-desc`, an
`option-row-desc`, or a hint, takes that text's size and color, and writes only phrasing
elements, so a `<p>` can hold it.

- Each line is a list item with a disc for its marker, so its text hangs clear of the bullet at
  every width. The list and its lines carry `role="list"` and `role="listitem"`, because a
  `<ul>` cannot sit inside a `<p>`.
- A list of more than three options shows its first two and a `btn--link` button, such as
  "2 More", whose accessible name is "Show 2 more options". A click opens the rest for the life
  of the page and moves focus to the first name it showed. Hover never opens it.
- A settings search that lands on the row opens the list, and the search reads every line.
- An option's effect reads on from its name, such as "Flat View shows every file in one list." It
  takes a second sentence when its reader needs one.
- A description that names several things, each longer than a few words, draws them as a plain
  list with `OptionLines::listHtml()`, under a lead that ends in a colon, rather than as a run of
  commas. The list never folds. A sentence after the list is the call's third argument, or an
  `option-lines__after` span of the view's own when it holds markup.

```php
<p class="modal-form-desc"><?= OptionLines::html('', [
    'Off' => 'imports no new tag, and linked tags keep syncing.',
    'Review' => 'waits for you to accept each new tag.',
    'Automatic' => 'imports each new tag.',
]) ?></p>
```

### Condition rows

Stylesheet `condition-rows.css`. One condition per row, as column, track, operator, value, And/Or
connector, and actions, under a header of the same grid. A column with no tracks leaves the track's
slot to the operator. Below 960px a row takes two lines and the header leaves.
`app/condition-rows` is the one markup source, and `app/condition-values` draws the value
cell. The Filter Builder and a title tag's rule conditions render them. The rows sit in the
shared builder's row frame, so each row also carries `shared-builder-row`. Once an OR splits
the rows into AND groups, the container takes `shared-builder-rows--grouped` and every other
group `shared-builder-row--group-alt`, as the [shared builder](#shared-builder) describes.

```html
<div class="condition-col-headers shared-builder-col-headers">…</div>
<div class="condition-rows shared-builder-rows">
    <div class="condition-row shared-builder-row" data-rule-id="1">
        …
        <div class="condition-comparison-cell">…</div>
        <div class="condition-connector-cell">…</div>
    </div>
</div>
```

### Columns picker

Stylesheet `columns-picker.css`. A cell that names a column, and the popover it opens, with every
source on the left and the chosen source's columns on the right. `app/column-picker` is the one
markup source. The Column, Filter, and Style Preset Builders, Only When, and a title tag's rule open
it. A style checks several columns with checkboxes. Every other cell takes one column, with no
checkboxes, and the pick closes the popover.
`columns-picker-body--search` hides the sources while a search lists matches from all of them.

Every list of columns by category names each category with `columnCategoryHeadingHtml()` from
`app/builder-columns`, a `menu-heading--category`. That is the picker's families of sources, its
sources in a search and in Selected, and the table header's Add Column. The picker sets
`--menu-category-inset` to the inset of its sources and columns, so a heading starts where they do.
Add Column's rows start at a menu's own inset, with the check column, so its headings need no setting.

A name too long for its cell shortens its source first and then the start of its field, so its end
stays. The cell's tooltip holds the whole name.

```html
<button class="columns-picker-trigger" type="button" aria-haspopup="dialog" aria-expanded="false" title="Audio › Language">
    <span class="columns-picker-trigger-label">
        <span class="columns-picker-trigger-source">Audio › </span><span class="columns-picker-trigger-field"><bdi>Language</bdi></span>
    </span>
    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
</button>
<div class="popover popover--flush popover--fixed columns-picker" role="dialog">
    <div class="columns-picker-search">…</div>
    <div class="columns-picker-body">
        <div class="columns-picker-sources">…</div>
        <div class="columns-picker-fields">…</div>
    </div>
    <div class="columns-picker-footer">…</div>
</div>
```

### Only When panel

Stylesheet `style-when.css`. The conditions of a style, under its row across every column but the
first. `app/style-when` is the one markup source. The panel holds [condition rows](#condition-rows).

```html
<div class="style-when">
    <div class="style-when-head"><strong>Only When</strong>…</div>
    <div class="shared-builder-rows">…</div>
</div>
```

### Show As popover

Stylesheet `style-display.css`. What a style shows a number as, the range it runs over, and its
color or color scale. `app/style-display-picker` is the one markup source, and the Style Preset
Builder opens it. It holds [Segmented controls](#segmented-control), one or three color stops
with a ramp between each two, and the swatch grid of the stop being chosen.

```html
<div class="popover popover--sm popover--fixed style-display" role="dialog">
    <div class="segmented-control segmented-control--sm segmented-control--fill">…</div>
    <div class="style-display-stops"><button class="style-display-stop">…</button></div>
    <div class="style-display-range"><label class="style-display-end">…</label></div>
    <label class="style-display-check">…</label>
</div>
```

### Shared builder

Stylesheet `shared-builder.css`. The frame of the Filter, Column, Style, and Tracks preset
builders: the dialog shell, the column headers, the rows of controls with their checkbox,
drag handle, number, and actions, and the value cells. A value cell holds a
[Token field](#token-field). A builder's own file
sets only its column tracks, through the input `--shared-builder-columns` on its header and
rows, as `style-builder-row` and `column-builder-row` do. A row centers its controls. A row whose
value cell can grow, with a hint or more values under its field, sets `--shared-builder-align` to
`start`, so every control stays on the first line.

- `shared-builder-rows--grouped` on the rows draws a 2px leading stripe on every row, and
  `shared-builder-row--group-alt` gives every other group a stronger stripe and the accent
  tint. The Filter builder's AND groups use it.
- `shared-builder-row-num.is-modified` marks a row that differs from what it started as, in
  the accent at weight 600. Edit Tracks marks a changed track with it.
- A value cell pads 8px at its end in every builder, and nothing in a row of two lines.
- Every value in a row reads at `--ctl-font-size-compact`, whatever control holds it.
- A list in a row is drawn closed by `app/resting-combobox` and built on its first use.
- `shared-builder-fold` holds the headers and the rows. Inside it a row takes two lines where its
  columns no longer fit: below 1200px in the Style builder, below 960px in the Filter builder and a
  title tag's rule, and by its own width in the Column builder, whose fold is
  `shared-builder-fold--contained`. The headers leave, and a control that needs its name shows it
  inside, as a `shared-builder-cell-label` in a `shared-builder-labeled` cell, through the inputs
  `--shared-builder-label`, `--shared-builder-label-room`, and `--shared-builder-row-gap`.
- A value's format hint shows while its field has the focus below 1200px. `aria-describedby` names
  it to a screen reader always.
- `shared-builder-header-main` keeps the preset, its menu, and its name on one line. The name is
  `--builder-name-width` wide, which is narrower than the preset's list beside it, because the
  list shows a preset's name with its marks and the name field shows the name alone. The description
  of a preset, `shared-builder-header-description`, stands on the same line, both fields give way below
  1200px, and below 960px the description takes a row of its own. The Tracks
  Preset Builder's Preset list takes the same `shared-builder-preset-select` width, its name field
  grows from `--builder-name-width` to the name it holds, and its Description field takes a row of
  its own below them, as wide as the header. A `shared-builder-header-field`
  is a label and its control, which wrap as one. An Auto Tagging rule's dialog uses the same header
  panel for Start From, Name, and Enabled, and a label hidden in an edit leaves the first visible
  label at the start of the line.
- `app/builder-rows` draws the rows of the Filter, Column, and Style builders near the screen and
  leaves the rest as `shared-builder-row--placeholder`, an empty row of the height it takes when
  drawn. An edit draws its own row again. The lists of Edit Subtitles, which can hold tens of
  thousands of cues, leave even the empty rows out and use `app/subtitle-step-rows`, and the server writes a
  long one through `LongList`.
- The Preset list takes a choice when it lists a saved preset, unless the builder holds a new
  draft the person started, which New Preset and a loaded draft are. `syncBuilderPresetList()`
  in `app/builder-modes` decides it for all three builders after every change to the list, so
  a template imported into an empty builder makes the list usable.
- A builder's footer, the footer of its Export, Import, Templates, and Merge Presets views, and its saving
  follow [Dialog actions](#dialog-actions).

```html
<div class="shared-builder-rows shared-builder-rows--grouped">
    <div class="shared-builder-row condition-row" data-rule-id="1">…</div>
    <div class="shared-builder-row condition-row shared-builder-row--group-alt" data-rule-id="2">
        <div class="shared-builder-row-ctl">
            <span class="shared-builder-row-num is-modified">2</span>
        </div>
        <div class="shared-builder-value-cell shared-builder-value-cell--token">
            <div class="token-field">…</div>
        </div>
    </div>
</div>
```

### Token field

Stylesheet `token-field.css`, and one markup source, `createTokenField()` in
`web/assets/js/app/token-field.js`. A field of values where each value is a token, such as a
list of languages or extensions. Server markup declares a `data-token-field` element with the
options as JSON, and `initTokenFieldsAuto()` builds the field inside it. `getTokenField(id)`
reads and sets the values, and a hidden input posts them comma-joined. The menu is
`app/token-field-menu` and reordering is `app/token-field-order`, and the field builds both.

- The field is a 28px box, `--ctl-height-sm`, that wraps its tokens 4px apart. A token's
  label ends in an ellipsis inside its 300px token. A catalog value shows its name and then
  its code muted in `token-field-code`, as `English en`, and any other value shows as typed.
  A catalog with `hideValues` holds IDs, such as connections and presets, so its tokens and
  rows show the name alone. An entry's `badge` draws a warning badge after the name, as a track
  preset that removes tracks has in Run Task.
  The field draws the box and the focus ring, and its text input is bare, inside a `.field`
  too, because `forms.css` leaves `token-field-text` and `token-field-edit` out of its form.
- A field of row IDs picks from the Library or the Connection catalog, or passes `valueFor`.
  Everything typed, pasted, or edited in it is a name, so a library named with digits alone is
  never read as an ID. Text that names none, or more than one, stays in the text input, a warning
  names it, and a save or a launch waits. A token shows `…` until the names load, and `Removed
  Library` for a row that is gone.
- Text becomes a token on Enter, a comma, Tab, or blur, and a paste splits on commas.
  Backspace in empty text removes the last token. A typed value is always accepted.
- A field of whole values, `wholeValues` with `separator: "\n"`, keeps a comma inside a token,
  so a comma no longer ends a value and a paste splits on lines instead. A task option asks for
  it with `whole_values`, as Strings to Keep and Other Tags to Keep do, because a phrase or a
  tag may hold a comma.
- A field that names a value catalog opens a [Menu](#menu), `menu menu--sm token-field-menu`,
  pinned under it with `app/popover-anchor`. The values the library holds come first, most
  used first, then the rest of the catalog by name under `Not in the Library`. Every entry
  shows, and the menu scrolls. The checkbox at the foot,
  `Show values not in the library`, shows or hides that group, and each browser remembers it
  per surface. A change in one field reaches every field on the same surface in the page at
  its next menu. It starts checked in task options and in settings, and clear in the builders.
  A catalog with no library source shows one list with no heading and no checkbox.
- `menuOnFocus: false` keeps the menu closed when the text takes focus, so it opens as the person
  types or presses an arrow key, and typing fetches the catalog first. A builder's date rule passes
  it, because focus there opens the date popover of `app/date-value-popover`, which holds the date
  and time field and its buttons over the dialog and would otherwise cover the menu, and so does a
  rule whose value has a help line, which the same popover shows.
- A catalog entry with members stands for several values, as `@video` stands for its
  extensions. The menu lists such entries under a `Groups` heading above the other groups,
  whatever the checkbox says, each row with its detail as the meta, such as `26 extensions`,
  and its members on hover. Typing `@` therefore narrows the menu to groups. A chosen group's
  token reads as stored, `@video`, and lists its members on hover.
- `normalize` rewrites a value as it becomes a token: `lowercase` lowercases it and
  `dropLeading` removes the characters it names from the start. The extension fields pass
  `{lowercase: true, dropLeading: "."}`, so `.MKV` becomes `mkv`. `separator` joins the
  hidden input's values, `,` unless given. Settings → Scanning passes `", "`, the spelling
  its stored values and defaults use, so Reset compares like with like.
- `source` hands the field a catalog of the host's own, which it offers in place of a fetched
  one. `leadItems` are rows above the groups, such as the Tracks Preset Builder's Original
  language, and a token of one shows the row's name with no code. Run Task's preset bar for
  Edit Tracks passes its presets as a `source` with no library, so they show as one list by
  name.
- `inputId` gives the text input an ID, so a `<label for>` names it. Run Task gives each
  list option's text input `<field id>-input`, as a combobox does.
- The text input is a `combobox` whose list is a `listbox` of `option` rows, and the checkbox
  sits outside the list. Up and Down move the highlight, Enter takes the highlighted row or
  the typed text, and Escape closes the menu before it closes a dialog. Typing highlights the
  row the text names best, an exact value or alias in any group before a name that starts
  with the text, so `sw` and Enter take Swahili rather than Swedish.
- A host with its own library values passes `library`, which answers the typed text, and those
  values replace the catalog's library half, kept as they are stored and ordered by the
  catalog's library, a regional tag after its base. The builders read the values a column
  holds this way. Without a catalog the answer is one list under the heading
  the host gives, such as `Templates`, and with no checkbox.
- `editable` turns a click on a token's name into an in-place edit, drawn as
  `token-field-token is-editing` holding a `token-field-edit` input. Enter or blur keeps the
  edit and Escape drops it.
- `freeText: false` adds a value only from the menu, as the title tag picker does. Its
  `fixedTokens` are tokens the host builds before the values, which neither post nor fall to
  Backspace.
- `token-field--stacked` sets the tokens bare and gives the text a framed line of its own
  under them, as the single-title tag editor draws its search.
- `orderable` makes each token draggable with the grab cursor. A dragged token dims with
  `is-dragging`, and the [drop line](#drop-line) marks the side a drop lands. Alt and an
  arrow key move a focused token.
- `decorate` paints a token after the field builds it, and `decorateRow` paints a menu row
  the same way. The title tag picker passes both, so its tokens and its menu rows show each
  tag as its chip. A field that passes neither keeps plain tokens and rows.
- A token painted as a title tag is `title-tag-chip--removable`, which `app/tag-chip` writes.
  The Tracks Preset Builder's lists are token fields. The builders' value cells, the title
  tag picker, and Edit Tracks' active presets draw the same `token-field-token`.

```html
<div class="token-field" id="opt-languages" data-token-field='{"name": "languages", "catalog": "subtitle-language", "surface": "task-options"}'>
    <span class="token-field-token" data-value="en"><span class="token-field-label">English</span><span class="token-field-code">en</span><button type="button" class="token-field-remove" aria-label="Remove English">×</button></span>
    <input type="text" class="token-field-text" role="combobox" aria-expanded="false" aria-controls="token-field-1-list">
    <input type="hidden" name="languages" value="en">
    <div class="menu menu--sm token-field-menu" hidden>…</div>
</div>
```

#### Value catalogs

A value catalog is a supplied list of values a field suggests, such as languages, subtitle
formats, or extensions. `App\Core\ValueCatalog` names each one, and a task option declares
`'suggest' => ValueCatalog::SubtitleLanguage` on its schema field.

- Each case has one provider in `App\Web\ValueCatalogs`, which `ValueCatalogRegistry` maps. A
  provider adapts its authority, such as `LanguageUtils` or `SubtitleFormat`, and holds no
  list of its own.
- `supplied()` is the list the field offers. `library()` is the values the library holds, most
  used first, or null for a catalog with no library source. The registry keeps only library
  values the supplied list holds, spelled as it spells them.
- `GET /ui/value-catalogs?ids=a,b` answers `{catalogs: {<id>: {entries, library}}}`, so one
  request serves a form with several fields. A catalog of internal IDs adds `hideValues`, and one
  of row IDs adds `gone`, the name of a value whose row was removed. An entry with `offered: false`
  names a stored value and is in no menu. An ID that names no catalog refuses the whole request.
- `app/value-catalogs` fetches a catalog on the first focus of a field that names it and keeps
  it for the page.
- A builder needs every value a column holds, not only the supplied ones, so it passes its own
  `library` to the token field.
- `LanguageMatcher` decides language matches. A base code covers its regions, so `en` matches
  `en`, `eng`, `en-US`, and `en-GB`, and `en-US` matches only `en-US`. A language covers its
  written forms, so `no` matches `nb` and `nn`, and a regional tag covers its other spellings, so
  `pt-BR` matches `pob`. A blank tag reads as `und`. Its `matches()` and `sqlCondition()` agree row
  for row, so a task's SQL prefilter never drops a file its per-file check would process.
- A track tagged `ice` is Icelandic, as one tagged `is` or `isl` is. A file name that holds the word
  is not, because `Black.Ice.srt` is a title, so every reader of a file name asks
  `LanguageUtils::isFileNameWord()` first.

### Folder picker

Stylesheet `folder-picker.css`. A folder browser sandboxed to server-selected roots, with a
breadcrumb, rows that select or open a folder, and a footer. The partial
`partials/folder-picker.php` is the one markup source, which `loadFolderPicker()` in
`app/folder-picker` fetches. The default is a bordered box that stops at 320px of rows, as
the Move dialog draws it.

- `folder-picker--fill` stretches down a flex column instead, for Run task's folder step.
  The caller asks for it with `loadFolderPicker({fill: true})`.
- `folder-picker--flush` drops the frame inside a panel that draws its own, so the rows run
  to the panel's edges, as the settings directory popover does. The caller asks for it with
  `loadFolderPicker({flush: true})`.
- `loadFolderPicker({libraryLevel: true})` adds the Libraries level above Library Paths, which
  only Run Task asks for. A library row is a `folder-picker__row` with `data-fp-library` and
  the paths its check box checks. It takes `is-selected` when every path is checked and
  `is-partial`, which draws a bar in the box, when only some are.
- A folder row takes `is-partial` too, when its own box is clear and a folder inside it is
  checked. A checked folder covers the folders inside it: their rows take `is-selected` and
  their boxes are disabled, and `app/folder-picker` keeps no folder in the selection that
  another chosen folder holds.
- `folder-picker__row-meta` is the muted note after a row's name, such as the library of a
  path whose folder name another library path shares.

```html
<div class="folder-picker folder-picker--fill" data-folder-picker data-multi="1">
    <div class="folder-picker__level" data-fp-level>
        <div class="folder-picker__breadcrumb" data-fp-breadcrumb>…</div>
        <div class="folder-picker__rows" data-fp-rows>…</div>
    </div>
    <div class="folder-picker__footer" data-fp-footer>…</div>
</div>
```

### Jump list

Stylesheet `jump-list.css`. Jump lists share headers, scrollable rows, group labels, and the
favorite editor across toolbar popovers and dialog destination fields. The component has
one size. Its host sets the panel width and height through placement rules.

Rows use `menu-row` and `menu-item` for their layout and interaction states.
`jump-list-row--grouped` indents the row link beneath its `jump-list-group` heading.
`jump-list-text` contains the label and an optional muted `jump-list-sub` path.
Actions are sibling buttons using `btn btn--xs btn--quiet btn--icon` in `jump-list-actions`,
and Remove adds `btn--danger-quiet`. They appear on hover and on keyboard focus.
`jump-list-actions--shown` keeps them visible, as on a Recent row that is already a favorite.
The favorite editor uses `control` fields and `btn` actions inside `jump-list-form`.

`app/jump-list` scopes search and arrow-key navigation to each `data-jump-list` root.
`app/path-lists` manages Favorites and Recent through registered hosts.
The shared `path-list-favorites.php` and `path-list-recent.php` partials render anchors in
`navigate` mode and buttons in `pick` mode. Recent includes search. Favorites has no search.
The partials use local data attributes without IDs, so several panels can coexist.

```html
<div class="card card--flush">
    <div data-jump-list data-path-list="favorites">
        <div class="jump-list-header">Favorites</div>
        <div class="jump-list-body" data-jump-list-body>
            <div class="menu-row jump-list-row" data-path="/media/Films"
                 data-jump-list-search-text="/media/films">
                <button type="button" class="menu-item jump-list-link"
                        data-jump-list-link data-path-list-choose>
                    <span class="jump-list-text">
                        <span class="jump-list-label">Films</span>
                        <span class="jump-list-sub">/media/Films</span>
                    </span>
                </button>
            </div>
        </div>
    </div>
</div>
```

### Template input

Stylesheet `template-input.css`. A single-line field where each `{token}` is a chip and the
text between the chips is editable, with an optional button that drops a menu of tokens.
`app/title-template-input` draws it for Edit Tracks' title formats and the Tracks Preset
Builder's track names, and `app/filename-template-input` for Bulk Rename's naming template. Both build it into a host
element, which takes the `template-input` class.

```html
<div class="template-input">
    <div class="template-input-editor" contenteditable="true">
        <span class="template-input-chip">language_name</span> (forced)
    </div>
    <button type="button" class="template-input-pick">…</button>
    <div class="template-input-menu" hidden>…</div>
</div>
```

### Section nav

Stylesheet `section-nav.css`. One entry in a side list that picks the page, section, or group
the rest of the view shows: the settings rail, the Libraries list, the Tags page's views,
the Run Task categories, and the Tracks Preset Builder's track kinds. A strip of choices
inside a form is a [chip](#chip) or a [segmented control](#segmented-control) instead.

- The item is `section-nav-item`, a link, a button, or a label for the
  `.section-nav-item__input` radio right before it, at 8px by 10px in `--text-sm`. Hover
  takes `--bg-hover`. The selected item takes `--bg-selected`, a 3px inset gold bar, and
  `--text-emphasis`, through `is-active`, `aria-current`, `aria-selected="true"`, or that
  radio being checked.
- `section-nav-item__icon` is the leading icon, which takes `--accent-icon` on the selected
  item, and `section-nav-item__label` ends a long label in an ellipsis.
- `is-drop-target` marks an item a dragged thing would land in, as a tag dragged onto a
  group in the Tags page does.
- `section-nav-item--sm` is the denser item of a page's table of contents, the settings
  rail.
- `--strip` draws the list as a row of bordered pills, for a view too narrow for a side
  list. `--strip-compact` and `--strip-narrow` do the same below the Compact and Narrow
  breakpoints of [section 12](#12-responsive-behavior--minimum-window-size). The container
  lays out the list in either form.
- A feature class beside it, such as `settings-master-item`, sets placement only.
- `section-nav-sep` is the rule between two groups of items, such as Pinned and the
  categories of Run task.
- `settings-rail-group` is a small heading over a run of rail links, in `--text-caption` at
  weight 600 and `--text-muted`. In the narrow strip
  it takes a row of its own.

```html
<nav class="settings-rail" aria-label="On this page">
    <a class="section-nav-item section-nav-item--sm section-nav-item--strip-narrow is-active" href="#appearance">Appearance</a>
    <a class="section-nav-item section-nav-item--sm section-nav-item--strip-narrow" href="#playback">Playback</a>
</nav>
```

### Drop zone

Stylesheet `drop-zone.css`. The box that takes files dragged onto it, and a click that
browses for them: the [Upload Files](../site/content/manual/manage-tasks/upload-files.md) dialog and Edit Subtitles' strip above the tree.

- At rest it is a dashed `--border` edge around the feature's own content, which the feature
  lays out. While files are dragged over it, `is-drag-over` on the zone draws a solid accent
  edge and the `--accent-bg` wash. A leading `<i>` takes `--accent-icon`.
- A zone that is itself the click target is a `<label>` for the file input right before it,
  and it takes the accent edge on hover and on keyboard focus.
- The default is the large zone of a dialog. `drop-zone--sm` is the one-line strip above a
  list.

```html
<input type="file" multiple class="upload-picker-input" id="upload-picker-input">
<label class="drop-zone upload-picker" for="upload-picker-input">
    <span class="upload-picker-label">Choose files or drop them here</span>
</label>
```

### Drop line

Stylesheet `drop-line.css`, script `app/drop-line`. Where a dragged item lands in a list it
is reordered in: Edit Tracks' rows, the builders' rows, the pinned tasks, the ranked rules of
the Tracks Preset Builder and an orderable token field's tokens.

- `markDropLine(item, after)` gives the item under the pointer `drop-line` and
  `is-drag-over-before` or `is-drag-over-after`, which draw a 2px accent line inside its top
  or bottom edge. The script that drags removes the state when the drag moves on.
- `markDropLine(item, after, true)` adds `drop-line--x` for a list that runs in a row, and
  the line is drawn inside the leading or trailing edge.

### Choice card

Stylesheet `choice-card.css`. A checkbox or a radio with its name, and a description where the
choice needs one, drawn as a bordered box that is the click target: a library path's
connections, the settings bundle's groups, an API token's scopes, and what a Default Apps rule opens
with.

- The box is a `<label class="choice-card">` holding the input and a `.choice-card__body`, as
  tall as a control at least. The body holds an optional `.choice-card__icon` image, the
  `.choice-card__title`, an optional `.choice-card__meta` on the title's line, and an optional
  `.choice-card__desc` on a line of its own under the title.
- A choice that holds more than a title and a description, such as a library on Setup's Libraries
  step with its folders and the field that chooses a missing folder, cannot sit inside a label, so
  its box is a `<div class="choice-card">` with the input first and a `div.choice-card__body`
  after it, and a `<label for>` inside the body makes the choice's first line the click target.
- Hover draws the `--border-hover` edge over the `--bg-hover` wash. A checked card draws the
  `--accent-border` edge over the `--bg-selected` wash, the look a selected Edit Tracks row
  also takes. Keyboard focus on the input rings the card. The body's `::before` draws the
  edge and the wash, so the input's state reaches them as a sibling.
- A card that carries `is-unavailable` dims to `--ctl-disabled-opacity`, and a disabled
  input takes the not-allowed cursor. A script that disables the input sets the class too.
- `choice-card--roomy` gives one choice a page's room, as the guided setup draws its choices.
  It pads the card wider, keeps the body on one line with its mark, an icon tile or a logo,
  centered against the text, sets the title at the base size, and mutes the description.
- The feature lays the cards out as a strip, a column, or a grid. A choice of a few names with
  no description is a [Segmented control](#segmented-control), and a filter token is a
  [Chip](#chip).

```html
<label class="choice-card">
    <input type="checkbox" name="scopes" value="read" checked>
    <span class="choice-card__body">
        <span class="choice-card__title">Read</span>
        <span class="choice-card__desc">Lists titles, files and tasks.</span>
    </span>
</label>
```

### Icon tile

Stylesheet `icon-tile.css`. A glyph centered in a tinted square that heads a section, a pane, or
a player, or stands for a kind of media: every settings section, the Tags page's views and
groups, a library's media type, and the audio player.

- The default is the 40px tile of a pane header. `--xs` is 22px inside a line of text, `--sm`
  28px for a section head or a list row, and `--lg` 52px for a player.
- A tile takes the accent wash and the accent glyph. `--neutral` is the muted bordered tile of
  the Other media type and of a library that has no path yet.
- `--tone` tints the tile from `--icon-tile-tone`, a color that is data, as a tag group's tile
  does, and stays muted while none is set. `--empty` is the dashed outline of a group with no
  color.
- `is-live` breathes the edge while what the tile stands for is playing. It stops under reduced
  motion.

```php
<span class="icon-tile icon-tile--sm" aria-hidden="true"><i class="fa-solid fa-gear"></i></span>
<span class="icon-tile icon-tile--tone" style="--icon-tile-tone: #3b82f6" aria-hidden="true"><i class="fa-solid fa-film"></i></span>
```

### Step progress

Stylesheet `step-progress.css`. The numbered strip under the header of a dialog in steps: Add
Trigger and Change Location.

- Each step is an `li` whose first child is its number and whose text is its name, a noun
  phrase such as Locations or Review.
- `is-active` marks the step on screen, with the accent rule under it. `is-done` fills the
  number of each step before it.
- A step the user can go to carries `role="button"` and `tabindex="0"`, and only such a step
  draws the pointer. Change Location makes Locations a button only while Review shows.
- Each step shows only its own commit, so Next and the final commit replace each other in
  the footer. Back leads the footer from the second step on.

```html
<ol class="step-progress">
    <li class="step-progress-step is-active" data-step="1"><span>1</span> Locations</li>
    <li class="step-progress-step" data-step="2"><span>2</span> Review</li>
</ol>
```

### Logo

Stylesheet `logo.css`. A service's or a site's mark: Plex, Sonarr, TMDB, and the rest, in the
settings marks, the kind picker, menus, the library cards, and the media panel's Links pane.

- Write it with `App\Web\Presenters\Logo::html()` in a view and `logoHtml()` or
  `logoElement()` from `app/logo` in a script, never as an `<img>`. Both take the logo's key, an
  optional label, which names it for a screen reader or else hides it, and the class of the
  place it sits in. An unknown key draws nothing.
- Every key has three files in `web/assets/img/logos`: `plex.svg` for a light ground,
  `plex-on-dark.svg` for a dark one, and `plex-mono.svg`, a silhouette in one solid fill. Each
  has a square viewBox and no embedded image, script, or outside link. `LogoTest` checks that
  every key in `Logo::keys()` has its files, its rule in `logo.css`, and its two tokens. The
  keys are a connection type's, from its descriptor, the sites and tools in
  `Logo::SITE_AND_TOOL_KEYS`, and the notification services in
  `Logo::NOTIFICATION_SERVICE_KEYS`, which a target type's descriptor names as its logo.
- TMDB's three files are its square logo from https://www.themoviedb.org/about/logos-attribution,
  so wherever TMDB and TheTVDB stand side by side, both show a square mark of one size, and TMDB
  never shows a wide logo.
- A logo is the mark of another product, shown only to name that product: beside its name, its data
  or a link to it, never as decoration. The "Service and site logos" entry of
  `deploy/notices/components.json` names each file's product and home page, and
  `ThirdPartyNoticesTest` fails when a key has no line there.
- The theme picks the file: `--logo-light-display` and `--logo-dark-display` show one of the
  two color files, so a page names no theme. `logo--mono` paints the silhouette in the current
  text color for a ground the color files do not suit.
- The logo is 1em square with no weight, so the context class sizes it: `kind-picker-logo`,
  `menu-item-icon`, `choice-card__icon`, `settings-mark__logo`, and `media-detail__logo`. A
  context sets size and placement only, as for any component.
- Every key has a brand color, `--plex`, and a dark ground, `--plex-bg`, in `tokens.css`, for a
  dot, an edge, or a tint in that service's color. Bazarr's logo is black and white, so its
  color is a neutral gray. The two Rotten Tomatoes grounds are a neutral dark gray, as Trakt's
  is, because a red tomato is lost on a ground of its own hue. MediaInfo's and MKVToolNix's blues are lifted to 60% lightness so
  they read on the dark ground.
- Tabularr's own lockup uses the same component through `App\Web\Presenters\Brand::logoHtml()`.
  Its context class names the two files, copied from `brand/logo/kit/` by `icons.py`, and sets
  the lockup's width and height: `brand-logo` in the top bar and `auth-brand-logo` on the
  sign-in card. The top bar's lockup is the theme's `--topbar-logo`, because the bar's ground
  is the theme's choice. The Light theme's bar is the logo's slate and the Dark theme's is dark,
  so both take the dark lockup. A lockup's
  height is a multiple of 8 px, which puts its tiles on whole pixels, so the bar and the card
  show it 32 px tall. A place that prints the name Tabularr beside the logo, such as the
  comparison of the apps' settings in Setup, passes `named: false`, so a screen reader does not
  say the name twice, and that place shows the app icon at the size of the other apps' logos.

```php
<?= Logo::html('plex', class: 'kind-picker-logo') ?>
<?= Logo::html('imdb', 'IMDb', mono: true) ?>
```

### List head

Stylesheet `list-head.css`. The strip of column names over a list whose rows are a grid
rather than a table: Edit Tracks' columns, Edit Subtitles' tree and diff, the Bulk Rename token
builder, the task dashboard's history, and the staged files. A [data table](#data-table) draws
its own head in the same look.

- The strip is the surface tint over a `--border` rule, in uppercase micro type at 700 in the
  muted color. The default is 34px tall, the data table's head, for a page. `list-head--sm` is
  28px, the head of `data-table--sm`, for a dialog or a dense pane.
- The feature lays the names out on the grid its rows use and places the strip, sticky where
  the rows scroll under it. It sets `--list-head-inset`, the side padding, so the first name
  sits over the first cell.
- `list-head__name` is a name in a narrow column, which ends in an ellipsis.

```html
<div class="list-head list-head--sm sm-tree-head">
    <span>Name</span><span>Language</span><span>Cues</span>
</div>
```

### Stat tile

Stylesheet `stat-tile.css`. One figure over its name in a bordered tile: a library's counts,
the storage facts on the Status page, the tag sync preview's counts, and a running task's
metrics. The feature lays the tiles out in a grid.

- `stat-tile__value` is the figure in tabular numbers and `stat-tile__label` its uppercase
  micro name under it, whichever comes first in the markup, so a `<dl>` puts its `<dt>` first
  and still reads value over name. `stat-tile__caption` is an optional muted line under the
  name, clipped to one line, and `stat-tile__caption--mono` sets it in the code font for a path.
- `stat-tile--mark` sets a mark, its first child, such as a site's logo, beside the figure and
  its name, in a shorter tile that clips the name to one line. The mark's column is 20px, and
  a feature that sets `--stat-tile-mark-size` on the tile widens it, as Overview's ratings do
  for the 28px ground their logos stand on.
- `stat-tile--warning` takes the warning wash and edge for a figure that needs attention, such
  as a library's files with no MediaInfo.
- `stat-tile--loading` holds the logo's loading grid, `Spinner::html(large: true)`, in place of
  the figure while the figure is counted, with room under the grid. Its caption says what is
  counted. Setup's First Scan step uses it.

```html
<div class="stat-tile stat-tile--warning">
    <div class="stat-tile__value">25</div>
    <div class="stat-tile__label">No MediaInfo</div>
</div>
```

### Growth chart

Stylesheet `growth-chart.css`. A total over time, or what each period added, under switches
that choose the measure and the period: the library panel's Overview and History, and a
folder's history.

- A set is an element with `data-growth` and `data-on-mount="growth-chart.mount"`. It holds a
  `growth-chart-head`, with a `growth-chart-head__title` and the `segmented-control--sm`s in
  `growth-chart-head__switches`, then one `growth-chart` per combination of the switches, all
  but one hidden. `GrowthChart` draws the charts and the switches, and `GrowthMeasures` names
  the measures Titles, Files, and Storage, with Albums for Titles in a music library.
- A chart of columns is a plot of `growth-chart__column` links, each holding a
  `growth-chart__bar` grown from the baseline, the running one `is-now` in `--accent2`.
- A chart of a line, `growth-chart--line`, is an SVG line over `--accent-bg` with a column of
  hits per point. It names its floor in the column beside the plot's foot. A single point is a
  level line.
- Both name the top of the scale over the plot, so the highest point sits under its label, and
  the last period stands at the axis's right edge with its value on the line under it,
  `growth-chart__axis-end`. The plot is 96px tall, and `growth-chart--lg` makes a line 200px
  for a dialog.
- A column or hit carries `data-chart-tip`, which `app/growth-chart` shows in
  `growth-chart__tip`. The same module applies a switch and keeps its choice across renders.
- A switch that loads its view again, as the folder history's period and date do, is a
  `segmented-control--sm` of `hx-get` buttons beside the others.

### Code token

Stylesheet `code-token.css`. A name as another app or a pattern writes it, set in the code font
in a hairline box so it reads apart from the words around it: an app's own name for a tag, a
filter's value, an extension group's name, and an icon prefix in a table.

- The token is a `<code class="code-token">` at the caption size on the surface tint.
- `code-token--clip` keeps it to one line and ends a long name in an ellipsis.
- `code-token--wrap` lets a long value break anywhere, for a token in running text, and
  `code-token__keep` holds a part of it on one line. The help pages draw a code span this way:
  `Site\Markdown\CodeSpan` keeps a short command or flag whole, so a browser never breaks it
  after a hyphen, and leaves a long path or address free to wrap. A box that sets
  `--code-token-keep: normal` and `--code-token-break: inline` gives up the kept part, as a table
  too wide for its column does.
- A fact about a file, such as its extension or its container, is a small [badge](#badge).

```html
<code class="code-token">anime</code>
```

### Change list

Stylesheet `change-list.css`, and one markup source, `partials/_change-list.php`, whose rows
`StagedChangesPresenter::summary()` builds. It says what changed between an original and its
output, a label and a value per row, and the Staged Files Changes panel draws it as a grid.
`change-list--strip` draws the same rows on one wrapping line, each label left of its value,
as the summary of the MediaInfo compare.

- A removed item is a `change-list__removed` chip in the danger tone, and an added item a
  `change-list__added` chip in the success tone.
- A changed value reads `change-list__from`, struck through, then the `change-list__arrow` and
  `change-list__to`, with a muted `change-list__note` after it.
- A plain item is a [badge](#badge).

### Name change

Stylesheet `change-list.css`, beside the change list. A file's name now over the name it gets,
as one set, which Bulk Rename and Rename in Sonarr draw a row of their file lists with.

- The set is a `name-change` element. Its first child is the name now, muted, and its second
  child the new name, emphasized. A name never wraps and every space in it shows, so the list
  around the sets scrolls across a long name.
- `name-change__kept` in the new name's place says that the name stays, muted.
- A feature that colors the names of its own states, as Bulk Rename does for a row left out
  of a rename, puts its own class on the child. A child after the second, such as Bulk Rename's
  name editor, keeps its own look.

```html
<div class="name-change"><div>Show - S01E02 - Old Title.mkv</div><div>Show - S01E02 - New Title.mkv</div></div>
```

### Log pane

Stylesheet `log-pane.css`, drawn by `app/log-pane`. Log lines in the code font, one element
per line, wrapping rather than scrolling sideways: the task log and the Settings → Logs
viewer.

- `log-pane-line` carries `log-pane-line--{level}`. Debug and verbose are muted, notice takes
  the info tone, and warning and error are a wash with a left rule.
- `log-pane-time` wraps a line's timestamp, and `log-pane--no-times` hides it.
- `log-pane-notice` is a line the viewer adds, such as a rotated file. No filter hides it.
- `log-pane--fill` takes the container's height, and `log-pane--framed` draws the pane as a
  framed well inside a dialog's padding.

```html
<div class="log-pane log-pane--framed" tabindex="0" role="log"></div>
```

---

## 8. Motion

- The standard transition is `0.15s` for hover and micro-interactions, and `0.2s` for buttons (`transition: all 0.2s`).
- The easing is `ease` by default, and `ease-out` for an entrance.
- A modal entrance is `modal-slide-in 0.16–0.18s ease`, and a fade is `0.14s`.
- A spinner is `fa-spin 1.5s linear infinite`.
- Keep UI durations at `0.25s` or under, and reserve a longer `1.2s` for an ambient image fade.

---

## 9. Z-index

Keep a small, fixed ladder and do not invent an ad-hoc value. Reference the tokens defined in `tokens.css` rather than a literal:

| Layer                             | Token                       | z-index |
|-----------------------------------|-----------------------------|---------|
| Sticky table header cells         | `--z-table-header`          | `5`     |
| Search suggestions                | `--z-search-suggest`        | `20`    |
| Content header (sticky)           | `--z-content-header`        | `50`    |
| Settings bar that holds Save      | `--z-settings-action-bar`   | `51`    |
| Topbar                            | `--z-topbar`                | `100`   |
| Dropdowns / popovers              | `--z-popover`               | `200`   |
| App modals (incl. context dialogs)| `--z-modal`                 | `9000`  |
| Full-screen preview / CLI viewer  | `--z-overlay`               | `9200`  |
| Task chip popup                   | `--z-task-chip-popup`       | `9900`  |
| Confirm dialog                    | `--z-confirm`               | `9950`  |
| Help over a confirm               | `--z-over-confirm`          | `9955`  |

A z-index counts only inside the nearest stacking context, so a box that holds a popover or a tooltip
sets no `isolation`, z-index, `transform`, `filter`, `opacity`, or `contain` that makes one. The
enlarged poster in the title header is a tooltip inside the poster's frame, and a frame that made a
stacking context let the table and its toolbar, which come later in the page, draw over it.
`EnlargedHeaderPicturesStackAgainstThePageTest` holds the boxes around it to this. A frame keeps a
glyph behind its picture by paint order instead: the glyph comes first, the picture after it, and
both are positioned.

---

## 10. Theming

Theming is a three-tier token model (see [CSS Architecture](#0-css-architecture)). The
`data-theme` attribute is set on `<html>` in `layout.php`, and the live theme switch,
`app/theme-switch`, sets it on `document.documentElement` after a General settings save.

It is on `<html>` and not on `<body>` because a custom property resolves its inner `var()`
at the element where it is declared and then inherits the resolved value. If `--accent-bg`
were declared in `:root`, which is `<html>`, while the theme overrode `--accent` on `<body>`,
the tint would bake from the root accent and never recolor. Putting `data-theme` on `<html>`
makes `:root` and `[data-theme="x"]` resolve on the same element, so derived tokens recolor
correctly. Do not move it back to `<body>`.

Tokens are added and maintained like this:

- A primitive, meaning a raw theme input, is added to the themes that have to override the light fallback and to the validator's required or optional theme contract as appropriate. Light and auto are not inversions, so preserve tuned values, especially for content contrast and application chrome.
- A role token, such as a tone's wash or border, or an overlay, is added once in `tokens.css`, computed from primitives, and never duplicated into a theme file. A theme overrides a role only where the derivation falls short, as the readable tone text does.
- A role or intent token (`--ctl-*`, the table and topbar states) has its shared default in `tokens.css`, and a per-theme override stays in the theme file rather than forcing one recipe across every palette.

References to values supplied dynamically by server-rendered inline styles require an explicit runtime-token entry in the validator. Third-party and minified styles are excluded; application references are not silently allowlisted.

To author a new theme, copy `light.css`, change the selector to `[data-theme="<key>"]`, and tune its primitives and existing role overrides. Remove an inherited override only after verifying that the shared default produces the intended appearance. Then run `npm run lint:css`, restart the webserver, and test dark, light, auto, and the new theme across all button intents and states before shipping.

### Color roles

The Light theme wears the brand's own colors: slate, teal, and a small mark of gold. Slate is the logo's ink, the Light theme's `--frame`, and the app icon's ground, and the Light theme's text takes its hue. Teal is the brand's color and the color of every control. The logo's teal and the Light theme's `--accent` are the same color. Its hue stays at 185 in every theme, clear of Lidarr's green, so a change to the teal changes only its brightness. The Dark theme takes the same two colors at a dark page's depth: a brighter teal, a darker slate frame, and text in slate's hue. Each color family has one role.

| Family | Role |
|---|---|
| `--accent`, teal | The brand and every control: focus rings, selection, links, primary buttons. |
| `--frame`, slate in the Light theme | What looks like part of the window rather than the page, such as the top bar and the Light theme's scrollbars. It is the frame's color in every theme, and a darker slate in the Dark theme. Never a control's on state, and never a background wash, which reads as disabled. |
| `--accent-highlight`, mint | The reader's own marks: edited values, unsaved changes, search matches. The top bar's current page too, because hover on the bar is a wash of the bar's text. |
| `--accent2`, gold | The second color where two are needed, such as a second chart series, the [gold mark](#the-gold-selected-mark) on a selected item, and a rating's star. |
| `--warning-highlight` and `--danger-highlight`, neon amber and red | A warning or an error that must catch the eye, such as the topbar health count. |

The highlights and gold follow the second-accent rules in every placement:

- They are never a button's fill and never a large fill. A filled chip in one holds only a
  count in a topbar link, such as the mint count of an alert like Staged Files, the More
  Pages button's sum and the counts in its menu, and the neon count of Health.
  The top bar's current page draws the mint at 13% behind its mint label, and a narrowing
  Filters or Libraries box on the media toolbar mixes the same `--accent-highlight-wash` into
  its fill inside its highlight edge.
- The mint and gold never mark a status. The status colors own that, and the warning and
  danger highlights are the neon of two of them.
- A neon is too bright to be text on a light page, so words beside it take the tone's own
  text color.
- Focus rings and selection stay teal. Gold only adds a thin line to a teal selected state,
  as the next section describes. The mint marks one selected control, the top bar's current
  page.
- A highlighter mark behind matched text is the one filled shape, because that is what a
  highlighter is.

### The gold selected mark

A selected item keeps its own selected state and adds a thin `--accent2` line. The state says
the item is selected, and the gold is a quiet accent on top of it, so it is held to no
contrast ratio. Every state below is teal except the header tab's ground.

| Item | Selected state | Gold mark |
|---|---|---|
| The open tab of a `tabs--header` strip | The panel's ground | 2px along its top |
| The current page number | `--ctl-active-bg` | 2px along its foot |
| The current sidebar nav link | `--ctl-active-bg` | 3px bar on its leading edge |
| The selected section nav item | `--bg-selected` | 3px bar on its leading edge |
| The previewed template in a builder's Templates list | `--bg-selected` | 3px bar on its leading edge |
| The folder in view, in the Recent Paths and Favorite Paths lists | `--bg-selected` | 3px bar on its leading edge |
| The chosen folder of a folder picker that takes one | `--bg-selected` | 3px bar on its leading edge |
| A selected row of the media table or a data table | The row's selected wash | 4px bar on its first cell |

- The mark is the current navigation item among its siblings, or a selected row. Toggle
  boxes, including segmented controls, stay teal only, as do switches, pressed buttons, and
  active filter chips.
- The mark is an inset `box-shadow`. A focus ring drawn as a `box-shadow` replaces it while
  the item has focus, which is the intended order.
- A strip variant of the section nav, a pill, draws no bar.

---

## 11. Page Layout

The app has one page-layout rule: chrome sits naked on the page canvas, and content lives in a bordered surface container. Every page obeys it, so all pages read as one family.

- Naked chrome is the toolbars, the page and section headers, the settings action bar, the sidebar nav, the buttons, and the filter pills. These sit directly on the `--bg-main` canvas with no card background, border, or radius. A sticky chrome strip, such as the
  Media Table's `.content-header` or the settings action bar, uses `background: var(--bg-main)` to mask content scrolling beneath it, and that is still naked, meaning the same tone as the page, rather than an elevated island.
- Contained content is the tables, card grids, lists, and the settings body. Each is a [card](#card): `background: var(--bg-elevated)`, `1px solid var(--border)` and `border-radius: var(--radius-xl)`.
  `card--flush` clips its children, and a padded card does not, so the settings comboboxes pop out of it. A card never holds another card.
- Never give chrome an island treatment, meaning an elevated, bordered, rounded strip floating on the canvas, and never leave the primary content uncontained, because the container is what anchors the flat page.
- A page that loads outside the app shell, the sign-in page and the migration gate, puts `standalone-shell` from `base.css` on its body. It sets the app's font and colors and centers the page's one card in the window.

Every page centers its body on the single shared token `--page-body-width`, through `max-width: var(--page-body-width); margin-inline: auto`. The Media Table is the one full-bleed
page, because the table consumes the width. Setup centers its step rail and its step as one body,
as the settings pages center their nav and content, and the rail sits on the canvas as the
settings nav does. Do not add a per-page width token. The token is a maximum, so a narrower window shrinks the body rather than scrolling it.

Settings pages add these rules:

- The settings nav and content are centered together as one capped body. The nav and content columns total `--page-body-width`, the nav included, so the overall width matches the dashboard body and does not shift when switching pages, and
  they are centered with `justify-content: center` on the full-width `.app-layout` scroll container so the browser scrollbar stays at the viewport edge rather than floating mid-page. Never center the content alone, because it detaches
  from its nav. `layout.php` writes this frame as `page-canvas` on `main` for every settings page, as it writes `page-media-table`, `page-task-dashboard`, and `page-staged-files`, and `layout.css` owns all four.
- The action bar is naked chrome: `--bg-main`, sticky, with no fill and no border. A form page shows status, Reset, and Save, right-aligned through `.settings-action-bar-actions`, and a CRUD or auto-save page shows a `.settings-action-bar-note` so the strip is
  never empty.
- Every settings page is on the settings shell, which [SETTINGS_UI.md](SETTINGS_UI.md) is the contract for: each section is a titled card, `.card`, beside an "On this page" rail, or across the
  whole width on a wide page. That document owns the numbers and the class vocabulary, and its status table says what shape every page has.

---

## 12. Responsive Behavior & Minimum Window Size

This is a desktop app. It is never expected to run on a phone, and the spreadsheet, meaning
the media table, is the core feature and a layout that needs width. The responsive contract
is therefore narrow: a small set of width tiers, a fixed shedding order, and hard invariants
that stop content from breaking its container. Nothing here aims at a 400px handset.

The `@media` rules that predate this section, at 1000, 900, 820, 800, 760, 680, 640, and 560
breakpoints scattered across component files, are ad-hoc additions rather than a convention.
Do not copy them. A new rule uses the ladder below, and a touched file migrates to it.

### Width tiers

| Tier        | Range           | Contract                                                                                                     |
|-------------|-----------------|--------------------------------------------------------------------------------------------------------------|
| **Full**    | ≥ 1200px        | Everything visible; zero adaptation may be required. The body grows to `--page-body-width`, then centers.    |
| **Compact** | 960 – 1199px    | Trim redundancy: drop decorative text and a label whose control still shows its value, and tighten gaps. Text that stays keeps its words, and every control is still visible. |
| **Narrow**  | 720 – 959px     | Reorganize: multi-column grids stack, buttons go icon-only, low-priority chrome and metadata is hidden.      |
| **Below floor** | < 720px     | Unsupported and not audited. A rule still avoids breaking it outright.                                      |

720px is the supported floor. It covers a half-screen window on any display 1440px wide or
more, which is the realistic narrow case for a desktop app, while excluding tablets in
portrait and phones, which are out of scope. Every page is presentable at every width from
720px up, meaning nothing clipped, nothing overflowing its container, and every primary
action reachable.

### Height floor

580 CSS px is the supported height floor. It covers a 1280×720 desktop display with the
browser chrome and taskbar visible. Heights below 580 CSS px are unsupported.

Every page and dialog at a supported width and height keeps these invariants:

1. A dialog's header, title, close button, footer, and every footer action fit inside the viewport.
2. Content that exceeds the available height scrolls inside the dialog body. A clipping
   ancestor never makes a control unreachable.
3. A scrolling list or content pane retains at least 120 CSS px of height. Form fields and
   floating menus keep their own sizing contracts.
4. Sibling regions do not overlap. A page's sticky bars leave the content they frame reachable.
5. A menu, combobox, or popover opened inside a dialog fits the viewport or flips and scrolls
   within it. The document never scrolls horizontally.

The short-window visual project checks representative dialogs from every modal size class
at 1280×580. Geometry checks cover chrome, scrolling panes, and sibling regions.

### Canonical breakpoints

Two viewport breakpoints exist, and they mark the tier boundaries:

```css
@media (width < 1200px) { /* Compact and below */ }
@media (width < 960px)  { /* Narrow */ }
```

- The floor of 720px is a testing gate rather than a breakpoint. There is no `@media` for it,
  because nothing new happens below Narrow, and it is the last width at which Narrow still has
  to look right.
- The top bar's wordmark leaves at 800px, the one other viewport breakpoint. At 950px the search
  field has room beside it, and at 720px it has none.
- No other viewport breakpoint value is allowed. A component whose available width is decoupled
  from the viewport by a variable sibling, such as content next to a collapsible rail, may use a
  container query instead, with a threshold derived from the same tiers, meaning the tier
  boundary minus the fixed chrome it sits beside, and a comment stating the derivation.
- Media queries live in the component's own CSS file, under the same ownership rules as
  everything else, in the `states` layer where they toggle the presentation of an existing
  component.
- Adaptation is CSS only. Never render a second DOM variant for a narrow width. HTMX partials
  stay single-source, hiding is `display: none`, and stacking is a grid change.

### Hard invariants (all supported widths)

1. The document never scrolls horizontally. Only designated scroll surfaces may: the media
   table wrapper, modal bodies as described below, log and CLI viewers, and `<code>` and
   `<pre>` wells. Everything else shrinks, wraps, truncates, or sheds. A page-level horizontal
   scrollbar at 720px or wider is a bug.
2. Nothing bleeds outside its container. Every unbroken string of user data, meaning file
   paths, URLs, IDs, filenames, and error messages, carries an explicit overflow strategy:
   - wrap, with `overflow-wrap: anywhere`, for a path or URL in a status readout,
   - truncate, with `text-overflow: ellipsis` and the full value in a `title` attribute or
     tooltip, or
   - scroll, with `overflow-x: auto` on the enclosing well, for a log excerpt or code sample.
   A bare `white-space: nowrap`, or a bare `<code>`, on user data with none of the three is a
   bug.
3. A shrinkable track is allowed to shrink. A grid track holding shrinkable content uses
   `minmax(0, …)`, and a flex child that has to shrink gets `min-width: 0`. A bare `1fr`, or
   the default flex min-content size, is what pushes a container open. A `0`-floor track
   combined with `overflow-wrap: anywhere` shreds text into one-character lines, so where text
   has to stay readable, floor the track at a sensible minimum such as `minmax(12ch, 1fr)`
   instead of `0`.
4. A fixed-height clipped band sheds rather than clipping. A region with a fixed height and
   `overflow: hidden`, such as the media detail band, hides lower-priority content through
   explicit rules so that what remains fits. Content that wraps to a second line and is cut off
   by the band edge is a bug, because the wrapped line either fits or was supposed to be
   hidden.
5. Units and labels stay attached. A value and its unit suffix (`200` and `MB`), an icon and
   its count, and a label and its control wrap or hide as one unit, and never split across a
   container edge.
6. Hidden is not unreachable. When shedding chrome, an element that is the only route to a
   function may collapse to an icon, with `title` and `aria-label`, and never disappears. An
   element that only displays information, such as a diagnostic or a decorative count, may
   vanish.

### Shedding priority

When a strip has to give up width, shed in this order, first listed first:

1. Diagnostics and decoration: the memory widget's figure, render-time footers, ambient counts.
2. A redundant text label becomes icon-only. The icon has to exist already, and it gains a `title`.
3. Secondary metadata: file-fact chips, studio, and status badges.
4. Secondary actions, collapsed into an overflow or kebab menu.
5. Primary actions and navigation, which are never shed within the supported range.

The media detail band is the worked example. It sheds in this fixed order, and the later an
item appears here, the longer it survives:

1. the tab summaries, the tab counts, and the ID numbers, below 1200px
2. the ratings, the title tags, and the ID chips (TVDB, TMDB, IMDb, and MusicBrainz), below 960px
3. the title and the location, which truncate with an ellipsis rather than hide. Below 960px
   the full band's lines run under the links: the title's ends in the tools, the facts' in the
   connections, and the location takes the whole width
4. the connections (Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby) and the two tools, which are
   never shed.

The connections and the tools are the band's actionable content, and every site stays one click
away in the sheet's Links pane. At the floor, a row's detail band is the title, the location,
the connections, and the tools, which is correct.

### The top bar

The top bar holds the brand, the search box, the alerts, and five controls that always show, which
are Tasks, Settings, the memory widget, Help, and the power widget. An alert is a link to a page of
Tabularr's own, and it shows at every count: its icon alone while nothing waits there, and its icon,
its short name, and its count while something does, so a page takes room for its words only while
it needs a person. Tasks follows the same rule, its icon alone while nothing runs and its name and
its count while something does. The health badge and the Read only and Not encrypted marks are
alerts too, and they show only while their state holds. The page of a feature that is turned off,
such as New Subtitles while List New Subtitles is off, has no alert, because
`TopbarCounts::alerts()` drops it from the list the bar reads. Metadata Matches stays while Match
Titles by Name is off whenever any of its areas has something waiting, because its areas of Episode
Matching and Media Server Matching need a person whether matching is on or off. Its count is what
waits in the area its overview suggests, and its link opens the overview. A save that turns a
feature on or off, on its Settings page or on Setup's Features step, refreshes the bar at once in
every open tab, through the `topbar.pages.changed` Mercure event and, in the tab that saved,
through the `topbar-pages-changed` body event its answer names, which the alerts always follow.

When the bar is short of room, it gives way in this order: the alerts where nothing waits fold
into the three-dot More Pages button, the alerts where something waits drop their names, the
marks drop their words, every alert folds into More Pages, Tasks and Settings drop their names,
the brand shows only its mark, the memory widget shows only its icon, and in the desktop app Back,
Forward, and Reload leave the bar, as they do below 960 pixels, because Alt+Left, Alt+Right, and F5
still do what they do. What waits stays in the bar longest, Tasks and Settings never fold, and each
control keeps its name as its tooltip and its accessible name. The More Pages button shows only
while an alert has folded into it, and its menu lists the folded pages, each row with the page's
icon, its full name, and its count or None waiting.

The bar takes the first of those steps that leaves the search box 340 pixels, or 280 in the desktop
app, whose window buttons and Back, Forward, and Reload take room a browser does not spend. An
inline script right after the bar in `layout.php` measures it before the first paint, so the bar is
drawn once at its step and never jumps, and it measures again when the window's width changes and
when anything in the bar changes, such as a count that arrives. The steps are the bar's
`data-fit-steps`, which `layout.css` reads, and no media query decides them. The More Pages button
shows the sum of the counts only once every alert has folded into it, so a count never shows twice,
and its tooltip then lists each count on a line of its own. While only the alerts where nothing
waits have folded, it is named More Pages alone, because nothing it holds waits. The partial
renders both names, and the script after the bar gives the button the one its step needs. An open
More Pages menu closes when the bar hides its button, as a wider window does, because it would
otherwise hang from nothing and show no row. An
alert, a row of the More Pages menu, and each line of the button's tooltip are named by the page's
name and its count alone, such as "New Subtitles, 16 waiting" or "Staged Files, none waiting", and
the tooltip of an alert is that same name, so a screen reader hears the page once and never again
as a description. Every count in the bar carries its thousands separator through `CountFormatter`,
in the text, the tooltip, and the accessible name.

A page of Tabularr's own is added in one place. It is a case of `App\Web\Config\AppDestination` with
the name of its count in `waitingName()` and the body events that change the count in
`countEvents()`, which makes it an alert page, and an arm in the private `countOf()` of
`App\Web\Services\TopbarCounts` that reads the count. The alerts list each page's events
once in their `hx-trigger`, so an event two pages share, such as the `scan-state-changed` that
Metadata Matches and New Subtitles both follow, fetches the counts once. The bar's alert and the
More Pages menu's row both read that case, the bar with its `shortLabel()` and the menu and the
tooltips with its full `label()`. Nothing in the bar or the menu is written by hand for one page.
The search box finds media in the media table and offers no page, because each page has a search
of its own.

### Component rules

- Tables: the media table is a designated horizontal-scroll surface and scrolls sideways by
  design, with a pinned column, at every width. Do not try to reflow it. Other row-grids, such
  as task history and CRUD lists, either fit or restack into cards at Narrow, and a restacked
  row hides its column-header strip, because grid headers floating over stacked cards is a bug,
  and defines an explicit cell order, so cells never scatter into the sparse diagonal a bare
  `grid-column` collapse produces.
- Modals fit. The shell, meaning the header, the close button, and the footer actions, always
  fits the viewport. A dense layout gives up its second pane before its content: the pane folds
  to a rail that opens over the rest, as Edit Subtitles' preview and its list do, or a button
  shows it in place of the first, as the Tracks Preset Builder's Result does. A dense row moves
  what is only read to a line under the fields that are edited, as Edit Tracks' rows do, under
  the same column heads, and that line follows the columns of the fields above it, so Edit
  Tracks' codec starts under the language field and its pills under the title field, and a list of rows of controls restacks, as the
  [shared builder](#shared-builder)'s do. Crushing a wide grid to fit is never the answer. A layout not reworked
  this way pans: its `.modal-body` is a horizontal scroll surface (`overflow-x: auto`) whose
  content keeps the `--modal-*` width it was designed at.
- Settings pages: at Narrow the settings nav collapses to an icon rail, where the icons exist,
  the labels hide, and each item carries a `title`, and `.settings-row` stacks the label above
  the control. Unit suffixes, path readouts, and status `<code>` values follow invariants 2 and
  5.
- Popovers, dropdowns, and tooltips clamp to the viewport, with `max-width` against `100vw`
  minus a gutter, and let inner content scroll, because a hover panel wider than the window is
  a bug. The scroll goes on an inner region, never on the popover's own root, and never on any
  ancestor between the popover and the page. A popover is an absolutely positioned child of the
  control that owns it, so a single `overflow` anywhere up that chain clips it out of
  existence. Even on the root it is wrong, because a hover panel's bridge, the pad that spans
  the gap between control and panel so the pointer does not cross dead space and drop
  `:hover`, sits outside the root's box. If a row of controls needs containment at Narrow, put
  it on the shrinkable children and leave the row itself visible.
- Topbar: it gives way in the steps that [The top bar](#the-top-bar) lists, and the system menu
  and the primary nav buttons survive to the floor. Below 800px the brand is its mark alone. At
  Narrow the desktop app's own title bar shows the brand as its mark alone, and its Back,
  Forward, and Reload leave, because Alt+Left, Alt+Right, and F5 still reach them. The search
  placeholder shows the full hint only where the field holds all of it with 8px to spare, Search
  elsewhere, and none where Search would be cut off. The page arrives with Search, so a field the
  script has not measured never shows the full hint cut off. While the focus is in it, a field with less room opens to
  568px over the buttons after it, and Escape gives the room back. Its list is as wide.

### Verification

Every UI change is checked at three gates: 1200, 960, and 720px of viewport width, which are
the Full boundary, the Narrow boundary, and the floor. "Looks fine maximized" is not
verification. Check with real data, meaning long titles, deep paths, and every connection chip
present, because an overflow bug hides behind a short fixture string.

`node tools/css-style-fingerprint.mjs overflow` opens the fingerprint's surfaces at 1440, 1199,
960, and 720px in both themes and reports every element that reaches past the edge of its
nearest clipping or edge-drawing ancestor, and the document scrolling sideways. It exits 1 on a
finding. `npm run lint:css` runs it with `--quick`, a short list of surfaces in the light
theme. An element that escapes its container on purpose, or a container that clips on purpose,
is listed in the tool with its reason.

---

## Auditing Checklist

Use these as search targets to find violations. Anything matching a pattern below probably violates the guide.

Hard-coded colors, which should be tokens:

- Raw hex in component rules: regex `#[0-9a-fA-F]{3,6}` outside the `:root`/theme blocks and the documented status/file-icon exceptions.
- Raw `rgba(` / `rgb(` for theme colors instead of `--backdrop`, `--shadow`, or accent/danger tints.
- Any `color-mix()` or relative color of a theme color in a component stylesheet. Use the role token for the use case. `node tools/css-color-roles.mjs --report` lists every one.

Radius drift:

- Buttons with `border-radius: var(--radius-sm)` (standard is `var(--radius-lg)`).
- Any `border-radius` value not using a `var(--radius-*)` token (raw `px` values).

Spacing drift:

- Odd padding/gap values (e.g. `7px` on non-icon elements, `13px`, `9px`) not on the scale.

Semantic mismatch:

- Green used for errors, accent used for destructive actions, danger used for success, etc.
- New modal backdrops not using `--backdrop`.
- Bespoke modal markup not reusing the shared `.modal-*` shell / `modal-slide-in`.
- An action row with two solid fills, a commit that is not its last button, or a bare `.btn`
  in a `.modal-footer`. See [Dialog actions](#dialog-actions).

Focus and disabled states:

- Inputs missing the standard focus ring (`box-shadow: var(--ctl-focus-shadow)` + accent border).
- A disabled control that keeps its tone or fades with opacity, or a disabled field without
  `--ctl-disabled-opacity` and `cursor: not-allowed`.

Theming:

- A required primitive missing from a theme that cannot safely inherit the light fallback.
- A derived token copied into a theme, or a role override added without a deliberate theme-specific visual difference.
- Any use of `--ctl-hover-wash`, `--ctl-hover-base`, `--ctl-danger-wash`, `--accent-mix`, or `--btn-hover-overlay`, none of which exist, because a hover uses `color-mix()` through `--ctl-bg-hover`.
- A control referencing `--accent`/`--bg-elevated`/`--border` directly for its fill/hover instead of the `--ctl-*` role tokens.
- A form field (input/select/textarea) referencing `--bg-main`/`--border`/`--accent` directly instead of the `--ctl-*` role tokens.
- A field with a hand-coded `height`/`width`/`padding`/`border-radius` that duplicates a `--ctl-*` geometry token, or an inline `style="width:NNpx"` on an input.
- A field missing the standard focus ring, or an invalid state using a bespoke color instead of `--ctl-invalid-*`.
- A native checkbox/radio without `accent-color: var(--ctl-check-accent)`, or a hand-built custom checkbox that should be the native element.
- A labeled-field row whose label is uppercase (labels are title case; only section banners are uppercase).
- A two-column modal body or field-group grid using a bare `1fr` instead of `minmax(0, 1fr)`.
- A hand-written `linear-gradient(var(--accent…), …)` hover on a button or component (should be `var(--ctl-bg-hover)` or an item state).
- `data-theme` assumed on `<body>` (it is on `<html>`).
- Component colors that won't re-theme (literal hex).

Z-index:

- Arbitrary z-index values outside the documented ladder.

Responsive rules (see [Responsive Behavior](#12-responsive-behavior--minimum-window-size)):

- Any `@media (width …)` value other than `< 1200px` / `< 960px` (legacy 1000/900/820/800/760/680/640/560 rules should migrate when touched).
- `white-space: nowrap` on an element that renders user data (paths, titles, URLs) with no truncate/scroll strategy.
- A grid/flex layout whose tracks can't shrink (bare `1fr`, missing `min-width: 0`) inside a width-constrained container.
- A fixed-height `overflow: hidden` band with no shedding rules for its wrapping content.
- A modal that lets its internal grid crush below its design width instead of scrolling its body.
- A page-level horizontal scrollbar at any width ≥ 720px.

Page layout:

- Chrome (toolbar, header, action bar) given a card/island treatment (`--bg-surface`/`--bg-elevated` + border + radius) instead of sitting naked on `--bg-main`.
- Primary content (table / list / settings body) not wrapped in a `card`.
- A page body using a hard-coded `max-width` or a per-page token instead of `--page-body-width` (the full-bleed Media Table is the exception).
- Centering the settings content alone instead of the nav + content together (`body[data-layout="canvas"] .app-layout`).
- A settings `hr` / divider bleeding to the container edge instead of being inset by the container padding.
- An empty `.settings-action-bar` (CRUD pages should carry a `.settings-action-bar-note`).

Visual verification:

- Run `npm run test:visual` after changing tokens, themes, shared layout, modals, settings, the Media
  Table, or dense editor CSS.
- Treat a changed screenshot as a review prompt, not an automatic baseline update. Update baselines
  only after verifying the structural assertions and inspecting every changed image.
- The suite covers every settings page, the login page, the Media Table, and its detail panel, the
  task monitor, and the edit-tracks / task-picker / bulk-rename / filter-builder / column-builder /
  track-preset-builder modals, in the projects `playwright.config.mjs` lists. The settings
  list comes from the rendered catalog: `tests/Visual/settings-pages.js` reads the `settings-nav`
  block generated by `SettingsDestination` in `layout.php`. A new catalog case gets a test
  and fails on its missing baseline. It also has to have a view file in
  `src/Web/Views/pages/settings/`, and has to appear in the sidebar the browser renders; the two
  coverage tests in `settings-pages.spec.js` report the disagreement.
- Something on the page that differs between two runs gets `data-visual-nondeterministic` in
  the view, and never a new selector in the spec. A selector in the spec goes stale unseen when
  the app renames its class, and the suite then photographs what it was meant to hide.
  The attribute has three forms, documented in `tests/Visual/visual-helpers.js`. Bare hides the
  element, where the content varies and the box does not. `="text"` pins a variable-length
  string to a constant clipped box in transparent ink, for a path, a size, or a commit hash,
  because hiding one is not enough when a longer one reflows what sits below it. `="value"`
  takes the ink out of a form control whose box the CSS already fixes. Anything that can be
  pinned at the source instead, such as a date format, a row count, or a preset ID, belongs in
  `tests/Visual/prepare-fixture.php` rather than behind the attribute.
- Six settings pages paint a placeholder and fetch their real contents on `hx-trigger="load"`.
  `preparePage()` waits for HTMX to go quiet, meaning nothing in flight and no request started
  or finished for 300ms, rather than for `.htmx-request` to be absent, which is true for a
  moment before the first request starts. A new page that swaps itself in needs nothing
  added; name it in `SETTINGS_PAGE_OPTIONS` only when you want a positive assertion that a
  particular card filled.
- A fixture file that has to exist on disk is photographed through a client-path alias rather
  than at its real path. Two `media_files` rows carry real, empty files, because the bulk-rename
  dialog drops anything `is_file()` cannot find, and the fixture may write only inside its own
  data root in the checkout. The Media Table prints each file's directory, so without the alias
  `media-table.png` and `media-detail-panel.png` would match only in the worktree that made
  them. `prepare-fixture.php` maps that directory to the client root `V:` through Path
  Translation and pins `ui.path_display` to `client`, so the folder header reads
  `V:\Series\ANIME\…` everywhere while `data-path`, `is_file()` and every value the app reads
  back stay the real server path. The synthetic `/srv/library/media/…` paths stay unmapped, so
  one picture carries both path forms. A new on-disk fixture file belongs under
  `VisualFixtureSeed::MEDIA_MOUNT_DIR`, and `VisualFixtureSeedTest` fails one that is not.
- Fixture rows live in `tests/Visual/VisualFixtureSeed.php`, which `VisualFixtureSeedTest` runs
  against a freshly migrated schema on every `composer test`, so a migration that renames a column
  the fixture writes fails there rather than the next time someone regenerates a baseline. Seed
  enough rows that the page renders populated: an empty-state screenshot is a picture of a heading
  and a disabled button.
- Nothing may fire on a timer while the suite runs, so `prepare-fixture.php` seeds the built-in
  system schedules itself and switches them off. A schedule left to the background runner would
  fire during a run, write logs into the folder Settings → Logs photographs, and print a next-run
  time that differs from one day to the next.
- Each worker's server binds the port `tests/Visual/fixture-port.mjs` derives from the checkout
  path, as TESTING.md "The visual suite" describes. On Windows an outbound connection can hold
  any port in the dynamic range, and the run then fails with `Process from config.webServer was
  not able to start`. `VISUAL_PORT` names another port.
- `pretest:visual` builds the help pages into `help/` with `tools/build-help.php` before it seeds
  the slots, so the Help page photographs the page list an installed app shows. A change to a
  guide or a manual page moves that baseline.
- Run it through npm rather than `npx playwright test` directly, because `pretest:visual`
  reseeds the fixture, and a run started against a fixture database a killed run left behind
  hangs on the first `page.goto` with no error. An interrupted run is retried through npm for the
  same reason.
- Roughly one navigation in twenty never completes: `page.goto` does not resolve
  even though the document reached `networkidle`, `document.readyState` stays `"loading"`, and no
  request is outstanding. It reproduces with a bare `page.goto` against the fixture server and
  nothing else, so it is the built-in PHP server rather than the specs. That is what `retries: 1`
  in `playwright.config.mjs` is for, and the only thing it is for, because over 136 navigations a
  pass would otherwise almost never come back green. A retried test is reported as `flaky`, and
  flaky here means that stall and nothing else, because a screenshot that differs fails the
  second attempt too. If a test goes flaky on something other than `page.goto` timing out, treat
  it as a real defect rather than as this.
