---
title: Overview
description: The API lets a script read the library, launch tasks, and follow their jobs over HTTP, with the same rules Tabularr's own pages follow.
order: 1
---

<!-- api:description -->

## Your first request

Create an API token on {page:Settings.Security} under *API Tokens*, then ask Tabularr who you are. Put your token in place of `your-token`, and replace `tabularr` with the address of the computer that runs Tabularr, such as `192.168.1.20`, or `localhost` on that computer itself. Every example in this reference uses `tabularr` the same way. Any other name that reaches the computer works as well, such as a container's service name, because Tabularr answers a request that carries a valid token under any name.

```console title="Check the token"
$ export TABULARR_TOKEN=[[your-token]]
$ curl http://[[tabularr]]:7676/api/v1/system/status -H "Authorization: Bearer $TABULARR_TOKEN"
```

The answer names the running version and the scopes the token holds. [Tokens and scopes](tokens-and-scopes.md) says what each scope allows.

## The description

Tabularr serves its OpenAPI 3.1 description at `/api/v1/openapi.json` to anybody, and this site offers the same file at [/openapi.json](/openapi.json). Every operation in the menu is rendered from it, so a tool that reads OpenAPI generates a client from the same source.

| Page | What it covers |
|---|---|
| [Tokens and scopes](tokens-and-scopes.md) | How a script authenticates, and what each scope allows |
| [Errors](errors.md) | Every error code, when it answers, and what it looks like |
| [Paging](paging.md) | How a list pages by cursor, sorts, and counts |
