---
title: Sign in and secure it
description: A new install serves your local network only and asks no one to sign in. Set a password before you reach it from anywhere else.
order: 16
start: 4
where: ['Settings → Security']
covers:
  - src/Web/Views/partials/settings/security/modals.php
  - page:Settings.Security
  - page:Settings.Status
  - setting:security_authentication_method
  - setting:security_authentication_required
  - setting:security_network_access
  - setting:server.listen
  - setting:security_allowed_networks
  - setting:security_trusted_proxies
  - setting:security.session_idle_minutes
  - setting:security.session_max_age_days
  - setting:security.remember_me_days
  - src/Web/Views/pages/login.php
  - src/Web/Views/partials/settings/security/section-authentication.php
  - src/Web/Views/partials/settings/security/section-access-policy.php
  - src/Web/Views/partials/settings/security/section-sessions.php
  - src/Web/Views/partials/settings/security/section-network.php
  - src/Web/Security/AuthMethod.php
  - src/Web/Security/AuthRequirement.php
  - src/Web/Security/NetworkAccess.php
  - src/Web/Security/AuthenticationDisabledHealthCheck.php
  - src/Web/Security/PlainHttpVisitorsHealthCheck.php
  - src/Web/Security/LoopbackRelayHealthCheck.php
  - src/Web/Views/partials/topbar-plain-http.php
  - src/Web/Security/LoginRateLimiter.php
  - src/Web/Controllers/SecurityController.php
  - src/Web/Views/partials/setup/security.php
  - src/Web/Setup/SetupSecurityStep.php
help:
  - dialog:api-token#create-an-api-token
---

## Set up sign-in on a new install

The first person who opens a new install lands on the Welcome of {page:Setup}, where they pick a theme and then walk through seven steps, sign-in among them in its *Security* step. Open Tabularr right after you install it, so that the first person is you. On an install that already has a library, sign-in is on {page:Settings.Security}. Either way you can set a password now or leave sign-in off.

A new install can instead show every visitor a page that asks for a one-time claim code until someone enters it, and only an administrator of the computer it runs on can read the code. It does so only when you turn it on before the first start, as [The optional claim code](claim-code.md) says. An upgraded install never asks for a code.

## What a new install allows

A new install answers every device on your local network without a sign-in, and refuses every request from outside it. Your local network is the private address ranges your router hands out.

| Device | No password set | Password set |
|---|---|---|
| On your local network | Served | Signs in |
| Outside it, with {setting:security_network_access} at *Local Network Only* | Refused | Refused |
| Outside it, with {setting:security_network_access} at *Anywhere* | Refused | Signs in |

Under Docker Desktop every visitor arrives from a private address, so each one counts as on your local network, as [Reach it from another computer](docker-desktop-on-windows.md#reach-it-from-another-computer) warns. A password is what protects Tabularr there.

The Windows installer's *In My Windows Account* and the Mac app go one step further, because they run for the person at the computer. They answer that computer alone, and [Use it from another device](#use-it-from-another-device) opens them to the rest of your network.

While no password is set, {page:Settings.Status} and the badge in the top bar remind you that no password is set. It is a reminder rather than a problem, so the badge shows it in blue and doesn't count it among the problems. Dismissed, the reminder comes back after 7 days, or at once when more devices can use Tabularr than it named, such as when you add an allowed network.

## Set a password

Open {page:Settings.Security} and set {setting:security_authentication_method} to *Forms (Login Page)*. Fill in *Username*, *Password*, and *Password Confirmation*, then choose *Save*. A password needs at least 8 characters and at most 72 bytes, where an accented letter takes two. Tabularr refuses one on its list of common passwords, such as `password1`, in capitals or not.

![The Authentication and Access Policy sections of Settings → Security](shot:security-sign-in "Authentication set to Forms, with Tabularr open to the local network only.")

The browser you saved from stays signed in. Every other browser opens the sign-in page, where *Sign In* starts a session. It ends when the browser closes, unless the remember box below the password was checked.

*Basic (Browser Popup)* checks the same account through the browser's own sign-in box rather than a page. Choose it only for a client that cannot show the sign-in page.

Changing the password or the username signs out every other browser at once. Each of them then counts as a browser that has never signed in, until it signs in with the new password, as [If you are locked out](#if-you-are-locked-out) explains. The browser you saved from keeps counting as one that signed in. Restoring a backup that holds another password or username does the same, for every browser.

## Use it from another device

*In My Windows Account* on Windows and the Mac app answer only the computer they run on, so a phone or another computer on your network gets no answer. To let them in:

1. Set a password, as [Set a password](#set-a-password) shows.
2. Keep {setting:security_authentication_required} at *Enabled*.
3. Set {setting:server.listen} to *Any Device on the Network*, choose *Save*, and restart Tabularr from its menu.

The page refuses *Any Device on the Network* while a visitor from the network could skip the sign-in, and refuses turning the sign-in off while other devices can connect. Set {setting:server.listen} back to *This Computer Only* first.

## Who Can Connect in Setup

The *Security* step of {page:Setup} asks the same questions as {page:Settings.Security}: a username and password, and *Who Can Connect*. Each choice there sets the settings in this table, so the step and the page always show the same answer.

| Choice | Who reaches Tabularr | What it sets |
|---|---|---|
| *This Computer Only* | The computer Tabularr runs on, from any account on it | {setting:server.listen} at *This Computer Only* |
| *Local Network Only* | The devices on your local network, and any network in {setting:security_allowed_networks} | {setting:server.listen} at *Any Device on the Network*, and {setting:security_network_access} at *Local Network Only* |
| *Anywhere* | Any device that reaches Tabularr's address, after it signs in | {setting:server.listen} at *Any Device on the Network*, and {setting:security_network_access} at *Anywhere* |

*This Computer Only* is a choice only in My Windows Account on Windows and in the Mac app. A Windows Service, Linux, Docker, and Homebrew answer on every network address, so there the step shows the other two choices and one line that says why.

The step saves through the *Security* page, so it refuses what that page refuses. *Anywhere* needs a password. On *In My Windows Account* and in the Mac app, *Local Network Only* needs one too. Saving *Anywhere* from a page served over plain HTTP asks you to confirm first, as [Reach it from outside your network](#reach-it-from-outside-your-network) explains. A move to or from *This Computer Only* takes effect when Tabularr restarts.

Typing a password while sign-in is off turns sign-in on, and from then on every visitor signs in on the sign-in page. Once sign-in is on, the step keeps it on. The password field then says a password is saved, without showing it. Leave the password fields blank to keep the current password, and type the current one to set a new password or username.

## Skip the sign-in at home

Set {setting:security_authentication_required} to *Disabled for Local Addresses*, and type your password under *Current Password* to save it. Devices on your local network then reach Tabularr without signing in, and a device anywhere else still signs in. It works only while {setting:security_network_access} is *Local Network Only*: under *Anywhere* every visitor signs in, the local network too. *In My Windows Account* and the Mac app then answer this computer alone.

Docker Desktop is an exception, and so is Podman when its container runs on the slirp4netns network rather than the pasta network that [Install with rootless Podman](install-with-rootless-podman.md) sets. Tabularr cannot tell their visitors apart, so every visitor still signs in.

> [!CAUTION]
> **A reverse proxy makes every visitor look like the proxy.** If one sits in front of Tabularr, list its address in {setting:security_trusted_proxies}, or keep {setting:security_authentication_required} at *Enabled*.

{setting:security_trusted_proxies} and {setting:security_allowed_networks} are under *Network and Certificates*, which the *Show advanced* switch in the page header reveals.

## Reach it from outside your network

There are four ways. The first two need nothing opened to the internet, and the last two put HTTPS in front of Tabularr.

| Way | What to set |
|---|---|
| A VPN such as Tailscale | Choose *Add Tailscale* beside {setting:security_allowed_networks}, then *Save* |
| An SSH tunnel to the server | Nothing, because the tunnel arrives from the server itself |
| A reverse proxy with HTTPS | A password, {setting:security_network_access} at *Anywhere*, and the proxy's address in {setting:security_trusted_proxies}, as [Behind a reverse proxy](behind-a-reverse-proxy.md) describes |
| Cloudflare Tunnel | A password, {setting:security_network_access} at *Anywhere*, and the address `cloudflared` reaches Tabularr from in {setting:security_trusted_proxies}, as [A Cloudflare Tunnel](#a-cloudflare-tunnel) describes |

A device in an allowed network reaches Tabularr as a local one does, and still signs in once a password is set. *Add Server Networks* adds this server's own networks that do not count as local already, such as a home network with public IPv6 addresses.

<!-- fold What is a reverse proxy? -->

A reverse proxy is a web server that stands in front of Tabularr, takes each visitor's request, and passes it on, usually adding HTTPS. Caddy, Nginx, and Traefik are common ones.

<!-- /fold -->

The tunnel forwards port 7676 on your computer to port 7676 on the server. Run this on your computer, with your account on the server in place of `you` and the server's address in place of `server.example`:

```console title="Terminal"
$ ssh -L 7676:localhost:7676 [[you]]@[[server.example]]
```

Then open `http://localhost:7676` on your computer while the SSH session stays open. `localhost` in the command means the server itself, as seen from the server, so Tabularr answers it as a local visitor.

The page refuses *Anywhere* until a password is set, and refuses any change that would lock out the browser making it.

A port opened on your router straight to Tabularr is not one of the four ways. It serves plain HTTP, so your password and session cross every network between you and home unencrypted, and anyone on one of them can read them. Tabularr still allows it. Saving *Anywhere* from a page served over plain HTTP asks you to confirm it in a dialog first. A visitor from outside who arrives over plain HTTP sees a warning on the sign-in page and *Not encrypted* in the top bar, and {page:Settings.Status} names its address until Tabularr restarts.

> [!CAUTION]
> **A relay or a router that passes visitors on without naming them makes each one look local.** A forward set up with `socat`, `ssh -R`, `netsh interface portproxy`, or a tunnel in TCP mode connects to Tabularr from the server itself. A router that rewrites each visitor's address to its own, called source NAT, NAT loopback, or hairpin NAT, connects from your local network. Either way *Local Network Only* lets every visitor in, and *Disabled for Local Addresses* asks none of them to sign in. {page:Settings.Status} warns about a relay on the server once a visitor asks for a name or port that is not the server's own, or for one of the server's own network addresses, which only a relay hands in from the server itself. It cannot see source NAT on a router, so use one of the four ways above instead of a router forward.

<!-- fold What is source NAT? -->

A router normally passes a visitor's own address on to the computer it forwards to. Some routers replace it with the router's own address, so that the answer comes back through the router. Tabularr then sees the router, which sits on your local network, instead of the visitor somewhere on the internet. Router settings call it NAT loopback, hairpin NAT, or masquerading.

<!-- /fold -->

<!-- fold What is the difference between HTTP and HTTPS? -->

HTTPS encrypts everything a browser and a server say to each other, so the networks in between carry it without being able to read it. HTTP sends the same words in the clear. The address bar tells them apart: an address that starts with `https://` is encrypted, and one that starts with `http://` is not. Tabularr itself speaks HTTP, and a reverse proxy, Cloudflare Tunnel, or a VPN adds the encryption in front of it.

<!-- /fold -->

### A Cloudflare Tunnel

A Cloudflare Tunnel runs a small program, `cloudflared`, on your server. It connects out to Cloudflare, which answers your name over HTTPS and passes each visit down the tunnel to Tabularr, so nothing on your router is opened. Set the tunnel up in Cloudflare's dashboard as its own guide says, and give its public hostname the address `cloudflared` reaches Tabularr at, which is `http://localhost:7676` when both run on one computer.

`cloudflared` names each visitor in `X-Forwarded-For`, and Tabularr reads that name only from a proxy it trusts. Until you list one, every visit through the tunnel counts as coming from outside your network, and *Local Network Only* refuses it. List the address as for any proxy:

| Where `cloudflared` runs | What to list in {setting:security_trusted_proxies} |
|---|---|
| On the computer that runs Tabularr's package | `127.0.0.1` |
| In Docker | The address block of its Docker network, as [Trust the proxy](behind-a-reverse-proxy.md#trust-the-proxy) shows |

Once the tunnel's address is listed, Tabularr answers the name the tunnel passes on, and needs no entry for it in {setting:security_allowed_host_names}.

### Add a sign-in in front of Tabularr

A sign-in in front of Tabularr asks each visitor who they are before the visit reaches Tabularr at all, so a stranger on the internet never sees Tabularr's own sign-in page. Cloudflare Access adds one to a Cloudflare Tunnel, and Authelia or Authentik adds one to a reverse proxy. Each can ask for a second step, such as a code from your phone, which Tabularr's own sign-in does not. Keep Tabularr's password set as well.

Leave a way through for each program that opens Tabularr by that name rather than a person:

| Path | Who opens it |
|---|---|
| `/api/health` | An uptime monitor, and the proxy's own check |
| `/api/v1/` | A program that uses an API token |
| `/hooks/` | Sonarr, Radarr, or Bazarr, when they reach Tabularr by that name |

A program on your local network that opens Tabularr at its own address on port 7676 needs none of these, because it does not pass through the name.

## Open it by a name

Tabularr answers to its IP address, `localhost`, and this computer's own names, such as `nas` and `nas.local`, as soon as it is installed. A name set up anywhere else needs adding first. That includes a name in your router, a Tailscale name, a Docker Compose service name, and the name a reverse proxy answers to.

1. Open Tabularr by its IP address, such as `http://192.168.1.20:7676`.
2. Open {page:Settings.Security} and add the name to {setting:security_allowed_host_names} under *Access Policy*, then choose *Save*.

When Tabularr has refused a name, it shows that name above the field with *Add*, which does both steps at once. A browser already signed in under a name adds it by itself. A reverse proxy listed in {setting:security_trusted_proxies} needs no entry, because Tabularr answers whatever name the proxy passes on. Inside a container Tabularr cannot read the server's own names, so add those too.

<!-- fold Why does Tabularr check the name? -->

A web page can point a name it owns at your server's address. Your browser then treats the page and Tabularr as one site, so the page could use Tabularr with your browser's access. A page cannot change an address it was opened at, which is why every IP address works without a list.

<!-- /fold -->

## Choose how long a session lasts

| Setting | Default | Ends a session |
|---|---|---|
| {setting:security.session_idle_minutes} | 0, never | After this long without a request |
| {setting:security.session_max_age_days} | 0, never | This long after the sign-in, however busy it has been |
| {setting:security.remember_me_days} | 30 days | This long after a sign-in with the remember box checked |

A new {setting:security.remember_me_days} applies from the next sign-in.

## Create an API token

A token lets another program or a script reach Tabularr without a password. *New Token* under *API Tokens* on {page:Settings.Security} opens the dialog that makes one.

| Field | What it decides |
|---|---|
| *Name* | The name the token is listed under, such as Sonarr. |
| *Expires* | When the token stops working. It cannot be extended, so you make a new one instead. |
| *Permissions* | What the token may do, by *System*, *Library*, *Tasks*, and *Triggers*. All are checked at the start. |
| *Path Mappings* | Paths the other program sends are rewritten to Tabularr's own before they match, for a container that mounts the library at another path. This runs before the global path translation. |

*Create Token* adds it to the list on the page, and its card shows the value for you to copy.

## If you are locked out

After 10 failed sign-ins in 15 minutes from one address, the sign-in page refuses that address for 15 minutes. An IPv6 address counts together with the rest of its /64 network, because one computer often holds all of it. A successful sign-in clears the count.

After 100 failed sign-ins in 15 minutes from all addresses together, Tabularr refuses every browser that has never signed in to it, from any address, on the sign-in page and in the browser's own sign-in box. A browser you signed in with before, by either method, keeps its own count of 10, so guesses from other people, from your own address, or through a shared proxy never lock it out. That browser can also type the current password on {page:Settings.Security} and change it, while a browser that has never signed in is refused there too. A browser counts as one you signed in with only for the password it signed in with: once the password or the username changes, it is a browser that has never signed in until it signs in again.

A forgotten password takes one edit. Open Tabularr's `config.json`, set `security_authentication_method` to `none` in `global_config`, save it, and restart Tabularr. The edit does nothing until the restart. The next request then needs no sign-in, so open {page:Settings.Security} and set a new password.

<!-- tabs -->
<!-- tab Linux -->

```console title="Linux"
$ EDITOR=nano sudoedit /var/lib/tabularr/config.json
$ sudo systemctl restart tabularr
```

Save with Ctrl+O and Enter, and leave with Ctrl+X. Debian, Ubuntu, and Fedora have `nano` already. Rocky Linux, AlmaLinux, RHEL, openSUSE, and Arch Linux may not, so install it first with `sudo dnf install nano`, `sudo zypper install nano`, or `sudo pacman -S nano`.

<!-- tab Windows -->

Open Notepad as an administrator, then open `C:\ProgramData\Tabularr\config.json` from it. Then restart Tabularr. A Windows service restarts with this command, in PowerShell opened as administrator. An app that runs while you are signed in restarts when you stop and start the server from the notification area icon.

```powershell title="Windows"
Restart-Service tabularr
```

<!-- tab Docker -->

The file is inside the `tabularr-data` volume that [Install with Docker](install-with-docker.md) makes, so copy it out, edit it, and copy it back. Run this from the folder that holds the compose file, with `sudo` in front of each command if Docker answers permission denied. The restart gives the file back to Tabularr's account and makes it private again. The copy holds Tabularr's keys, so the last line deletes it. A folder you mounted at `/data` in place of the volume holds `config.json` itself, so edit it there with `sudo nano` and restart.

```console title="Docker"
$ docker cp tabularr:/data/config.json config.json
$ nano config.json
$ docker cp config.json tabularr:/data/config.json
$ docker restart tabularr
$ rm config.json
```

<!-- tab Docker Desktop -->

The file is inside the `tabularr-data` volume, so copy it out, edit it, and copy it back. The restart gives it back to Tabularr's account and makes it private again. The copy holds Tabularr's keys, so the last line deletes it.

```powershell title="Docker Desktop"
docker cp tabularr:/data/config.json config.json
notepad config.json
docker cp config.json tabularr:/data/config.json
docker restart tabularr
del config.json
```

<!-- tab Rootless Podman -->

The file is inside the `tabularr-data` volume, whose folder your account can open only through `podman unshare`.

```console title="Rootless Podman"
$ podman unshare nano "$(podman volume inspect tabularr-data --format '{{.Mountpoint}}')/config.json"
$ systemctl --user restart tabularr
```

<!-- /tabs -->

A device refused by {setting:security_network_access} gets back in from the local network or through an SSH tunnel. Or add its network to `security_allowed_networks` in the same file.
