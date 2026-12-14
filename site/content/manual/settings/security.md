---
title: Security
description: Security decides who must sign in and from where, how long a session lasts, which proxies and networks Tabularr trusts, and which programs hold an API token.
order: 17
where:
  - Settings → Security
covers:
  - page:Settings.Security
  - src/Web/Views/pages/settings/security.php
  - src/Web/Views/partials/settings/security
  - web/assets/js/app/settings-security.js
  - web/assets/js/app/settings-api-tokens.js
  - setting:security_authentication_method
  - setting:server.listen
  - setting:security_network_access
  - setting:security_authentication_required
  - setting:security.session_idle_minutes
  - setting:security.session_max_age_days
  - setting:security.remember_me_days
  - setting:security_trusted_proxies
  - setting:security_allowed_networks
  - setting:security_api_allowed_origins
  - setting:security_allowed_host_names
  - setting:security_certificate_validation
help:
  - page:Settings.Security
  - subject:sign-in-methods#authentication
  - subject:network-and-certificates#network-and-certificates
---

Come here before you open Tabularr to anyone outside your own network, and when another program needs a token to call it. A new install doesn't ask anyone to sign in. It only answers your local network, and *In My Windows Account* and the Mac app only answer the computer they run on. [Sign in and secure it](../../guides/getting-started/sign-in-and-secure-it.md) walks through each step.

## Authentication

| Setting | What it does |
|---|---|
| {setting:security_authentication_method} | *Forms (Login Page)* asks for the username and password on a sign-in page. *Basic (Browser Popup)* asks through the browser's own box, for a client that can't show the page. *None (Disabled)* doesn't ask anyone. |
| *Username* | The account name typed to sign in. Changing it signs out every other browser. |
| *Password*, *Password Confirmation* | A new password of 8 to 72 characters, typed twice. An accented letter counts as two. A new password signs out every other browser. A password on Tabularr's list of common passwords is refused, whatever its capitals. Leave both blank to keep the current one. |
| *Current Password* | Shown while sign-in is on and a password is set. You need it to save a new username or password, to turn sign-in off, to change {setting:security_authentication_required} away from *Enabled*, or to add a {setting:security_trusted_proxies} entry while it is *Disabled for Local Addresses*. A wrong one counts as a failed sign-in. |

Saving a new username or password signs out every other browser. The browser you saved from stays signed in.

## Access Policy

| Setting | What it does |
|---|---|
| {setting:server.listen} | Shown for *In My Windows Account* and the Mac app. *This Computer Only* only answers this computer. *Any Device on the Network* answers other devices too, and needs a password with {setting:security_authentication_required} set to *Enabled*. A change takes effect when Tabularr restarts. |
| {setting:security_network_access} | *Local Network Only* refuses every request from outside your local network and the allowed networks below. *Anywhere* accepts them, and only takes effect once a password is set. |
| {setting:security_authentication_required} | *Enabled* makes every request sign in. *Disabled for Local Addresses* lets a device on your local network in without signing in, which trusts the client's address and so is only as safe as the proxy settings below. It only takes effect under *Local Network Only*, and never for a visitor passed on by a relay on the server, so under *Anywhere* every visitor signs in. Under Docker Desktop, and on Podman's slirp4netns network, Tabularr can't tell its visitors apart, so every visitor still signs in, and a notice above this setting says so. |
| {setting:security_allowed_host_names} | Names Tabularr answers to, besides its IP addresses, `localhost`, this computer's own names, and the host of *Tabularr Address*. Any other name gets a page that says to open Tabularr by its IP address instead. A browser already signed in under a name adds that name here automatically. Names Tabularr refused show above the field with *Add* and *Dismiss*, up to the 20 most recent, with a count of any older ones. |

The page won't save *Anywhere* while no password is set, and refuses a change that would lock out the browser making it. On a page served over plain HTTP, saving *Anywhere* asks you to confirm once, because a password typed on a device outside your network would then cross the internet unencrypted. The dialog names HTTPS and a VPN as the ways to keep them encrypted. *Allow Anywhere* saves, and *Cancel* saves nothing and keeps your changes on the page. A line under *Network Access* says the save will ask while *Anywhere* is chosen. Once *Anywhere* is saved, the page asks nothing more. A list of host names that leaves out the name this page is open under is refused too.

## Sessions

| Setting | What it does |
|---|---|
| {setting:security.session_idle_minutes} | Signs out a session that has gone this long without a request. A page that is just left open doesn't send any that count, so it is signed out too. 0, the default, never signs out, so a long scan is never interrupted by a sign-in prompt. |
| {setting:security.session_max_age_days} | Signs out a session this long after it signed in, however active it has been. 0, the default, never signs out. |
| {setting:security.remember_me_days} | How long a sign-in with the remember box checked lasts, 30 days by default, unless one of the two limits above ends it sooner. A change applies from the next sign-in. |

## Network and Certificates

Every setting here is advanced.

| Setting | What it does |
|---|---|
| {setting:security_trusted_proxies} | The addresses or CIDR blocks of proxies Tabularr trusts to report a visitor's address, the host name they used, and whether they came over HTTPS. Leave it blank unless a reverse proxy is in front of Tabularr. Without it, every visitor coming through the proxy looks like the proxy. |
| {setting:security_allowed_networks} | Address blocks that count as local under *Local Network Only*. Visitors from them still sign in once a password is set. Blank allows only the private address ranges. *Use Private Networks*, *Add Server Networks*, and *Add Tailscale* fill it in. |
| {setting:security_api_allowed_origins} | Web pages from these origins may call the API from a browser, each with its own API token. Blank allows none. |
| {setting:security_certificate_validation} | How strictly an outgoing HTTPS call to an address you enter, such as a connection or a notification target, checks the other side's certificate. TMDB, TVDB, plex.tv, Discord, and ntfy.sh are always checked, whatever this is set to. *Disabled for Local Addresses* accepts a self-signed certificate from a private IP address, but never from a host name. *Disabled* accepts any certificate, which is never safe outside your own network. |

## API Tokens

A token lets a program or a script use Tabularr without a password. *New Token* opens *New API Token*, which [the guide](../../guides/getting-started/sign-in-and-secure-it.md#create-an-api-token) describes field by field. Each token's card shows:

- its name
- the token, with *Show token* to reveal it and a copy button
- its scopes
- any path mappings
- when it expires
- when it was last used

*Revoke* stops it working at once. A trigger can make its own token when you add it. *Show Revoked and Expired Tokens* lists the ones that no longer work.

## Pitfalls

### Outside visitors are refused behind a proxy

The proxy's address isn't in {setting:security_trusted_proxies}, so every request it passes on counts as coming from outside. {page:Settings.Status} names the address of a proxy it saw passing requests on, and adding it there clears the warning.

### Unknown Host Name

You opened Tabularr by a name it doesn't know, such as a name you gave it in your router, a Tailscale name, or a container's service name. The check stops a web page from borrowing a name that points at Tabularr and using it from your browser. Open Tabularr by its IP address, then add the name under {setting:security_allowed_host_names}, or press *Add* beside it. Inside a container Tabularr can't read your server's own names, so add those too.

### Not encrypted in the top bar

This page reached you from outside your local network over plain HTTP, so your password and session went across the internet unencrypted. Put a reverse proxy with HTTPS in front of Tabularr, or reach it through a VPN such as Tailscale. {page:Settings.Status} names the last such address until Tabularr restarts.

### Locked out after a forgotten password

Set `security_authentication_method` to `none` in `config.json`, restart Tabularr, and open this page again. [If you are locked out](../../guides/getting-started/sign-in-and-secure-it.md#if-you-are-locked-out) gives the file's place for each install.
