// What every page shares: the theme switch, the screenshot lightbox, the request sample tabs,
// the copy buttons, the "/" key that opens search, the search as the visitor types, the
// download picker, the section menu's current page and its phone button, the page's tabs, the
// contents column's current section, the changelog's kind filter and the area a link to a
// changelog entry opens.
// theme.js sets the saved theme before paint.
(() => {
    const root = document.documentElement;

    const apply = (theme) => {
        root.dataset.theme = theme;
        for (const img of document.querySelectorAll("img[data-shot]")) {
            img.src = img.getAttribute("src").replace(/\/(dark|light)\//, "/" + theme + "/");
        }
        for (const img of document.querySelectorAll("img[data-logo]")) {
            const src = img.getAttribute("src").replace("-on-dark.svg", ".svg");
            img.src = theme === "dark" ? src.replace(/\.svg$/, "-on-dark.svg") : src;
        }
    };
    apply(root.dataset.theme === "light" ? "light" : "dark");

    const themeBtn = document.getElementById("theme-btn");
    if (themeBtn !== null) {
        themeBtn.addEventListener("click", () => {
            const next = root.dataset.theme === "light" ? "dark" : "light";
            apply(next);
            globalThis.siteTheme?.save(next);
        });
    }

    // A shot opens in the lightbox with its alt text as the caption. On a phone the shot shows
    // at full size: a finger pans it as the view scrolls, and a mouse drag pans it too. A click
    // that did not pan closes it.
    const box = document.getElementById("lightbox");
    if (box !== null) {
        const view = box.querySelector(".lightbox-view");
        const big = view.querySelector("img");
        const caption = box.querySelector(".lightbox-caption");
        let drag = null;
        let panned = false;
        document.addEventListener("click", (event) => {
            const img = event.target.closest("img[data-shot]");
            if (img === null) {
                return;
            }
            big.src = img.src;
            big.alt = img.alt;
            caption.textContent = img.alt;
            box.showModal();
            view.scrollTo(0, 0);
        });
        view.addEventListener("pointerdown", (event) => {
            if (event.pointerType !== "mouse" || event.button !== 0) {
                return;
            }
            drag = {x: event.clientX, y: event.clientY, left: view.scrollLeft, top: view.scrollTop};
            panned = false;
            view.setPointerCapture(event.pointerId);
        });
        view.addEventListener("pointermove", (event) => {
            if (drag === null) {
                return;
            }
            const dx = event.clientX - drag.x;
            const dy = event.clientY - drag.y;
            panned = panned || Math.abs(dx) + Math.abs(dy) > 4;
            view.scrollLeft = drag.left - dx;
            view.scrollTop = drag.top - dy;
        });
        const endDrag = () => { drag = null; };
        view.addEventListener("pointerup", endDrag);
        view.addEventListener("pointercancel", endDrag);
        box.addEventListener("click", () => {
            if (panned) {
                panned = false;
                return;
            }
            box.close();
        });
    }

    // An API request sample switches between curl and Python.
    for (const tab of document.querySelectorAll(".tabs [data-tab]")) {
        tab.addEventListener("click", () => {
            const box = tab.closest(".code");
            for (const other of box.querySelectorAll(".tabs [data-tab]")) {
                other.setAttribute("aria-selected", String(other === tab));
            }
            for (const pane of box.querySelectorAll("pre[data-pane]")) {
                pane.hidden = pane.dataset.pane !== tab.dataset.tab;
            }
        });
    }

    // A table too wide for its column breaks its labels and its code between their words, and one
    // that is still too wide scrolls in its box. A box that scrolls sideways takes the focus, so
    // the arrow keys scroll it. Safari gives such a box no tab stop of its own.
    const scrollers = document.querySelectorAll(".code pre, .table-scroll");
    const tables = document.querySelectorAll(".table-scroll");
    const markScrollers = () => {
        for (const box of tables) {
            box.classList.remove("is-tight");
        }
        for (const box of [...tables].filter((table) => table.scrollWidth > table.clientWidth + 1)) {
            box.classList.add("is-tight");
        }
        for (const box of scrollers) {
            if (box.scrollWidth > box.clientWidth + 1) {
                box.tabIndex = 0;
            } else {
                box.removeAttribute("tabindex");
            }
        }
    };
    markScrollers();
    window.addEventListener("resize", markScrollers);
    document.addEventListener("toggle", markScrollers, true);
    document.fonts?.ready.then(markScrollers);

    // A console block copies its commands without the prompt and without their output, and one
    // that holds no command copies as it is.
    for (const btn of document.querySelectorAll(".code .copy")) {
        btn.addEventListener("click", () => {
            const pre = btn.closest(".code").querySelector("pre:not([hidden])");
            let text = pre.textContent;
            if (pre.dataset.lang === "console") {
                const commands = text.split("\n").filter((line) => line.startsWith("$ ")).map((line) => line.slice(2));
                text = commands.length > 0 ? commands.join("\n") : text;
            }
            navigator.clipboard?.writeText(text).catch(() => {});
            btn.textContent = "Copied";
            setTimeout(() => { btn.textContent = "Copy"; }, 1500);
        });
    }

    const searchInput = document.getElementById("q");
    document.addEventListener("keydown", (event) => {
        const typing = event.target.closest("input, textarea, select, [contenteditable]");
        if (event.key !== "/" || typing !== null || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        event.preventDefault();
        if (searchInput === null) {
            window.location.href = document.querySelector(".search-pill")?.href ?? "/search";
        } else {
            searchInput.focus();
            searchInput.select();
        }
    });

    // A search box fetches the same page 150 ms after the last key, swaps in its results and
    // replaces the address, so the list keeps a URL. A link marked `data-search` inside the
    // results does the same, and so does a list that belongs to the form. Each changes the last
    // address asked for, so a choice made while another is on its way keeps both. Without this
    // script the form submits and the links open.
    const searchForm = document.querySelector(".search-box");
    const searchBox = searchForm?.querySelector("input[type='search']") ?? null;
    if (searchForm !== null && searchBox !== null) {
        let timer = 0;
        let pending = null;
        let asked = window.location.pathname + window.location.search;
        const run = async (url) => {
            clearTimeout(timer);
            pending?.abort();
            pending = new AbortController();
            asked = url;
            try {
                const answer = await fetch(url, {signal: pending.signal});
                const page = new DOMParser().parseFromString(await answer.text(), "text/html");
                const fresh = page.getElementById("search-results");
                if (fresh === null) {
                    return false;
                }
                const focused = document.activeElement?.id ?? "";
                document.getElementById("search-results").replaceWith(fresh);
                if (focused !== "" && document.activeElement?.id !== focused) {
                    document.getElementById(focused)?.focus();
                }
                history.replaceState(null, "", url);
                return true;
            } catch {
                // An aborted or failed fetch leaves the list as it was.
                return false;
            }
        };
        const urlWith = (base, changes) => {
            const url = new URL(base, window.location.href);
            for (const [name, value] of Object.entries({...changes, [searchBox.name]: searchBox.value})) {
                url.searchParams.set(name, value);
            }
            for (const [name, value] of [...url.searchParams]) {
                if (value.trim() === "") {
                    url.searchParams.delete(name);
                }
            }
            return url.pathname + url.search;
        };
        // New words or another order start from the first page.
        const typed = () => run(urlWith(asked, {page: ""}));
        const later = () => {
            clearTimeout(timer);
            timer = setTimeout(typed, 150);
        };

        searchBox.addEventListener("input", later);
        searchBox.addEventListener("keydown", (event) => {
            if (event.key === "Escape") {
                event.preventDefault();
                searchBox.value = "";
                later();
            }
        });
        searchForm.addEventListener("submit", (event) => {
            event.preventDefault();
            typed();
        });
        document.addEventListener("change", (event) => {
            if (event.target !== searchBox && event.target.form === searchForm) {
                run(urlWith(asked, {page: "", [event.target.name]: event.target.value}));
            }
        });
        document.addEventListener("click", async (event) => {
            const link = event.target.closest("#search-results a[data-search]");
            if (link === null || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
                return;
            }
            event.preventDefault();
            const done = await run(urlWith(link.getAttribute("href"), {}));
            if (done && link.dataset.search === "top") {
                document.getElementById("search-results").scrollIntoView();
            }
        });
        if (searchBox.autofocus) {
            searchBox.setSelectionRange(searchBox.value.length, searchBox.value.length);
        }
    }

    // A phone's header menu scrolls sideways, and opens with the current page's link in view.
    const current = document.querySelector("nav.main a[aria-current]");
    if (current !== null && current.parentElement.scrollWidth > current.parentElement.clientWidth) {
        current.parentElement.scrollLeft = current.offsetLeft - current.parentElement.offsetLeft - 60;
    }

    // A link to an entry inside a closed area opens that area, so the entry shows. A fragment
    // that is not valid percent encoding names no entry.
    const fragment = () => {
        try {
            return decodeURIComponent(window.location.hash.slice(1));
        } catch {
            return "";
        }
    };
    const reveal = () => {
        const id = fragment();
        const target = id !== "" ? document.getElementById(id) : null;
        const area = target?.closest("details:not([open])");
        if (area) {
            area.open = true;
            target.scrollIntoView();
        }
    };
    reveal();
    window.addEventListener("hashchange", reveal);

    // The section menu scrolls to the current page, which the API's long menu hides. A task page
    // has no link of its own there, so the menu scrolls to its category's link instead.
    const menu = document.querySelector(".docs-nav");
    const here = menu?.querySelector("a[aria-current='page']") ?? menu?.querySelector("a[aria-current]");
    if (here && menu.scrollHeight > menu.clientHeight && here.offsetTop > menu.clientHeight - 80) {
        menu.scrollTop = here.offsetTop - menu.clientHeight / 2;
    }

    // On a phone the menu closes behind its button, so a page opens with its own text in view.
    const menuToggle = menu?.querySelector(".docs-nav-toggle");
    menuToggle?.addEventListener("click", () => {
        const open = menu.classList.toggle("is-open");
        menuToggle.setAttribute("aria-expanded", String(open));
    });

    // A step's tabs show one version. Choosing a tab switches every block on the page with the
    // same tabs and is remembered for the next page. A first visit opens on the visitor's system.
    const tabBoxes = Array.from(document.querySelectorAll("[data-tabs]"));
    const tabsOf = (box) => Array.from(box.querySelectorAll("[role='tab']"));
    const tabSet = (box) => tabsOf(box).map((tab) => tab.dataset.tab).join(",");
    const showTab = (set, slug) => {
        for (const box of tabBoxes.filter((candidate) => tabSet(candidate) === set)) {
            for (const tab of tabsOf(box)) {
                const on = tab.dataset.tab === slug;
                tab.setAttribute("aria-selected", String(on));
                tab.tabIndex = on ? 0 : -1;
            }
            for (const panel of box.querySelectorAll("[data-panel]")) {
                panel.classList.toggle("is-on", panel.dataset.panel === slug);
            }
        }
        markScrollers();
    };
    const chooseTab = (tab) => {
        const set = tabSet(tab.closest("[data-tabs]"));
        showTab(set, tab.dataset.tab);
        try {
            localStorage.setItem("tabularr-site-tab:" + set, tab.dataset.tab);
        } catch {
            // A blocked store keeps the tabs working for this page.
        }
    };
    for (const box of tabBoxes) {
        const tabs = tabsOf(box);
        const set = tabSet(box);
        let saved = null;
        try {
            saved = localStorage.getItem("tabularr-site-tab:" + set);
        } catch {
            // A blocked store falls back to the visitor's system.
        }
        // An iPad names itself Macintosh too, and only its touch screen tells it from a Mac, as on
        // the download page, so an iPad keeps the first tab.
        const agent = navigator.userAgent;
        const mac = /Macintosh/.test(agent) && navigator.maxTouchPoints < 2;
        const system = /Windows/.test(agent) ? "windows" : mac ? "mac" : /Linux/.test(agent) ? "linux" : "";
        const start = [saved, system].find((slug) => tabs.some((tab) => tab.dataset.tab === slug));
        if (start !== undefined) {
            showTab(set, start);
        }
        box.querySelector("[role='tablist']").addEventListener("click", (event) => {
            const tab = event.target.closest("[role='tab']");
            if (tab !== null) {
                chooseTab(tab);
            }
        });
        box.querySelector("[role='tablist']").addEventListener("keydown", (event) => {
            const step = {ArrowRight: 1, ArrowLeft: -1}[event.key];
            if (step === undefined) {
                return;
            }
            event.preventDefault();
            const next = tabs[(tabs.indexOf(event.target) + step + tabs.length) % tabs.length];
            chooseTab(next);
            next.focus();
        });
    }

    // The download picker shows one panel: the platform the address names, else the visitor's
    // own. Without this script every panel shows.
    const picks = document.querySelectorAll(".pick");
    if (picks.length > 0) {
        const show = (os) => {
            for (const p of picks) {
                p.setAttribute("aria-selected", String(p.dataset.os === os));
            }
            for (const panel of document.querySelectorAll(".download-panel")) {
                panel.hidden = panel.dataset.panel !== os;
            }
        };
        // An iPad names itself Macintosh too, and only its touch screen tells it from a Mac.
        const ua = navigator.userAgent;
        const mac = /Macintosh/.test(ua) && navigator.maxTouchPoints < 2;
        const yours = /Windows/.test(ua) ? "windows" : mac ? "macos" : /Fedora|Red Hat|Rocky/.test(ua) ? "rpm" : /SUSE/.test(ua) ? "opensuse" : /Linux/.test(ua) ? "deb" : "docker";
        const known = (os) => Array.from(picks).some((p) => p.dataset.os === os);
        document.querySelector(`.pick[data-os="${yours}"]`)?.classList.add("is-yours");
        for (const p of picks) {
            p.addEventListener("click", () => {
                show(p.dataset.os);
                history.replaceState(null, "", "#" + p.dataset.os);
            });
        }
        const named = window.location.hash.slice(1);
        show(known(named) ? named : known(yours) ? yours : picks[0].dataset.os);
        window.addEventListener("hashchange", () => {
            const os = window.location.hash.slice(1);
            if (known(os)) {
                show(os);
            }
        });
    }

    // The kind buttons show one kind of change across the page, or all of them.
    const kindButtons = document.querySelectorAll(".kinds button");
    for (const btn of kindButtons) {
        btn.addEventListener("click", () => {
            for (const other of kindButtons) {
                other.setAttribute("aria-pressed", String(other === btn));
            }
            for (const group of document.querySelectorAll("[data-kind]")) {
                group.hidden = btn.dataset.show !== "all" && group.dataset.kind !== btn.dataset.show;
            }
        });
    }

    // The contents column, and the changelog's version list, mark the section the reader is in.
    const toc = document.querySelectorAll(".toc a[href^='#'], .versions a[href^='#']");
    if (toc.length > 0) {
        const targets = Array.from(toc, (a) => document.getElementById(a.getAttribute("href").slice(1))).filter(Boolean);
        const mark = () => {
            let current = targets[0];
            for (const t of targets) {
                if (t.getBoundingClientRect().top < 110) {
                    current = t;
                }
            }
            for (const a of toc) {
                a.classList.toggle("on", a.getAttribute("href") === "#" + current.id);
            }
        };
        document.addEventListener("scroll", mark, {passive: true});
        mark();
    }
})();
