---
title: Developer
description: Developer lists every setting Tabularr knows, with its stored value, its type, its default, and where it is kept, and Tabularr's own internal state. It changes nothing.
order: 27
where:
  - Settings → Developer
covers:
  - page:Settings.Developer
  - src/Web/Views/pages/settings/developer.php
  - web/assets/js/app/settings-developer.js
  - src/Config/SettingsRegistry.php
help:
  - page:Settings.Developer
---

Come here when a setting doesn't behave the way its page says, or when a support request asks what a value is set to. It shows the values Tabularr actually uses, including the ones no other page shows.

The page only appears in the settings menu while `development_mode` is `true` in `config.json`. Otherwise its address shows a page-not-found error.

## The list

Each group of settings has a section, and each row shows:

| Part | Holds |
|---|---|
| The key | The setting's name in Tabularr, such as `library_read_only` |
| The store | `config.json` for this machine's settings, `app_settings` for those kept in the database, or internal state for what Tabularr records about itself |
| Type, default, and bounds | The kind of value, the value a new install starts with, and the lowest and highest it accepts |
| The value | What is stored now, or a dash when nothing is |

*Internal State* shows what Tabularr remembers between visits, such as the last view of the {page:MediaTable}, your pinned tasks in *Run Task*, and your favorite folders. It is listed so you can find a stuck value, not so you can edit it.

The search box at the top hides every row whose key doesn't contain the text, and any group left empty.

## Change a value

Change a setting on its own page, where its description says what it does. A value in `config.json` can also be edited in that file while Tabularr is stopped. The *Developer* page itself can't save anything.
