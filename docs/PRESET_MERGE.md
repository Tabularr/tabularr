---
covers:
  - src/Web/Views/partials/media-table/builder-merge-entry.php
  - src/Web/Views/partials/media-table/builder-merge-footer.php
  - src/Web/Views/partials/media-table/builder-merge-view.php
  - web/assets/js/app/preset-merge.js
  - web/assets/js/app/preset-merge-rules.js
---

# Merge presets

Merge Presets is a view of the column and style builders. It saves several saved presets as one
new preset, and the parts stay. A filter preset has no merge, because nothing says whether two
filters join with AND or OR.

`preset-merge-rules.js` holds what a merge contains, as pure functions. `preset-merge.js` draws
the view and saves. The result goes through the builder's own save endpoint, so it is a preset
like any other: defaults, tag workspaces, Hide Preset, exports, and settings bundles need nothing
of their own for it.

## What a merged preset holds

Every saved style preset can be a part, Tabularr Default included, because no style preset is built
in. A merged style preset holds every part's styles in the merge order, turned off ones included, and
each style keeps every key it had. A style whose ID an earlier part has takes a new ID, because
the builder finds a style by its ID.

That is what makes a merge draw what its parts drew. `StyleEvaluator` tries the styles of a value
in the order of the active presets and then in row order, and stops at the first match, so it
reads one preset of joined styles as it reads the presets one after another.
`MergedStylePresetTest` compares the two over the shipped templates, in both orders.

A merged column preset follows these rules.

| Of a column | Comes from |
|---|---|
| Place, width, format, name, wrap, and highlight | The first part that holds it |
| Shown or turned off | Shown when any part shows it |
| Pin | The first part alone. The app keeps pins in one block at the left |
| Sort | The first part that sorts by a column it shows, wherever that column stands |

## When the order matters

`styleOverlaps()` finds each pair of parts whose styles can mark a value of the same column. It
leaves out a style that is turned off, and two styles on different numbered tracks of a column that
has tracks. The view names each pair and the part that comes first. Parts with no such column draw
the same in every order, and the view says so.

Two styles on one column can still test for values that never meet, so a named pair is one the
order can decide rather than one it always does.

## The view

- The preset the builder edits starts checked. Checking another puts it last.
- A checked preset moves by its handle, or by Alt and an arrow key on the handle.
- The result is drawn by the builder's row renderer, read-only, under a heading for each part.
- The builder's rows are set aside as the view opens and come back on Back. An unsaved edit of a
  part is left out of the merge, and the view says so.
- Hide the Originals starts on, so the message after the save names each original it hid and the
  menu it left, the Columns menu or the Styles menu, because a person who did not see the switch
  would otherwise find presets gone from the menu with no word of why.

A merge can also move a part past a preset that is no part. All Styles tries the presets the menu
lists, oldest first, so with the originals hidden the merged preset comes last there. A table that
shows styles by name tries it where its first part stood. `reorderedPairs()` finds each pair that
changes places and shares a column, and the view names it before the save.

After a save the table shows the merged preset in place of its parts. A merged style preset takes
the first part's place among the active styles. A table on All Styles, one that shows none of the
parts, and a tab that holds column changes of its own keep what they show. The builder then opens
the merged preset, or returns to its unsaved edit.

Closing the builder while the save runs leaves the save running, and what the builder shows when it
ends is left alone.

The save runs the checks of PRESET_TEMPLATES "Preset checks" and its limits. The parts come from the
presets the server listed, which hold only what those checks know, and the view names a part that
lost something.

A failed save changes nothing and leaves the view open. Each original is hidden by its own
request after the save, and the ones that could not be hidden are named.
