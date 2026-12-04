/**
 * Stylelint configuration for the Tabularr CSS codebase.
 *
 * Mirrors the ESLint config pattern (eslint.config.mjs).
 * CSS architecture: docs/STYLE_GUIDELINES.md.
 *
 * Key enforced rules:
 *  - No raw hex colors outside tokens.css.
 *  - Custom properties must be kebab-case.
 *  - Color functions use modern notation.
 */

module.exports = {
    extends: ["stylelint-config-standard"],

    rules: {
        // ── Color enforcement ──────────────────────────────────────
        // No raw hex outside tokens.css (overridden below)
        "color-no-hex": true,

        // Modern color-function notation (no legacy commas)
        "color-function-notation": "modern",

        // Component colors must be expressed through theme/role tokens. Raw
        // color functions belong in tokens.css (theme files are ignored below).
        "function-disallowed-list": ["rgb", "rgba", "hsl", "hsla", "oklch"],

        // If a value is already part of a design scale, consume the token so
        // future theme/system changes propagate to every component.
        "declaration-property-value-disallowed-list": {
            // A radius is a --radius-* token, so no corner is a length written out.
            "/^border(?:-[a-z]+)*-radius$/": ["/(?:^|[\\s(,])(?:\\d*\\.)?\\d+(?:px|rem|em)/"],
            "font-size": ["/^(?:\\d*\\.)?\\d+(?:px|rem|em)$/"],
            "/^(?:padding(?:-(?:top|right|bottom|left))?|margin(?:-(?:top|right|bottom|left))?|gap|row-gap|column-gap|inset|top|right|bottom|left|width|min-width|max-width|height|min-height|max-height)$/": ["/var\\(--radius-/"],
        },

        // The browsers read no `border-bottom-radius`, so a declaration of one sets nothing.
        "property-disallowed-list": [
            ["/^border-(?:top|right|bottom|left)-radius$/"],
            {message: "Set the two corners, such as border-bottom-left-radius, or border-radius"},
        ],

        // ── Custom property naming ──────────────────────────────────
        "custom-property-pattern": [
            "^([a-z][a-z0-9]*)(-[a-z0-9]+)*$",
            {message: "Custom property must be kebab-case (e.g. --bg-main, --radius-lg)"},
        ],

        // ── BEM-friendly class naming ──────────────────────────────
        // Allow BEM double-dash modifiers and double-underscore elements
        "selector-class-pattern": [
            "^[a-z][a-zA-Z0-9]*((-{1,2}|__)[a-z][a-zA-Z0-9]*)*$",
            {
                message:
                    "Class selector must be kebab-case or BEM (e.g. .nav-link, .nav-link--active, .nav-link__icon)",
            },
        ],

        // Keep feature selectors shallow enough that state and override layers
        // can change them without escalating specificity.
        "selector-max-specificity": "0,4,1",

        // A `:has()` rule's cost depends on each engine's invalidation, and one over the media
        // table made the Linux window 10 to 20 times slower. A sibling selector, a rendered
        // class or one the changing script sets replaces it (docs/STYLE_GUIDELINES.md).
        "selector-pseudo-class-disallowed-list": [
            ["has"],
            {
                message: "Use a sibling selector or a class the markup or script sets instead of :has()",
            },
        ],

        // Important declarations are exceptional. A focused disable comment
        // must explain each external or inline-style boundary that requires one.
        "declaration-no-important": true,

        // Safari reads `user-select` only with the prefix until 27.3, and `backdrop-filter` until
        // 18, above the browser floor of 17. Each carries its `-webkit-` twin first
        // (CODING_STANDARDS "The browser floor"), and no other prefix is written.
        "property-no-vendor-prefix": [
            true,
            {ignoreProperties: ["-webkit-user-select", "-webkit-backdrop-filter"]},
        ],

        // ── Suppressed: formatting / noise ─────────────────────────
        // The codebase uses compact comment formatting; these are not bugs
        "comment-whitespace-inside": null,
        // Descending-specificity is normal for interactive state overrides
        "no-descending-specificity": null,
        // Existing formatting quirks — not blocking issues
        "declaration-empty-line-before": null,
        "comment-empty-line-before": null,
        "rule-empty-line-before": null,
    },

    // ── Overrides ──────────────────────────────────────────────────
    overrides: [
        {
            // tokens.css is the single file permitted to define raw hex values
            files: ["web/assets/css/app/tokens.css"],
            rules: {
                "color-no-hex": null,
                "function-disallowed-list": null,
            },
        },
        {
            // A title tag chip derives its Colorful fill and icon from its own tag color with a
            // relative oklch(), and a token in tokens.css resolves on the root rather than per chip.
            // The tile of a title with no poster takes its hue from the title's name the
            // same way, for the same reason.
            files: ["web/assets/css/app/tag-chip.css", "web/assets/css/app/media-panel.css"],
            rules: {
                "function-disallowed-list": ["rgb", "rgba", "hsl", "hsla"],
            },
        },
        {
            // The website's one stylesheet and the preset pages' beside it. The first declares its own tokens, and SiteTokensTest holds
            // them to the app's. The app's size and radius scales do not exist there, its
            // colors are written as the app's theme files write them, and its rules sit one
            // per line as the mockups wrote them.
            files: ["site/public/assets/**/*.css", "presets/public/assets/**/*.css", "presets/preview/**/*.css", "feedback/public/assets/**/*.css"],
            rules: {
                "function-disallowed-list": null,
                "declaration-property-value-disallowed-list": null,
                "declaration-block-single-line-max-declarations": null,
                "lightness-notation": null,
                "hue-degree-notation": null,
                "alpha-value-notation": null,
            },
        },
    ],

    // ── Ignored files ──────────────────────────────────────────────
    ignoreFiles: [
        "web/assets/css/app.css",       // retired monolith (1-line comment only)
        "web/assets/css/app.css.bak",   // backup copy
        "web/assets/css/themes/**",     // theme files — raw colors by design
        "node_modules/**",
        "vendor/**",
        "**/*.min.css",
    ],
};
