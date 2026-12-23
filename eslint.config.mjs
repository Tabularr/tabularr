// The plugins come from tools/lint/, which pins the TypeScript the type-aware rules read.
import {globals, tseslint, stylistic} from "./tools/lint/index.mjs";
import tabularr from "./tools/eslint-rules/index.mjs";

export default tseslint.config(
    {ignores: [
        "dist",
        "build",
        "node_modules",
        "vendor",
        "package",
        // Cargo's build output for the desktop shell. Gitignored, but eslint has its own
        // list, and tauri-build generates JavaScript in there.
        "desktop/target/**",
        ".worktrees",
        ".claude/worktrees/**",
        // What `npm run test:visual` leaves behind. Both are gitignored, but eslint keeps its own
        // list, and the HTML reporter writes a bundled third-party trace viewer into
        // playwright-report/.
        "playwright-report/**",
        "test-results/**",
        "**/*.min.js",
        "**/*.d.ts",
        "web/assets/js/jassub*",
        "web/assets/js/libbitsub.js",
        // The vendored libbitsub build and its wasm binding, carried so an upgrade is a file
        // copy. PlayerVendoringTest holds them to what they are.
        "web/assets/js/libbitsub/**",
        // Shaka Player, vendored the same way. Its bundle is *.min.js and already ignored
        // above; the directory entry is what keeps a future non-minified file out too.
        "web/assets/shaka/**",
        "web/assets/js/libpgs-js.js",
        // The comment-sweep guard's fixtures. One of them is JavaScript that does not
        // tokenize, which is the input CommentOnlyDiffTest asserts the guard reports as an
        // error, and eslint reads the same file as a parsing failure of its own.
        "tests/Fixtures/CommentOnlyDiff/**",
        // UiCapitalizationTest reads this file as data containing invalid UI text.
        "tests/Unit/Web/Views/data/ui-capitalization/banned-shapes.js",
        // HoverOverlapTest reads this file as data, by line, and its constants are never used.
        "tests/Unit/Web/Views/data/hover-overlap/**",
    ]},

    // Base recommended configs
    tseslint.configs.recommended,           // or .recommendedTypeChecked if you want stricter type-aware rules
    // tseslint.configs.stylistic,          // optional: nice stylistic TS rules

    {
        files: ["web/assets/js/**/*.{js,ts,mjs,cjs}"],
        // A `var` is function-scoped and hoisted, so a closure made in a loop shares one
        // binding and a name declared twice is one variable. `let` and `const` are block-scoped,
        // and `const` tells a reader the binding never changes.
        plugins: {"tabularr": tabularr},
        rules: {
            "no-var": "error",
            "prefer-const": "error",
            // Help is the app's own tooltip, and a native title is only for a value a reader
            // sees clipped, set through app/value-title, which is the one module exempt below.
            "tabularr/no-native-title": "error",
        },
    },

    {
        // The one module that sets a native title, for a clipped value, and writes its mark.
        files: ["web/assets/js/app/value-title.js"],
        rules: {"tabularr/no-native-title": "off"},
    },

    {
        // The website's scripts are plain browser scripts, with no module and no build step.
        files: ["site/public/assets/**/*.js", "presets/public/assets/**/*.js", "feedback/public/assets/**/*.js"],
        languageOptions: {
            sourceType: "script",
            globals: {...globals.browser},
        },
        rules: {
            "no-var": "error",
            "prefer-const": "error",
            "no-undef": "error",
        },
    },

    {
        files: ["web/assets/js/app/**/*.{js,ts,mjs,cjs}"],
        languageOptions: {
            globals: {...globals.browser, ...globals.node},
            parserOptions: {
                project: "./tsconfig.json",
                tsconfigRootDir: import.meta.dirname,
            },
        },

        plugins: {
            "@stylistic": stylistic,
            // This repository's own rules, in tools/eslint-rules/.
            "tabularr": tabularr,
            // No need to manually add @typescript-eslint here — tseslint.configs.* already does it
        },

        rules: {
            // Override / fine-tune typescript-eslint rules
            "@typescript-eslint/no-unused-vars": ["error", {
                argsIgnorePattern: "^_",
                varsIgnorePattern: "^_",
            }],
            "@typescript-eslint/no-explicit-any": "error",
            "@typescript-eslint/consistent-type-imports": "error",
            "@typescript-eslint/no-floating-promises": "error",
            "@typescript-eslint/await-thenable": "error",
            "@typescript-eslint/no-misused-promises": "error",

            // Stylistic rules
            "@stylistic/semi": ["error", "always"],
            "@stylistic/quotes": ["error", "double", {avoidEscape: true}],
            "@stylistic/comma-dangle": ["error", "always-multiline"],

            // General rules
            "eqeqeq": ["error", "always"],
            "curly": ["error", "all"],
            "no-console": ["warn", {allow: ["warn", "error"]}],
            "no-debugger": "error",
            "no-alert": "error",

            // The server renders this app's HTML. Where a module builds markup instead, a
            // value it interpolates is parsed as markup, so it is escaped or it says in its
            // name that it is already HTML.
            "tabularr/no-unescaped-html-interpolation": "error",

            // The three shapes the Content Security Policy refuses. An `on*=` attribute and
            // a string compiled at runtime are both `script-src` refusals, and both fail
            // where nobody is looking: the handler when the control is pressed, and the
            // compile inside whatever catch the caller wrapped it in.
            "tabularr/no-inline-handler-in-markup": "error",
            "tabularr/no-direct-csrf": "error",
            "tabularr/no-response-json": "error",
            "tabularr/no-request-json-catch": "error",
            "no-eval": "error",
            "no-implied-eval": "error",
            "no-new-func": "error",
        },
    },
    {
        // These modules predate the checkJs migration and currently account
        // for hundreds of TypeScript errors. Keep the exception explicit so
        // new suppressions still fail the repository-wide rule.
        files: [
            "web/assets/js/app/title-template-input.js",
            "web/assets/js/app/title-template.js",
            "web/assets/js/app/track-editor-history.js",
            "web/assets/js/app/track-editor-modified.js",
            "web/assets/js/app/track-editor-staged-note.js",
            "web/assets/js/app/track-editor-ordering.js",
            "web/assets/js/app/track-editor-presets.js",
            "web/assets/js/app/track-editor-rows.js",
            "web/assets/js/app/track-editor-state.js",
            "web/assets/js/app/track-editor-title-format.js",
            "web/assets/js/app/track-editor.js",
            "web/assets/js/app/track-preset-builder.js",
        ],
        rules: {
            "@typescript-eslint/ban-ts-comment": "off",
        },
    },
);
