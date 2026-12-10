/**
 * The Font Awesome Free solid choices a person picks an icon from, and the words every tab of
 * the icon picker finds an icon by.
 *
 * The full catalog is generated from the bundled webfont CSS and the search terms Font
 * Awesome publishes for each icon. This module owns the curated quick and recommended sets
 * and the searches over both.
 *
 * It also owns the search every tab shares, because the Media page loads it already and a
 * module of its own would be one more file before that page runs. Each icon carries its names
 * and its own search words, and one list of synonyms Tabularr keeps for the words people type
 * lets a word find the icons that show it even when no name holds the word. Searching for
 * block finds a cube, a square, and a ban sign, because the list sends block to those words.
 * The list is directed, so a word leads to the words that show it and not back, which keeps
 * cube from finding every ban sign. {@link iconSearchRank} puts a match on a name first, then a
 * match on the icon's own search words, then a match through a synonym, so the closest icons
 * lead the grid and a one-word search still fills it. A whole word ranks ahead of the start of
 * a longer word, so person finds the person icons before a personal computer.
 */

import {FONT_AWESOME_SOLID_CATALOG} from "app/font-awesome-solid-catalog";

export const FONT_AWESOME_SOLID_ICON_COUNT = FONT_AWESOME_SOLID_CATALOG.length;

/** @typedef {{name: string, label: string, keywords: string, category: string}} FontAwesomeChoice */

const LABEL_OVERRIDES = Object.freeze({
    "fa-tv": "TV",
    "fa-id-card": "ID card",
    "fa-file-pdf": "PDF file",
    "fa-circle-info": "Information",
    "fa-magnifying-glass": "Search",
    "fa-gear": "Settings",
    "fa-house": "Home",
    "fa-hard-drive": "Drive",
    "fa-gamepad": "Game",
});

const KEYWORD_OVERRIDES = Object.freeze({
    "fa-box-archive": "archive storage zip",
    "fa-bolt": "lightning fast power",
    "fa-briefcase": "work business job",
    "fa-camera": "photo picture",
    "fa-check": "done yes complete",
    "fa-circle-info": "about details help",
    "fa-compact-disc": "cd dvd disc media",
    "fa-database": "data storage server",
    "fa-desktop": "computer monitor screen",
    "fa-envelope": "mail email message",
    "fa-face-smile": "happy emoji",
    "fa-file-lines": "document text notes",
    "fa-filter": "funnel narrow search",
    "fa-floppy-disk": "save storage",
    "fa-gear": "settings preferences options cog",
    "fa-globe": "world internet web",
    "fa-hard-drive": "disk storage hdd",
    "fa-house": "home start",
    "fa-image": "photo picture",
    "fa-lightbulb": "idea hint",
    "fa-list-check": "tasks todo checklist",
    "fa-location-dot": "pin place gps",
    "fa-magnifying-glass": "search find lookup",
    "fa-map-location-dot": "map place pin gps",
    "fa-mobile-screen": "phone device",
    "fa-music": "audio song",
    "fa-palette": "color art design",
    "fa-screwdriver-wrench": "tools repair maintenance",
    "fa-star": "favorite featured rating",
    "fa-tag": "label category",
    "fa-triangle-exclamation": "warning alert danger",
    "fa-tv": "television show series",
    "fa-user-group": "people team users",
    "fa-video": "movie camera recording",
});

/**
 * Converts a Font Awesome class into a readable label.
 *
 * @param {string} name
 * @returns {string}
 */
export function fontAwesomeIconLabel(name) {
    if (LABEL_OVERRIDES[name]) {
        return LABEL_OVERRIDES[name];
    }
    const words = name.replace(/^fa-/, "").replace(/-/g, " ");
    return words.charAt(0).toUpperCase() + words.slice(1);
}

const RECOMMENDED_GROUPS = Object.freeze({
    General: [
        "fa-folder", "fa-star", "fa-house", "fa-bookmark", "fa-heart", "fa-tag",
        "fa-gear", "fa-magnifying-glass", "fa-bolt", "fa-globe", "fa-check", "fa-plus",
    ],
    Media: [
        "fa-film", "fa-tv", "fa-music", "fa-camera", "fa-play", "fa-pause",
        "fa-compact-disc", "fa-headphones", "fa-microphone", "fa-image", "fa-video", "fa-radio",
    ],
    Files: [
        "fa-book", "fa-hard-drive", "fa-download", "fa-upload", "fa-file", "fa-file-lines",
        "fa-copy", "fa-clipboard", "fa-box-archive", "fa-floppy-disk", "fa-database", "fa-folder-open",
    ],
    People: [
        "fa-user", "fa-users", "fa-user-group", "fa-address-card", "fa-id-card", "fa-face-smile",
        "fa-hand", "fa-thumbs-up", "fa-comment", "fa-comments", "fa-envelope", "fa-bell",
    ],
    Places: [
        "fa-map", "fa-map-location-dot", "fa-location-dot", "fa-compass", "fa-route", "fa-plane",
        "fa-car", "fa-bus", "fa-train", "fa-ship", "fa-building", "fa-store",
    ],
    Work: [
        "fa-calendar", "fa-clock", "fa-briefcase", "fa-list-check", "fa-filter", "fa-wrench",
        "fa-screwdriver-wrench", "fa-hammer", "fa-calculator", "fa-chart-line", "fa-chart-pie", "fa-table",
    ],
    Objects: [
        "fa-gamepad", "fa-gift", "fa-lightbulb", "fa-trophy", "fa-crown", "fa-gem",
        "fa-palette", "fa-brush", "fa-eye", "fa-phone", "fa-laptop", "fa-desktop",
    ],
    Nature: [
        "fa-sun", "fa-moon", "fa-cloud", "fa-cloud-sun", "fa-snowflake", "fa-leaf",
        "fa-tree", "fa-paw", "fa-fire", "fa-flag", "fa-shield", "fa-triangle-exclamation",
    ],
});

/** @type {ReadonlyArray<FontAwesomeChoice>} */
export const FONT_AWESOME_RECOMMENDED = Object.freeze(
    Object.entries(RECOMMENDED_GROUPS).flatMap(function ([category, names]) {
        return names.map(function (name) {
            const label = fontAwesomeIconLabel(name);
            return Object.freeze({
                name,
                label,
                keywords: KEYWORD_OVERRIDES[name] || label.toLowerCase(),
                category,
            });
        });
    }),
);

const QUICK_NAMES = Object.freeze([
    "fa-folder", "fa-star", "fa-film", "fa-tv", "fa-music", "fa-book",
    "fa-gamepad", "fa-camera", "fa-hard-drive", "fa-download", "fa-user", "fa-heart",
    "fa-magnifying-glass", "fa-gear", "fa-bolt", "fa-globe", "fa-house", "fa-bookmark",
]);

/** @type {ReadonlyArray<FontAwesomeChoice>} */
export const FONT_AWESOME_QUICK_ICONS = Object.freeze(
    QUICK_NAMES.map(function (name) {
        const recommended = FONT_AWESOME_RECOMMENDED.find((choice) => choice.name === name);
        if (!recommended) {
            throw new Error("Quick icon is missing from Recommended: " + name);
        }
        return recommended;
    }),
);

/** @type {ReadonlySet<string>} */
const ALL_NAMES = new Set(
    FONT_AWESOME_SOLID_CATALOG.flatMap((entry) => [entry.name, ...entry.aliases]),
);

/**
 * Resolves either solid prefix to the local font class.
 * @param {string} spec
 * @returns {string}
 */
export function fontAwesomeClass(spec) {
    return spec.startsWith("fa-solid-") ? "fa-" + spec.slice(9) : spec;
}

/** @param {string} name @returns {boolean} */
export function isFontAwesomeSolidIcon(name) {
    name = fontAwesomeClass(name);
    return /^fa-[a-z0-9]+(?:-[a-z0-9]+)*$/.test(name) && ALL_NAMES.has(name);
}

/**
 * Searches Recommended by each icon's name, label, own keywords, the search terms Font Awesome
 * publishes for it, and category, and through the shared synonyms, ranked as All icons ranks
 * them, so a word finds among Recommended's icons what it finds among them in All icons.
 *
 * The icons that match keep Recommended's order within a rank, so a category still reads in
 * its curated order.
 *
 * @param {string} query
 * @returns {FontAwesomeChoice[]}
 */
export function searchRecommendedIcons(query) {
    if (query.trim() === "") {
        return FONT_AWESOME_RECOMMENDED.slice();
    }
    return searchIconsByWords(FONT_AWESOME_RECOMMENDED, query, recommendedFields);
}

/** @type {WeakMap<FontAwesomeChoice, import("app/font-awesome-icons").IconSearchFields>} */
const recommendedFieldCache = new WeakMap();

/** @type {Map<string, readonly string[]> | null} */
let catalogTermsByName = null;

/**
 * The search terms Font Awesome publishes for an icon, found by its name or one of its aliases.
 *
 * @param {string} name
 * @returns {readonly string[]}
 */
function catalogTermsOf(name) {
    if (catalogTermsByName === null) {
        catalogTermsByName = new Map();
        for (const entry of FONT_AWESOME_SOLID_CATALOG) {
            for (const each of [entry.name, ...entry.aliases]) {
                catalogTermsByName.set(each, entry.terms ?? []);
            }
        }
    }
    return catalogTermsByName.get(name) ?? [];
}

/** @param {FontAwesomeChoice} choice */
function recommendedFields(choice) {
    let fields = recommendedFieldCache.get(choice);
    if (!fields) {
        fields = iconSearchFields([choice.name, choice.label], [choice.keywords, ...catalogTermsOf(choice.name)], choice.category);
        recommendedFieldCache.set(choice, fields);
    }
    return fields;
}

/**
 * @typedef {{name: string, label: string, aliases: readonly string[],
 *     fields: import("app/font-awesome-icons").IconSearchFields}} CatalogSearchEntry
 */

/** @type {CatalogSearchEntry[] | null} */
let catalogSearchEntries = null;

/**
 * The catalog with each icon's search fields, ordered by label, built on the first search.
 *
 * @returns {CatalogSearchEntry[]}
 */
function catalogEntries() {
    if (catalogSearchEntries === null) {
        catalogSearchEntries = FONT_AWESOME_SOLID_CATALOG.map(function (entry) {
            const names = [entry.name, ...entry.aliases];
            return {
                name: entry.name,
                label: fontAwesomeIconLabel(entry.name),
                aliases: entry.aliases,
                fields: iconSearchFields([...names, ...names.map(fontAwesomeIconLabel)], entry.terms),
            };
        }).sort((left, right) => left.label.localeCompare(right.label));
    }
    return catalogSearchEntries;
}

/**
 * Searches the full bundled solid catalog by name, alias, and search term.
 *
 * A match on the canonical name or an alias ranks first, then a match on the search terms
 * Font Awesome publishes for the icon, then a match through the shared synonyms, and icons
 * of one rank run in label order. An alias match returns the canonical class, and an alias
 * stays valid for a choice already stored.
 *
 * @param {string} query
 * @param {number} [limit]
 * @returns {Array<{name: string, label: string, aliases: readonly string[]}>}
 */
export function searchFontAwesomeIcons(query, limit = 256) {
    const normalized = query.trim().replace(/^fa-/i, "");
    const entries = catalogEntries();
    const matches = normalized === ""
        ? entries
        : searchIconsByWords(entries, normalized, (entry) => entry.fields);
    return matches.slice(0, limit).map(({name, label, aliases}) => ({name, label, aliases}));
}

/**
 * The synonyms for the words people type, each list closest first.
 *
 * A key is one lowercase word, and so is every synonym, because a synonym is matched
 * against single words of a name or a search word. A plural finds the list of its singular.
 *
 * @type {Readonly<Record<string, readonly string[]>>}
 */
export const ICON_SEARCH_SYNONYMS = Object.freeze({
    account: ["user", "person", "profile", "key", "lock"],
    add: ["plus", "new", "create"],
    alert: ["warning", "bell", "exclamation", "notification", "danger", "siren"],
    animal: ["paw", "dog", "cat", "horse", "fish", "dove", "hippo"],
    audio: ["sound", "music", "volume", "speaker", "headphones", "microphone", "wave"],
    award: ["trophy", "medal", "crown", "ribbon", "star", "certificate"],
    ball: ["football", "basketball", "baseball", "volleyball", "futbol", "bowling"],
    bin: ["trash", "dumpster", "recycle", "garbage", "waste"],
    block: ["cube", "square", "ban", "stop", "box", "brick", "shield", "barrier"],
    book: ["read", "library", "journal", "bookmark", "magazine"],
    broken: ["crack", "slash", "burst", "bandage"],
    bug: ["virus", "insect", "spider", "error"],
    buy: ["cart", "bag", "basket", "dollar", "credit"],
    calendar: ["date", "day", "schedule", "month"],
    camera: ["photo", "video", "film", "image", "picture"],
    cancel: ["xmark", "ban", "cross", "stop", "close"],
    car: ["vehicle", "taxi", "truck", "van", "road"],
    caption: ["closed", "subtitle", "text", "comment", "language"],
    cat: ["paw", "animal", "pet"],
    caution: ["warning", "alert", "cone", "danger", "exclamation"],
    chart: ["graph", "bar", "pie", "line", "stats"],
    chat: ["comment", "message", "comments", "bubble", "sms"],
    child: ["kid", "baby", "boy", "girl", "children", "person", "family"],
    cinema: ["film", "movie", "clapperboard", "ticket", "popcorn", "video"],
    clock: ["time", "watch", "alarm", "hourglass", "stopwatch"],
    close: ["xmark", "cross", "cancel", "door"],
    cloud: ["weather", "storage", "upload", "download", "sky"],
    code: ["terminal", "laptop", "brackets", "file", "bug"],
    cold: ["snowflake", "ice", "winter", "temperature"],
    comedy: ["laugh", "smile", "mask", "masks", "theater"],
    computer: ["desktop", "laptop", "monitor", "pc", "display", "screen"],
    config: ["gear", "cog", "sliders", "wrench", "settings"],
    country: ["flag", "nation", "globe", "earth", "map"],
    danger: ["warning", "hazard", "skull", "radioactive", "biohazard", "fire", "alert"],
    data: ["database", "chart", "table", "server"],
    date: ["calendar", "day", "clock"],
    delete: ["trash", "remove", "eraser", "xmark", "ban", "minus", "garbage"],
    disk: ["drive", "floppy", "disc", "database", "record"],
    document: ["file", "paper", "page", "note", "text"],
    dog: ["paw", "bone", "animal", "pet"],
    done: ["check", "finish", "complete", "flag"],
    download: ["arrow", "save", "cloud", "inbox"],
    drama: ["masks", "mask", "theater", "face"],
    drink: ["glass", "mug", "coffee", "wine", "beer", "bottle", "martini"],
    drive: ["disk", "hard", "database", "server", "usb"],
    edit: ["pen", "pencil", "write", "marker", "eraser"],
    education: ["graduation", "school", "book", "chalkboard"],
    email: ["envelope", "mail", "at", "inbox"],
    energy: ["bolt", "battery", "plug", "power"],
    error: ["warning", "exclamation", "xmark", "bug", "ban"],
    eye: ["view", "visible", "watch", "see"],
    face: ["smile", "emoji", "user", "person", "head"],
    family: ["people", "child", "children", "users", "house", "heart"],
    fast: ["bolt", "rocket", "gauge", "forward", "lightning"],
    favorite: ["star", "heart", "bookmark", "crown", "award"],
    file: ["document", "paper", "page", "folder"],
    film: ["movie", "video", "clapperboard", "cinema", "camera", "ticket", "reel", "projector"],
    find: ["search", "magnifying", "binoculars"],
    fire: ["flame", "hot", "burn"],
    fix: ["wrench", "hammer", "screwdriver", "bandage", "tools"],
    flower: ["leaf", "seedling", "spa", "plant"],
    folder: ["directory", "file", "box", "archive"],
    food: ["utensils", "burger", "pizza", "apple", "bowl", "plate"],
    game: ["gamepad", "dice", "puzzle", "chess", "controller", "joystick"],
    garbage: ["trash", "dumpster", "recycle", "waste", "bin"],
    gift: ["present", "box", "ribbon"],
    graph: ["chart", "bar", "pie", "line"],
    group: ["people", "users", "team", "layer"],
    health: ["heart", "medical", "hospital", "pills", "stethoscope"],
    heart: ["love", "favorite", "like"],
    help: ["question", "info", "lightbulb", "support"],
    hidden: ["slash", "mask", "ghost", "invisible"],
    history: ["clock", "book", "landmark", "scroll"],
    home: ["house", "building", "door"],
    horror: ["ghost", "skull", "spider", "mask"],
    hot: ["fire", "sun", "temperature", "pepper"],
    house: ["home", "building"],
    human: ["person", "user", "man", "woman", "child", "people"],
    idea: ["lightbulb", "brain", "star"],
    image: ["picture", "photo", "camera", "painting"],
    info: ["information", "help", "question", "about"],
    internet: ["globe", "wifi", "network", "cloud", "link"],
    key: ["lock", "password", "access"],
    kid: ["child", "baby", "boy", "girl", "children"],
    label: ["tag", "bookmark", "price"],
    language: ["translate", "globe", "flag", "comment", "earth"],
    light: ["lightbulb", "sun", "lamp", "bolt"],
    like: ["heart", "thumbs", "star"],
    link: ["chain", "paperclip", "url"],
    list: ["table", "bars", "menu", "checklist"],
    location: ["pin", "map", "marker", "compass", "place", "gps"],
    lock: ["key", "secure", "password", "shield", "security"],
    love: ["heart", "kiss", "favorite"],
    mail: ["envelope", "email", "inbox", "letter", "message"],
    man: ["person", "male", "user", "people"],
    map: ["location", "pin", "compass", "route", "globe"],
    medical: ["hospital", "pills", "syringe", "stethoscope", "kit"],
    menu: ["bars", "list", "ellipsis"],
    message: ["comment", "chat", "envelope", "sms", "bubble"],
    money: ["dollar", "coins", "cash", "wallet", "credit", "sack"],
    moon: ["night", "dark", "sleep", "star"],
    movie: ["film", "video", "clapperboard", "cinema", "ticket", "camera", "popcorn"],
    music: ["song", "audio", "note", "headphones", "guitar", "microphone", "radio"],
    nation: ["country", "globe", "earth"],
    nature: ["tree", "leaf", "seedling", "mountain", "flower"],
    network: ["wifi", "server", "signal", "sitemap", "ethernet"],
    new: ["plus", "star", "sparkles", "certificate", "badge"],
    news: ["newspaper", "rss", "bullhorn", "broadcast"],
    night: ["moon", "dark", "star", "sleep"],
    no: ["ban", "xmark", "stop", "cross", "thumbs", "cancel"],
    ok: ["check", "thumbs", "yes", "done"],
    people: ["users", "person", "group", "team", "family", "user"],
    person: ["user", "people", "human", "man", "woman", "child", "face", "head", "silhouette", "profile"],
    pet: ["paw", "dog", "cat", "bone"],
    phone: ["mobile", "smartphone", "telephone", "call"],
    photo: ["image", "picture", "camera"],
    picture: ["image", "photo", "camera", "painting"],
    place: ["location", "map", "pin", "building"],
    plant: ["leaf", "seedling", "tree", "flower"],
    power: ["bolt", "plug", "battery", "energy"],
    price: ["tag", "dollar", "money", "cart"],
    prize: ["trophy", "medal", "award", "gift"],
    profile: ["user", "person", "id", "face", "silhouette"],
    quality: ["star", "award", "gem", "certificate", "medal", "gauge"],
    question: ["help", "info"],
    rain: ["cloud", "umbrella", "water", "drop"],
    rating: ["star", "thumbs", "award"],
    read: ["book", "glasses", "eye"],
    refresh: ["rotate", "sync", "arrows", "reload"],
    remove: ["delete", "trash", "minus", "xmark", "eraser"],
    save: ["floppy", "disk", "download", "bookmark"],
    school: ["graduation", "book", "pencil", "chalkboard"],
    science: ["flask", "atom", "microscope", "vial", "dna"],
    screen: ["monitor", "display", "desktop", "tv"],
    search: ["magnifying", "glass", "binoculars", "lookup"],
    security: ["lock", "shield", "key", "fingerprint"],
    series: ["tv", "television", "show", "film", "list"],
    server: ["database", "network", "cloud", "computer"],
    settings: ["gear", "cog", "sliders", "wrench", "tools", "options"],
    share: ["link", "arrow", "network", "nodes"],
    shop: ["store", "cart", "bag", "basket"],
    show: ["tv", "television", "series", "film", "screen"],
    snow: ["snowflake", "cold", "winter", "ice"],
    song: ["music", "audio", "note", "microphone"],
    sound: ["audio", "volume", "speaker", "music", "wave"],
    space: ["rocket", "star", "moon", "planet", "satellite", "astronaut"],
    speaker: ["volume", "sound", "audio"],
    sport: ["football", "basketball", "ball", "trophy", "medal", "futbol"],
    star: ["favorite", "rating", "sparkles", "award"],
    stats: ["chart", "graph", "bar", "pie"],
    stop: ["ban", "hand", "square", "octagon", "block", "sign"],
    storage: ["database", "server", "drive", "box", "archive", "warehouse"],
    subtitle: ["closed", "caption", "text", "comment", "language"],
    sun: ["day", "light", "weather", "sunny"],
    sync: ["rotate", "refresh", "arrows", "repeat"],
    tag: ["label", "price", "bookmark"],
    team: ["people", "users", "group"],
    television: ["tv", "screen", "monitor", "show"],
    time: ["clock", "hourglass", "stopwatch", "calendar", "timer"],
    tools: ["wrench", "screwdriver", "hammer", "toolbox", "gear"],
    translate: ["language", "globe"],
    trash: ["delete", "garbage", "bin", "recycle", "dumpster", "waste", "remove", "rubbish"],
    travel: ["plane", "suitcase", "luggage", "map", "car", "globe"],
    tree: ["leaf", "nature", "forest", "plant"],
    tv: ["television", "screen", "monitor", "show", "series"],
    upload: ["arrow", "cloud", "share"],
    user: ["person", "people", "profile", "account", "face", "silhouette"],
    video: ["film", "movie", "camera", "play", "clapperboard", "tv"],
    view: ["eye", "visible", "watch", "glasses"],
    warning: ["alert", "caution", "danger", "exclamation", "attention", "hazard", "error"],
    water: ["drop", "droplet", "wave", "rain", "ocean"],
    weather: ["sun", "cloud", "rain", "snow", "wind", "umbrella"],
    web: ["globe", "internet", "link", "browser"],
    wifi: ["wireless", "signal", "network", "internet"],
    win: ["trophy", "medal", "crown", "award"],
    woman: ["person", "female", "user", "people"],
    work: ["briefcase", "building", "laptop", "toolbox"],
    world: ["globe", "earth", "map"],
    write: ["pen", "pencil", "edit", "keyboard", "signature"],
    yes: ["check", "thumbs", "ok"],
});

/** The rank a search gives an icon that it does not match. */
export const ICON_SEARCH_NO_MATCH = -1;

/**
 * The ranks, lowest first.
 *
 * A whole name ranks first, then a name that begins with the typed words, then a word of a
 * name, then a word of the icon's own search words. A word that only begins with what was
 * typed follows the whole words, a name's before the icon's own, because a person who is
 * still typing a word has not said which icon they mean. A synonym comes after all of those,
 * and a match inside a longer word comes last, so a typed part of a word still finds
 * something.
 */
const RANK = Object.freeze({
    NAME: 0,
    NAME_START: 1,
    NAME_WORD: 2,
    OWN_WORD: 3,
    NAME_WORD_START: 4,
    OWN_WORD_START: 5,
    SYNONYM: 6,
    INSIDE_A_WORD: 7,
});

/**
 * @typedef {Object} IconSearchFields
 * @property {readonly string[]} names The icon's names as phrases, such as "photo film".
 * @property {ReadonlySet<string>} nameWords Every word of those names.
 * @property {ReadonlySet<string>} ownWords Every word of the icon's own search words.
 * @property {readonly string[]} ownPhrases The icon's own search words as they are written.
 * @property {ReadonlySet<string>} groupWords Every word of the group the icon is listed under.
 * @property {readonly string[]} allWords The name words and the own words, for a match inside a word.
 */

/**
 * Splits text into lowercase words at spaces, hyphens, underscores, colons, and slashes.
 *
 * @param {string} text
 * @returns {string[]}
 */
export function iconSearchWords(text) {
    return String(text).toLowerCase().split(/[\s\-_:/,.()'’]+/).filter(Boolean);
}

/**
 * Prepares an icon's names and search words once, so a search per keystroke only compares.
 *
 * @param {readonly string[]} names The icon's names, such as a Font Awesome class or "Language Flag".
 * @param {readonly string[]} ownWords The icon's own search words, each a word or a phrase.
 * @param {string} [group] The group the icon is listed under, such as Recommended's People.
 *     Typing the group's name finds every icon in it, which a synonym never does, so person
 *     finds the people of the People group and not its envelope and bell.
 * @returns {IconSearchFields}
 */
export function iconSearchFields(names, ownWords, group = "") {
    const nameWordLists = names.map((name) => iconSearchWords(String(name).replace(/^(?:fa-|auto:|utf:)/i, "")));
    const nameWords = new Set(nameWordLists.flat());
    const ownWordSet = new Set(ownWords.flatMap((word) => iconSearchWords(word)));
    return {
        names: nameWordLists.map((words) => words.join(" ")).filter(Boolean),
        nameWords,
        ownWords: ownWordSet,
        ownPhrases: ownWords.map((word) => iconSearchWords(word).join(" ")),
        groupWords: new Set(iconSearchWords(group)),
        allWords: [...nameWords, ...ownWordSet],
    };
}

/**
 * The synonyms Tabularr keeps for one typed word, or for its singular.
 *
 * @param {string} word
 * @returns {readonly string[]}
 */
export function iconSearchSynonyms(word) {
    const normalized = String(word).toLowerCase().trim();
    for (const candidate of [normalized, singular(normalized, "es"), singular(normalized, "s")]) {
        if (candidate !== "" && Object.hasOwn(ICON_SEARCH_SYNONYMS, candidate)) {
            return ICON_SEARCH_SYNONYMS[candidate];
        }
    }
    return [];
}

/**
 * Ranks one icon for a search, lowest first, or returns {@link ICON_SEARCH_NO_MATCH}.
 *
 * Every typed word has to match. The rank is the weakest of the words' matches, so a search
 * of two words where one is a name and the other only a synonym ranks as a synonym match.
 * An empty query matches every icon at the first rank.
 *
 * @param {string} query
 * @param {IconSearchFields} fields
 * @returns {number}
 */
export function iconSearchRank(query, fields) {
    const terms = iconSearchWords(query);
    if (terms.length === 0) {
        return RANK.NAME;
    }
    const phrase = terms.join(" ");
    if (fields.names.includes(phrase)) {
        return RANK.NAME;
    }
    if (fields.names.some((name) => name.startsWith(phrase + " "))) {
        return RANK.NAME_START;
    }
    let weakest = RANK.NAME_WORD;
    for (const term of terms) {
        const rank = termRank(term, fields);
        if (rank === ICON_SEARCH_NO_MATCH) {
            return ICON_SEARCH_NO_MATCH;
        }
        weakest = Math.max(weakest, rank);
    }
    if (terms.length > 1 && fields.ownPhrases.includes(phrase)) {
        weakest = Math.min(weakest, RANK.OWN_WORD);
    }
    return weakest;
}

/**
 * Searches a list of icons and returns the ones that match, closest first.
 *
 * Icons of the same rank keep the order they are given in, so a caller orders them by label
 * or keeps a curated order.
 *
 * @template T
 * @param {readonly T[]} items
 * @param {string} query
 * @param {(item: T) => IconSearchFields} fieldsOf
 * @returns {T[]}
 */
export function searchIconsByWords(items, query, fieldsOf) {
    const ranked = [];
    items.forEach(function (item, index) {
        const rank = iconSearchRank(query, fieldsOf(item));
        if (rank !== ICON_SEARCH_NO_MATCH) {
            ranked.push({item, rank, index});
        }
    });
    ranked.sort((left, right) => left.rank - right.rank || left.index - right.index);
    return ranked.map((entry) => entry.item);
}

/**
 * @param {string} term
 * @param {IconSearchFields} fields
 * @returns {number}
 */
function termRank(term, fields) {
    // A word and its plural are the same word, whichever of the two was typed.
    const forms = [term, term + "s", term + "es", singular(term, "es"), singular(term, "s")].filter(Boolean);
    if (forms.some((form) => fields.nameWords.has(form))) {
        return RANK.NAME_WORD;
    }
    if (forms.some((form) => fields.ownWords.has(form) || fields.groupWords.has(form))) {
        return RANK.OWN_WORD;
    }
    if (startsAWord(fields.nameWords, term)) {
        return RANK.NAME_WORD_START;
    }
    if (startsAWord(fields.ownWords, term) || startsAWord(fields.groupWords, term)) {
        return RANK.OWN_WORD_START;
    }
    for (const synonym of iconSearchSynonyms(term)) {
        for (const form of [synonym, synonym + "s", synonym + "es"]) {
            if (fields.nameWords.has(form) || fields.ownWords.has(form)) {
                return RANK.SYNONYM;
            }
        }
    }
    if (fields.allWords.some((word) => word.includes(term))) {
        return RANK.INSIDE_A_WORD;
    }
    return ICON_SEARCH_NO_MATCH;
}

/**
 * @param {ReadonlySet<string>} words
 * @param {string} term
 * @returns {boolean}
 */
function startsAWord(words, term) {
    for (const word of words) {
        if (word.startsWith(term)) {
            return true;
        }
    }
    return false;
}

/**
 * The word without one plural ending, or "" when it has none to drop.
 *
 * @param {string} word
 * @param {string} ending
 * @returns {string}
 */
function singular(word, ending) {
    return word.length > ending.length + 2 && word.endsWith(ending) ? word.slice(0, -ending.length) : "";
}
