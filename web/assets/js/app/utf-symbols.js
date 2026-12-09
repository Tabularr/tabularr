import {iconSearchFields, searchIconsByWords} from "app/font-awesome-icons";

/**
 * The curated dictionary of UTF symbols the icon picker offers.
 *
 * Each entry carries a glyph, which is the character itself, its name, and a set of keywords
 * to search by. The name is the glyph's Unicode character name, or the flag's country for a
 * flag, which Unicode names only letter by letter. The first keyword is the label the picker
 * shows, and the rest say what the glyph shows and what people use it for. A flag is marked
 * `isFlag: true`, because it renders as it is and ignores the style color, which is correct
 * for a pre-colored glyph.
 *
 * A selection produces a `utf:` spec carrying the glyph, which the renderer outputs as a bare
 * text node, so it depends on no image and no icon font.
 *
 * @typedef {{glyph: string, name: string, keywords: string[], isFlag?: boolean}} UtfSymbol
 * @type {UtfSymbol[]}
 */
export const UTF_SYMBOLS = [
    // Arrows.
    {glyph: "→", name: "rightwards arrow", keywords: ["arrow", "right", "forward", "next", "east", "go"]},
    {glyph: "←", name: "leftwards arrow", keywords: ["arrow", "left", "back", "previous", "west", "return"]},
    {glyph: "↑", name: "upwards arrow", keywords: ["arrow", "up", "increase", "top", "north", "upload"]},
    {glyph: "↓", name: "downwards arrow", keywords: ["arrow", "down", "decrease", "bottom", "south", "download"]},
    {glyph: "↔", name: "left right arrow", keywords: ["arrow", "left-right", "horizontal", "swap", "width", "both"]},
    {glyph: "↕", name: "up down arrow", keywords: ["arrow", "up-down", "vertical", "swap", "height", "sort"]},
    {glyph: "⇒", name: "rightwards double arrow", keywords: ["arrow", "right", "double", "implies", "then", "result"]},
    {glyph: "⇐", name: "leftwards double arrow", keywords: ["arrow", "left", "double", "from"]},
    {glyph: "⇑", name: "upwards double arrow", keywords: ["arrow", "up", "double", "upload"]},
    {glyph: "⇓", name: "downwards double arrow", keywords: ["arrow", "down", "double", "download"]},
    {glyph: "⇔", name: "left right double arrow", keywords: ["arrow", "left-right", "double", "iff", "equivalent", "swap"]},
    {glyph: "↗", name: "north east arrow", keywords: ["arrow", "up-right", "northeast", "diagonal", "external", "open", "trend"]},
    {glyph: "↘", name: "south east arrow", keywords: ["arrow", "down-right", "southeast", "diagonal", "trend", "fall"]},
    {glyph: "↙", name: "south west arrow", keywords: ["arrow", "down-left", "southwest", "diagonal", "collapse"]},
    {glyph: "↖", name: "north west arrow", keywords: ["arrow", "up-left", "northwest", "diagonal", "corner"]},
    {glyph: "⟶", name: "long rightwards arrow", keywords: ["arrow", "right", "long", "mapsto", "next"]},
    {glyph: "⟵", name: "long leftwards arrow", keywords: ["arrow", "left", "long", "back"]},
    {glyph: "⬆", name: "upwards black arrow", keywords: ["arrow", "up", "filled", "upload", "bold"]},
    {glyph: "⬇", name: "downwards black arrow", keywords: ["arrow", "down", "filled", "download", "bold"]},
    {glyph: "⬅", name: "leftwards black arrow", keywords: ["arrow", "left", "filled", "back", "bold"]},
    {glyph: "➡", name: "black rightwards arrow", keywords: ["arrow", "right", "filled", "next", "bold"]},
    {glyph: "⇦", name: "leftwards white arrow", keywords: ["arrow", "left", "white", "outline", "back"]},
    {glyph: "⇧", name: "upwards white arrow", keywords: ["arrow", "up", "white", "outline", "shift", "keyboard", "uppercase"]},
    {glyph: "⇨", name: "rightwards white arrow", keywords: ["arrow", "right", "white", "outline", "next"]},
    {glyph: "⇩", name: "downwards white arrow", keywords: ["arrow", "down", "white", "outline", "download"]},
    {glyph: "↞", name: "leftwards two headed arrow", keywords: ["arrow", "left", "two-headed", "fast", "rewind"]},
    {glyph: "↠", name: "rightwards two headed arrow", keywords: ["arrow", "right", "two-headed", "fast", "forward"]},
    {glyph: "↟", name: "upwards two headed arrow", keywords: ["arrow", "up", "two-headed", "top"]},
    {glyph: "↡", name: "downwards two headed arrow", keywords: ["arrow", "down", "two-headed", "bottom"]},
    {glyph: "⇠", name: "leftwards dashed arrow", keywords: ["arrow", "left", "dashed", "back"]},
    {glyph: "⇢", name: "rightwards dashed arrow", keywords: ["arrow", "right", "dashed", "next"]},
    {glyph: "↩", name: "leftwards arrow with hook", keywords: ["arrow", "return", "back", "undo", "hook", "reply"]},
    {glyph: "↪", name: "rightwards arrow with hook", keywords: ["arrow", "return", "forward", "redo", "hook", "share"]},
    {glyph: "⤴", name: "arrow pointing rightwards then curving upwards", keywords: ["arrow", "curve", "up", "right", "share", "jump"]},
    {glyph: "⤵", name: "arrow pointing rightwards then curving downwards", keywords: ["arrow", "curve", "down", "right", "insert", "drop"]},
    {glyph: "↺", name: "anticlockwise open circle arrow", keywords: ["arrow", "circle", "counterclockwise", "undo", "rotate", "refresh", "reload", "again"]},
    {glyph: "↻", name: "clockwise open circle arrow", keywords: ["arrow", "circle", "clockwise", "redo", "rotate", "refresh", "reload", "again", "sync"]},
    {glyph: "↵", name: "downwards arrow with corner leftwards", keywords: ["arrow", "return", "enter", "newline", "carriage", "line break"]},
    {glyph: "⏎", name: "return symbol", keywords: ["arrow", "return", "enter", "keyboard", "line break", "newline"]},
    {glyph: "➤", name: "black rightwards arrowhead", keywords: ["arrow", "right", "wedge", "pointer", "send", "go", "play"]},
    {glyph: "➥", name: "heavy black curved downwards and rightwards arrow", keywords: ["arrow", "right", "wedge", "heavy", "send", "reply"]},
    {glyph: "➢", name: "three-d top-lighted rightwards arrowhead", keywords: ["arrow", "right", "triangle", "pointer", "send", "go"]},
    {glyph: "➣", name: "three-d bottom-lighted rightwards arrowhead", keywords: ["arrow", "right", "triangle", "pointer", "heavy", "send", "go"]},
    {glyph: "↤", name: "leftwards arrow from bar", keywords: ["arrow", "left", "bar", "start"]},
    {glyph: "↦", name: "rightwards arrow from bar", keywords: ["arrow", "right", "bar", "mapsto", "end"]},
    {glyph: "⇸", name: "rightwards arrow with vertical stroke", keywords: ["arrow", "right", "bar", "long", "skip"]},
    {glyph: "⇱", name: "north west arrow to corner", keywords: ["arrow", "up-left", "corner", "home", "start"]},
    {glyph: "⇲", name: "south east arrow to corner", keywords: ["arrow", "down-right", "corner", "end"]},
    {glyph: "⬉", name: "north west black arrow", keywords: ["arrow", "up-right", "white", "corner"]},
    {glyph: "⬋", name: "south west black arrow", keywords: ["arrow", "down-left", "white", "corner"]},
    {glyph: "⬈", name: "north east black arrow", keywords: ["arrow", "up-right", "black", "corner"]},
    {glyph: "⬊", name: "south east black arrow", keywords: ["arrow", "down-right", "black", "corner"]},

    // Stars.
    {glyph: "★", name: "black star", keywords: ["star", "filled", "favourite", "favorite", "rating", "award", "best", "top", "solid"]},
    {glyph: "☆", name: "white star", keywords: ["star", "empty", "outline", "rating", "favorite", "award"]},
    {glyph: "✦", name: "black four pointed star", keywords: ["star", "four-pointed", "sparkle", "shine", "magic", "new"]},
    {glyph: "✧", name: "white four pointed star", keywords: ["star", "four-pointed", "white", "sparkle", "shine", "magic", "new"]},
    {glyph: "⭐", name: "white medium star", keywords: ["star", "emoji", "rating", "favourite", "award", "best", "gold"]},

    // Checks and marks.
    {glyph: "✓", name: "check mark", keywords: ["check", "tick", "yes", "ok", "done", "mark", "correct", "approved", "valid", "success"]},
    {glyph: "✔", name: "heavy check mark", keywords: ["check", "heavy", "tick", "yes", "ok", "done", "correct", "approved", "valid", "success"]},
    {glyph: "✗", name: "ballot x", keywords: ["cross", "x", "no", "wrong", "fail", "error", "mark", "incorrect", "invalid", "cancel", "delete", "close"]},
    {glyph: "✘", name: "heavy ballot x", keywords: ["cross", "heavy", "x", "no", "wrong", "fail", "error", "incorrect", "invalid", "cancel", "delete", "close"]},
    {glyph: "☐", name: "ballot box", keywords: ["checkbox", "empty", "unchecked", "square", "todo", "box", "task", "ballot"]},
    {glyph: "☑", name: "ballot box with check", keywords: ["checkbox", "checked", "tick", "square", "box", "task", "ballot", "done"]},
    {glyph: "☒", name: "ballot box with x", keywords: ["checkbox", "crossed", "x", "square", "box", "ballot", "cancel"]},

    // Dots and shapes.
    {glyph: "⏺", name: "black circle for record", keywords: ["circle", "filled", "dot", "bullet", "black", "record", "shape", "round"]},
    {glyph: "○", name: "white circle", keywords: ["circle", "empty", "outline", "white", "ring", "shape", "round", "radio"]},
    {glyph: "◉", name: "fisheye", keywords: ["circle", "target", "bullseye", "dot", "radio", "selected", "shape"]},
    {glyph: "◎", name: "bullseye", keywords: ["circle", "double", "bullseye", "target", "aim", "shape", "round"]},
    {glyph: "⊕", name: "circled plus", keywords: ["circle", "plus", "add", "positive"]},
    {glyph: "⊖", name: "circled minus", keywords: ["circle", "minus", "remove", "negative", "subtract", "delete", "shape"]},
    {glyph: "⊗", name: "circled times", keywords: ["circle", "times", "multiply", "close", "cancel", "x", "shape"]},
    {glyph: "⬤", name: "black large circle", keywords: ["circle", "large", "filled", "dot", "shape", "round", "solid"]},
    {glyph: "◐", name: "circle with left half black", keywords: ["circle", "half", "left", "contrast", "theme", "dark", "light", "shape"]},
    {glyph: "◑", name: "circle with right half black", keywords: ["circle", "half", "right", "contrast", "theme", "dark", "light", "shape"]},
    {glyph: "◒", name: "circle with lower half black", keywords: ["circle", "half", "bottom", "shape"]},
    {glyph: "◓", name: "circle with upper half black", keywords: ["circle", "half", "top", "shape"]},
    {glyph: "◔", name: "circle with upper right quadrant black", keywords: ["circle", "quarter", "right", "pie", "progress", "shape"]},
    {glyph: "◕", name: "circle with all but upper left quadrant black", keywords: ["circle", "quarter", "left", "pie", "progress", "shape"]},
    {glyph: "◌", name: "dotted circle", keywords: ["circle", "dotted", "dashed", "placeholder", "empty", "shape"]},
    {glyph: "◍", name: "circle with vertical fill", keywords: ["circle", "vertical", "half", "shape", "pattern"]},
    {glyph: "◼", name: "black medium square", keywords: ["square", "filled", "block", "stop", "box", "cube", "solid", "shape"]},
    {glyph: "◻", name: "white medium square", keywords: ["square", "empty", "outline", "white", "box", "frame", "shape"]},
    {glyph: "▣", name: "white square containing black small square", keywords: ["square", "inset", "filled", "box", "target", "shape"]},
    {glyph: "▤", name: "square with horizontal fill", keywords: ["square", "horizontal", "fill", "half", "pattern", "box", "shape"]},
    {glyph: "▥", name: "square with vertical fill", keywords: ["square", "vertical", "fill", "half", "pattern", "box", "shape"]},
    {glyph: "▦", name: "square with orthogonal crosshatch fill", keywords: ["square", "fill", "hatch", "pattern", "grid", "box", "shape"]},
    {glyph: "▧", name: "square with upper left to lower right fill", keywords: ["square", "fill", "crosshatch", "pattern", "box", "shape"]},
    {glyph: "◆", name: "black diamond", keywords: ["diamond", "filled", "black", "gem", "rhombus", "shape", "solid"]},
    {glyph: "◇", name: "white diamond", keywords: ["diamond", "empty", "outline", "white", "gem", "rhombus", "shape"]},
    {glyph: "◈", name: "white diamond containing black small diamond", keywords: ["diamond", "dot", "inset", "gem", "shape"]},
    {glyph: "◊", name: "lozenge", keywords: ["lozenge", "diamond", "math", "rhombus", "shape"]},
    {glyph: "⬥", name: "black medium diamond", keywords: ["diamond", "small", "filled", "gem", "shape"]},
    {glyph: "⬦", name: "white medium diamond", keywords: ["diamond", "small", "outline", "gem", "shape"]},
    {glyph: "⬢", name: "black hexagon", keywords: ["hexagon", "filled", "shape", "polygon", "solid"]},
    {glyph: "⬡", name: "white hexagon", keywords: ["hexagon", "outline", "shape", "polygon"]},
    {glyph: "⏣", name: "benzene ring with circle", keywords: ["hexagon", "horizontal", "benzene", "chemistry", "shape"]},
    {glyph: "⬟", name: "black pentagon", keywords: ["pentagon", "filled", "shape", "polygon", "solid"]},
    {glyph: "⬠", name: "white pentagon", keywords: ["pentagon", "outline", "shape", "polygon"]},
    {glyph: "▲", name: "black up-pointing triangle", keywords: ["triangle", "up", "filled", "play", "increase", "arrow", "shape"]},
    {glyph: "△", name: "white up-pointing triangle", keywords: ["triangle", "up", "empty", "outline", "arrow", "shape", "delta"]},
    {glyph: "▼", name: "black down-pointing triangle", keywords: ["triangle", "down", "filled", "decrease", "dropdown", "arrow", "shape"]},
    {glyph: "▽", name: "white down-pointing triangle", keywords: ["triangle", "down", "empty", "arrow", "shape"]},
    {glyph: "▶", name: "black right-pointing triangle", keywords: ["triangle", "right", "play", "filled", "resume", "go", "run"]},
    {glyph: "▷", name: "white right-pointing triangle", keywords: ["triangle", "right", "empty", "play", "arrow", "shape"]},
    {glyph: "◀", name: "black left-pointing triangle", keywords: ["triangle", "left", "filled", "back", "previous", "arrow", "shape"]},
    {glyph: "◁", name: "white left-pointing triangle", keywords: ["triangle", "left", "empty", "back", "arrow", "shape"]},
    {glyph: "▸", name: "black right-pointing small triangle", keywords: ["triangle", "right", "small", "pointer", "expand", "collapsed", "arrow"]},
    {glyph: "▹", name: "white right-pointing small triangle", keywords: ["triangle", "right", "small", "outline", "expand", "arrow"]},
    {glyph: "◂", name: "black left-pointing small triangle", keywords: ["triangle", "left", "small", "collapse", "arrow"]},
    {glyph: "◃", name: "white left-pointing small triangle", keywords: ["triangle", "left", "small", "outline", "arrow"]},
    {glyph: "▴", name: "black up-pointing small triangle", keywords: ["triangle", "up", "small", "arrow", "collapse"]},
    {glyph: "▵", name: "white up-pointing small triangle", keywords: ["triangle", "up", "small", "outline", "arrow"]},
    {glyph: "▾", name: "black down-pointing small triangle", keywords: ["triangle", "down", "small", "expand", "dropdown", "expanded", "arrow"]},
    {glyph: "▿", name: "white down-pointing small triangle", keywords: ["triangle", "down", "small", "outline", "arrow", "dropdown"]},
    {glyph: "◧", name: "square with left half black", keywords: ["square", "triangle", "left", "half", "split", "shape"]},
    {glyph: "◨", name: "square with right half black", keywords: ["square", "triangle", "right", "half", "split", "shape"]},
    {glyph: "◩", name: "square with upper left diagonal half black", keywords: ["square", "triangle", "top-left", "split", "shape"]},
    {glyph: "◪", name: "square with lower right diagonal half black", keywords: ["square", "triangle", "bottom-right", "split", "shape"]},

    // Bullets and separators.
    {glyph: "•", name: "bullet", keywords: ["bullet", "dot", "list", "item", "black", "point", "middle", "solid"]},
    {glyph: "◦", name: "white bullet", keywords: ["bullet", "white", "dot", "list", "point", "outline"]},
    {glyph: "‣", name: "triangular bullet", keywords: ["bullet", "triangle", "list", "pointer", "point", "arrow"]},
    {glyph: "⁃", name: "hyphen bullet", keywords: ["bullet", "hyphen", "list", "dash", "point", "line"]},
    {glyph: "·", name: "middle dot", keywords: ["dot", "middle", "separator", "interpunct", "point", "bullet"]},
    {glyph: "‑", name: "non-breaking hyphen", keywords: ["hyphen", "non-breaking", "dash", "line"]},
    {glyph: "–", name: "en dash", keywords: ["dash", "en", "range", "separator", "minus", "line"]},
    {glyph: "—", name: "em dash", keywords: ["dash", "em", "separator", "pause", "line", "long"]},
    {glyph: "―", name: "horizontal bar", keywords: ["bar", "horizontal", "separator", "quotation", "line", "divider"]},
    {glyph: "│", name: "box drawings light vertical", keywords: ["line", "vertical", "separator", "pipe", "divider", "bar"]},
    {glyph: "┃", name: "box drawings heavy vertical", keywords: ["line", "vertical", "heavy", "separator", "divider", "bar", "bold"]},
    {glyph: "╎", name: "box drawings light double dash vertical", keywords: ["line", "vertical", "dashed", "separator", "divider"]},
    {glyph: "╏", name: "box drawings heavy double dash vertical", keywords: ["line", "vertical", "heavy", "dashed", "divider"]},
    {glyph: "█", name: "full block", keywords: ["block", "full", "bar", "progress", "solid", "square", "rectangle", "box", "brick", "cube"]},
    {glyph: "▌", name: "left half block", keywords: ["block", "half", "left", "bar", "solid", "rectangle"]},
    {glyph: "▐", name: "right half block", keywords: ["block", "half", "right", "bar", "solid", "rectangle"]},
    {glyph: "░", name: "light shade", keywords: ["block", "fill", "light", "shade", "pattern", "texture"]},
    {glyph: "▒", name: "medium shade", keywords: ["block", "fill", "medium", "shade", "pattern", "texture", "checker"]},
    {glyph: "▓", name: "dark shade", keywords: ["block", "fill", "dark", "shade", "pattern", "texture", "solid"]},

    // Brackets and fences.
    {glyph: "«", name: "left-pointing double angle quotation mark", keywords: ["quote", "guillemet", "left", "double", "angle", "chevron", "arrow", "back"]},
    {glyph: "»", name: "right-pointing double angle quotation mark", keywords: ["quote", "guillemet", "right", "double", "angle", "chevron", "arrow", "next"]},
    {glyph: "‹", name: "single left-pointing angle quotation mark", keywords: ["quote", "guillemet", "left", "single", "chevron", "arrow", "back"]},
    {glyph: "›", name: "single right-pointing angle quotation mark", keywords: ["quote", "guillemet", "right", "single", "chevron", "arrow", "next"]},
    {glyph: "⌈", name: "left ceiling", keywords: ["bracket", "ceiling", "left", "math", "corner", "top"]},
    {glyph: "⌉", name: "right ceiling", keywords: ["bracket", "ceiling", "right", "math", "corner", "top"]},
    {glyph: "⌊", name: "left floor", keywords: ["bracket", "floor", "left", "math", "corner", "bottom"]},
    {glyph: "⌋", name: "right floor", keywords: ["bracket", "floor", "right", "math", "corner", "bottom"]},

    // Keyboard and modifier keys.
    {glyph: "⌘", name: "place of interest sign", keywords: ["command", "cmd", "mac", "key", "apple", "shortcut", "keyboard", "loop"]},
    {glyph: "⌥", name: "option key", keywords: ["option", "opt", "alt", "mac", "key", "shortcut", "keyboard"]},
    {glyph: "⌃", name: "up arrowhead", keywords: ["control", "ctrl", "key", "modifier", "shortcut", "keyboard", "caret", "up"]},
    {glyph: "⇪", name: "upwards white arrow from bar", keywords: ["caps lock", "key", "uppercase", "keyboard", "capital"]},
    {glyph: "⇧", name: "upwards white arrow", keywords: ["shift", "key", "modifier", "keyboard", "uppercase", "up"]},
    {glyph: "⌫", name: "erase to the left", keywords: ["delete", "backspace", "key", "erase", "keyboard", "remove", "clear"]},
    {glyph: "⌦", name: "erase to the right", keywords: ["delete", "forward", "key", "keyboard", "remove", "clear"]},
    {glyph: "⎋", name: "broken circle with northwest arrow", keywords: ["escape", "esc", "key", "keyboard", "cancel", "exit"]},
    {glyph: "⏎", name: "return symbol", keywords: ["return", "enter", "key", "keyboard", "line break", "newline"]},
    {glyph: "⇥", name: "rightwards arrow to bar", keywords: ["tab", "right", "key", "keyboard", "indent", "next"]},
    {glyph: "⇤", name: "leftwards arrow to bar", keywords: ["tab", "left", "key", "shift", "keyboard", "outdent", "previous"]},
    {glyph: "␣", name: "open box", keywords: ["space", "blank", "key", "keyboard", "spacebar"]},
    {glyph: "⎵", name: "bottom square bracket", keywords: ["space", "blank", "key", "bottom", "keyboard", "spacebar"]},

    // Typography and punctuation.
    {glyph: "†", name: "dagger", keywords: ["dagger", "footnote", "reference", "cross", "death", "died", "obituary"]},
    {glyph: "‡", name: "double dagger", keywords: ["dagger", "double", "footnote", "reference", "note"]},
    {glyph: "§", name: "section sign", keywords: ["section", "paragraph", "law", "silcrow", "legal", "clause"]},
    {glyph: "¶", name: "pilcrow sign", keywords: ["paragraph", "pilcrow", "newline", "section", "text", "line"]},
    {glyph: "№", name: "numero sign", keywords: ["numero", "number", "hash", "count", "numero sign"]},
    {glyph: "©", name: "copyright sign", keywords: ["copyright", "legal", "rights", "copy", "owner", "company"]},
    {glyph: "®", name: "registered sign", keywords: ["registered", "trademark", "legal", "brand", "company"]},
    {glyph: "™", name: "trade mark sign", keywords: ["trademark", "brand", "tm", "legal", "mark", "company"]},
    {glyph: "°", name: "degree sign", keywords: ["degree", "temperature", "angle", "celsius", "fahrenheit", "weather"]},
    {glyph: "′", name: "prime", keywords: ["prime", "foot", "minute", "mark", "feet", "apostrophe"]},
    {glyph: "″", name: "double prime", keywords: ["prime", "double", "inch", "second", "inches", "quote"]},
    {glyph: "‴", name: "triple prime", keywords: ["prime", "triple", "mark"]},
    {glyph: "…", name: "horizontal ellipsis", keywords: ["ellipsis", "dots", "more", "waiting", "loading", "continue", "etc", "menu"]},
    {glyph: "※", name: "reference mark", keywords: ["reference", "mark", "note", "asterisk", "attention", "important"]},
    {glyph: "⁂", name: "asterism", keywords: ["asterism", "stars", "section", "break", "divider"]},
    {glyph: "‽", name: "interrobang", keywords: ["interrobang", "question", "exclamation", "wtf", "surprise", "confused"]},

    // Math.
    {glyph: "∞", name: "infinity", keywords: ["infinity", "forever", "unlimited", "math", "loop", "endless", "always", "repeat"]},
    {glyph: "≈", name: "almost equal to", keywords: ["approximately", "almost", "similar", "math", "about", "roughly"]},
    {glyph: "≠", name: "not equal to", keywords: ["not equal", "different", "math", "unequal", "differs", "compare"]},
    {glyph: "≤", name: "less-than or equal to", keywords: ["less or equal", "leq", "math", "compare", "less"]},
    {glyph: "≥", name: "greater-than or equal to", keywords: ["greater or equal", "geq", "math", "compare", "greater", "more"]},
    {glyph: "±", name: "plus-minus sign", keywords: ["plus minus", "math", "tolerance", "approximately", "about", "more or less"]},
    {glyph: "×", name: "multiplication sign", keywords: ["multiply", "times", "cross", "math", "x", "close", "cancel", "delete", "dimension"]},
    {glyph: "÷", name: "division sign", keywords: ["divide", "division", "math", "split", "share"]},
    {glyph: "∑", name: "n-ary summation", keywords: ["sum", "sigma", "total", "math", "add", "summation"]},
    {glyph: "∏", name: "n-ary product", keywords: ["product", "pi", "multiply", "math"]},
    {glyph: "√", name: "square root", keywords: ["square root", "radical", "math", "root", "check"]},
    {glyph: "∛", name: "cube root", keywords: ["cube root", "radical", "math", "root", "cube"]},
    {glyph: "∝", name: "proportional to", keywords: ["proportional", "varies", "math", "ratio"]},
    {glyph: "∠", name: "angle", keywords: ["angle", "corner", "math", "degree"]},
    {glyph: "∡", name: "measured angle", keywords: ["angle", "measured", "math", "corner", "degree"]},
    {glyph: "∟", name: "right angle", keywords: ["angle", "right", "corner", "math", "square"]},
    {glyph: "⊥", name: "up tack", keywords: ["perpendicular", "right angle", "normal", "math", "bottom", "base", "up tack"]},
    {glyph: "∥", name: "parallel to", keywords: ["parallel", "math", "lines", "pause"]},
    {glyph: "∦", name: "not parallel to", keywords: ["parallel", "not", "oblique", "math", "lines"]},
    {glyph: "∼", name: "tilde operator", keywords: ["similar", "tilde", "approximate", "math", "about", "wave"]},
    {glyph: "≃", name: "asymptotically equal to", keywords: ["similar", "tilde", "equal", "math", "asymptotically", "about"]},
    {glyph: "≅", name: "approximately equal to", keywords: ["congruent", "equal", "math", "same"]},
    {glyph: "≡", name: "identical to", keywords: ["identical", "equivalent", "math", "same", "menu", "lines"]},
    {glyph: "≢", name: "not identical to", keywords: ["identical", "not", "math", "different"]},
    {glyph: "⊂", name: "subset of", keywords: ["subset", "contained", "set", "math", "inside", "part"]},
    {glyph: "⊃", name: "superset of", keywords: ["superset", "contains", "set", "math", "includes"]},
    {glyph: "⊆", name: "subset of or equal to", keywords: ["subset", "or equal", "set", "math", "inside"]},
    {glyph: "⊇", name: "superset of or equal to", keywords: ["superset", "or equal", "set", "math", "includes"]},
    {glyph: "∩", name: "intersection", keywords: ["intersection", "and", "set", "math", "common", "both", "overlap"]},
    {glyph: "∪", name: "union", keywords: ["union", "or", "set", "math", "combine", "merge", "join"]},
    {glyph: "∅", name: "empty set", keywords: ["empty set", "null", "nothing", "math", "none", "empty", "zero", "no"]},
    {glyph: "∈", name: "element of", keywords: ["element", "member", "in", "set", "math", "inside", "belongs"]},
    {glyph: "∉", name: "not an element of", keywords: ["element", "not", "set", "math", "outside", "excluded"]},
    {glyph: "∀", name: "for all", keywords: ["for all", "every", "quantifier", "math", "all"]},
    {glyph: "∃", name: "there exists", keywords: ["exists", "some", "quantifier", "math", "any"]},
    {glyph: "∇", name: "nabla", keywords: ["nabla", "del", "gradient", "triangle", "math", "down", "arrow"]},
    {glyph: "∂", name: "partial differential", keywords: ["partial", "derivative", "math", "change", "delta"]},
    {glyph: "∫", name: "integral", keywords: ["integral", "sum", "math", "calculus", "area", "total"]},
    {glyph: "∬", name: "double integral", keywords: ["integral", "double", "math", "surface", "area"]},
    {glyph: "∮", name: "contour integral", keywords: ["integral", "contour", "closed", "math", "loop"]},
    {glyph: "¬", name: "not sign", keywords: ["not", "negation", "logic", "math", "negate", "no", "opposite"]},
    {glyph: "∧", name: "logical and", keywords: ["and", "logical", "wedge", "conjunction", "math", "both", "caret", "up"]},
    {glyph: "∨", name: "logical or", keywords: ["or", "logical", "vee", "disjunction", "math", "either", "down", "chevron"]},
    {glyph: "⊕", name: "circled plus", keywords: ["xor", "exclusive", "direct sum", "math", "add", "plus", "circle"]},
    {glyph: "∴", name: "therefore", keywords: ["therefore", "conclusion", "math", "logic", "so", "thus", "result"]},
    {glyph: "∵", name: "because", keywords: ["because", "since", "math", "logic", "reason"]},
    {glyph: "∶", name: "ratio", keywords: ["ratio", "colon", "math", "proportion", "time"]},
    {glyph: "∷", name: "proportion", keywords: ["proportion", "math", "dots", "grid"]},

    // Media and playback.
    {glyph: "▶", name: "black right-pointing triangle", keywords: ["play", "media", "start", "video", "audio", "triangle", "resume", "go", "run"]},
    {glyph: "⏸", name: "double vertical bar", keywords: ["pause", "media", "video", "audio", "hold", "break", "wait", "bars"]},
    {glyph: "⏹", name: "black square for stop", keywords: ["stop", "media", "square", "video", "audio", "block", "end", "halt"]},
    {glyph: "⏪", name: "black left-pointing double triangle", keywords: ["rewind", "back", "previous", "media", "fast", "reverse"]},
    {glyph: "⏩", name: "black right-pointing double triangle", keywords: ["forward", "next", "media", "skip", "fast", "ahead"]},
    {glyph: "⏏", name: "eject symbol", keywords: ["eject", "media", "remove", "disc", "out", "open"]},
    {glyph: "♪", name: "eighth note", keywords: ["music", "note", "audio", "sound", "eighth", "melody", "song", "tune"]},
    {glyph: "♫", name: "beamed eighth notes", keywords: ["music", "notes", "audio", "sound", "beamed", "melody", "song", "tune"]},
    {glyph: "♬", name: "beamed sixteenth notes", keywords: ["music", "notes", "audio", "sound", "sixteenth", "melody", "song", "tune"]},
    {glyph: "♩", name: "quarter note", keywords: ["music", "note", "quarter", "audio", "melody", "song", "tune"]},
    {glyph: "🔊", name: "speaker with three sound waves", keywords: ["volume", "loud", "audio", "sound", "speaker", "music", "max", "high"]},
    {glyph: "🔉", name: "speaker with one sound wave", keywords: ["volume", "medium", "audio", "sound", "speaker", "music", "middle"]},
    {glyph: "🔈", name: "speaker", keywords: ["volume", "low", "audio", "sound", "speaker", "quiet", "music"]},
    {glyph: "🔇", name: "speaker with cancellation stroke", keywords: ["volume", "mute", "audio", "sound", "silent", "off", "quiet", "speaker", "muted", "no sound"]},

    // Files and folders.
    {glyph: "📁", name: "file folder", keywords: ["folder", "directory", "file", "files", "storage", "library", "closed"]},
    {glyph: "📂", name: "open file folder", keywords: ["folder", "open", "directory", "files", "browse", "library"]},
    {glyph: "📄", name: "page facing up", keywords: ["file", "document", "page", "paper", "text", "note", "sheet"]},
    {glyph: "📋", name: "clipboard", keywords: ["clipboard", "copy", "paste", "list", "notes", "board", "checklist"]},
    {glyph: "📌", name: "pushpin", keywords: ["pin", "pushpin", "tack", "location", "mark", "save", "important", "pinned"]},
    {glyph: "📎", name: "paperclip", keywords: ["paperclip", "attach", "link", "attachment", "clip", "paper"]},

    // Weather and nature.
    {glyph: "☀", name: "black sun with rays", keywords: ["sun", "sunny", "weather", "day", "light", "summer", "bright", "hot", "clear"]},
    {glyph: "☁", name: "cloud", keywords: ["cloud", "cloudy", "weather", "sky", "overcast", "storage", "online"]},
    {glyph: "☂", name: "umbrella", keywords: ["umbrella", "rain", "weather", "protect", "cover", "shelter"]},
    {glyph: "❄", name: "snowflake", keywords: ["snow", "snowflake", "winter", "cold", "weather", "ice", "frozen", "cool", "christmas"]},
    {glyph: "☃", name: "snowman", keywords: ["snowman", "snow", "winter", "cold", "christmas", "holiday", "frozen"]},
    {glyph: "⚡", name: "high voltage sign", keywords: ["lightning", "bolt", "electric", "power", "fast", "flash", "energy", "thunder", "storm", "quick", "voltage"]},
    {glyph: "🔥", name: "fire", keywords: ["fire", "flame", "hot", "burning", "trending", "popular", "heat"]},
    {glyph: "💧", name: "droplet", keywords: ["water", "drop", "liquid", "wet", "rain", "tear", "drip"]},

    // Hearts.
    {glyph: "♥", name: "black heart suit", keywords: ["heart", "like", "love", "favourite", "favorite", "card", "suit", "romance"]},
    {glyph: "♡", name: "white heart suit", keywords: ["heart", "empty", "outline", "like", "love", "favorite"]},
    {glyph: "❤", name: "heavy black heart", keywords: ["heart", "red", "like", "love", "favorite", "romance"]},

    // Misc symbols.
    {glyph: "ℹ", name: "information source", keywords: ["info", "information", "help", "about", "details", "notice", "more"]},
    {glyph: "⚠", name: "warning sign", keywords: ["warning", "caution", "alert", "danger", "triangle", "hazard", "attention", "error", "exclamation", "sign"]},
    {glyph: "☠", name: "skull and crossbones", keywords: ["skull", "danger", "toxic", "poison", "death", "pirate", "dead", "warning", "hazard", "horror"]},
    {glyph: "☢", name: "radioactive sign", keywords: ["radioactive", "nuclear", "danger", "toxic", "radiation", "hazard", "warning"]},
    {glyph: "⌛", name: "hourglass", keywords: ["hourglass", "time", "wait", "loading", "timer", "sand", "duration", "pending", "busy"]},
    {glyph: "⏳", name: "hourglass with flowing sand", keywords: ["hourglass", "flowing", "time", "wait", "timer", "sand", "pending", "progress", "busy"]},
    {glyph: "⌚", name: "watch", keywords: ["watch", "time", "clock", "wrist", "duration"]},
    {glyph: "⏰", name: "alarm clock", keywords: ["alarm", "clock", "time", "wake", "reminder", "schedule"]},
    {glyph: "🔒", name: "lock", keywords: ["lock", "locked", "secure", "private", "security", "closed", "protected", "padlock", "block"]},
    {glyph: "🔓", name: "open lock", keywords: ["lock", "unlocked", "open", "security", "padlock", "unprotected"]},
    {glyph: "🔑", name: "key", keywords: ["key", "password", "access", "security", "unlock", "login", "sign in"]},
    {glyph: "💡", name: "electric light bulb", keywords: ["idea", "light", "bulb", "tip", "insight", "lamp", "hint", "lightbulb", "suggestion"]},
    {glyph: "⚙", name: "gear", keywords: ["gear", "settings", "config", "cog", "options", "preferences", "tools", "machine"]},
    {glyph: "⛭", name: "gear without hub", keywords: ["gear", "settings", "config", "cog", "preferences", "options"]},
    {glyph: "🔗", name: "link symbol", keywords: ["link", "chain", "connect", "url", "hyperlink", "web", "address"]},
    {glyph: "✂", name: "black scissors", keywords: ["scissors", "cut", "trim", "edit", "clip", "snip", "cut out"]},
    {glyph: "✏", name: "pencil", keywords: ["pencil", "edit", "write", "modify", "draw", "note", "rename", "pen"]},
    {glyph: "🗑", name: "wastebasket", keywords: ["trash", "delete", "remove", "bin", "wastebasket", "garbage", "rubbish", "waste", "can", "discard", "recycle"]},
    {glyph: "📧", name: "e-mail symbol", keywords: ["email", "mail", "message", "envelope", "letter", "inbox", "e-mail"]},
    {glyph: "📞", name: "telephone receiver", keywords: ["phone", "call", "telephone", "contact", "support", "handset"]},
    {glyph: "🏠", name: "house building", keywords: ["home", "house", "main", "index", "building", "start", "family"]},
    {glyph: "🌐", name: "globe with meridians", keywords: ["globe", "world", "web", "internet", "global", "earth", "language", "online", "network", "planet"]},
    {glyph: "👤", name: "bust in silhouette", keywords: ["user", "person", "profile", "account", "human", "member", "head", "silhouette", "individual", "man", "woman"]},
    {glyph: "👥", name: "busts in silhouette", keywords: ["users", "people", "group", "team", "persons", "members", "family", "silhouette", "friends"]},
    {glyph: "💬", name: "speech balloon", keywords: ["speech", "comment", "chat", "message", "bubble", "talk", "conversation", "subtitle", "caption", "dialogue"]},
    {glyph: "⛔", name: "no entry", keywords: ["no entry", "blocked", "forbidden", "denied", "stop", "block", "ban", "prohibited", "no", "entry"]},
    {glyph: "🚫", name: "no entry sign", keywords: ["prohibited", "no", "blocked", "forbidden", "stop", "block", "ban", "not allowed", "denied", "forbid"]},
    {glyph: "✅", name: "white heavy check mark", keywords: ["check", "tick", "done", "green", "task", "yes", "ok", "complete", "approved", "success"]},
    {glyph: "❌", name: "cross mark", keywords: ["cross", "x", "no", "cancel", "error", "delete", "remove", "close", "wrong", "fail"]},
    {glyph: "❓", name: "black question mark ornament", keywords: ["question", "help", "unknown", "doubt", "faq", "what", "missing", "ask"]},
    {glyph: "❗", name: "heavy exclamation mark symbol", keywords: ["exclamation", "important", "warning", "alert", "attention", "danger", "notice", "urgent"]},
    {glyph: "✨", name: "sparkles", keywords: ["sparkle", "new", "shine", "magic", "highlight", "special", "clean", "stars", "glitter"]},
    {glyph: "🎬", name: "clapper board", keywords: ["clapperboard", "movie", "film", "video", "media", "cinema", "director", "action", "scene", "clapper", "show"]},
    {glyph: "📺", name: "television", keywords: ["tv", "television", "monitor", "screen", "display", "show", "series", "episode", "broadcast", "channel"]},
    {glyph: "💿", name: "optical disc", keywords: ["disc", "cd", "dvd", "bluray", "optical", "media", "music", "album", "record", "blu-ray", "cd-rom"]},
    {glyph: "🎵", name: "musical note", keywords: ["music", "note", "audio", "song", "tune", "melody"]},
    {glyph: "🎶", name: "multiple musical notes", keywords: ["music", "notes", "audio", "melody", "tune", "song"]},
    {glyph: "🎤", name: "microphone", keywords: ["microphone", "mic", "audio", "voice", "record", "sing", "karaoke", "speak", "vocals"]},
    {glyph: "🎧", name: "headphone", keywords: ["headphones", "audio", "listen", "music", "sound", "headset", "earphones", "podcast"]},
    {glyph: "📷", name: "camera", keywords: ["camera", "photo", "picture", "image", "snapshot", "photograph", "shoot", "film"]},
    {glyph: "🎥", name: "movie camera", keywords: ["camera", "video", "movie", "film", "record", "cinema", "camcorder", "recording", "clip", "projector"]},
    {glyph: "💻", name: "personal computer", keywords: ["computer", "laptop", "pc", "device", "notebook", "screen"]},
    {glyph: "🖥", name: "desktop computer", keywords: ["monitor", "desktop", "screen", "display", "computer", "pc", "workstation"]},
    {glyph: "⌨", name: "keyboard", keywords: ["keyboard", "input", "type", "typing", "keys", "text"]},
    {glyph: "🖱", name: "three button mouse", keywords: ["mouse", "input", "point", "click", "pointer", "cursor", "select"]},
    {glyph: "📱", name: "mobile phone", keywords: ["phone", "mobile", "smartphone", "device", "cellphone", "app", "touch"]},
    {glyph: "🖨", name: "printer", keywords: ["printer", "print", "output", "paper", "document", "copy"]},
    {glyph: "💾", name: "floppy disk", keywords: ["disk", "save", "floppy", "storage", "diskette", "backup", "file"]},
    {glyph: "📀", name: "dvd", keywords: ["disc", "dvd", "bluray", "optical", "disk", "movie", "film", "video"]},
    {glyph: "🎮", name: "video game", keywords: ["game", "controller", "gaming", "video", "gamepad", "joystick", "console", "play"]},
    {glyph: "🧩", name: "jigsaw puzzle piece", keywords: ["puzzle", "piece", "extension", "plugin", "addon", "add-on", "module"]},
    {glyph: "📦", name: "package", keywords: ["package", "box", "archive", "shipping", "parcel", "delivery", "container", "crate", "cube"]},
    {glyph: "🏷", name: "label", keywords: ["tag", "label", "price", "category", "sticker", "name"]},
    {glyph: "📊", name: "bar chart", keywords: ["chart", "bar", "graph", "stats", "data", "statistics", "analytics", "report", "columns"]},
    {glyph: "📈", name: "chart with upwards trend", keywords: ["chart", "up", "graph", "growth", "trend", "increase", "rise", "statistics", "success"]},
    {glyph: "📉", name: "chart with downwards trend", keywords: ["chart", "down", "graph", "decline", "trend", "decrease", "fall", "statistics", "loss"]},
    {glyph: "🗂", name: "card index dividers", keywords: ["files", "folder", "index", "catalog", "organize", "tabs", "dividers", "cards"]},
    {glyph: "♠", name: "black spade suit", keywords: ["spade", "card", "suit", "cards", "poker", "game", "black"]},
    {glyph: "♣", name: "black club suit", keywords: ["club", "card", "suit", "clover", "cards", "poker", "game", "luck"]},
    {glyph: "♥", name: "black heart suit", keywords: ["heart", "like", "love", "favourite", "favorite", "card", "suit", "romance"]},
    {glyph: "♦", name: "black diamond suit", keywords: ["diamond", "card", "suit", "cards", "poker", "game", "gem"]},
    {glyph: "☞", name: "white right pointing index", keywords: ["hand", "pointing", "right", "index", "finger", "point", "direction", "next"]},
    {glyph: "☜", name: "white left pointing index", keywords: ["hand", "pointing", "left", "index", "finger", "point", "direction", "back"]},
    {glyph: "☝", name: "white up pointing index", keywords: ["hand", "pointing", "up", "index", "finger", "point", "direction", "attention"]},
    {glyph: "☟", name: "white down pointing index", keywords: ["hand", "pointing", "down", "index", "finger", "point", "direction", "below"]},
    {glyph: "⚐", name: "white flag", keywords: ["flag", "white", "text", "surrender", "banner", "mark", "outline"]},
    {glyph: "⚑", name: "black flag", keywords: ["flag", "black", "text", "banner", "mark", "report", "solid"]},
    {glyph: "⚲", name: "neuter", keywords: ["neuter", "gender", "symbol", "neutral", "genderless"]},
    {glyph: "⚤", name: "interlocked female and male sign", keywords: ["symbol", "sex", "gender", "male", "female", "couple"]},
    {glyph: "⌂", name: "house", keywords: ["house", "home", "building", "start"]},
    {glyph: "⌕", name: "telephone recorder", keywords: ["telephone", "receiver", "phone", "search", "magnifier", "lookup"]},
    {glyph: "⌖", name: "position indicator", keywords: ["target", "point", "aim", "crosshair", "location", "position"]},

    // Country flags, which are pre-colored and ignore the style color.
    {glyph: "🇺🇸", name: "flag: united states", keywords: ["flag", "usa", "united states", "america", "us", "english", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇬🇧", name: "flag: united kingdom", keywords: ["flag", "uk", "united kingdom", "britain", "great britain", "gb", "english", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇫🇷", name: "flag: france", keywords: ["flag", "france", "french", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇩🇪", name: "flag: germany", keywords: ["flag", "germany", "german", "de", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇯🇵", name: "flag: japan", keywords: ["flag", "japan", "japanese", "jp", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇰🇷", name: "flag: south korea", keywords: ["flag", "korea", "south korea", "korean", "kr", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇨🇳", name: "flag: china", keywords: ["flag", "china", "chinese", "cn", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇳", name: "flag: india", keywords: ["flag", "india", "indian", "in", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇧🇷", name: "flag: brazil", keywords: ["flag", "brazil", "brazilian", "br", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇺", name: "flag: australia", keywords: ["flag", "australia", "australian", "au", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇨🇦", name: "flag: canada", keywords: ["flag", "canada", "canadian", "ca", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇹", name: "flag: italy", keywords: ["flag", "italy", "italian", "it", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇪🇸", name: "flag: spain", keywords: ["flag", "spain", "spanish", "es", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇳🇱", name: "flag: netherlands", keywords: ["flag", "netherlands", "dutch", "nl", "holland", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇷🇺", name: "flag: russia", keywords: ["flag", "russia", "russian", "ru", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇲🇽", name: "flag: mexico", keywords: ["flag", "mexico", "mexican", "mx", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇸🇪", name: "flag: sweden", keywords: ["flag", "sweden", "swedish", "se", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇳🇴", name: "flag: norway", keywords: ["flag", "norway", "norwegian", "no", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇩🇰", name: "flag: denmark", keywords: ["flag", "denmark", "danish", "dk", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇫🇮", name: "flag: finland", keywords: ["flag", "finland", "finnish", "fi", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇵🇱", name: "flag: poland", keywords: ["flag", "poland", "polish", "pl", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇹🇷", name: "flag: türkiye", keywords: ["flag", "turkey", "turkish", "tr", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇵🇹", name: "flag: portugal", keywords: ["flag", "portugal", "portuguese", "pt", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇷", name: "flag: argentina", keywords: ["flag", "argentina", "argentinian", "ar", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇨🇭", name: "flag: switzerland", keywords: ["flag", "switzerland", "swiss", "ch", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇧🇪", name: "flag: belgium", keywords: ["flag", "belgium", "belgian", "be", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇹", name: "flag: austria", keywords: ["flag", "austria", "austrian", "at", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇬🇷", name: "flag: greece", keywords: ["flag", "greece", "greek", "gr", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇪", name: "flag: ireland", keywords: ["flag", "ireland", "irish", "ie", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇨🇿", name: "flag: czechia", keywords: ["flag", "czech", "czechia", "cz", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇹🇭", name: "flag: thailand", keywords: ["flag", "thailand", "thai", "th", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇻🇳", name: "flag: vietnam", keywords: ["flag", "vietnam", "vietnamese", "vn", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇩", name: "flag: indonesia", keywords: ["flag", "indonesia", "indonesian", "id", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇵🇭", name: "flag: philippines", keywords: ["flag", "philippines", "filipino", "ph", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇿🇦", name: "flag: south africa", keywords: ["flag", "south africa", "za", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇪🇬", name: "flag: egypt", keywords: ["flag", "egypt", "egyptian", "eg", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇳🇬", name: "flag: nigeria", keywords: ["flag", "nigeria", "nigerian", "ng", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇸🇦", name: "flag: saudi arabia", keywords: ["flag", "saudi arabia", "arabic", "sa", "ar", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇧🇬", name: "flag: bulgaria", keywords: ["flag", "bulgaria", "bulgarian", "bg", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇭🇺", name: "flag: hungary", keywords: ["flag", "hungary", "hungarian", "hu", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇭🇷", name: "flag: croatia", keywords: ["flag", "croatia", "croatian", "hr", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇷🇴", name: "flag: romania", keywords: ["flag", "romania", "romanian", "ro", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇸🇰", name: "flag: slovakia", keywords: ["flag", "slovakia", "slovak", "sk", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇷🇸", name: "flag: serbia", keywords: ["flag", "serbia", "serbian", "rs", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇺🇦", name: "flag: ukraine", keywords: ["flag", "ukraine", "ukrainian", "ua", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇩", name: "flag: andorra", keywords: ["flag", "andorra", "catalan", "ad", "ca-language", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇪🇪", name: "flag: estonia", keywords: ["flag", "estonia", "estonian", "ee", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇱🇹", name: "flag: lithuania", keywords: ["flag", "lithuania", "lithuanian", "lt", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇱🇻", name: "flag: latvia", keywords: ["flag", "latvia", "latvian", "lv", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇸🇮", name: "flag: slovenia", keywords: ["flag", "slovenia", "slovenian", "si", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇱", name: "flag: albania", keywords: ["flag", "albania", "albanian", "al", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇬🇪", name: "flag: georgia", keywords: ["flag", "georgia", "georgian", "ge", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇲", name: "flag: armenia", keywords: ["flag", "armenia", "armenian", "am", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇦🇿", name: "flag: azerbaijan", keywords: ["flag", "azerbaijan", "azerbaijani", "az", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇰🇿", name: "flag: kazakhstan", keywords: ["flag", "kazakhstan", "kazakh", "kz", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇰🇬", name: "flag: kyrgyzstan", keywords: ["flag", "kyrgyzstan", "kyrgyz", "kg", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇲🇳", name: "flag: mongolia", keywords: ["flag", "mongolia", "mongolian", "mn", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇲🇲", name: "flag: myanmar", keywords: ["flag", "myanmar", "burmese", "mm", "burma", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇳🇵", name: "flag: nepal", keywords: ["flag", "nepal", "nepali", "np", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇺🇿", name: "flag: uzbekistan", keywords: ["flag", "uzbekistan", "uzbek", "uz", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇲🇰", name: "flag: north macedonia", keywords: ["flag", "macedonia", "macedonian", "mk", "north macedonia", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇱🇰", name: "flag: sri lanka", keywords: ["flag", "sri lanka", "sinhala", "lk", "sinhalese", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇱", name: "flag: israel", keywords: ["flag", "israel", "hebrew", "il", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇵🇰", name: "flag: pakistan", keywords: ["flag", "pakistan", "urdu", "pk", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇲🇾", name: "flag: malaysia", keywords: ["flag", "malaysia", "malay", "my", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇱🇦", name: "flag: laos", keywords: ["flag", "laos", "lao", "la", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇰🇭", name: "flag: cambodia", keywords: ["flag", "cambodia", "khmer", "kh", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇸", name: "flag: iceland", keywords: ["flag", "iceland", "icelandic", "is", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇧🇾", name: "flag: belarus", keywords: ["flag", "belarus", "belarusian", "by", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇮🇷", name: "flag: iran", keywords: ["flag", "iran", "persian", "ir", "farsi", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇧🇩", name: "flag: bangladesh", keywords: ["flag", "bangladesh", "bengali", "bd", "bangla", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇧🇦", name: "flag: bosnia and herzegovina", keywords: ["flag", "bosnia", "bosnian", "ba", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇲🇹", name: "flag: malta", keywords: ["flag", "malta", "maltese", "mt", "country", "nation", "banner"], isFlag: true},
    {glyph: "🇹🇿", name: "flag: tanzania", keywords: ["flag", "tanzania", "swahili", "tz", "country", "nation", "banner"], isFlag: true},

    // Audio / subtitle track symbols.
    {glyph: "🎙", name: "studio microphone", keywords: ["microphone", "studio", "audio", "recording", "podcast", "broadcast", "voice", "mic"]},
    {glyph: "🗣", name: "speaking head in silhouette", keywords: ["speaking", "voice", "narration", "voiceover", "person", "head", "talk", "speech", "dialogue", "silhouette"]},
    {glyph: "👁", name: "eye", keywords: ["eye", "visible", "view", "watch", "see", "look", "vision", "show"]},
    {glyph: "⟳", name: "clockwise gapped circle arrow", keywords: ["refresh", "reload", "sync", "update", "loop", "repeat", "redo", "rotate", "again"]},
];

/**
 * Convert a flag glyph made of Regional Indicator Symbols to a lowercase
 * ISO 3166-1 alpha-2 country code.  Returns empty string for non-flag glyphs.
 *
 * RIS codepoints range from U+1F1E6 ('A') to U+1F1FF ('Z'), so
 * subtracting 0x1F1E6 and adding 65 (ASCII 'A') yields the letter.
 *
 * @param {string} glyph
 * @returns {string}
 */
export function flagGlyphToCountryCode(glyph) {
    const RIS_A = 0x1F1E6;
    let cc = "";
    for (const ch of glyph) {
        const code = /** @type {number} */ (ch.codePointAt(0));
        if (code >= RIS_A && code <= RIS_A + 25) {
            cc += String.fromCodePoint(code - RIS_A + 65);
        }
    }
    return cc.toLowerCase();
}

/**
 * Build a Twemoji (Twitter) flag SVG URL from a flag glyph.
 * A flat rectangular design, with no wavy edges.
 *
 * @param {string} glyph  Flag emoji glyph, e.g. "🇺🇸"
 * @returns {string}
 */
export function flagImageUrl(glyph) {
    /** @type {string[]} */
    const cps = [];
    for (const ch of glyph) {
        const code = /** @type {number} */ (ch.codePointAt(0));
        if (code >= 0x1F1E6 && code <= 0x1F1FF) {
            cps.push(code.toString(16));
        }
    }
    return "/assets/flags/" + cps.join("-") + ".svg";
}

/** @type {WeakMap<UtfSymbol, import("app/font-awesome-icons").IconSearchFields>} */
const symbolFieldCache = new WeakMap();

/**
 * A symbol's search fields: its label and Unicode name as names, and its keywords as its own
 * search words.
 *
 * @param {UtfSymbol} symbol
 */
function symbolFields(symbol) {
    let fields = symbolFieldCache.get(symbol);
    if (!fields) {
        fields = iconSearchFields([symbol.keywords[0] || "", symbol.name], symbol.keywords);
        symbolFieldCache.set(symbol, fields);
    }
    return fields;
}

/**
 * Searches the symbols by glyph, name, and keyword, and through the shared synonyms.
 *
 * Typing a glyph itself finds that glyph first. A word ranks a symbol whose label or Unicode
 * name holds it first, then one whose keywords hold it, then one a synonym of the word finds,
 * and symbols of one rank keep the dictionary's order.
 *
 * @param {string} query
 * @returns {UtfSymbol[]}
 */
export function searchUtfSymbols(query) {
    const q = (query || "").trim();
    if (q === "") {
        return UTF_SYMBOLS.slice();
    }
    const exact = UTF_SYMBOLS.filter((symbol) => symbol.glyph === q);
    const byWords = searchIconsByWords(UTF_SYMBOLS, q, symbolFields)
        .filter((symbol) => symbol.glyph !== q);
    return [...exact, ...byWords];
}
