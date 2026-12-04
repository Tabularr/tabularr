/**
 * The curated dictionary of UTF symbols the icon picker offers.
 *
 * Each entry carries a glyph, which is the character itself, and a set of keywords to search
 * by. A flag is marked `isFlag: true`, because it renders as it is and ignores the style
 * color, which is correct for a pre-colored glyph.
 *
 * A selection produces a `utf:` spec carrying the glyph, which the renderer outputs as a bare
 * text node, so it depends on no image and no icon font.
 *
 * @typedef {{glyph: string, keywords: string[], isFlag?: boolean}} UtfSymbol
 * @type {UtfSymbol[]}
 */
export const UTF_SYMBOLS = [
    // Arrows.
    {glyph: "→", keywords: ["arrow", "right", "forward", "next"]},
    {glyph: "←", keywords: ["arrow", "left", "back", "previous"]},
    {glyph: "↑", keywords: ["arrow", "up", "increase", "top"]},
    {glyph: "↓", keywords: ["arrow", "down", "decrease", "bottom"]},
    {glyph: "↔", keywords: ["arrow", "left-right", "horizontal"]},
    {glyph: "↕", keywords: ["arrow", "up-down", "vertical"]},
    {glyph: "⇒", keywords: ["arrow", "right", "double", "implies"]},
    {glyph: "⇐", keywords: ["arrow", "left", "double"]},
    {glyph: "⇑", keywords: ["arrow", "up", "double"]},
    {glyph: "⇓", keywords: ["arrow", "down", "double"]},
    {glyph: "⇔", keywords: ["arrow", "left-right", "double", "iff"]},
    {glyph: "↗", keywords: ["arrow", "up-right", "northeast", "diagonal"]},
    {glyph: "↘", keywords: ["arrow", "down-right", "southeast", "diagonal"]},
    {glyph: "↙", keywords: ["arrow", "down-left", "southwest", "diagonal"]},
    {glyph: "↖", keywords: ["arrow", "up-left", "northwest", "diagonal"]},
    {glyph: "⟶", keywords: ["arrow", "right", "long", "mapsto"]},
    {glyph: "⟵", keywords: ["arrow", "left", "long"]},
    {glyph: "⬆", keywords: ["arrow", "up", "filled"]},
    {glyph: "⬇", keywords: ["arrow", "down", "filled"]},
    {glyph: "⬅", keywords: ["arrow", "left", "filled"]},
    {glyph: "➡", keywords: ["arrow", "right", "filled"]},
    {glyph: "⇦", keywords: ["arrow", "left", "white", "outline"]},
    {glyph: "⇧", keywords: ["arrow", "up", "white", "outline", "shift"]},
    {glyph: "⇨", keywords: ["arrow", "right", "white", "outline"]},
    {glyph: "⇩", keywords: ["arrow", "down", "white", "outline"]},
    {glyph: "↞", keywords: ["arrow", "left", "two-headed"]},
    {glyph: "↠", keywords: ["arrow", "right", "two-headed"]},
    {glyph: "↟", keywords: ["arrow", "up", "two-headed"]},
    {glyph: "↡", keywords: ["arrow", "down", "two-headed"]},
    {glyph: "⇠", keywords: ["arrow", "left", "dashed"]},
    {glyph: "⇢", keywords: ["arrow", "right", "dashed"]},
    {glyph: "↩", keywords: ["arrow", "return", "back", "undo", "hook"]},
    {glyph: "↪", keywords: ["arrow", "return", "forward", "redo", "hook"]},
    {glyph: "⤴", keywords: ["arrow", "curve", "up", "right"]},
    {glyph: "⤵", keywords: ["arrow", "curve", "down", "right"]},
    {glyph: "↺", keywords: ["arrow", "circle", "counterclockwise", "undo", "rotate"]},
    {glyph: "↻", keywords: ["arrow", "circle", "clockwise", "redo", "rotate"]},
    {glyph: "↵", keywords: ["arrow", "return", "enter", "newline", "carriage"]},
    {glyph: "⏎", keywords: ["arrow", "return", "enter"]},
    {glyph: "➤", keywords: ["arrow", "right", "wedge", "pointer"]},
    {glyph: "➥", keywords: ["arrow", "right", "wedge", "heavy"]},
    {glyph: "➢", keywords: ["arrow", "right", "triangle", "pointer"]},
    {glyph: "➣", keywords: ["arrow", "right", "triangle", "pointer", "heavy"]},
    {glyph: "↤", keywords: ["arrow", "left", "bar"]},
    {glyph: "↦", keywords: ["arrow", "right", "bar", "mapsto"]},
    {glyph: "⇸", keywords: ["arrow", "right", "bar", "long"]},
    {glyph: "⇱", keywords: ["arrow", "up-left", "corner"]},
    {glyph: "⇲", keywords: ["arrow", "down-right", "corner"]},
    {glyph: "⬉", keywords: ["arrow", "up-right", "white"]},
    {glyph: "⬋", keywords: ["arrow", "down-left", "white"]},
    {glyph: "⬈", keywords: ["arrow", "up-right", "black"]},
    {glyph: "⬊", keywords: ["arrow", "down-right", "black"]},

    // Stars.
    {glyph: "★", keywords: ["star", "filled", "favourite", "favorite", "rating"]},
    {glyph: "☆", keywords: ["star", "empty", "outline", "rating"]},
    {glyph: "✦", keywords: ["star", "four-pointed", "sparkle"]},
    {glyph: "✧", keywords: ["star", "four-pointed", "white", "sparkle"]},
    {glyph: "⭐", keywords: ["star", "emoji", "rating", "favourite"]},

    // Checks and marks.
    {glyph: "✓", keywords: ["check", "tick", "yes", "ok", "done", "mark"]},
    {glyph: "✔", keywords: ["check", "heavy", "tick", "yes", "ok", "done"]},
    {glyph: "✗", keywords: ["cross", "x", "no", "wrong", "fail", "error", "mark"]},
    {glyph: "✘", keywords: ["cross", "heavy", "x", "no", "wrong", "fail", "error"]},
    {glyph: "☐", keywords: ["checkbox", "empty", "unchecked", "square", "todo"]},
    {glyph: "☑", keywords: ["checkbox", "checked", "tick", "square"]},
    {glyph: "☒", keywords: ["checkbox", "crossed", "x", "square"]},

    // Dots and shapes.
    {glyph: "⏺", keywords: ["circle", "filled", "dot", "bullet", "black"]},
    {glyph: "○", keywords: ["circle", "empty", "outline", "white", "ring"]},
    {glyph: "◉", keywords: ["circle", "target", "bullseye", "dot"]},
    {glyph: "◎", keywords: ["circle", "double", "bullseye", "target"]},
    {glyph: "⊕", keywords: ["circle", "plus", "add", "positive"]},
    {glyph: "⊖", keywords: ["circle", "minus", "remove", "negative"]},
    {glyph: "⊗", keywords: ["circle", "times", "multiply", "close"]},
    {glyph: "⬤", keywords: ["circle", "large", "filled", "dot"]},
    {glyph: "◐", keywords: ["circle", "half", "left", "contrast"]},
    {glyph: "◑", keywords: ["circle", "half", "right", "contrast"]},
    {glyph: "◒", keywords: ["circle", "half", "bottom"]},
    {glyph: "◓", keywords: ["circle", "half", "top"]},
    {glyph: "◔", keywords: ["circle", "quarter", "right"]},
    {glyph: "◕", keywords: ["circle", "quarter", "left"]},
    {glyph: "◌", keywords: ["circle", "dotted", "dashed"]},
    {glyph: "◍", keywords: ["circle", "vertical", "half"]},
    {glyph: "◼", keywords: ["square", "filled", "block", "stop"]},
    {glyph: "◻", keywords: ["square", "empty", "outline", "white"]},
    {glyph: "▣", keywords: ["square", "inset", "filled"]},
    {glyph: "▤", keywords: ["square", "horizontal", "fill", "half"]},
    {glyph: "▥", keywords: ["square", "vertical", "fill", "half"]},
    {glyph: "▦", keywords: ["square", "fill", "hatch"]},
    {glyph: "▧", keywords: ["square", "fill", "crosshatch"]},
    {glyph: "◆", keywords: ["diamond", "filled", "black"]},
    {glyph: "◇", keywords: ["diamond", "empty", "outline", "white"]},
    {glyph: "◈", keywords: ["diamond", "dot", "inset"]},
    {glyph: "◊", keywords: ["lozenge", "diamond", "math"]},
    {glyph: "⬥", keywords: ["diamond", "small", "filled"]},
    {glyph: "⬦", keywords: ["diamond", "small", "outline"]},
    {glyph: "⬢", keywords: ["hexagon", "filled"]},
    {glyph: "⬡", keywords: ["hexagon", "outline"]},
    {glyph: "⏣", keywords: ["hexagon", "horizontal", "benzene"]},
    {glyph: "⬟", keywords: ["pentagon", "filled"]},
    {glyph: "⬠", keywords: ["pentagon", "outline"]},
    {glyph: "▲", keywords: ["triangle", "up", "filled", "play"]},
    {glyph: "△", keywords: ["triangle", "up", "empty", "outline"]},
    {glyph: "▼", keywords: ["triangle", "down", "filled"]},
    {glyph: "▽", keywords: ["triangle", "down", "empty"]},
    {glyph: "▶", keywords: ["triangle", "right", "play", "filled"]},
    {glyph: "▷", keywords: ["triangle", "right", "empty"]},
    {glyph: "◀", keywords: ["triangle", "left", "filled"]},
    {glyph: "◁", keywords: ["triangle", "left", "empty"]},
    {glyph: "▸", keywords: ["triangle", "right", "small", "pointer"]},
    {glyph: "▹", keywords: ["triangle", "right", "small", "outline"]},
    {glyph: "◂", keywords: ["triangle", "left", "small"]},
    {glyph: "◃", keywords: ["triangle", "left", "small", "outline"]},
    {glyph: "▴", keywords: ["triangle", "up", "small"]},
    {glyph: "▵", keywords: ["triangle", "up", "small", "outline"]},
    {glyph: "▾", keywords: ["triangle", "down", "small"]},
    {glyph: "▿", keywords: ["triangle", "down", "small", "outline"]},
    {glyph: "◧", keywords: ["square", "triangle", "left", "half"]},
    {glyph: "◨", keywords: ["square", "triangle", "right", "half"]},
    {glyph: "◩", keywords: ["square", "triangle", "top-left"]},
    {glyph: "◪", keywords: ["square", "triangle", "bottom-right"]},

    // Bullets and separators.
    {glyph: "•", keywords: ["bullet", "dot", "list", "item", "black"]},
    {glyph: "◦", keywords: ["bullet", "white", "dot", "list"]},
    {glyph: "‣", keywords: ["bullet", "triangle", "list", "pointer"]},
    {glyph: "⁃", keywords: ["bullet", "hyphen", "list", "dash"]},
    {glyph: "·", keywords: ["dot", "middle", "separator", "interpunct"]},
    {glyph: "‑", keywords: ["hyphen", "non-breaking", "dash"]},
    {glyph: "–", keywords: ["dash", "en", "range", "separator", "minus"]},
    {glyph: "—", keywords: ["dash", "em", "separator", "pause"]},
    {glyph: "―", keywords: ["bar", "horizontal", "separator", "quotation"]},
    {glyph: "│", keywords: ["line", "vertical", "separator", "pipe"]},
    {glyph: "┃", keywords: ["line", "vertical", "heavy", "separator"]},
    {glyph: "╎", keywords: ["line", "vertical", "dashed", "separator"]},
    {glyph: "╏", keywords: ["line", "vertical", "heavy", "dashed"]},
    {glyph: "█", keywords: ["block", "full", "bar", "progress"]},
    {glyph: "▌", keywords: ["block", "half", "left"]},
    {glyph: "▐", keywords: ["block", "half", "right"]},
    {glyph: "░", keywords: ["block", "fill", "light", "shade"]},
    {glyph: "▒", keywords: ["block", "fill", "medium", "shade"]},
    {glyph: "▓", keywords: ["block", "fill", "dark", "shade"]},

    // Brackets and fences.
    {glyph: "«", keywords: ["quote", "guillemet", "left", "double", "angle"]},
    {glyph: "»", keywords: ["quote", "guillemet", "right", "double", "angle"]},
    {glyph: "‹", keywords: ["quote", "guillemet", "left", "single"]},
    {glyph: "›", keywords: ["quote", "guillemet", "right", "single"]},
    {glyph: "⌈", keywords: ["bracket", "ceiling", "left", "math"]},
    {glyph: "⌉", keywords: ["bracket", "ceiling", "right", "math"]},
    {glyph: "⌊", keywords: ["bracket", "floor", "left", "math"]},
    {glyph: "⌋", keywords: ["bracket", "floor", "right", "math"]},

    // Keyboard and modifier keys.
    {glyph: "⌘", keywords: ["command", "cmd", "mac", "key"]},
    {glyph: "⌥", keywords: ["option", "opt", "alt", "mac", "key"]},
    {glyph: "⌃", keywords: ["control", "ctrl", "key", "modifier"]},
    {glyph: "⇪", keywords: ["caps lock", "key", "uppercase"]},
    {glyph: "⇧", keywords: ["shift", "key", "modifier"]},
    {glyph: "⌫", keywords: ["delete", "backspace", "key", "erase"]},
    {glyph: "⌦", keywords: ["delete", "forward", "key"]},
    {glyph: "⎋", keywords: ["escape", "esc", "key"]},
    {glyph: "⏎", keywords: ["return", "enter", "key"]},
    {glyph: "⇥", keywords: ["tab", "right", "key"]},
    {glyph: "⇤", keywords: ["tab", "left", "key", "shift"]},
    {glyph: "␣", keywords: ["space", "blank", "key"]},
    {glyph: "⎵", keywords: ["space", "blank", "key", "bottom"]},

    // Typography and punctuation.
    {glyph: "†", keywords: ["dagger", "footnote", "reference", "cross"]},
    {glyph: "‡", keywords: ["dagger", "double", "footnote", "reference"]},
    {glyph: "§", keywords: ["section", "paragraph", "law", "silcrow"]},
    {glyph: "¶", keywords: ["paragraph", "pilcrow", "newline", "section"]},
    {glyph: "№", keywords: ["numero", "number", "hash"]},
    {glyph: "©", keywords: ["copyright", "legal", "rights"]},
    {glyph: "®", keywords: ["registered", "trademark", "legal"]},
    {glyph: "™", keywords: ["trademark", "brand", "tm", "legal"]},
    {glyph: "°", keywords: ["degree", "temperature", "angle"]},
    {glyph: "′", keywords: ["prime", "foot", "minute", "mark"]},
    {glyph: "″", keywords: ["prime", "double", "inch", "second"]},
    {glyph: "‴", keywords: ["prime", "triple"]},
    {glyph: "…", keywords: ["ellipsis", "dots", "more", "waiting"]},
    {glyph: "※", keywords: ["reference", "mark", "note", "asterisk"]},
    {glyph: "⁂", keywords: ["asterism", "stars", "section", "break"]},
    {glyph: "‽", keywords: ["interrobang", "question", "exclamation", "wtf"]},

    // Math.
    {glyph: "∞", keywords: ["infinity", "forever", "unlimited", "math"]},
    {glyph: "≈", keywords: ["approximately", "almost", "similar", "math"]},
    {glyph: "≠", keywords: ["not equal", "different", "math"]},
    {glyph: "≤", keywords: ["less or equal", "leq", "math"]},
    {glyph: "≥", keywords: ["greater or equal", "geq", "math"]},
    {glyph: "±", keywords: ["plus minus", "math", "tolerance"]},
    {glyph: "×", keywords: ["multiply", "times", "cross", "math"]},
    {glyph: "÷", keywords: ["divide", "division", "math"]},
    {glyph: "∑", keywords: ["sum", "sigma", "total", "math"]},
    {glyph: "∏", keywords: ["product", "pi", "multiply", "math"]},
    {glyph: "√", keywords: ["square root", "radical", "math"]},
    {glyph: "∛", keywords: ["cube root", "radical", "math"]},
    {glyph: "∝", keywords: ["proportional", "varies", "math"]},
    {glyph: "∠", keywords: ["angle", "corner", "math"]},
    {glyph: "∡", keywords: ["angle", "measured", "math"]},
    {glyph: "∟", keywords: ["angle", "right", "corner", "math"]},
    {glyph: "⊥", keywords: ["perpendicular", "right angle", "normal", "math"]},
    {glyph: "∥", keywords: ["parallel", "math"]},
    {glyph: "∦", keywords: ["parallel", "not", "oblique", "math"]},
    {glyph: "∼", keywords: ["similar", "tilde", "approximate", "math"]},
    {glyph: "≃", keywords: ["similar", "tilde", "equal", "math", "asymptotically"]},
    {glyph: "≅", keywords: ["congruent", "equal", "math"]},
    {glyph: "≡", keywords: ["identical", "equivalent", "math"]},
    {glyph: "≢", keywords: ["identical", "not", "math"]},
    {glyph: "⊂", keywords: ["subset", "contained", "set", "math"]},
    {glyph: "⊃", keywords: ["superset", "contains", "set", "math"]},
    {glyph: "⊆", keywords: ["subset", "or equal", "set", "math"]},
    {glyph: "⊇", keywords: ["superset", "or equal", "set", "math"]},
    {glyph: "∩", keywords: ["intersection", "and", "set", "math"]},
    {glyph: "∪", keywords: ["union", "or", "set", "math"]},
    {glyph: "∅", keywords: ["empty set", "null", "nothing", "math"]},
    {glyph: "∈", keywords: ["element", "member", "in", "set", "math"]},
    {glyph: "∉", keywords: ["element", "not", "set", "math"]},
    {glyph: "∀", keywords: ["for all", "every", "quantifier", "math"]},
    {glyph: "∃", keywords: ["exists", "some", "quantifier", "math"]},
    {glyph: "∇", keywords: ["nabla", "del", "gradient", "triangle", "math"]},
    {glyph: "∂", keywords: ["partial", "derivative", "math"]},
    {glyph: "∫", keywords: ["integral", "sum", "math", "calculus"]},
    {glyph: "∬", keywords: ["integral", "double", "math", "surface"]},
    {glyph: "∮", keywords: ["integral", "contour", "closed", "math"]},
    {glyph: "¬", keywords: ["not", "negation", "logic", "math"]},
    {glyph: "∧", keywords: ["and", "logical", "wedge", "conjunction", "math"]},
    {glyph: "∨", keywords: ["or", "logical", "vee", "disjunction", "math"]},
    {glyph: "⊕", keywords: ["xor", "exclusive", "direct sum", "math"]},
    {glyph: "∴", keywords: ["therefore", "conclusion", "math", "logic"]},
    {glyph: "∵", keywords: ["because", "since", "math", "logic"]},
    {glyph: "∶", keywords: ["ratio", "colon", "math", "proportion"]},
    {glyph: "∷", keywords: ["proportion", "math"]},

    // Media and playback.
    {glyph: "▶", keywords: ["play", "media", "start", "video", "audio"]},
    {glyph: "⏸", keywords: ["pause", "media", "video", "audio"]},
    {glyph: "⏹", keywords: ["stop", "media", "square", "video", "audio"]},
    {glyph: "⏪", keywords: ["rewind", "back", "previous", "media"]},
    {glyph: "⏩", keywords: ["forward", "next", "media", "skip"]},
    {glyph: "⏏", keywords: ["eject", "media", "remove"]},
    {glyph: "♪", keywords: ["music", "note", "audio", "sound", "eighth"]},
    {glyph: "♫", keywords: ["music", "notes", "audio", "sound", "beamed"]},
    {glyph: "♬", keywords: ["music", "notes", "audio", "sound", "sixteenth"]},
    {glyph: "♩", keywords: ["music", "note", "quarter", "audio"]},
    {glyph: "🔊", keywords: ["volume", "loud", "audio", "sound", "speaker"]},
    {glyph: "🔉", keywords: ["volume", "medium", "audio", "sound"]},
    {glyph: "🔈", keywords: ["volume", "low", "audio", "sound", "speaker"]},
    {glyph: "🔇", keywords: ["volume", "mute", "audio", "sound", "silent"]},

    // Files and folders.
    {glyph: "📁", keywords: ["folder", "directory", "file"]},
    {glyph: "📂", keywords: ["folder", "open", "directory"]},
    {glyph: "📄", keywords: ["file", "document", "page", "paper"]},
    {glyph: "📋", keywords: ["clipboard", "copy", "paste"]},
    {glyph: "📌", keywords: ["pin", "pushpin", "tack"]},
    {glyph: "📎", keywords: ["paperclip", "attach", "link"]},

    // Weather and nature.
    {glyph: "☀", keywords: ["sun", "sunny", "weather", "day", "light"]},
    {glyph: "☁", keywords: ["cloud", "cloudy", "weather"]},
    {glyph: "☂", keywords: ["umbrella", "rain", "weather"]},
    {glyph: "❄", keywords: ["snow", "snowflake", "winter", "cold", "weather"]},
    {glyph: "☃", keywords: ["snowman", "snow", "winter", "cold"]},
    {glyph: "⚡", keywords: ["lightning", "bolt", "electric", "power", "fast", "flash"]},
    {glyph: "🔥", keywords: ["fire", "flame", "hot", "burning"]},
    {glyph: "💧", keywords: ["water", "drop", "liquid", "wet"]},

    // Hearts.
    {glyph: "♥", keywords: ["heart", "like", "love", "favourite", "favorite"]},
    {glyph: "♡", keywords: ["heart", "empty", "outline", "like"]},
    {glyph: "❤", keywords: ["heart", "red", "like", "love"]},

    // Misc symbols.
    {glyph: "ℹ", keywords: ["info", "information", "help", "about"]},
    {glyph: "⚠", keywords: ["warning", "caution", "alert", "danger", "triangle"]},
    {glyph: "☠", keywords: ["skull", "danger", "toxic", "poison", "death"]},
    {glyph: "☢", keywords: ["radioactive", "nuclear", "danger", "toxic"]},
    {glyph: "⌛", keywords: ["hourglass", "time", "wait", "loading", "timer"]},
    {glyph: "⏳", keywords: ["hourglass", "flowing", "time", "wait", "timer"]},
    {glyph: "⌚", keywords: ["watch", "time", "clock"]},
    {glyph: "⏰", keywords: ["alarm", "clock", "time", "wake"]},
    {glyph: "🔒", keywords: ["lock", "locked", "secure", "private", "security"]},
    {glyph: "🔓", keywords: ["lock", "unlocked", "open", "security"]},
    {glyph: "🔑", keywords: ["key", "password", "access", "security"]},
    {glyph: "💡", keywords: ["idea", "light", "bulb", "tip", "insight"]},
    {glyph: "⚙", keywords: ["gear", "settings", "config", "cog", "options"]},
    {glyph: "⛭", keywords: ["gear", "settings", "config", "cog"]},
    {glyph: "🔗", keywords: ["link", "chain", "connect", "url"]},
    {glyph: "✂", keywords: ["scissors", "cut", "trim", "edit"]},
    {glyph: "✏", keywords: ["pencil", "edit", "write", "modify"]},
    {glyph: "🗑", keywords: ["trash", "delete", "remove", "bin", "wastebasket"]},
    {glyph: "📧", keywords: ["email", "mail", "message", "envelope"]},
    {glyph: "📞", keywords: ["phone", "call", "telephone"]},
    {glyph: "🏠", keywords: ["home", "house", "main", "index"]},
    {glyph: "🌐", keywords: ["globe", "world", "web", "internet", "global"]},
    {glyph: "👤", keywords: ["user", "person", "profile", "account"]},
    {glyph: "👥", keywords: ["users", "people", "group", "team"]},
    {glyph: "💬", keywords: ["speech", "comment", "chat", "message", "bubble"]},
    {glyph: "⛔", keywords: ["no entry", "blocked", "forbidden", "denied"]},
    {glyph: "🚫", keywords: ["prohibited", "no", "blocked", "forbidden"]},
    {glyph: "✅", keywords: ["check", "tick", "done", "green", "task"]},
    {glyph: "❌", keywords: ["cross", "x", "no", "cancel", "error"]},
    {glyph: "❓", keywords: ["question", "help", "unknown", "doubt"]},
    {glyph: "❗", keywords: ["exclamation", "important", "warning", "alert"]},
    {glyph: "✨", keywords: ["sparkle", "new", "shine", "magic", "highlight"]},
    {glyph: "🎬", keywords: ["clapperboard", "movie", "film", "video", "media"]},
    {glyph: "📺", keywords: ["tv", "television", "monitor", "screen", "display"]},
    {glyph: "💿", keywords: ["disc", "cd", "dvd", "bluray", "optical", "media"]},
    {glyph: "🎵", keywords: ["music", "note", "audio", "song"]},
    {glyph: "🎶", keywords: ["music", "notes", "audio", "melody"]},
    {glyph: "🎤", keywords: ["microphone", "mic", "audio", "voice", "record"]},
    {glyph: "🎧", keywords: ["headphones", "audio", "listen", "music"]},
    {glyph: "📷", keywords: ["camera", "photo", "picture", "image", "snapshot"]},
    {glyph: "🎥", keywords: ["camera", "video", "movie", "film", "record"]},
    {glyph: "💻", keywords: ["computer", "laptop", "pc", "device"]},
    {glyph: "🖥", keywords: ["monitor", "desktop", "screen", "display"]},
    {glyph: "⌨", keywords: ["keyboard", "input", "type"]},
    {glyph: "🖱", keywords: ["mouse", "input", "point", "click"]},
    {glyph: "📱", keywords: ["phone", "mobile", "smartphone", "device"]},
    {glyph: "🖨", keywords: ["printer", "print", "output"]},
    {glyph: "💾", keywords: ["disk", "save", "floppy", "storage"]},
    {glyph: "📀", keywords: ["disc", "dvd", "bluray", "optical"]},
    {glyph: "🎮", keywords: ["game", "controller", "gaming", "video"]},
    {glyph: "🧩", keywords: ["puzzle", "piece", "extension", "plugin"]},
    {glyph: "📦", keywords: ["package", "box", "archive", "shipping"]},
    {glyph: "🏷", keywords: ["tag", "label", "price"]},
    {glyph: "📊", keywords: ["chart", "bar", "graph", "stats", "data"]},
    {glyph: "📈", keywords: ["chart", "up", "graph", "growth", "trend"]},
    {glyph: "📉", keywords: ["chart", "down", "graph", "decline", "trend"]},
    {glyph: "🗂", keywords: ["files", "folder", "index", "catalog"]},
    {glyph: "♠", keywords: ["spade", "card", "suit"]},
    {glyph: "♣", keywords: ["club", "card", "suit", "clover"]},
    {glyph: "♥", keywords: ["heart", "like", "love", "favourite", "favorite", "card"]},
    {glyph: "♦", keywords: ["diamond", "card", "suit"]},
    {glyph: "☞", keywords: ["hand", "pointing", "right", "index", "finger"]},
    {glyph: "☜", keywords: ["hand", "pointing", "left", "index", "finger"]},
    {glyph: "☝", keywords: ["hand", "pointing", "up", "index", "finger"]},
    {glyph: "☟", keywords: ["hand", "pointing", "down", "index", "finger"]},
    {glyph: "⚐", keywords: ["flag", "white", "text"]},
    {glyph: "⚑", keywords: ["flag", "black", "text"]},
    {glyph: "⚲", keywords: ["neuter", "gender", "symbol"]},
    {glyph: "⚤", keywords: ["symbol", "sex"]},
    {glyph: "⌂", keywords: ["house", "home", "building"]},
    {glyph: "⌕", keywords: ["telephone", "receiver", "phone"]},
    {glyph: "⌖", keywords: ["target", "point", "aim"]},

    // Country flags, which are pre-colored and ignore the style color.
    {glyph: "🇺🇸", keywords: ["flag", "usa", "united states", "america", "us", "english"], isFlag: true},
    {glyph: "🇬🇧", keywords: ["flag", "uk", "united kingdom", "britain", "great britain", "gb", "english"], isFlag: true},
    {glyph: "🇫🇷", keywords: ["flag", "france", "french"], isFlag: true},
    {glyph: "🇩🇪", keywords: ["flag", "germany", "german", "de"], isFlag: true},
    {glyph: "🇯🇵", keywords: ["flag", "japan", "japanese", "jp"], isFlag: true},
    {glyph: "🇰🇷", keywords: ["flag", "korea", "south korea", "korean", "kr"], isFlag: true},
    {glyph: "🇨🇳", keywords: ["flag", "china", "chinese", "cn"], isFlag: true},
    {glyph: "🇮🇳", keywords: ["flag", "india", "indian", "in"], isFlag: true},
    {glyph: "🇧🇷", keywords: ["flag", "brazil", "brazilian", "br"], isFlag: true},
    {glyph: "🇦🇺", keywords: ["flag", "australia", "australian", "au"], isFlag: true},
    {glyph: "🇨🇦", keywords: ["flag", "canada", "canadian", "ca"], isFlag: true},
    {glyph: "🇮🇹", keywords: ["flag", "italy", "italian", "it"], isFlag: true},
    {glyph: "🇪🇸", keywords: ["flag", "spain", "spanish", "es"], isFlag: true},
    {glyph: "🇳🇱", keywords: ["flag", "netherlands", "dutch", "nl", "holland"], isFlag: true},
    {glyph: "🇷🇺", keywords: ["flag", "russia", "russian", "ru"], isFlag: true},
    {glyph: "🇲🇽", keywords: ["flag", "mexico", "mexican", "mx"], isFlag: true},
    {glyph: "🇸🇪", keywords: ["flag", "sweden", "swedish", "se"], isFlag: true},
    {glyph: "🇳🇴", keywords: ["flag", "norway", "norwegian", "no"], isFlag: true},
    {glyph: "🇩🇰", keywords: ["flag", "denmark", "danish", "dk"], isFlag: true},
    {glyph: "🇫🇮", keywords: ["flag", "finland", "finnish", "fi"], isFlag: true},
    {glyph: "🇵🇱", keywords: ["flag", "poland", "polish", "pl"], isFlag: true},
    {glyph: "🇹🇷", keywords: ["flag", "turkey", "turkish", "tr"], isFlag: true},
    {glyph: "🇵🇹", keywords: ["flag", "portugal", "portuguese", "pt"], isFlag: true},
    {glyph: "🇦🇷", keywords: ["flag", "argentina", "argentinian", "ar"], isFlag: true},
    {glyph: "🇨🇭", keywords: ["flag", "switzerland", "swiss", "ch"], isFlag: true},
    {glyph: "🇧🇪", keywords: ["flag", "belgium", "belgian", "be"], isFlag: true},
    {glyph: "🇦🇹", keywords: ["flag", "austria", "austrian", "at"], isFlag: true},
    {glyph: "🇬🇷", keywords: ["flag", "greece", "greek", "gr"], isFlag: true},
    {glyph: "🇮🇪", keywords: ["flag", "ireland", "irish", "ie"], isFlag: true},
    {glyph: "🇨🇿", keywords: ["flag", "czech", "czechia", "cz"], isFlag: true},
    {glyph: "🇹🇭", keywords: ["flag", "thailand", "thai", "th"], isFlag: true},
    {glyph: "🇻🇳", keywords: ["flag", "vietnam", "vietnamese", "vn"], isFlag: true},
    {glyph: "🇮🇩", keywords: ["flag", "indonesia", "indonesian", "id"], isFlag: true},
    {glyph: "🇵🇭", keywords: ["flag", "philippines", "filipino", "ph"], isFlag: true},
    {glyph: "🇿🇦", keywords: ["flag", "south africa", "za"], isFlag: true},
    {glyph: "🇪🇬", keywords: ["flag", "egypt", "egyptian", "eg"], isFlag: true},
    {glyph: "🇳🇬", keywords: ["flag", "nigeria", "nigerian", "ng"], isFlag: true},
    {glyph: "🇸🇦", keywords: ["flag", "saudi arabia", "arabic", "sa", "ar"], isFlag: true},
    {glyph: "🇧🇬", keywords: ["flag", "bulgaria", "bulgarian", "bg"], isFlag: true},
    {glyph: "🇭🇺", keywords: ["flag", "hungary", "hungarian", "hu"], isFlag: true},
    {glyph: "🇭🇷", keywords: ["flag", "croatia", "croatian", "hr"], isFlag: true},
    {glyph: "🇷🇴", keywords: ["flag", "romania", "romanian", "ro"], isFlag: true},
    {glyph: "🇸🇰", keywords: ["flag", "slovakia", "slovak", "sk"], isFlag: true},
    {glyph: "🇷🇸", keywords: ["flag", "serbia", "serbian", "rs"], isFlag: true},
    {glyph: "🇺🇦", keywords: ["flag", "ukraine", "ukrainian", "ua"], isFlag: true},
    {glyph: "🇦🇩", keywords: ["flag", "andorra", "catalan", "ad", "ca-language"], isFlag: true},
    {glyph: "🇪🇪", keywords: ["flag", "estonia", "estonian", "ee"], isFlag: true},
    {glyph: "🇱🇹", keywords: ["flag", "lithuania", "lithuanian", "lt"], isFlag: true},
    {glyph: "🇱🇻", keywords: ["flag", "latvia", "latvian", "lv"], isFlag: true},
    {glyph: "🇸🇮", keywords: ["flag", "slovenia", "slovenian", "si"], isFlag: true},
    {glyph: "🇦🇱", keywords: ["flag", "albania", "albanian", "al"], isFlag: true},
    {glyph: "🇬🇪", keywords: ["flag", "georgia", "georgian", "ge"], isFlag: true},
    {glyph: "🇦🇲", keywords: ["flag", "armenia", "armenian", "am"], isFlag: true},
    {glyph: "🇦🇿", keywords: ["flag", "azerbaijan", "azerbaijani", "az"], isFlag: true},
    {glyph: "🇰🇿", keywords: ["flag", "kazakhstan", "kazakh", "kz"], isFlag: true},
    {glyph: "🇰🇬", keywords: ["flag", "kyrgyzstan", "kyrgyz", "kg"], isFlag: true},
    {glyph: "🇲🇳", keywords: ["flag", "mongolia", "mongolian", "mn"], isFlag: true},
    {glyph: "🇲🇲", keywords: ["flag", "myanmar", "burmese", "mm", "burma"], isFlag: true},
    {glyph: "🇳🇵", keywords: ["flag", "nepal", "nepali", "np"], isFlag: true},
    {glyph: "🇺🇿", keywords: ["flag", "uzbekistan", "uzbek", "uz"], isFlag: true},
    {glyph: "🇲🇰", keywords: ["flag", "macedonia", "macedonian", "mk", "north macedonia"], isFlag: true},
    {glyph: "🇱🇰", keywords: ["flag", "sri lanka", "sinhala", "lk", "sinhalese"], isFlag: true},
    {glyph: "🇮🇱", keywords: ["flag", "israel", "hebrew", "il"], isFlag: true},
    {glyph: "🇵🇰", keywords: ["flag", "pakistan", "urdu", "pk"], isFlag: true},
    {glyph: "🇲🇾", keywords: ["flag", "malaysia", "malay", "my"], isFlag: true},
    {glyph: "🇱🇦", keywords: ["flag", "laos", "lao", "la"], isFlag: true},
    {glyph: "🇰🇭", keywords: ["flag", "cambodia", "khmer", "kh"], isFlag: true},
    {glyph: "🇮🇸", keywords: ["flag", "iceland", "icelandic", "is"], isFlag: true},
    {glyph: "🇧🇾", keywords: ["flag", "belarus", "belarusian", "by"], isFlag: true},
    {glyph: "🇮🇷", keywords: ["flag", "iran", "persian", "ir", "farsi"], isFlag: true},
    {glyph: "🇧🇩", keywords: ["flag", "bangladesh", "bengali", "bd", "bangla"], isFlag: true},
    {glyph: "🇧🇦", keywords: ["flag", "bosnia", "bosnian", "ba"], isFlag: true},
    {glyph: "🇲🇹", keywords: ["flag", "malta", "maltese", "mt"], isFlag: true},
    {glyph: "🇹🇿", keywords: ["flag", "tanzania", "swahili", "tz"], isFlag: true},

    // Audio / subtitle track symbols.
    {glyph: "🎙", keywords: ["microphone", "studio", "audio", "recording"]},
    {glyph: "🗣", keywords: ["speaking", "voice", "narration", "voiceover"]},
    {glyph: "👁", keywords: ["eye", "visible", "view", "watch"]},
    {glyph: "⟳", keywords: ["refresh", "reload", "sync", "update", "loop"]},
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

/**
 * Search UTF symbols by a query string.
 * Matches against glyph (exact) and keywords (substring).
 * Returns results sorted by relevance: keyword matches first, then glyph matches.
 *
 * @param {string} query
 * @returns {UtfSymbol[]}
 */
export function searchUtfSymbols(query) {
    const q = (query || "").toLowerCase().trim();
    if (q === "") {
        return UTF_SYMBOLS.slice();
    }

    const results = [];
    for (const s of UTF_SYMBOLS) {
        if (s.glyph === q) {
            results.push({symbol: s, score: 100});
        } else {
            let bestScore = 0;
            for (const kw of s.keywords) {
                if (kw === q) {
                    bestScore = Math.max(bestScore, 50);
                } else if (kw.startsWith(q)) {
                    bestScore = Math.max(bestScore, 30);
                } else if (kw.includes(q)) {
                    bestScore = Math.max(bestScore, 10);
                }
            }
            if (bestScore > 0) {
                results.push({symbol: s, score: bestScore});
            }
        }
    }

    results.sort((a, b) => b.score - a.score);
    return results.map(r => r.symbol);
}
