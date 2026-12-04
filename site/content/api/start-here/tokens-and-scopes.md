---
title: Tokens and scopes
description: A script sends an API token with every request, and the token's scopes decide which operations it may call.
order: 2
where: ['Settings → Security']
---

## Create a token

Open {page:Settings.Security} and choose *New Token* under *API Tokens*. Give the token a name you will recognize later, such as the script's, and check only the *Permissions* the script needs. Every permission is checked by default.

*Expires* offers *Never*, *30 Days*, *90 Days*, and *1 Year*. A token cannot be extended, so a token that has run out is replaced by a new one. The token stays listed in *API Tokens*, where it can be copied again or revoked.

## Send the token

A request carries the token in the `Authorization` header. Replace `tabularr` with Tabularr's address, as [Your first request](overview.md#your-first-request) says.

```console title="Any request"
$ curl http://[[tabularr]]:7676/api/v1/libraries -H "Authorization: Bearer $TABULARR_TOKEN"
```

A missing, unknown, revoked, or expired token answers `401` `unauthenticated`, and a token without the operation's scope answers `403` `forbidden`. Ten refusals of one token within fifteen minutes and that token waits fifteen minutes, from any address, with `429` `throttled` and `Retry-After`, while every other token is still answered. Fifty refused tokens from one address within fifteen minutes, whatever the tokens, and the whole address waits the same way.

> [!NOTE]
> A browser that is signed in to Tabularr reaches the same operations with its session and holds every scope. It sends the session's `X-CSRF-Token` header on a request that changes something. A web page on another origin sends a token instead, once {page:Settings.Security} lists its origin under *Allowed Origins*.

## Scopes

Each operation names the one scope it needs, and the table lists the operations each scope opens.

<!-- api:scopes -->

Settings, tokens, backups, and streaming have no scope and stay out of the API, so a token can never mint a token or change how Tabularr is secured.

`tasks:run` starts the tasks [List tasks](/api/tasks/list-tasks) answers: what *Run Task* and a trigger start, and the scan tasks. The upkeep Tabularr runs itself, such as installing an update or emptying the trash, stays in Tabularr. A token moves a file to the trash or restores one only through the file's own operations, which need `library:write`.

## Path mappings

A path in a request or an answer is in the caller's view. When a script sees the library under other paths than Tabularr does, give its token *Path Mappings* in *API Tokens*. The token's mappings apply first, then *Client Path Translation* on {page:Settings.MediaTable}.
