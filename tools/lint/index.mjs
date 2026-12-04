/**
 * The plugins `eslint.config.mjs` loads, resolved from this package rather than the root.
 *
 * `typescript-eslint` reads types with the TypeScript installed beside it. The root package
 * carries TypeScript 7 for `tsc` and the comment-sweep tokenizer, which is outside the parser's
 * peer range, so this package has its own lockfile and its own TypeScript 6. The root's
 * `postinstall` runs `npm ci` here, and the root keeps the `eslint` that `npx eslint .` runs.
 */

export {default as globals} from "globals";
export {default as tseslint} from "typescript-eslint";
export {default as stylistic} from "@stylistic/eslint-plugin";
