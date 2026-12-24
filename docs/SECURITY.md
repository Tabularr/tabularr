---
covers:
  - src/Web/Security
  - src/Auth
  - src/Core/Net
  - src/Core/Http/OutboundDestinationPolicy.php
  - src/Core/Utils/PathGuard.php
  - src/Core/Process/CommandRedactor.php
  - src/Library/Access/LibraryPathGuard.php
  - src/Library/Access/TaskTargetRefusalList.php
  - src/Core/Files/AppFileBoundary.php
  - src/Core/Files/SignInFolders.php
  - src/Core/Process/ToolPathTrust.php
  - src/Core/Process/ProgramFolders.php
  - src/Tasks/Scripts/ScriptTaskMasterSwitch.php
  - src/Backup/SupportExport
  - src/Web/Controllers/AuthController.php
  - src/Web/Controllers/ClaimController.php
  - src/Config/Deployment/ClaimCodeFile.php
  - deploy/linux/tabularr-claim.sh
  - deploy/linux/com.tabularr.tabularr.claim.policy
  - desktop/src/claim.rs
  - src/Config/Deployment/ListenScope.php
  - src/Core/Lifecycle/DesktopServer.php
  - src/Web/Controllers/SecurityController.php
  - src/Web/Controllers/ApiTokenController.php
  - src/Web/Controllers/DesktopOpenController.php
  - src/Web/Controllers/FolderPickerController.php
  - src/Web/Controllers/IconProxyController.php
  - src/Web/Services/IconProxyUrls.php
  - src/MediaTable/OnlinePresets
  - src/Web/Services/ServerFilesystemRoots.php
  - src/Web/Views/pages/settings/security.php
  - src/Web/Views/partials/settings/security
  - web/assets/js/app/actions.js
  - web/assets/js/app/csrf.js
  - web/assets/js/app/csrf-recovery.js
  - web/assets/js/app/settings-security.js
  - tools/eslint-rules/no-unescaped-html-interpolation.mjs
  - Caddyfile.template
  - deploy/linux/tabularr.service
  - deploy/docker/entrypoint.sh
  - page:Settings.Security
  - setting:server.listen
  - setting:security_authentication_method
  - setting:security_authentication_required
  - setting:security_trusted_proxies
  - setting:security_network_access
  - setting:security_allowed_networks
  - setting:security_api_allowed_origins
  - setting:security_allowed_host_names
  - setting:security_certificate_validation
  - setting:security.session_idle_minutes
  - setting:security.session_max_age_days
  - setting:security.remember_me_days
  - setting:tasks_outside_libraries
---

# Security — authentication & access control

This document says how the app decides who may reach it and what a request may touch. It
covers authentication, network access, CSRF, sessions, API tokens, the response headers and
the Content Security Policy, the paths a request may name, and the secrets the app keeps out
of pages, logs, and exports. Settings → Security (`/settings/security`) configures the policy
and holds the API tokens. [API.md](API.md) is the contract of the public API those tokens
reach.

An owner who is locked out goes to [Lockout recovery](#lockout-recovery). It takes one edit
to one JSON file and a restart.

---

## The model in one paragraph

Access control is deny-by-default in the kernel. `WebKernel::dispatchRequest()` asks
`App\Web\Security\NetworkAccessGuard` first, and a request from outside the local network is
refused unless [Network access](#network-access) allows it. `App\Web\Security\AuthGuard`
runs next, before the router, so every one of the app's 200+ routes is protected the moment
it is registered. `CsrfGuard` runs after it on the same terms. A route is public only when
`App\Web\Security\PublicRouteRegistry` names it. No controller calls a guard of its own, and
`RouteAuthCoverageTest` fails the build when a route lands on the public side without a
deliberate entry.

| Step in `dispatchRequest()` | What it decides |
| --- | --- |
| `MigrationGate::blockingResponse()` | Whether a schema migration holds the app. A remote client gets the network refusal instead of the gate page. |
| `ConfigSettingsHydrator` | Refreshes the policy from config.json and `app_settings`. |
| `NetworkAccessGuard::refusalFor()` | Whether the client may reach the app at all. |
| `HostNameGuard::refusalFor()` | Whether the name in the address is the app's own. |
| `ApiCors::isPreflight()` | Answers a browser preflight for `/api/v1/`, before any session. |
| `OversizedBodyGuard::oversizedRefusal()` | Whether the body is past the limit that holds for every caller. |
| Session start | Skipped for a path `PublicRouteRegistry::servedWithoutSession()` names. |
| `ClaimGate::holdingResponse()` | Holds a new install at `/claim` until its claim code is entered, when the claim code was turned on before its first start. |
| `AuthGuard::guard()` | Whether the caller is signed in, or needs to be. |
| `OversizedBodyGuard::refusalFor()`, for a signed-out caller | Whether the body is past the signed-out limit. |
| `CsrfGuard::failureForRequest()` | Whether a state-changing request carries the token. |
| `OversizedBodyGuard::refusalFor()`, for a signed-in caller | Whether there is memory to decode the body, which is decoded here. |
| `MercureSubscriberCookie::issue()` | Hands the hub cookie to an authenticated request only. |

The guards are resolved per request and never cached beside the router. A save that turns
authentication off has to reach an already-warm FrankenPHP worker, which is the state a
locked-out owner makes that save from.

## The optional claim code

A new install can serve nothing but its claim page until someone enters a one-time claim code
that only an administrator of the machine can read. Without it, the first visitor on the local
network could set their own password and Network Access in one save and lock the user out.

The claim code is off by default, so a new install opens the way Sonarr, Radarr, Jellyfin, and
Emby do: the first person who opens it lands on Setup's Welcome and sets up sign-in in its
Security step. `App\Config\Deployment\ClaimCodeSwitch` is the one switch, and no other gate
stands in its place. Turning it on by default is the maintainers' answer if people report that
someone else took over a new install.

- The switch is the `security_claim_code` key of config.json, internal so no settings page edits
  it, and the environment variable `TABULARR_CLAIM_CODE`, which wins whenever it is not empty. The
  variable turns the claim code off only when it holds 0, false, no, or off, in any case, and any
  other value turns it on, because a person who sets the variable wants the claim code and a
  mistyped value has to fail closed. Provisioning mints the code before config.json exists, so the
  variable is how it is turned on before the first start: a container's environment, the line
  `TABULARR_CLAIM_CODE=1` in `/etc/default/tabularr` or `/etc/sysconfig/tabularr`, which the
  service reads and the Linux packages' install scripts hand to their provisioning, Windows
  Setup's `/CLAIMCODE`, which post-install.ps1 turns into the variable, and `launchctl setenv` on
  a Mac. The config template writes the key as false, and provisioning stores it as true while a
  code waits to be entered, so a later start without the variable still waits for the code. When
  the value is none of the eight words 1, true, yes, on, 0, false, no, and off, provisioning names
  it in its output and says that it turned the claim code on.
- With the switch off, provisioning mints nothing and prints nothing about a code, the closing
  reports and Setup's last page have no code to show, and `ClaimGate` holds nothing whatever the
  data root holds. A `claim-code.txt` nobody entered is removed by provisioning while the switch
  is off, so a variable at 0 before anyone entered the code leaves the install opening like a new
  one. A claimed install has no file, so nothing changes for it.
- `App\Web\Setup\NewInstallLanding` sends a page visit of `/` to Setup's Welcome while the install
  has no library and no saved Setup step, which is what a new install is, so the first visitor is
  in Setup whether the claim code is on or off. `/media`, where Exit Setup goes, always opens.
- With the switch on, everything below holds.
- `bin/provision.php` mints the code only when it creates config.json, so an upgraded install
  is never held. It writes `{data root}/claim-code.txt` with mode 0600 before the code goes in.
  On Windows the file takes the data root's access, which the installer limits to SYSTEM,
  Administrators, and the shape's own account.
- Provisioning prints the code on every run until it is entered. That puts it in the install
  output and the service log. The Linux packages' closing report names it again with the command
  that prints it, and Windows Setup shows it on the last page of both choices. A container's
  entrypoint holds provisioning's report back and prints the code once, in its last lines.
  The `.deb` prints its closing report after the lines of every other package, which
  PACKAGING.md says how.
- `App\Web\Security\ClaimGate` runs after the network gate and before `AuthGuard`. A page gets a
  redirect to `/claim`, HTMX, and JSON get 403, and `/api/v1/` gets problem details. The claim
  page and the probes `/api/health`, `/migration-status`, `/api/v1/openapi.json`, and
  `/ui/system/tray-activity` still answer.
- In a container whose data nothing outside it keeps, the claim page also says so and names the
  data root and the line that mounts it. It names no other mount.
- The claim page gives the one command that prints the code on this kind of install, which
  `ClaimCodeCommand` builds and `ClaimCodePlace` puts into a sentence. A browser on the machine
  itself always gets it, meaning `LoopbackRelay::isOnThisComputer()`:
  `ClientAddress::isSameMachine()` with no relay `LoopbackRelay` spots. Every other visitor gets it
  only when the path names nothing private, which is `/var/lib/tabularr` of the Linux packages,
  `Tabularr` in Windows' program data folder, and a Mac's path shortened to `~`. For any other
  path that visitor reads only that the code is in `claim-code.txt` in the data folder and that
  the page shows the command on the computer itself, because the path can name an account or a
  folder of the user's, and `/api/health` carries no paths for the same reason. A container's
  visitors all get `docker exec tabularr cat` or `podman exec tabularr cat` with the file's path
  inside the container, which is run on the computer that runs the container.
- The code is 16 characters from 32, 80 bits, and is matched ignoring case, spaces, and dashes.
  A wrong code counts against the sign-in throttle of the address and logs a warning with it.
- The right code deletes the file, rotates the session, and the form token, and logs the address
  at info. It opens the setup's Welcome while no library exists, because the setup's Security
  step holds the same settings, and the Security page on an install that has one. The user may
  still leave sign-in off.
- The Windows Desktop window and the Mac app enter the code themselves when their account can
  read the file, because their user is at the machine.
- The Linux window's Enter the Claim Code asks polkit for an administrator's password and enters
  the code. Its root helper, `tabularr-claim`, takes no argument, reads what the service account
  owns only as that account, in a transient unit, and prints nothing that is not a claim code. `com.tabularr.tabularr.claim` asks every
  time. An account that cannot give an administrator's password gains nothing, and one that can
  gains what `sudo cat` of the file already gave it. The window asks only from the claim page of
  the Server on its own port, sends the code only to a connection the `tabularr` account holds,
  and puts it in no log, command line, environment, file, or page. [DESKTOP.md](DESKTOP.md#linux)
  has the mechanics.

An administrator who has lost the code reads it again from the file. Deleting the file ends
the claim state, and a running worker sees it on its next request.

## Who can connect

A Desktop Server answers this computer alone unless every visitor from the network signs in.
A Desktop Server is the Windows Desktop shape or the Mac app, both of which run for one person
at the machine. A service, a container, and a Homebrew install serve other devices by design,
so they listen on every interface and the setting means nothing there.

- `server.listen` in config.json holds `this_computer` or `network`, and an unknown value reads
  as `this_computer`. `DesktopServer::runsHere()` is true for `APP_INSTALL_SHAPE=desktop` and
  for `APP_MACOS_DESKTOP=1`, which the Mac app's launch agent sets and the Homebrew formula
  sets to `0`.
- With `this_computer` the rendered Caddyfile binds `127.0.0.1` and `[::1]`, so another device
  gets no answer at all. A restart applies a change, because the bind lives in the Caddyfile.
- Network visitors sign in when the method is not `none` and Authentication Required is
  Enabled. Local addresses skipping sign-in does not count, because every device on the home
  network is a local address.
- While the value is `network`, the Security page refuses a save that would leave network
  visitors signed out, and a settings file import keeps this install's sign-in and network
  rules when the file's would. `MachineBundleSection::keepSignInADesktopNetworkNeeds()` holds
  the import's half.

The config.json template carries `this_computer`, so a new install answers this computer
alone, and a settings file never carries the key from another install. Provisioning never
writes the key, so a settings file without it reads the registry default, `this_computer`, and
only the Security page's Reachable From changes it.

## Settings

| Setting | Values | Default | Store |
| --- | --- | --- | --- |
| `security_authentication_method` | `forms`, `basic`, `none` | `none` | config.json |
| `security_authentication_required` | `enabled`, `disabled_for_local_addresses` | `enabled` | config.json |
| `security_trusted_proxies` | comma-separated CIDRs | empty | config.json |
| `security_network_access` | `local_only`, `anywhere` | `local_only` | config.json |
| `security_allowed_networks` | comma-separated CIDRs | empty | config.json |
| `security_api_allowed_origins` | comma-separated web origins | empty | config.json |
| `security_allowed_host_names` | comma-separated host names | empty | config.json |
| `security_certificate_validation` | `enabled`, `disabled_for_local_addresses`, `disabled` | `enabled` | config.json |
| `security.session_idle_minutes` | `0` to `43200`, 0 for no timeout | `0` | app_settings |
| `security.session_max_age_days` | `0` to `3650`, 0 for no limit | `0` | app_settings |
| `security.remember_me_days` | `1` to `365` | `30` | app_settings |

The policy lives in config.json and the credential does not. The eight policy keys are
file-backed because config.json is the lockout escape hatch, so an owner who has locked
themselves out edits one value and is back in without opening SQLite. `Config` reads each
through a getter of its own, such as `getSecurityAuthenticationMethod()`. The username and
password hash live in the `users` table, because `/ui/settings/export` hands config.json to
the browser as a download and a password hash must not ride along in it.

Password rules and the login throttle are constants on `App\Config\SettingsRegistry`:
`PASSWORD_MIN_LENGTH`, `PASSWORD_MAX_BYTES`, `LOGIN_FAILURE_THRESHOLD`,
`LOGIN_FAILURE_WINDOW_MINUTES`, `LOGIN_LOCKOUT_SECONDS`, and `LOGIN_ATTEMPT_RETENTION_DAYS`.
They are safety rails rather than preferences, so they have no UI.

### Authentication methods

| Method | Label | What it does |
| --- | --- | --- |
| `forms` | Login Page | Signs in at `/login` and issues a session cookie. The normal choice. |
| `basic` | Browser Popup | Checks HTTP Basic against the same credential, and promotes a good header to a session, so later requests skip the 150 ms password hash. The browser keeps sending the credentials, so live updates and the idle timeout follow the browser, not a session. |
| `none` | Disabled | Applies no gate. |

`none` is the shipped default, because an install that ran before accounts existed must not
lock its user out on upgrade. The Security page shows a standing warning while it is
selected, and switching to it goes through an escalated confirm dialog.

`AuthenticationDisabledHealthCheck` carries the warning beyond that page. It raises a health
reminder while the method is `none`, so the topbar badge and Settings, Status show it on every
page under the title "No password is set": "Any device on the local network can use Tabularr."
With an allowed network listed it says "the local network or an allowed network". On a Desktop
Server set to This Computer Only it says "Anyone who uses this computer can use Tabularr." It is a
reminder rather than a problem, because no password is the shipped default and a choice a
person may keep, so a new install shows no problem it does not have: the badge counts it in a
calm blue apart from the problems, the API's status stays `ok`, and no Health Alert is sent for
it. A real risk stays a problem, such as `security.remote_access_needs_password` while Network
Access is Anywhere. The reminder is dismissable, because a user who trusts their network has
made the decision, and it returns seven days after the dismissal, because a forgotten decision
is how an install ends up public by accident. The check reports the stored fingerprint back while the dismissal is
fresh, which is what `SystemHealthService` compares, and a new one once it is not. The new
one holds still between reads until the next dismissal, so the list shows the reminder again
once and not on every read. The fingerprint opens with the devices the reminder names, this
computer, the local network, or the local network with a digest of the allowed networks, so a
dismissal holds only while no more devices can use Tabularr than it named, and a Desktop Server
that opens to the local network or a new allowed network brings the reminder back at once.

Authentication cannot be turned on without a credential. `SecurityController::save()`
refuses a method other than `none` unless the same save carries a username and either a new
password or an existing hash. The app therefore has no first-run account page, which would
belong to whoever reached it first. The same save refuses a username that comes without a
password while no account exists, because there is no account to rename and nowhere to keep
the name, and answering "Saved" would drop what the person typed.

### Authentication Required, and the reverse-proxy trap

`Disabled for Local Addresses` is only as trustworthy as the client address behind it. A
reverse proxy in front of the app with no `security_trusted_proxies` makes every request
arrive from the proxy. A request that carries `X-Forwarded-For`, `X-Real-IP`, or `Forwarded`
from such a peer is therefore never local, for Network Access and for `Disabled for Local
Addresses` alike. A proxy that strips those headers before it forwards still looks like the
proxy, and with `Disabled for Local Addresses` that turns authentication off for the entire
internet. Either set the trusted-proxy list or use `Enabled`.

`Disabled for Local Addresses` takes effect only while Network Access is Local Network Only,
and never for a relayed visitor. `AuthPolicy::allowsWithoutCredentials()` holds the rule.

| Case | A local address skips sign-in |
| --- | --- |
| Local Network Only | Yes |
| Anywhere | No. A relay or a proxy nobody listed would hand a visitor from the internet a local address, and under Anywhere nothing else stops that visitor |
| A container runtime's relay, as `RelayedVisitors` detects it | No |
| A relay on this computer, as `LoopbackRelay` spots it for the request | No |

The Security page says so under Authentication Required, and while the exemption is chosen
under Anywhere it says that every visitor signs in.

- The client address is `REMOTE_ADDR` and nothing else by default. `App\Web\Security\ClientAddress`
  reads it.
- `X-Forwarded-For`, the RFC 7239 `Forwarded` header's `for=` and `X-Real-IP` are believed
  only when the peer itself matches `security_trusted_proxies`. The right-most hop that is
  not itself a trusted proxy then wins, because the left-hand entries are what a client can
  forge. `X-Real-IP` names the visitor only when neither of the other two is sent. Sent beside
  them, it has to name the same visitor, unless it names a trusted proxy, which is what an
  inner proxy writes for the outer one.
- A trusted proxy's request whose visitor cannot be read is never local. That covers a hop
  met before the visitor that is not an address, such as `for=unknown` or an obfuscated
  `for=_hidden`, a `Forwarded` element with no `for=`, and two of `X-Forwarded-For`,
  `Forwarded`, and `X-Real-IP` naming different visitors. A proxy that sets one header passes a
  client's forged copy of the others through, so they have to agree. The request keeps the proxy's
  address for the sign-in throttle.
- Local means loopback, RFC1918, link-local, or IPv6 ULA, as `App\Core\Net\IpRange` defines
  it. An IPv4-mapped IPv6 address such as `::ffff:192.168.1.4` is unwrapped first, and a
  link-local zone such as `%Ethernet 3` is stripped. Carrier-grade NAT, `100.64/10`, is not
  local, because it is the ISP's network rather than the user's.
- A blank forwarded header claims no address and changes nothing.
- `X-Forwarded-Proto` answers a different question, the scheme rather than the address, and
  gets the same gate in `App\Web\Security\ForwardedProto`, which reads `Forwarded`'s `proto=`
  when no `X-Forwarded-Proto` is sent. It decides the `secure` attribute
  on the session cookie and the Mercure subscriber cookie. It reads the left-most hop rather
  than the right-most, because each proxy appends the scheme it received and the left end is
  the one the browser spoke. Each header has one authority, and neither rule is copied onto
  the other.
- Two answers skip the trusted-proxy list, and code names them
  `ForwardedProto::isHttpsBeforeTrustPolicyIsReadable()`. The config schema refusal answers
  before `Config` exists, and the session cookie keeps the same answer, so a deployment that
  terminates TLS at a proxy it has not listed still marks the cookie `Secure`. The header
  can only turn `secure` on, and a client that marks its own cookie `Secure` on an `http://`
  origin has only stopped its own browser from sending it.
- A trusted-proxy entry `IpRange` cannot parse never matches, so it fails closed, and the
  Security page refuses to save one.

## Network access

The app refuses every request from outside its local network unless Network Access is
Anywhere and a password is set. A fresh install and an upgraded one both start at Local
network only, because nothing writes `anywhere` into an existing config.json.

| Network access | Password set | Local client | Remote browser | Remote `/api/v1/*` |
| --- | --- | --- | --- | --- |
| Local network only | No | Served | Refused | Refused |
| Local network only | Yes | Signs in | Refused | Refused |
| Anywhere | No | Served | Refused | Token checked |
| Anywhere | Yes | Signs in | Signs in | Token checked |

A password is set when `security_authentication_method` is `forms` or `basic`. A
`/api/v1/*` call with a bearer token carries a credential of its own, so it follows Network
access alone. A Sonarr outside the network posting a webhook needs Anywhere or an allowed
network. Authentication on with no account is `AuthGuard`'s fail-closed state, described
under [Lockout recovery](#lockout-recovery).

`Disabled for Local Addresses` changes the Signs in of a local client to Served, except for a
visitor the app cannot tell apart:

| Install | Peer | Network Access | Password set, `Enabled` | Password set, `Disabled for Local Addresses` |
| --- | --- | --- | --- | --- |
| Every other install | A local address | Local | Signs in | Served |
| Docker Desktop | The relay, which every published-port visitor arrives from | Local | Signs in | Signs in |
| Docker Desktop | Another container on the app's network, or the container's own loopback | Local | Signs in | Served |
| Podman | `10.0.2.100`, which rootlessport connects every visitor from on the slirp4netns network | Local | Signs in | Signs in |

The relay stays local for Network Access so the app opens for first-time setup, and with no
password it serves everyone who reaches it. The Docker Desktop guides therefore publish the port
on `127.0.0.1` until a password is set, because the host's own browser arrives from the relay
too, and the publish address is the one place the two still differ. `RelayedVisitors` names the relay and
`AuthPolicy::allowsWithoutCredentials()` refuses it the exemption. It reads the peer rather than
the resolved client, so listing the relay in Trusted Proxies lets no visitor forge a local
address with a forwarded header. Settings → Security and Settings → Status state this on a
Docker Desktop install, and [The address a container sees](#the-address-a-container-sees) says
how the app knows. The app cannot read the publish address, so under Docker Desktop Settings →
Status names both ways out while Network Access is Local Network Only: publish on `127.0.0.1`,
or set a password. With no password that row is sticky. With a password it is dismissable,
because a port published on `0.0.0.0` still shows the sign-in page to anyone who reaches it. Under Podman the relay is `10.0.2.100`, which only the slirp4netns network
hands the app. The entrypoint names that network, so Settings → Status and Settings → Security
state it there as well.

### Local means `IpRange` or an allowed network

A client is local for the gate when `ClientAddress::isLocal()` says so, which means the
`IpRange` blocks, or when its address is inside `security_allowed_networks`. That list covers
the two gaps in `IpRange`:

- A home network that hands out global IPv6 addresses, whose own laptops arrive from a
  global address.
- Tailscale, whose `100.64.0.0/10` addresses are not local. Its IPv6 range,
  `fd7a:115c:a1e0::/48`, is unique-local and counts already.

An allowed network widens the network gate only. It never counts as local for `Disabled for
Local Addresses`, because adding a Tailscale range to reach the app would otherwise turn the
password off for that range too. An entry `IpRange` cannot parse matches nothing. So does a
block that covers every address, such as `0.0.0.0/0`, which `IpRange::coversEveryAddress()`
names, because it would serve the whole internet without a password.

A request relayed by a peer outside `security_trusted_proxies` is remote whatever the peer's
own address is, as [the reverse-proxy trap](#authentication-required-and-the-reverse-proxy-trap)
says. `ClientAddress` carries that as `forwardedByUntrustedPeer`, and both `isLocal()` and
`isInside()` read it. An address the app cannot read is remote too, so a request with no
`REMOTE_ADDR` is refused.

### The gate runs before every public route

`WebKernel::dispatchRequest()` asks `NetworkAccessGuard::refusalFor()` right after the
settings hydrator and before the session starts. A refused request gets no session cookie,
no CSRF token, and no Mercure cookie, and never reaches `AuthGuard`. Under Local Network Only
a remote client gets no path at all, `/login`, `/api/health`, and `/migration-status`
included. An exempt path would tell a scanner that the app answers on this port and keep the
login form open to password guessing. An uptime monitor outside the network needs Anywhere
or an allowed network.

While the migration gate holds, the guard runs before the gate page on the policy `Config`
read at boot, because the hydrator reads the database the migration is rewriting.

The guard reads the policy on every request and caches nothing, for the reason `AuthPolicy`
gives. Caddy answers `/assets/*` and the Mercure hub without PHP, so the gate does not cover
them. The assets are the app's own scripts and stylesheets, and the hub needs the cookie a
refused request never gets.

### How a refusal looks

| Client | Response |
| --- | --- |
| Page navigation | `403` with a plain page that names the setting, its path, and the `security_network_access` key |
| HTMX, `fetch`, JSON, and any `/api/` or `/ui/` path | `403` `{"ok":false,"error":"…","code":"…"}` |

The `code` says which condition failed. `remote_access_refused` means Network Access is
Local network only, and `remote_access_needs_password` means it is Anywhere with no
password. The page carries no layout, no stylesheet, and no app name in its title. A refusal
is logged at Debug, because a scanner on the port would otherwise fill the Events page.

### The Security page and its save rules

Network access is a row under Access Policy, and Allowed Networks is a row under Network and
Certificates. Two buttons beside Allowed Networks add blocks to the field without saving:

- Add Server Networks adds this server's interface subnets that `IpRange` does not count as
  local, read by `ServerNetworks` from `net_get_interfaces()`. It leaves out a down interface,
  a full-length prefix, and every local block, so a home network with IPv4 only offers nothing
  and the button is disabled. On a rented server a public subnet can hold other customers'
  machines, which is why nothing applies without a save.
- Add Tailscale adds `IpRange::TAILSCALE_BLOCK`, `100.64.0.0/10`.

`SecurityController::save()` resolves Network Access before it writes anything:

| Submitted | Result |
| --- | --- |
| Anywhere with method `none`, while Local Network Only is stored | Refused: "Set a password before allowing remote access." |
| Method `none` while Anywhere and a password are stored | Writes Local Network Only, and the status says so |
| Method `none` with Anywhere already stored and no password | Keeps Anywhere, which the row marks as waiting for a password |
| An allowed network that covers every address, such as `0.0.0.0/0` or `::/0` | Refused, naming Anywhere and a password as the way to allow every network |
| Any values after which the gate would refuse this browser | Refused, with the reason |
| Reachable From set to Any Device on the Network without a method and Authentication Required at Enabled | Refused, naming both |
| A method or requirement that lets a network visitor skip sign-in while Any Device on the Network is stored | Refused, naming This Computer Only as the first step |
| Anywhere while Local Network Only is stored, from a page served over plain HTTP, without `accept_plain_http` | Refused, naming a confirmed save and HTTPS as the two ways on |

The page asks for `accept_plain_http` in its confirm dialog, which says that passwords from
other networks then travel unencrypted and names HTTPS and a VPN as the ways around it. A
confirmed save sends `accept_plain_http=1` with that one request, and nothing stores it, because
a checkbox on a settings page is a stored setting and this answer belongs to one save. A
canceled dialog sends nothing and leaves the form changed. The setup's Security step asks the
same question in the same dialog.

The row before the plain HTTP one asks `NetworkAccessGuard::decideUnder()`, which resolves the client address under
the submitted trusted proxies. A remote saver therefore cannot choose Local Network Only,
remove its own allowed network, remove the proxy it arrives through or turn authentication
off. Under Anywhere with a password a remote saver may remove its own proxy, because the gate
then serves it as a remote client with a password. A request that omits a field keeps its
stored value.

Reachable From shows only on a Desktop Server, and a save outside one ignores it. A changed
value says it takes effect when the app restarts. The page moves the dropdown to Local Network Only
while authentication is turned off, so it shows what the save writes.

The setup's Security step posts to the same save, so every row above holds there, and it adds
no setting. Its Who Can Connect choice writes two of the stored keys:

| Choice | `server.listen` | `security_network_access` |
| --- | --- | --- |
| This Computer Only | `this_computer` | `local_only` |
| Local Network Only | `network` | `local_only` |
| Anywhere | `network` | `anywhere` |

Outside a Desktop Server the step offers the last two and writes Network Access alone, with a
line saying This Computer Only needs the Desktop app. A password typed while sign-in is off
posts method `forms` with Authentication Required at Enabled. While sign-in is on, the step
posts neither, so blank password fields keep the password, and it offers no way to turn sign-in
off. A card the page loaded with and a username nobody changed post nothing either, and the save
keeps every field it does not get, so a change another tab made stays.

An encrypted settings file writes the same four rules from another installation. Its import
asks `NetworkAccessGuard::refusalUnder()`, the same decision with the values spelled as
config.json stores them, and keeps all four local when they would refuse the importing
browser. The import report says so. See [SETTINGS.md](SETTINGS.md#sealed-files).

An import from a page served over plain HTTP keeps Network Access local when the file would
turn Local Network Only into Anywhere, as the save above refuses it without a confirmation.
The import asks no such question, so its report names a confirmed save on the Security page.

### Plain HTTP from outside the local network

A visitor from outside the local network that reaches the app over plain HTTP sends its
password and session cookie unencrypted across networks nobody here controls. The app warns
about it and refuses nothing. The supported ways in from outside are a reverse proxy with
HTTPS, Cloudflare Tunnel, and a VPN such as Tailscale.

`PlainHttpVisitor` decides who counts. The request is not HTTPS by `ForwardedProto`, which
believes `X-Forwarded-Proto` only from a trusted proxy, and the client is neither local, nor
inside Allowed Networks, nor inside `IpRange::TAILSCALE_BLOCK`. A request a proxy outside
Trusted Proxies relayed does not count, because `security.untrusted_proxy` names that proxy.

| Surface | What it says |
| --- | --- |
| The sign-in page | A warning above the form that the connection is not encrypted |
| The topbar | Not encrypted, linking to Network Access, on every page that visitor opens |
| Settings → Status | `security.plain_http_visitors`, naming the last such address since the server started |
| Settings → Security | A line under Network Access saying the save asks to confirm once, and the confirm dialog on Save, while a save would turn Anywhere on from a page served over plain HTTP |
| Setup → Security | A warning that names the three ways in, and the same dialog on Save, while Anywhere is picked on a page served over plain HTTP |

### Health checks

| Key | Raised while |
| --- | --- |
| `security.authentication_off` | No password is set. A reminder rather than a problem, dismissable for seven days. |
| `security.remote_access_needs_password` | Network access is Anywhere and no password is set |
| `security.untrusted_proxy` | A local peer outside Trusted Proxies sent a forwarded header since the server started |
| `security.plain_http_visitors` | The gate served a visitor from outside the local network over plain HTTP since the server started |
| `security.loopback_relay` | A visit from loopback that names no visitor asked for a host or port that is not this computer's own since the server started. Dismissable per host. |
| `security.relayed_visitors` | The app runs under Docker Desktop or on Podman's slirp4netns network, and no password is set |
| `security.relayed_visitors_local_only` | The app runs under Docker Desktop with a password set, and Network Access is Local Network Only. Dismissable. |

`NetworkAccessGuard::refusalFor()` records the third through `UntrustedProxySighting`, a file
under the runtime directory that names the server's launch. A flag on a service would not
work, because each FrankenPHP worker thread holds its own objects and the health list is
built in whichever thread renders it. The background runner reads the same file for the
health notifications. `ServerProcess::launchKey()` gives both processes the same answer: the
supervisor's `APP_LAUNCH_ID`, which the runner inherits from its server, or the server's pid
when nothing supervises it. A pid alone would repeat after a container restart, where the
server gets the pid it had before. A restart starts a new launch, so the sighting lapses, and
the row goes quiet as soon as the peer is listed. A remote peer sending its own
`X-Forwarded-For` is not recorded, because a scanner is not a proxy.
`PlainHttpVisitorSighting` works the same way for `security.plain_http_visitors`, and only a
served request is recorded, so a refused scanner raises nothing.

`LoopbackRelaySighting` works the same way for `security.loopback_relay`, and `LoopbackRelay`
decides what it records. A relay on this computer, such as socat, `ssh -R`, or `netsh interface
portproxy`, connects from loopback and adds no forwarded header, so its visitors read as this
computer. A browser on this computer asks for one of its own names or a loopback address and
the port the running server serves, which `ServedPort` reads from the rendered Caddyfile, while a
relay's visitor asks for the relay's name or port. A browser writes the port
whenever it is not its scheme's own, 80 or 443, so a Host with no port counts as this computer only
when the app serves port 80 or 443. The install summary and the desktop window write their port as a
browser does. Any name with no port, `localhost` and this computer's host name included, is what a
proxy on port 80 of this computer passes, so on any other port it is a relay's mark. A proxy on this computer that passes Host
`127.0.0.1:<port>` and no forwarded header, as nginx does without its `proxy_set_header` lines,
cannot be told from a browser on this computer, which is why the reverse proxy guide says that such
a proxy must send `X-Forwarded-For`. This computer's own
names are its host name, its fully qualified name, its `.local` name, `localhost`, and every
`.localhost` name. `ThisMachineNames` reads them and reads them again after a minute. An
interface address other than loopback is a relay's mark too, because a browser on this computer
that connects to it arrives from that address and not from loopback, as measured on Windows 10
and Debian 13 on 2026-11-21. Debian maps the host name to `127.0.1.1`, so a name still counts as
this computer's own. A relay listening on the LAN address at the app's own port raises the row. A request that carries a forwarded header is left to the proxy
rules. Inside a container the host's names and its published port cannot be read, so nothing
is judged there.

### The address a container sees

The gate is only as good as the peer address the runtime hands the app. Two default setups
hand it a private address for a client that is not on the network, and the gate then serves
that client as local. Measured on 2026-10-25 with a client at a public IPv4 address and one at
a global IPv6 address on the same network as the host:

| Runtime and network | LAN IPv4 client | Public IPv4 client | Global IPv6 client | The host's own loopback |
| --- | --- | --- | --- | --- |
| `.deb` service, no container | Its address | Its address | Its address | `127.0.0.1` |
| Docker 29, default bridge, `-p 7676:7676` | Its address | Its address | `172.17.0.1`, served as local | `172.17.0.1` |
| Docker 29, a network created with `--ipv6` | Its address | Its address | Its address | Not measured |
| Rootless Podman 5, pasta, the default | Its address | Its address | Its address, and `127.0.0.1` with passt 2026-01-20 | The host's LAN address |
| Rootless Podman 5, `Network=pasta:--host-lo-to-ns-lo` | Its address | Its address | Its address, and `127.0.0.1` with passt 2026-01-20 | `127.0.0.1`, served as local |
| Rootless Podman 5, the shipped quadlet, `Network=pasta:--host-lo-to-ns-lo,-4` | Its address | Its address | No answer | `127.0.0.1`, served as local |
| Rootless Podman 4.9, `Network=pasta:--map-gw,-4`, the quadlet line for Podman 4 | Its address | Its address | No answer | The gateway, served as local |
| Rootless Podman 4.9, slirp4netns with `rootlessport`, the default | `10.0.2.100` | `10.0.2.100`, served as local | `10.0.2.100`, served as local | Not measured |
| Rootless Podman 4.9 with `--network pasta` | Its address | Its address | Not forwarded | `127.0.0.1`, served as local |
| Rootless Podman 4.9, `Network=pasta:--map-gw` | Its address | Its address | Not measured | `127.0.0.1`, served as local |
| Docker Desktop 4.98 on Windows, `0.0.0.0:7676:7676` | `172.18.0.1`, served as local | `172.18.0.1`, served as local | Not measured | `172.18.0.1` |

Docker's userland proxy relays an IPv6 connection to a bridge with no IPv6 and connects from
the bridge gateway. The shipped compose file therefore publishes on IPv4 only,
`0.0.0.0:7676:7676`, which refuses the IPv6 connection. Setting `"userland-proxy": false` in
`daemon.json` refuses it too. A network created with `--ipv6` keeps the client's address.
Docker 27 and newer pick its IPv6 subnet, and Docker 26 needs one named with `--subnet`.
The Docker guide warns against a `ports` line that takes IPv6, and sends IPv6 visitors through a
reverse proxy.

Podman's `rootlessport` relays every connection from `10.0.2.100`, so under Podman 4's
default network Network Access refuses nobody. The app counts that address as relayed under
Podman, so `Disabled for Local Addresses` still asks it for the password, and Settings → Status
warns while no password is set. The entrypoint tells the networks apart by whether the
container holds `10.0.2.100`, which `/proc/net/fib_trie` lists. Podman 5 defaults to pasta, which keeps the
address. Ubuntu 24.04 packages Podman 4.9.3, while Fedora 44 packages 5.8.1 and Rocky 9.8
packages 5.8.2. Docker Engine 29.9 and both Podmans handed the app a public IPv4 client's own
address again on 2026-11-06, and the app refused it. The shipped quadlet sets
`Network=pasta:--host-lo-to-ns-lo,-4` for Podman 5, and Podman 4 takes
`Network=pasta:--map-gw,-4`, because Ubuntu 24.04's passt refuses the other option and the unit
never starts. Both need the `passt` package, as
[deploy/podman/README.md](../deploy/podman/README.md) says. A start that fails for want of
`passt` is loud, while a relayed address serves the internet without a word.

Podman 5.8.1 with passt `0^20260120.g386b5f5` handed the app `127.0.0.1` for a global IPv6
client on 2026-11-19, with the default network and with the `--host-lo-to-ns-lo` line, so
Local Network Only served that client as this computer. The shipped quadlet therefore keeps
the container on IPv4 with pasta's `-4`, and the guides send a visitor over IPv6 through a
reverse proxy. Podman drops the address from `PublishPort=0.0.0.0:7676:7676`, so that line
leaves pasta listening on IPv6, measured on Podman 5.8.1 and 4.9.3 on 2026-11-20. A quadlet
written from an older guide needs `-4` added to its network line.

`--host-lo-to-ns-lo` matters only on a host whose only address is public, where Podman 5's
pasta would otherwise forward a visit to the host's own loopback with a copy of that public
address as its source, and the gate would refuse it. On a LAN host the forwarded address is
already private, so the option changes nothing there. Podman 4.9's passt hands the app
`127.0.0.1` for that visit with either of its lines. Measured on a Scaleway arm64 server with
only a public address, Debian 13, Podman 5.4.2, on 2026-11-13. The two Podman 4.9 pasta rows
and the shipped quadlet row were measured again that day on lab guests, with the public
client at `203.0.113.50` and a host whose default route held only a public address.

A reverse proxy on the container host arrives as the last column says, so that address goes
in Trusted Proxies rather than `127.0.0.1`.

A gateway address does not identify Docker Desktop, because a browser on the host arrives from
the gateway under Docker Engine too, `172.18.0.1` on the shipped Compose network. `deploy/docker/entrypoint.sh` therefore reads the runtime at
every start and exports `APP_CONTAINER_RUNTIME`, which `ContainerRuntime` reads and no other
install sets. Measured on 2026-11-06 inside a running container:

| Runtime | `/desktop-containerd/` in the mount table | `vm.docker.internal` and `gateway.docker.internal` | `host.docker.internal` |
| --- | --- | --- | --- |
| Docker Desktop 4.98, containerd image store | Yes | Both resolve | Resolves |
| Docker Desktop 4.98, older `overlay2` store | No | Both resolve | Not measured |
| Docker Desktop 4.98, older store, `--dns` naming another server | No | Neither | Not measured |
| Docker Engine 29.9 | No | Neither | Not resolved, and a Compose file can add it |
| Rootless Podman 4.9 and 5.8 | No | Neither | Resolves, from `/etc/hosts` |

Either of the first two columns marks Docker Desktop. The kernel release is no mark, because
Docker Engine inside a WSL 2 distribution has the same one. The third row is the known miss, and
such a container behaves as it did before the check.

## Host names

The app serves a request only under one of its own names, and refuses every other `Host`. A
page under a name that resolves to the app is same-origin with it in a browser, so without the
check a web page whose name points at the app reads every page, posts every form, and opens the
hub under sign-in off. `HostNameGuard` runs in `WebKernel::dispatchRequest()` right after the
network gate, so a refused request gets no session, no CSRF token, and no hub cookie. The check
holds from the first request on a fresh install and an upgraded one alike.

| Source | Names | Inside a container |
| --- | --- | --- |
| Any IP literal, IPv4 or IPv6 | Every address the app answers on, a published port and a VPN address included | Counts |
| `localhost` and `*.localhost` | The loopback names | Counts |
| `ThisMachineNames` | The host name, its short and `.local` forms, and its fully qualified name | Does not count, because the host's names cannot be read there |
| Tabularr Address, `server.app_address` | Its host, without scheme or port | Counts |
| Allowed Host Names, `security_allowed_host_names` | The comma-separated names listed under Settings → Security | Counts |
| A listed trusted proxy | Whatever `Host` the proxy forwards, because the proxy decides which names reach it | Counts |

`ThisMachineNames` reads the host name, its short and `.local` forms, and the interface addresses
itself, because they need no lookup, and reads them again after a minute. The fully qualified name takes
a lookup of the host name and one of its address, which wait for as long as the system's resolver does,
so no request makes them. The background runner's `ThisMachineNamesDuty` makes them as it starts and every
five minutes after, and writes the answer to `runtime/this-machine-names.json`, which every process reads.
A pass the resolver does not answer leaves the file as it was. On a lab guest whose host name was missing
from `/etc/hosts`, the lookups inside a request held a web worker and every page it served for as long as a
slow resolver took. Until the runner has written the file and a worker has read it, which takes up to a
minute after the first start of a new install, a browser that opens Tabularr by its fully qualified name is
refused as under any unknown name.

A page cannot change the address it was served from, so an IP literal is never a borrowed name.
A request with no `Host` is served, because a browser always sends one. The port is not part
of the name.

### Names a signed-in browser teaches

A request under an unknown name that carries a signed-in session adds the name to Allowed Host
Names and is served. The session cookie is host-only, so a browser sends it only to the name
that issued it, and the cookie proves a signed-in user opened the app by that name. The kernel reads the
session only for such a request, and a refused one leaves no session and sends no cookie. The
addition writes a Settings Changed row on the Events page.

### Requests with an API token

A request that authenticates with a valid API token is served under any name and adds none. A
page cannot borrow a token, because the browser holds none to send. The token counts only where
the app reads one: `Authorization: Bearer` on `/api/v1/*` and the hooks, and Basic credentials
with the username `token` on the hooks. A valid token on any other path counts for nothing.
`ApiAuthGuard::carriesAValidToken()` asks the API token throttle first and counts a wrong token,
so a name the app does not know is no faster to guess tokens under than the API itself. A cookie
beside the token is never read, so it neither serves the request nor teaches the name. A webhook
or a script from a container therefore needs no name listed, while `/api/health`, which takes no
token, still answers only the app's own names. While a migration holds the database no token is
checked.

### What a refused request gets

| Client | Response |
| --- | --- |
| Page navigation | `403` with a plain page that says to open this server by its IP address and add the name under Settings → Security |
| HTMX, `fetch`, JSON, and any `/api/` or `/ui/` path | `403` `{"ok":false,"error":"…","code":"host_name_not_allowed"}` |

Neither carries a token, app data, or any of the server's addresses. Each refusal is logged at
Debug. The first refusal of each name is a Warning, which is an Events row, and puts the name
in a notice under Allowed Host Names with Add and Dismiss. `RefusedHostNames` keeps the
`SettingsRegistry::REFUSED_HOST_NAMES_LIMIT` most recently refused names, and a name refused
again moves to the end. A new name past a full list replaces the oldest, logs at Debug, and adds
no Events row, and the notice counts the names it let go, so a client that sends a new name on
every request adds no more rows than the limit and keeps no later name off the notice. The
count clears when the last name leaves the notice. While a migration holds the database the
check runs on the names `Config` read at boot, and learns and records nothing.

A settings file never carries the list, because it names this computer. A save on the Security
page that would leave out the name the page is open under is refused,
because the next request from that page would be.

## Request bodies

A request body is decoded only for a caller that has proved who it is. `Request::fromInputs()`
reads the bytes before the network gate, sign-in, and CSRF, and `RequestBody` decodes them the
first time a field is asked for, up to the limit the caller has by then.

| Caller | Limit | Accepted by |
| --- | --- | --- |
| Signed in, or let in without signing in | 8 MB, `SettingsRegistry::REQUEST_BODY_MAX_BYTES` | `WebKernel::dispatchRequest()`, after `AuthGuard` |
| A valid API token, on `/api/v1/*` and the hooks | 8 MB | `ApiAuthGuard::authenticate()` |
| Anyone else | 64 KB, `SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES` | Nothing, so the sign-in, claim, and database recovery forms fit in it |

A body past its caller's limit reads as empty, so a new public route cannot decode one by asking
for a field. The kernel refuses it with `413`. A request that carries a token gets no limit from
the kernel, because the token is what proves the caller, and a wrong token answers `401` with the
body still undecoded. Nobody is accepted while the install waits for its claim, though it asks for
no sign-in yet.

- `Content-Length` past the limit refuses the body before the app reads a byte of it. A chunked
  body declares no length, so the read stops one byte past the limit.
- The limits cover every body the app decodes, whatever its `Content-Type` says, because each is
  tried as JSON and then as a form.
- PHP parses a form post into `$_POST` before any of the app runs. `post_max_size` and
  `max_input_vars` bound that, and the largest costs a signed-out caller 46 ms and 16 MB. Its
  fields answer to the same limits.
- PHP drops a form past `post_max_size` whole, so a form whose `Content-Length` passes it is refused
  as too large rather than handled with no fields. The refusal names the lower of the two limits.
- PHP keeps the first `max_input_vars` fields of a form and drops the rest without a word, so a
  form that holds as many values as that limit allows is refused with the same `413` rather than
  acted on in part, because the app cannot tell whether any were dropped. Its answer asks the
  person to choose fewer items. A page that can post more values than that, such as Remove
  Albums Without Audio or Video with thousands of albums checked, posts them as one JSON body.
- A streamed upload, `application/octet-stream`, is not covered. Its controller reads it in
  chunks of `SettingsRegistry::UPLOAD_CHUNK_BYTES`.
- The largest body a page posts is a select all, which names every file the table matches by ID.
  On a library of more than 500,000 files it is 4.7 MB, and over 1,000,000 files at most 7.6 MB.
- A dialog that opens on a selection, such as Edit Tracks, Edit Subtitles, Release Info, Bulk
  Rename, Move, Copy, or Delete, posts the selection as a JSON body to its `/open` route, which
  `Router::getWithPostedQuery()` registers beside the GET route and which answers what the GET
  answers. An address past about 20 KB is refused with `431`, and a form post past
  `max_input_vars` loses every field after the 1,000th, so neither carries a large selection. The
  route is a POST, so the kernel's CSRF check and access control cover it as they cover every POST.
- A body is decoded only when there is memory for it. 8 MB of small nested lists decode to 466 MB,
  past `server.memory_limit_mb` at its default, and running out of memory ends the worker.
  `RequestBodyMemory` counts the punctuation first, in 1 to 10 ms, and a body that could need more
  than three quarters of the memory left is refused. Its figure covers what PHP takes from the system,
  which is what the limit counts: whole pages, 2 MB chunks, and both copies of a list that grows.
  A body that is one string is counted by its length, because it decodes to that string.
- A body is decoded only when no object in it has more than 20,000 members,
  `SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS`. PHP looks through the keys that share a
  slot one by one, so an object whose keys were chosen to share one takes time that grows with
  the square of their number: 0.25 s for 20,000, 4 s for 80,000, and minutes for the 500,000
  that fit in 8 MB. `RequestBodyMembers` counts the members of each object first, in under a
  second for any body, and the same limit holds for the fields of a form the app parses itself. A
  list has no keys, so a select all is not held to it. A v1 `cursor` longer than 16,384
  characters, `SettingsRegistry::API_CURSOR_MAX_LENGTH`, reads as no cursor for the same reason.
- A form field, a query parameter, or a pasted file that holds JSON of its own, such as a
  table's column list, a tag rule's conditions, or a settings file, is decoded a second time by
  the route that reads it, after the body passed. `App\Core\Http\RequestJson` holds that second
  decode to the same two limits, through `RequestBodyMemory` and `RequestBodyMembers`, so a value
  past either is read as JSON the route cannot read, and the route answers as it does for any
  value that is not JSON. `RequestInputMustUseRequestJsonRule` keeps every decode of a value read
  from a request in `RequestJson`, wherever the route hands the value. It follows the value
  through variables, a list taken apart into variables, calls, the text functions such as
  `trim()` and `strtr()`, and, while it is still the value as it came rather than text built
  around it, a text property that one method sets and another reads, a promoted parameter of a
  public constructor, and a method's text return value. An argument given by its parameter's
  name is followed as one given in its place. It counts the superglobals a request fills as
  request values. It does not follow a value handed to a view template into the template, a
  value used as an array key, or a decoder called through a first-class callable such as
  `Json::decodeValue(...)`.
- A text with a NUL byte names no file and is no honest value of any field, so `Request`,
  `RequestBody`, and `RequestJson` leave it out where they take a request and its JSON in, and
  every reader treats it as not sent. Each refusal is logged at Warning under the request, as
  [PATHS.md](./PATHS.md#names-with-a-nul-byte) says.

The refusal of a body past 8 MB follows the network gate and the host-name check, so a client outside them gets
their `403`. It starts no session. `OversizedBodyGuard` logs every refusal as a notice and adds
no Events row, because an anonymous caller could otherwise fill the Events page. A hook that
passed its token check records a receipt and a rejected webhook.

| Client | Response |
| --- | --- |
| Page navigation | `413` with a plain page |
| HTMX, `fetch`, and JSON | `413` `{"ok":false,"error":"…","code":"content_too_large"}` |
| `/api/v1/*` and the hooks | `413` problem details with `content_too_large` |

## Public routes

`PublicRouteRegistry` is the complete allowlist. Its `PUBLIC_PATHS` are exact paths anybody
may reach, and its token paths and prefixes are reached by a caller that carries an API token.

| Path | Why |
| --- | --- |
| `/login` | The sign-in surface. Gating it is a redirect loop. |
| `/claim` | The page a new install is held at until its claim code is entered, when the claim code was turned on before the first start. It takes the code and nothing else, a wrong code counts against the sign-in limit, and once the install is claimed the path is a redirect that starts no session. [The optional claim code](#the-optional-claim-code) has the rest. |
| `/api/health` | The uptime probe. Its payload is `ok`, `service`, `status`, `storage`, `time`, and `launch`, and `HealthResponse` owns the shape. It carries no paths, no config, and no build identity, because an anonymous caller does not get to learn which build is running. `MigrationGateTest` fails if a version field appears. |
| `/migration-status` | The database-migration gate polls it to know when the app is back. The gate is shown instead of every page, sign-in included, so a session-gated endpoint could never be reached from it. It reads one file under the runtime directory and returns schema version numbers and a step description. It leaves out the text of a failure, which can name folders on the computer Tabularr runs on, and names the backup by its file name alone. |
| `/ui/system/tray-activity` | The Windows tray asks whether a task is running, to spin its gold cell while one is. The tray holds no session or token and cannot read the data folder. `TrayActivityController` answers only a request from this machine, with one yes or no, and refuses a request a proxy outside Trusted Proxies relayed. |
| `/api/v1/openapi.json` | The API's description. It is the same file on every install and the project website publishes it, so it tells an anonymous caller nothing new. |
| `/api/v1/*` with `Authorization: Bearer` | The public API. `ApiAuthGuard` authenticates the token on each request and the operation checks its scope. Session-gating it would turn a machine caller's `401` into an HTML login redirect. A `/api/v1/*` request without a bearer token is the browser's, and passes the session gate and the CSRF check as a page does. |
| `/hooks/*` | The trigger hooks. Each authenticates with the trigger's own token, sent as a Bearer header or a Basic password, because the apps calling them cannot all send a Bearer header. A token in the query string is never read. |
| `/plex-provider/<secret>/…` | The Tabularr Metadata Provider, off by default. `PlexProviderGate` accepts a request whose secret part is the key's, answers 404 for an address that was replaced, and leaves any other to be answered as a path that does not exist. [The Tabularr Metadata Provider's address](#the-tabularr-metadata-providers-address) has the rule. |
| `/ui/system/memory/idle-release` | The idle memory release's probe, which carries the internal `system:memory` token no browser holds. |

`PublicRouteRegistry::carriesItsOwnCredential()` is the one place that decides whether a
request brings its own token. `AuthGuard`, `CsrfGuard`, and `WebKernel` all ask it. A Basic
header does not count, because the Basic login method sends `Authorization: Basic` on every
browser request.

A public path other than `/login` starts no session. `session_start()` under
`use_strict_mode` writes a session file per cookieless request, and an uptime probe is
cookieless by definition, so `/api/health` alone would write thousands of files a day.

The two authentication systems are disjoint, so an API token never opens a browser route.
If a `tasks:read` token also worked on `/ui/media`, a token minted so Sonarr could poll a job
status would hand over the whole library index and `/ui/files/{id}/stream` with it.

### API tokens are stored in plaintext, deliberately

`api_tokens.token` holds the token verbatim and is the indexed authentication lookup key.
This is the model Sonarr, Radarr, and Plex use, and it is an owner decision. The token stays
re-displayable and copyable from Settings → Security, which is what a service API key is
for. It is re-displayed on request rather than embedded in the page, as
[Stored secrets are absent until an explicit reveal](#stored-secrets-are-absent-until-an-explicit-reveal)
says.

The trade is explicit. Read access to the library database is read access to every API
token, as it is for the Servarr API keys the same database stores. The defense is the
database file's own permissions. A hash stored beside its own preimage would protect
nothing, because anyone who can read the row reads the token in the next column.

A token is `tbr_` and 32 random bytes in hex. The prefix makes a leaked token recognizable.
`verify()` refuses a token without it before any lookup, schema step V185 deleted every stored
token made under the app's earlier name, and the settings import leaves out any such token a
file carries, so a token without `tbr_` is neither stored nor accepted.
`ApiTokenService::verify()` finds the token on its unique index and confirms the match with
`hash_equals()`. The index lookup is a variable-time compare, and only the confirmation is
constant-time. Against a 64-hex-character random secret over HTTP the residual timing signal
is not practically exploitable.

A token may carry an expiry date, chosen once when it is minted from Never, 30 days, 90 days,
and 1 year, which `ApiTokenExpiry` lists. Never is the default. `verify()` refuses an expired
token the way it refuses a revoked one, and the caller cannot tell the two apart from the
`401`. The date is stored rather than the span, because a token's expiry is a moment. A stored
date that will not parse counts as expired. The column is written by this app from one enum,
so a value that cannot be read is a corrupted row, and a corrupted credential does not
authenticate.

A token's scopes are fixed at mint, and [API.md](API.md#scopes) lists them. Password
credentials remain hashed, as [Passwords](#passwords) says.

### Triggers

A webhook fires a stored trigger at `/hooks/triggers/{uid}`, and the trigger names its task,
its presets, and the one API token allowed to fire it. A request must authenticate with a
token holding `triggers:fire`, and that token must be the trigger's own. Any other token
answers `403`, so a URL leaked with its token fires only that one trigger, with the task and
presets the user stored. The caller chooses no task and no option, because the URL carries
no override.

- `triggers:fire` grants nothing else. A token holding only that scope cannot launch, read,
  cancel, or retry a job through the rest of the API.
- The trigger is looked up after authentication, so an unauthenticated caller cannot map
  which IDs exist.
- A `/hooks/*` URL accepts the token as a Bearer header and as Basic credentials with the
  username `token`, because the Servarr apps and Bazarr send only Basic credentials. The
  `/api/v1/*` routes accept only the Bearer header.
- No route reads a token from the query string, because a sender stores that URL and a proxy
  logs it. A request whose only token is `?token=` answers `401`, and its problem and log
  line say to send the token as a header.
- A revoked or expired token fails authentication, so its triggers stop firing until another
  token is chosen. A trigger with no token cannot be fired by anyone.
- A call that arrives while Tabularr can take none is written to `runtime/held-calls` with its
  headers, so its token stands in a file of mode 0600 until the call is taken up, which is minutes
  at most while the server runs. It is kept before its token is checked, because that check needs the
  database, and it is checked when it is taken up, so a call with a wrong token starts nothing.
  `HELD_CALLS_MAX` and `HELD_CALLS_MAX_BYTES` bound what a stranger can make Tabularr keep.
  [API.md](API.md#calls-that-arrive-while-tabularr-can-take-none) has the rest.
- The line a refused call logs names the route, and no part of the path its caller chose but a
  number, so the calls of one route are one row on Events.
- A refused call is counted for the health list only when its sender is no stranger, and the
  warning's words come from nothing in the request. `TriggerCallerReader` decides who is one, and
  [HEALTH.md "Refused triggers"](HEALTH.md#refused-triggers) holds the rule and its limits. Each
  trigger's row in `runtime.trigger_refusals` keeps the newest address outside the local network it
  accepted a call from. No page, API answer, or notification shows it, and a support export
  clears it.
- A settings bundle carries a trigger without its token, so an imported trigger arrives
  disabled with no token. A notification target travels without its address, headers, token,
  and signing secret in the same way, and arrives switched off. Only an encrypted settings file
  carries them, and its import applies them only after its password opened it.
- Target paths pass through the token's mappings and the task's library guard, as every
  launch does.
- The subtitle path Bazarr's hook reports to New Subtitles is registered only when it names a
  subtitle file inside a library once `..` is collapsed, which `BazarrSubtitleArrivals` asks
  `LibraryPathGuard` before it reads anything at the path. Any other path is left alone with a
  notice that does not name it.

### The Tabularr Metadata Provider's address

Plex asks the provider without signing in, so the address is the credential:
`/plex-provider/<secret>/…`, where the secret part is 32 random bytes in 43 characters.

| Rule | How |
|---|---|
| Off until a person turns it on | `plex_provider.enabled` in config.json, which no settings file, backup, or restore carries |
| The one caller | `PlexProviderGate::admit()` compares the secret part with `hash_equals()`, while the switch is on and the install is claimed |
| An address that was replaced | A GET or a POST gets the provider's 404 from the gate, which the kernel sends after the network gate, the host names, and the body's size, and before the session, `AuthGuard`, and CSRF. Plex keeps asking it until it is given the new address, and where nobody signs in each request would otherwise write a CSRF warning line. Only the person who held the address learns that it was replaced |
| Any other address | Not accepted by the gate, so it meets `AuthGuard`, CSRF, and the router as a path no route has. `KernelPlexProviderTest` compares the two answers |
| Methods | GET and POST. The one POST is `matches`, which reads |
| The network gate | Holds as for a browser, so Anywhere needs a password. The secret part is not a token there |
| Host names | Served under any name, because a page cannot borrow the secret part, and no name is learned |
| Session, hub cookie, and activity | None is started, given, or counted |
| Body | 16 KB, and the 64 KB of a signed-out caller before it is decoded |
| Answer | 2,000 episodes of a season, 500 seasons, a list of a series that ends with the season that passes 2,000, 8 MB, and no further read after 3 s |
| Rate | A burst of 2,000, then 100 a second, over every worker, for each Plex connection whose host the request's address matches and once more for every other caller together, which a refresh of about a thousand series stays under and a caller that asks without end does not. The address is the one `ClientAddress` resolves with `security_trusted_proxies`, never a header the request names, so a caller with the secret part cannot use up a connected Plex's allowance from another address. Where two Plex connections share an address, the ID the request gives chooses between those two alone, so a caller at that address can use up either one's allowance and no other connection's. An answer counts one more for each 25 episodes it was made from, a page of a list for the whole list, so a caller that asks for a long series again and again is held to what its answers cost. A request that cannot be counted is not answered. The rate is asked before the body's size, so a body past 16 KB is counted too |
| What it can read | The text of a series whose file path the caller names or whose signed key it holds: titles, dates, summaries, taglines, original titles, season names, and an episode's directors and writers. There is no list and no search |
| Who asked | Last Asked keeps eight servers, and a server Tabularr has a connection to keeps its line however many other names callers give. A line that came from a connection's address changes only for requests from that address |
| What it writes | Two small files under `runtime/`, who asked last with the allowance, and the key, and one row in `runtime.mediaserver_provider_requests` for each request it answers, of which the newest 50,000 of each caller are kept, so another caller cannot push a connected Plex's rows out. A refusal for the rate is a row only for the first 60 of a minute, so a caller that asks without end writes no faster than the rate lets it be answered |

- `Request` cuts the secret part off the path as it is built, so `getPath()` is `/plex-provider` for
  every log line, event, redirect, and timing. `SecretPath::redact()` runs inside `AddressRedactor` and
  `UrlRedactor`, for text that came from anywhere else, such as the address Plex lists.
- `runtime/plex-provider.json` holds the key, 0600. It is no setting, so a database, a backup, a settings
  file, sealed or not, and a support export hold none, and a restore brings no replaced address back.
- A page holds no secret part. Show and Copy ask `POST /settings/connections/plex-provider/reveal`,
  with the CSRF check, and the answer is `no-store`. The host in the field is stored nowhere.
- Replace Address ends the old one for every worker at once. Its hash is kept, so a Plex that still
  asks it is named on the page while it gets the provider's 404.
- Adding it to Plex sends the address to the Plex server the person chose, and needs the connection's
  Allow Changing Library Agents permission.
- Plex logs the address whole and lists it to whoever may read that server's settings. A reverse proxy
  that logs paths logs it too. The manual says both.

### What people watched, and other people's access

Save Watch History reads the history of every account a media server lets the app read. On Plex that
takes each Home user's and each friend's access token, which plex.tv gives the server owner. Set Episode
Order reads and writes with the same tokens.

- `WatchAccount` holds a token for one run. It is never stored, logged, or sent to the page, and
  `__debugInfo()` and `__serialize()` leave it out.
- A save is one folder of 0700 with files of 0600 under `<data root>/watch-history`, which no setting
  moves. No route hands out its files, and no backup, settings bundle, or support export holds one.
- Task logs and closing lines hold counts and account names, the task monitor's rows hold counts alone, and the dry run's lines reach the page of
  a signed-in user alone. The app's log names the address of a request that got no answer, and of every
  request while it logs debug lines. On Jellyfin and Emby that holds the IDs of the account and the items, and no name.
- A restore writes only while the connection is on and permits it, which neither a settings bundle nor a backup can grant.
- The account a Plex connection signs in as takes only marks that were saved of the same person.
- The Set Episode Order in Media Servers dialog shows a signed-in user which accounts have a mark on an episode, read from
  Plex when it opens and kept nowhere.
- Its preview sends the connection's token to `metadata.provider.plex.tv`, Plex's own service, with the
  server's ID and the IDs of the show and its seasons.

[MEDIA_SERVERS.md](MEDIA_SERVERS.md#watch-history) "Watch history" has the rest.

### Stored secrets are absent until an explicit reveal

A page render and its initial DOM hold no stored credential. A reveal action requests one
credential through a CSRF-protected POST and places it in the active control. Escaping is
not the question here. An escaped API key is still an API key in the page source, and
anything that runs on that page reads it.

| Secret | What the page holds | How it is revealed |
| --- | --- | --- |
| A connection's API key | `data-conn-has-api-key`, a flag. The edit dialog opens with the field empty. | Show asks `POST /settings/connections/reveal-key` for the selected connection. Closing or changing the dialog invalidates an in-flight answer. |
| A key a connection sign-in found, such as Plex's token | A grant ID in the form's `api_key_grant`. The key stays in the session. | Show asks `POST /settings/connections/reveal-key` with the grant and the form's address, and gets the key only for the type and the addresses it was granted for. A Jellyfin or Emby grant holds the server's session and no key, so Show gets nothing before the save. |
| The app's own API tokens | `ApiToken::displayPrefix()` and bullets. The trigger wizard's dropdown offers token IDs. | Show, Copy, and the wizard's third step ask `POST /ui/settings/api-tokens/{id}/reveal` for one token. The route refuses an internal token. |
| The Tabularr Metadata Provider's address | The host and dots for the secret part. The rows load only while the provider is on. | Show and Copy ask `POST /settings/connections/plex-provider/reveal`, which answers the path while the switch is on. Replace Address answers the new one once. |
| A notification target's address, headers, ntfy access token, and signing secret | `stored.url`, `stored.headers`, and `stored.token` flags in the row's `data-notification-target`, and bullets for the signing secret. The dialog opens with the fields empty. | Show asks `POST /ui/settings/notifications/{id}/reveal` for one of `url`, `headers`, `token`, or `signingSecret`, and refuses any other field. Regenerate answers the new signing secret once, from `POST /ui/settings/notifications/{id}/signing-secret`. |

A settings file holds no key, and one that moves a connection to another address brings it keyless
and off, so an import never sends a stored key to an address the file names.

A blank key field on save keeps the stored key, and the Remove control beside it clears one.
A notification target's blank address, headers, and token keep the stored ones in the same way,
while the address names the same server. An address with another scheme, host, or port drops
the stored ntfy token or webhook headers unless new ones arrive with it, as a connection's key
is dropped, because they are credentials for the old server.
A user name and password written into a Discord, ntfy, or Apprise address leave it as a Basic
`Authorization` header, so the request carries them only in the header.
`ApiToken::jsonSerialize()` carries no plaintext, so `GET /ui/settings/api-tokens` lists
tokens without their secrets.

The server reuses a stored key for a connection test only while the request still points at
the address that key was stored for. `ConnectionsController::resolveApiKey()` decides that by
comparing the posted address, port, TLS flag, and base URL against the stored connection's.
Without that binding a caller posts the connection's ID beside an address of its own and the
app carries the credential there. A genuine address change re-enters the key, because it is a
credential for a different server. A type with a fixed address, which TMDB and TheTVDB are, posts
no address, so `ConnectionTarget` takes the type's own base URL as its address, and a key stored
for one of them is never sent to the other. `/settings/connections/validate-web-url` never resolves a
stored key at all, because it calls a URL the request names. Its probe reads the resulting
`401` as "something is answering here", the weaker verdict and the honest one.

A sign-in in the connection dialog or in Setup's Connections step, Sign In with Plex, a Jellyfin
or Emby username and password, or Jellyfin's Quick Connect, keeps what it finds in the session
for an hour, through `ConnectionSignInSessions`. The browser holds a grant ID, and Save, Test, and
Show turn it into the key only when the posted type and address are the ones it was granted for,
so a grant cannot carry a key to a server the form names afterwards. A save that stores the key
drops the grant and every other grant the same sign-in left, and a canceled dialog asks
`POST /settings/connections/sign-in/cancel` to drop the sign-in and its grants. Signing out drops
every one, and signs out each session a grant holds. Each request drops the expired sign-ins and
grants in `WebKernel` before it releases the session lock, so the drop reaches the session file.
They end on their services after the response, with the session closed, because a server that
does not answer takes 5 s to give up on. So do those of a session the request found ended. A
session keeps at most eight, counting the grants of one sign-in as one. Plex's grant holds the
server's own key, and the account's token beside it, which only the save uses, to remove the
device of the sign-in the connection held before from plex.tv, and which no route reveals and
the grant takes with it when it leaves. A Jellyfin or Emby grant holds the signed-in session instead, which a Test
sends and Show never reveals. The save creates the API key from it, deletes that key again when
the save is refused, and signs the session out once the key is stored. Every other way the grant
leaves signs it out without creating a key, so no key the user did not save and no session or
device is left on the server:

| What ends it | Where |
| --- | --- |
| A cancel, a dialog that starts over, a second sign-in in the same dialog, or a page that is left | `POST /settings/connections/sign-in/cancel`, which a page that is left sends with `keepalive` |
| A cancel while Continue is on its way | The cancel names the sign-in, which ends the grants that Continue left |
| A Setup row whose Test or Save fails | The row cancels its grant |
| Expiry | The browser's next page load, or Clean Up Tabularr Data for a browser that never came back |
| Eviction | The sign-in that pushed it out |
| A sign-out of Tabularr | `POST /logout` |
| A session that idled out, reached its age limit, or met a new password | The first request the sign-in refuses |
| A deleted session file | Clean Up Tabularr Data |

Jellyfin opens the session, and lists its device, when the user approves a Quick Connect code. A
sign-in that leaves before Continue is therefore abandoned: Tabularr signs in with the code to
reach that session and signs it out. Emby keeps a device after its session signs out, so its
sign-out deletes the session's own device by the client ID, which ends the session too.
`HeldSignIns` ends every kind for the web layer and for `SessionFileSweeper`. A save whose grant
is gone, or is for another address, is refused rather than stored with another key or none.
`UrlRedactor` takes the key out of the `/Auth/Keys/<key>` path a refused save deletes it at.

A password reaches Tabularr only in the body of `POST /settings/connections/sign-in/password`,
and goes on only to the server's `/Users/AuthenticateByName`. Tabularr stores the key that the
save creates and never the password. The parameter is `#[\SensitiveParameter]`, so a stack trace
leaves it out. The log line of the sign-in names the type and no credential, the grant holds the
session token and no password, and the browser empties the field once the answer comes, so the
password reaches no log, task log, Events row, settings export, backup, or page. The fields carry
`autocomplete="off"` and `new-password` and the ignore marks of the common password managers, so neither the browser nor a password manager fills them with the password it keeps for Tabularr.
A found row of Setup names its fields, because the script of the step reads them from the form, so the row is a
form that posts: a submit the script did not take is refused for its missing form token, and writes no field into
the address of the page. The dialog's sign-in fields carry no name at all.

A Plex server listed without a token of its own
is left out, because the account token opens the whole Plex account, and a shared Plex
server's local addresses are offered only by their certificate-checked `plex.direct` names,
because a private address on the sharing account's network may be another machine on this one.
Plex's sign-in page sends the browser back only to `/settings/connections/sign-in/return` on a
host that names Tabularr, which `ConnectionAutofillController::isReturnUrl()` checks through the
same `AppHostNames::acceptsOrigin()` the origin check uses, whether or not the request carries an
`Origin`. When it carries one, the address must also be at that origin. That page carries
nothing from the sign-in. A sign-in from the desktop window names no return page at all, because
its page opens in the person's web browser, which holds no Tabularr session, so plex.tv sends that
browser nowhere and no return page needs to answer without sign-in. plex.tv is always verified, as the table under
"Certificate validation" says.

`ViewSecretScanner` stops the next leak, and `ViewsCarryNoStoredSecretTest` runs it over
every view. It reads the name a value is printed by, follows a view's own assignments to a
fixed point so an encoded payload cannot launder one, and reports anything matching
`api_key`, `token`, `secret`, `password`, `passphrase`, `jwt`, or `credential`. Its exemption
list is a name and a reason, and `ViewSecretScannerTest` removes each entry in turn to prove
it still holds something back.

The scanner reads names, so it cannot see a key inside a list printed under a plain name such
as `$connections`. Every connection list a browser receives is therefore built by
`Connection::toBrowserArray()` or `Connection::browserArrayOf()`, which put `has_api_key` in
place of the key. That covers the Connections and Libraries pages' `window.__settingsBootstrap`,
the connections table every connection endpoint swaps in, and the Libraries page's JSON twin.
`ConnectionsControllerTest` and `LibraryControllerEndpointsTest` plant a key in each and assert
it is absent.

### Paths a request names stay inside the library

Every path that arrives in a request is checked against the configured library roots, and
`App\Core\Utils\PathGuard::isAllowed()` is the one rule that decides. The service that knows
which roots to ask about is `App\Library\Access\LibraryPathGuard`.

The rule reads `.` and `..` out of both sides before comparing, and compares case-folded
where the filesystem is. `PathNormalizer::normalize()` does not collapse traversal, because a
stored path is compared byte-wise and must not be rewritten. Without the collapse,
`/media/Movies/../../Windows/System32` would start with `/media/Movies/` and pass as a path
inside the library. A path with a NUL byte names no file on any filesystem, and the rule reads
it as outside, so a launch refuses it before a task's file call would fail on it.

The rule does not resolve symbolic links. A task launch names files by the thousand,
`realpath()` against an unreachable share blocks for seconds each, and a failed stat is not
cached, so a check meant to refuse a path would become the thing that wedges the app. It
also reads the configured roots rather than the existing ones, so a share that is
temporarily away does not turn into "nothing is in the library", which would refuse every
launch on the install. What this gives up is a symbolic link inside a library root pointing
out of it, which needs write access to a library root, and whoever has that can put a file
there directly.

A request that names a path in its query, such as `?path=` on the media table, the tree, the
breadcrumb chevrons, the title lookup, the folder history, and the folder picker, is checked
against the library roots before the disk is asked anything about it. On Windows asking about
`\\host\share` opens an SMB session to that host, which on the Desktop shape carries the
signed-in user's NTLMv2, so a link or an `<img>` naming a share outside every library makes no
connection. The folder picker reads the path against its own roots before it resolves it.

A path a media manager hands over is checked the same way before anything moves.

- Rename Files in Media Manager skips a suggestion that is not a path inside the title folder,
  such as one with `..`, a leading slash, or a drive, and the file keeps its name.
  `ServarrRenamePath::insideTitleFolder()` decides it, and a title folder rename takes only one
  plain folder name. [MEDIA_MANAGERS.md](MEDIA_MANAGERS.md#rescan-and-rename) has the rest.
- Setup's folder check opens a root folder a service names only when it is a full local path.
  `SetupFolderCheck` refuses a relative name and an address such as `ftp://host/x` before the disk
  is asked anything.

### Linked folders that point out of the libraries

A linked folder inside a library may point outside every library, and its files are indexed
under the link's path. These checks keep that from widening what a request, a task, or a scan can
reach.

| Check | Rule |
|---|---|
| `PlayableFileLocator`, for playback, direct serving, and the MediaInfo viewer | Serves a stored path that lies inside a library or work folder once `..` is collapsed, and opens it as a regular file. A file that is itself a symbolic link must also resolve inside a library or work folder, so a link named like a video cannot serve `config.json`. A trashed copy that is a link must too, and so must an external subtitle in Edit Subtitles, through `locatePath()`, for its preview, raw view, player, and download, and for the cue count and language its row shows. A file ends in a link when its real path is not its folder's real path and its own name, which one answer each decides. `LinkedFileRoots` holds the rule. |
| `NfoLinks`, for an NFO file a scan finds | The same rule, from the same class. A `.nfo` that is itself a symbolic link is read only when it lands inside a library or a work folder, and one behind a linked folder is read as any other. [NFO_FILES.md](NFO_FILES.md#which-files-are-read) has what becomes of a refused one. |
| `LibraryPathGuard::isWithin()` and `rootContaining()`, for the folder picker and a move or copy destination | Resolve the candidate and each root by where they land, as [PATHS.md](PATHS.md#where-a-link-lands) defines, so a linked folder whose target is outside the libraries is shown and refused, and so is one whose target Windows cannot name. |
| `DownloadFileLocator`, for Download File | Reaches the folders Upload Files writes into and no others, as [Download File reaches what Upload reaches](#download-file-reaches-what-upload-reaches) says. Unlike playback, a linked folder that leads out of every library is refused. |
| `WritePolicy::placementVerdictFor()`, for every file placed, moved, or removed, through `FileTransfer`, the batch loop, and Write NFO Files | Judges the deepest folder of the path that exists where it lands, so a linked title folder or a linked `.tmp/` leading into a Read Only library takes its access, and one leading out of every library is refused. [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md#files-placed-through-a-linked-folder) has the rule. |
| `HardLinkGuard::beforeInPlaceEdit()`, for every edit a tool makes in place, such as mkvpropedit or a subtitle cleaner | Asks `WritePolicy::inPlaceVerdictFor()`, which refuses a file whose real path no library, work folder, temp, or transcode directory holds, so a link in a library never has its target outside the libraries changed. [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md#edits-in-place) has the rule. |

A row exists only for a path a scan found inside a library, which is why the stored path is
the boundary for playback. On Windows and Debian 13 on 2026-10-30, a file behind a linked
folder played and answered a range request with `206`, and a file symlink to the data root's
`config.json` answered `403`.

### Download File reaches what Upload reaches

`GET /ui/files/{id}/download` offers a library file to save. The path comes from the
`media_files` row, never from the request, and only a live row downloads. `DownloadFileLocator`
holds it to the rule `UploadPlanBuilder` keeps for the folder an upload writes into, and both
ask `LibraryPathGuard` the same two questions.

| Question | Method | A refusal |
|---|---|---|
| Is the file's folder spelled inside a library, as configured or as resolved? | `spellsLibraryFolder()` | `403`, asked before the disk, so a row naming a share on another computer makes no connection |
| Does the folder land inside a library? | `reachesLibraryFolder()` | `403` for a linked folder that leads out of every library, and for a work folder |
| Does a file that is itself a link land in such a folder? | `reachesLibraryFolder()` on its real folder | `403` |

The disk questions go through `UnreachableRootGuard`, so a silent share answers `503` at once.
The answer streams through `Response::serveFile()` given the real path, so a link swapped in
after the check sends nothing, and a `Range` request is honored, so a broken download of a
large file resumes. The response carries `Content-Disposition: attachment` and
`Cache-Control: no-store`.

Under FrankenPHP the web server streams a whole file after these checks pass. PHP answers with
`X-Tabularr-File-Root` and `X-Tabularr-File-Path`, and the Caddyfile's `intercept` block
serves exactly that file with `file_server` and removes both headers. Only a PHP response sets
them, so a request cannot name a file, and the app copies no header from another service's
answer. `App\Web\Http\FileHandoff` refuses a path with `..`, an empty name, or a control
character, and PHP streams that file itself.

The file sent is the file checked, even when a link is swapped into its path after the check.
Before this, a library file swapped in a loop for a link to a file outside every library sent
the outside file on 119 of 400 serves streamed by PHP and 143 of 400 handed off, measured on
Debian 13 on 2026-11-11. Three rules close that:

- The locator decides whether a file ends in a link from two real paths, never from `is_link()`
  asked beside `realpath()`, so a swap between two questions cannot pass an outside file.
- `Response::serveFile()` opens the file once, proves the handle is the regular file the path
  names, and streams from that handle. A path the locator resolved that ends in a link at that
  moment changed after the check, and answers `404`. A route that sends a file's text, such as
  a subtitle for the player, reads it through `OpenedFile::contentsOf()` with the same proof.
- On Linux the hand-off names descriptor 3 of a short-lived process that holds the handle PHP
  proved, `/proc/PID/fd/3`, which the web server opens as the same file however the path
  changes. `App\Web\Http\FileHolder` starts it, closes every other descriptor it inherited,
  and it ends after 15 s, so the file closes then and its drive can unmount. Hand-offs of the
  same file from one PHP thread within its first 5 s share it, and each still has 10 s for the
  web server to open the file. A host without bash or `/proc` starts no holder, and PHP streams
  the file. PHP's own handle closes on exec, so no other child keeps it. On Windows and macOS the web server opens the
  path PHP proved. A swap there needs a file link at the end of the path, which Windows lets
  only an administrator make and its SMB client does not follow.
- A staged output and a trash copy kept by a task run are served from the real path their
  locator resolved, so a link at the end of that path is refused as above. A staged output
  that is a link at all, or that sits in a `.tmp` folder that is a link, is refused, because
  the app never makes either.
  Their HLS, probe, and embedded subtitle routes read the same resolved path through
  `PlaybackSubjects`, and name no path of their own.

A linked folder still points wherever its owner made it point, as the table above allows, so
these rules guard the file at the end of the path.

### The desktop opener and task launches

`POST /ui/desktop/open` starts a program on the machine the server runs on: the default
player, the OS "open with" chooser, or the file manager. It is gated to a loopback client and
to CSRF, and all three verbs are confined to the library. A refusal is a `403` logged with the
path.

`ClientAddress::isSameMachine()` answers no for a request that carries a forwarded header from a
peer outside Trusted Proxies, as `isLocal()` does, because a proxy on this host that nobody
listed connects from loopback for every visitor. The opener, the tray's activity route, the
page's choice to offer the three items and the claim page all ask
`LoopbackRelay::isOnThisComputer()`, which adds that the request shows no relay `LoopbackRelay`
spots. A visitor through a relay on this computer that asks for another host or port is refused.
Open and "open with" take a folder or a file whose type `OpenableFiles` lists, whatever the
client, and refuse every other file. The list is the scanner's video, audio, subtitle, image, and
text types in `FileTypeService`, so a program, a file with no extension, and a type nobody listed
are all refused. A folder named like a macOS bundle or `name.{CLSID}` opens as a program and is
refused as well. The name is read as given, then as Windows reads it, without its trailing dots
and spaces and again without a stream after a colon, and every reading must pass. Linux and macOS
keep `Film.mkv.` as given, a name with no extension, so it is refused. Showing any file in the
file manager runs nothing, so it is still allowed.

On Linux outside a desktop session, as for the Server under systemd, the page offers none of the
three items, and the route fails each with a message that the app runs outside this computer's
desktop, before any file is typed and with nothing started. A session is a desktop xdg-utils names
or a display. Inside one, Open and "open with" then ask `xdg-mime query filetype`, the lookup
`xdg-open` picks a program by, and open only a type `DesktopFileTypes` lists. When it names none,
as on an Xfce desktop without the `gio` command, `mimetype` is asked, which reads the same
shared-mime-info rules as the desktop. `file` reads rules of its own, which can disagree with the
desktop's, so it is never asked there. The list is video, audio, and image, plain text, the text
subtitle types, LRC lyrics, the media containers filed under `application/` and a folder, with SVG
and EPS refused as images that run code. A file the lookup types as unknown bytes,
`application/octet-stream`, goes to the "open with" chooser alone and never to `xdg-open`, so the
person names the program, and where no chooser exists it is refused. That chooser, `mimeopen -a`,
asks in a terminal the server does not have, so where it would be the one to run the answer says
so and nothing starts. Every other type is refused and nothing starts. A web page, XML, SMIL,
SAMI, a desktop entry, and a program are among them, and so is a file the lookup cannot type. The
desktop types a file by its content when no glob covers its extension, and a stock Debian 12 KDE
Plasma has none for `sup`, `idx`, `lrc`, `m2v`, or the checksum extensions, so the extension alone
does not decide what runs there. The window makes the same check before its Open and Open With,
and `desktop/src/program_files.rs` mirrors the lists. A named Default Apps program is not asked
about, because the person chose it. Windows and macOS do not ask. The type is read once before the
open, so a file rewritten between the two opens as its new content.

The desktop window hands the OS opener only `http`, `https`, and `mailto` links, and a link with
any other scheme, such as `file:` or `ms-settings:`, opens nothing. It answers its commands only
for the Server on its own port, as [DESKTOP.md](DESKTOP.md#windows) says.

A task launch checks its targets in `TaskHandler`, where the browser, `POST /api/v1/jobs`, and
a trigger meet, and where every source of a target has already contributed: the request's
own list, the IDs it resolved, the plan it carried, and what the edit-tracks planner compiled.
One path outside the roots refuses the whole launch rather than being filtered out, because a
launch that did less than it was asked is worse than one that said no.

`bin/run.php` reaches an executor without a launch. `CliTaskRunner` makes the same check on
its `--dir` and `--file` targets, with the same sentence, before a job exists. It reads the
`library_paths` table, so it syncs config.json into it first, which a data root the web never
booted needs.

A target outside every library is allowed in one case: the user opted in, and the target
passes the refusal list. The browser, the API, and a trigger ask the `tasks_outside_libraries`
setting in config.json, "Tasks outside libraries" on Settings → General, off by default. The
CLI asks `--outside-library` on the run instead, because a shell user already has every right
the process has, so the flag catches a mistyped path rather than an attacker. The setting is
not a boundary against someone signed in, whose library path field already accepts any
existing folder. It records intent, and it keeps an API token or a trigger inside the
libraries on an install that never asked for more.

An allowed target becomes a work folder before the job exists. A work folder counts as inside
whether or not the opt-in holds, because the opt-in governs creating one. A work folder the
user already has keeps its tasks and its staged output until the user removes it.
`App\Library\Access\TaskTargetRefusalList` refuses a filesystem root, the operating system's
directories on both path styles, Tabularr's data root and its configured directories, and the
trash directory, including a folder that holds one of them. It reads paths without resolving
them and compares them case-folded on every host.

A task that means to reach outside declares `acceptsOutsideLibraryPaths: true` on its own
`#[Task]` attribute, where the reason sits beside it. `import-files` is the only one, because
bringing a file in from outside is what it does, and its own destination check runs the other
way. The flag is opt-in, so a new task is confined unless somebody says otherwise. A system
task gets no scope override, because the maintenance tasks run unattended from a schedule
with nobody reading the target.

### Script targets run only files from the scripts folder

A Script notification target runs a program on the server, as the app's own account, so a
target names a file by name and nothing else. The settings form never takes a path. The
file is resolved through `App\Core\DataFolder\HandFilledFolder` on `TABULARR_DATA_DIR/scripts/`, which
refuses a separator, `..`, a subfolder, and a link that resolves outside the folder. The app
creates the folder empty and never writes into it, so a file there was put there by someone
with write access to the data root, who could already change `config.json`.

- Switching a target on stores the SHA-256 of its file as it is then. The sender hashes the
  file before every run, and a file that no longer matches switches its target off unrun,
  logs a warning, and raises `notifications.script_changed` on Settings → Status until the
  user switches the target on again. A settings bundle carries the file's name and never
  the fingerprint, so an imported target arrives switched off.
- The run is an argv list with no arguments, from the folder as its working directory, with
  the envelope on standard input and the event's IDs in `TABULARR_*` variables. A `.cmd` or
  `.bat` whose path holds `%` is refused, because the `cmd.exe` Windows starts for it expands
  the path.
- The dialog says that a script runs as Tabularr's own account and can read, change, or
  delete anything Tabularr can. With authentication off, anyone who reaches Settings can
  point a target at a file already in the folder, and no one can add a file there through
  the app.

### What a token starts

A `tasks:run` token starts what a person starts from Run Task, and the scan tasks, through
`POST /api/v1/jobs`, and a trigger starts the same set. `TaskDefinition::startsFromAnotherApp()`
is the one rule, and `GET /api/v1/tasks` lists only those tasks. The upkeep the app runs on its
own never starts this way: Install Update, Install External Tools, Empty Trash, Clear Connection
Data, Change Media Location, a watch history restore, and the rest. Nor do Move
to Trash, Restore File Version, and Delete Title, so a token removes or restores a file only through
`POST /api/v1/files/{id}/trash` and `/restore`, which ask for `library:write`. A retry through the
API of a run of such a task is refused too, so a `tasks:run` token cannot repeat a trash that a
`library:write` call queued. A cancel of such a run is refused as well, so the same token cannot
end Install Update, Empty Trash, a watch history restore, or Change Media Location partway, and a
person stops one on the Tasks page.

### The script task master switch

No web login turns on script tasks. `script_tasks_enabled` in config.json decides it, off by
default, and [SCRIPT_TASKS.md](SCRIPT_TASKS.md#the-master-switch) says what off does. A person with
access to the server edits the file and restarts the app. A signed-in user who could change the key
or write to the tasks folder could run code as the app's account, so each route is closed.

| Route | What closes it |
|---|---|
| A settings save | `POST /settings/save` refuses every `store=file` key, and no `SettingsPage` lists the key |
| A settings bundle or a backup's config | `ConfigBundleSection::PORTABLE_GLOBAL_KEYS` and `MachineBundleSection::machineGlobalKeys()` are allowlists without the key, and `MachineBundleSection::NEVER_TRAVELS` names it |
| Any other config.json write | `ConfigJsonStore::mutate()` keeps each `SettingsRegistry::HAND_EDITED_KEYS` value as the file has it |
| A backup restored where config.json is missing | `BackupService` drops those keys from the snapshot before it becomes the file |
| A library path, or Change Media Location | `AppFileBoundary::folderRefusal()` refuses a path that holds the data or program folder or sits in their app files |
| A work folder | `TaskTargetRefusalList` refuses the data root, a folder inside it, and a folder that holds it |
| Import Files reading the folder | `ImportPlanBuilder` asks `AppFileBoundary::folderRefusal()` about each source, and [Import Files reads no private folder](#import-files-reads-no-private-folder) about each source and file |
| A file task writing the file or the folder | `LibraryWriteAccess` asks `AppFileBoundary::writeRefusal()` first, and every layer asks `LibraryWriteAccess` |
| A write into a folder that runs programs at sign-in | [Folders that run programs at sign-in](#folders-that-run-programs-at-sign-in) |
| A settings directory | The page save asks `AppFileBoundary::diskRefusal()` before it stores the value |
| A program named as a media tool | [A tool path names a program an administrator chose](#a-tool-path-names-a-program-an-administrator-chose) |
| Another update feed | [The update feed is signed](#the-update-feed-is-signed), and `updates.feed_url` is a hand-edited key, so a web login cannot point the updater at another build or turn a check back on that `off` stopped |

While the switch is off, Upload Files refuses a program, a file the system runs when someone opens
it. `ProgramFiles` holds the one list of extensions and matches the last one, ignoring case. The
upload dialog's launch asks it, and so does the task's run, because the switch can go off between
them. The refusal covers uploads only, so a file renamed, copied, or imported is not refused for its
extension, and a list is never complete. The folder refusals above stay the boundary.

`writeRefusal()` reads the path as a string, because a table asks once per row.
`LibraryWriteAccess` keeps the folders it compares against in `VersionedCache`, under a key
naming the data root, the program folder, and `tools.trusted_folders`, so a row costs string
comparisons alone. The environment that names the system folders and PATH is read when that
entry is built, since nothing in the app changes it while a process runs. `diskRefusal()` also
asks the disk, and `FileTransfer` and every settings directory use it. `folderRefusal()` also asks
whether the folder holds a protected one, for a library, a work folder, and an import.

| Check | What it catches |
|---|---|
| The spelling | Case, `.`, and `..`, `\\.\C:\`, `\\?\C:\`, an administrative share on `localhost`, a loopback address, or the computer's name, an NTFS stream such as `::$DATA`, and the trailing dots and spaces Windows drops |
| The resolved path | A symlink, a junction, and an 8.3 short name |
| The identity, device and inode of each folder on the way | Any other name for the folder, such as a share of it, a share on the machine's own address, a `subst` drive, or a bind mount |

The Windows service runs as SYSTEM or NetworkService, and either can write the app's files, so all of
these reach them there, and a write landed through each on Windows 11 under SYSTEM. The walk stops at the data root and the system temp folder, by spelling
as well as identity, because the service keeps its temp files under `C:\Windows` and a data root that
boot has not created has no identity. A folder inside either is still refused when it is listed.

### Folders that run programs at sign-in

No write the app makes lands in a folder the operating system runs or trusts when someone signs
in. A library may sit in one of them and stays readable, so its files are scanned and played, and
every upload, rename, Copy, Move, extraction, work folder output, and task output there is refused.
`App\Core\Files\SignInFolders` holds the list, and `AppFileBoundary` asks it for every write.

| Folder or file | What the system does with it |
|---|---|
| The all-users and per-user Startup folders, `...\Microsoft\Windows\Start Menu\Programs\Startup` | Windows runs each program in them at the next sign-in |
| `Documents\WindowsPowerShell` and `Documents\PowerShell` | PowerShell runs a profile from them when it starts |
| `C:\ProgramData\ssh` and any `.ssh` folder | The SSH server reads the keys it trusts from them |
| `~/Library/LaunchAgents` | macOS starts each agent in it at the next login |
| A shell profile such as `.zshrc`, `.bashrc`, or `.profile` | The shell runs it when it starts |
| `~/.config/autostart` and `~/.config/systemd/user` | A Linux desktop starts each entry at the next sign-in, and the user's service manager starts each unit |

- A folder run matches wherever it appears in a path, so every account's profile is covered,
  through a share or a drive letter alike. The Windows service reaches every profile on the
  machine, which is why the list is not limited to the app's own account.
- `C:\ProgramData\ssh` has no run of its own, so the `ProgramData` variable names it, and the
  account's own folders come from `APPDATA`, `USERPROFILE`, and `HOME`. `diskRefusal()` also
  compares each of those by device and inode, so a link or another name for them is refused.
- `WriteBoundary` reads the spelling for a table, `FileTransfer` asks the disk at the moment of
  every write, and a Copy or Move launch asks both about its destination before a job exists.
  An upload's plan asks both too, so a link in a library that leads to one of these folders is
  refused with the reason before a byte is staged.
- The list is a backstop, never complete. The Windows service account and the Linux service's
  systemd sandbox are what bound the rest.

### Import Files reads no private folder

Import Files copies or moves what the server's account can read into a library, where anyone
who can open the library reads it. On the Windows service that account reads every profile on
the machine. So no import reads a folder that holds someone's keys, passwords, or browser data,
whether it is dropped itself, holds the dropped file, or sits inside a dropped folder.
`App\Core\Files\PrivateFolders` holds the list, and `AppFileBoundary::importReadRefusal()`
asks it with the data root.

| Folder | Why |
|---|---|
| The data root and everything in it | It holds config.json, the databases, and the app's own files |
| Any `.ssh` or `.gnupg` folder, and `ProgramData\ssh` | Private keys and the keys a server trusts |
| `/etc` | The system's accounts and service settings |
| The browser profile folders under `AppData`, `~/Library`, and `~/snap` | Saved passwords, cookies, and history |
| A hidden folder or file in a home folder, such as `~/.config` or `~/.netrc` | Where Linux and macOS keep the rest of an account's settings and secrets |

The home folder itself stays a source, because Downloads lives there, and so does a hidden folder
deeper in a tree, such as a library's `.thumbnails`. A dropped home folder is refused for the first
private file the walk finds, with its path. The source is read through its real path, and the walk
follows no link, so a link into one of them is refused as well.

### A tool path names a program an administrator chose

`tools.*_path` stays editable on Settings, Media Tools, and authentication can be off for local
addresses, so the setting is no evidence of anyone's choice. `ToolPathTrust` decides, before any
spawn, because asking a program for its version already starts it. Any one row proves a choice, and
everything else is refused.

| Proof | Which file |
|---|---|
| Its folder is listed under `tools.trusted_folders` in config.json | Any file, by both the typed and the resolved path |
| It sits directly in a folder on PATH | A file with the tool's name |
| The account cannot change it, a folder above it, or a link on the way | A file with the tool's name, under an account that does not write everywhere |
| It sits in a folder of installed programs, which `AppFileBoundary` refuses to write | A file with the tool's name, on Windows and under root, where write permission proves nothing |

- Whether the account can change a folder or the file is asked of `is_writable()`, and a no is
  asked again by a write: a probe file in a folder, and an open for writing that writes nothing on
  the file. A network folder can answer `is_writable()` from permissions its server does not
  apply, as a Windows SMB share does, and either yes refuses. A folder that lets the probe create
  its file takes new files, so it counts as one the account can change, whatever step of the
  probe fails after.
- The tool's name allows a version and a program extension, such as `ffmpeg-7.1` and `ffmpeg.exe`.
  `/usr/bin/python3` passes the location tests, and FFmpeg's arguments would name a file for it to run.
- A folder below one on PATH proves nothing, because `C:\Windows` is on PATH and the service writes
  `C:\Windows\Temp`.
- `tools.trusted_folders` is a hand-edited key, and a library or work folder that holds a listed
  folder is refused.
- The rule holds at the page save, in the field's status line and in `ToolLocator`, so a value already
  in config.json starts nothing. `ToolPathResolver::path()` then returns the bare tool name rather than
  the setting, because several spawners have no check of their own.
- A blank setting still finds the app's own copy and then a copy on PATH. The `tools` folder is
  written only by the installer, against a pinned SHA-256.

The rule lists proofs rather than places because of what a web request can write.
`ToolPathWebWritableLocationsTest` plants a program in each of these and proves it never starts.

| Location | How a request writes there |
|---|---|
| A library or work folder | Upload Files keeps any name and extension, and Import Files, file tasks, and subtitle saves write there |
| The trash, temp, transcode, and backup directories | A settings page names them |
| The data root's logs, temp, transcode, backups, runtime, cache, support, and exports folders | The app's own output and staged uploads |
| The system temp folder | Staged uploads and working files |

A library path can name almost any folder and can be removed later with the file left behind, so no
list of places to avoid stays true. `tools.*` is the only setting that names a program. A notification
script comes from the hand-filled scripts folder, and no task option passes raw arguments.

### The folder picker browses a set the server owns

`/partials/folder-picker` and its `children` endpoint enumerate directory names. Both take a
named `scope` and neither takes a root, because a sandbox whose boundary the caller names is
not one.

| Scope | What it browses |
| --- | --- |
| `libraries` | The configured library paths. Run Task's picker also lists the libraries above them, and each library names only those of its paths that are among these roots, so the level reaches no other folder. |
| `server` | The allowlist `App\Web\Services\ServerFilesystemRoots` builds from the data root, the configured library paths, the parent of each of those, and the directory each of the four settings directory fields already names. |
| `outside-libraries` | The `server` allowlist without the library paths, for a task's destination folder. |
| `library-path` | The whole filesystem: `/`, or every drive letter the server can open on Windows, with the `server` allowlist beside them so a library on a share stays in reach. |

A parent that resolves to a filesystem root is refused, because the app infers that parent
rather than reading it from configuration. A folder that is gone, such as a title folder a run
moved since the picker listed it, lists the nearest folder above it that is still there, and the
climb stops at the first parent spelled outside the roots, so it never asks the disk about a
path the roots do not hold.

A folder spelled inside a configured library path whose share `UnreachableRootGuard` holds as
silent answers `FolderPickerController::STORAGE_SILENT`, which says the drive or share did not
answer, in place of the refusal for a path outside the roots. The guard drops a silent root
from the roots before the picker reads them, so without this check such a folder read as
outside them. The check reads only the configured paths and the guard's mark, asks the disk
nothing, and applies to every scope but `outside-libraries`, which holds no library path.

`library-path` is the one scope that holds the whole disk, and it serves the *Path* field of
Add Library Path alone. A new library is new media, which lies outside every directory the
install names, so a bounded set cannot reach the folder that field asks for. The field sits
behind the same Settings access as the field's own path check, which already says whether
any typed path exists. The scope still names no root, so a request cannot move it.

`PathGuard::isAllowed()` skips a root that reads as `/`, in any spelling such as `/media/..` or a
space before the slash, so a library path of `/` admits nothing. `ServerFilesystemRoots::spellsLibraryPathFolder()` is the one
place that reads `/` as a root, and the controller asks it for the `library-path` scope alone. So
that scope opens every folder on Linux and macOS, and no other scope gains one.

No scope can hand `isWithin()` an empty root.
`ServerFilesystemRoots::roots()` resolves every candidate through `realpath()`, and
`libraryRoots()` runs `preserveFilesystemRoot()`, so both refuse the empty string before it
becomes a root. An empty root would match every path through the one containment check both
scopes rely on. `FolderPickerControllerTest` and `ServerFilesystemRootsTest` hold the
boundary, the latter over fixture directories rather than the host's own drives. `PosixDiskGuard`
gives both sides a disk that starts at `/` on every host the suite runs on.

### Internal scopes, the tokens the app mints for itself

`POST /ui/system/memory/idle-release` is called by the app's own scheduler process, which
can reach the web workers only over HTTP. `IdleMemoryReleaser` is the caller. It
authenticates like any other machine caller, with a token `SystemApiTokenProvider`
provisions on first use.

That token holds `system:memory` and nothing else, and the scope lives in
`ApiTokenService::INTERNAL_SCOPES` rather than `SCOPES`. The separation runs both ways and
is enforced at mint time. `mint()` is the user-facing path, and `ApiTokenController` hands it
the full user set when a request names no scopes, so `normalizeScopes()` drops every
internal scope. `mintInternal()` drops every user scope. Without that split every token
minted from Settings → Security would carry the power to drop the web tier's caches.

Internal tokens do not appear in the Settings → Security list or the JSON token endpoint,
which `ApiToken::isInternal()` decides. Listing one would offer a revoke button whose only
effect is to disable the release until the app mints another, a control that looks like a
security decision and is not one. The endpoint requires that exact scope rather than any
scope.

## The headers every response carries

`App\Web\Security\ResponseHeaderPolicy` is the authority, and `WebKernel::handle()` sends
every response through it. That includes the login page, the 401 and 403 shapes, the 404,
both 500s, and the one raised before the container exists, so the set is a structural fact
rather than a habit each `return` has to keep.

| Header | Value | Why |
| --- | --- | --- |
| `X-Content-Type-Options` | `nosniff` | A browser second-guessing a declared Content-Type is how a JSON endpoint that echoes a filename becomes a script tag. |
| `X-Frame-Options` | `DENY` | Nothing here is meant to be framed, and a sign-in form is what clickjacking aims at. |
| `Referrer-Policy` | `same-origin` | An internal navigation keeps its `Referer`, which several HTMX partials are easier to trace with, and nothing carrying a media path leaves for another host. |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=(), payment=()` | The app asks for none of them. |
| `Cross-Origin-Opener-Policy` | `same-origin` | A page opened from this one cannot reach back through `window.opener`. |
| `Cross-Origin-Resource-Policy` | `same-origin` | Another origin cannot embed a response of this one as an image, a script, or a media element, which keeps a cover image or a subtitle document from being read cross-site by a page that cannot make a readable fetch. The brand icons under `/assets/img/brand/` are the one exception, below. |
| `Strict-Transport-Security` | `max-age=31536000`, over TLS only | A browser that honors it takes the whole host off http for a year, and the user cannot undo that. The app is served over plain HTTP by default, so `ForwardedProto` decides, reading `X-Forwarded-Proto` only from a peer inside `security_trusted_proxies`. |
| `Cache-Control` | `no-store` on HTML and JSON | A rendered page and a JSON answer are scoped to the session that asked, and a shared browser that can press Back into a signed-out session has not signed out. |

No answer carries `X-Powered-By`. PHP adds it with its exact version before the app runs
whenever `expose_php` is on, which is PHP's default, and an anonymous caller does not get to
learn the build. Three places keep it off, because each covers a server the others cannot reach:

| Layer | What it covers |
| --- | --- |
| `php_ini expose_php 0` in `Caddyfile.template` | Every packaged install, since each serves through the rendered Caddyfile. PHP never adds the header there, so this layer alone covers a PHP fatal error, which PHP answers without the app. |
| `Response::send()` withdraws it before writing its own headers | Any other server in front of `web/index.php`, whatever its ini. Every answer the app writes leaves through `send()`, the one raised before the container exists included. |
| `web/router.php` withdraws it first | The answers `php -S` gives without reaching `index.php`. A static file it serves never carries the header. |

`ResponseThroughServerTest` and `DevRouterThroughServerTest` serve real answers with
`expose_php=1` beside a control that proves the server adds the header. The `Server` header
reads `FrankenPHP Caddy` and names no version.

`web/router.php` answers 404 under any server but `php -S`. A packaged server runs any PHP
file under `web/` that a request names, so `/router.php/<path>` would otherwise boot a second
app outside the worker for each anonymous request, at about half a second each.
`DevRouterThroughServerTest` runs the router under the CLI and proves it reaches no other file.

A media stream is absent from the `no-store` rule. `no-store` on a range request makes the
browser re-fetch on every seek, which is the difference between a video that scrubs and one
that stalls, and the bytes are behind `AuthGuard` either way.

A header the response already carries is left alone. The artwork and cover reads set a long
`Cache-Control` on purpose, and a blanket overwrite would put every cover image back on the
wire on every page load. For the same reason `Response::send()` withdraws the `Expires` date in
the past and the `Pragma: no-cache` that PHP's session adds to every answer, but only from an
answer that names its own `Cache-Control`, because Chromium asks the server again for an answer
with `Pragma: no-cache` whatever its max-age says. An answer that names none keeps both.

The `Caddyfile` sends the same six and is the copy, not the authority. It stays because it
also covers the static assets and the Mercure endpoint, which never reach the PHP process,
and because a deployment that puts something else in front still gets the headers from the
app. `ResponseHeaderPolicyTest` compares the two spellings and fails the build on a drift.

Each header is a block of its own in the Caddyfile, written `?Name "value"` with `defer`.
`?` sends the header only when the response does not carry it, and `defer` moves that test
after PHP has written its own, which is `ResponseHeaderPolicy::addMissing()` at the proxy.
Sent plainly the header arrives twice on a PHP response, and a repeated
`Cross-Origin-Resource-Policy` reads as `same-origin, same-origin`, which the Fetch
specification does not accept, so the duplicate turns off the protection. One block per
header keeps the test per header, because Caddy compiles the `?` lines of one block into a
single response matcher.

The brand icons under `/assets/img/brand/` answer `Cross-Origin-Resource-Policy:
cross-origin`, and nothing else does. A dashboard such as Homepage or Dashy shows the app's
icon from a page of its own origin, which `same-origin` refuses. The icons are the same public
files on every install and carry nothing about it. The Caddyfile sets the header with a path
matcher before the file is written, so the deferred default finds it and leaves it.
`testOnlyTheBrandIconsLoosenTheResourcePolicy` holds the exception to that one path.

## Browser access to the API

A page on another origin reads a `/api/v1/` answer only when `security_api_allowed_origins`
lists that origin. The list is empty by default, and the Allowed Origins field of the Network
and Certificates section edits it. `App\Web\Security\ApiCors` is the one place that answers.

- An entry is an origin and nothing more: `http` or `https`, a host, and an optional port.
  `ApiCors::normalize()` lowercases it and drops a default port. A path, a wildcard, or another
  scheme is refused at save, because a browser compares the whole origin and a wildcard would
  hand every site the same reach as the listed one.
- A listed origin's answers carry `Access-Control-Allow-Origin` with that origin and never
  `Access-Control-Allow-Credentials`, so the browser sends no cookie with the call. The page
  sends an API token, and the token's scopes decide what it reaches, as they do for a script.
  The session's every-scope reach never crosses an origin.
- A preflight, `OPTIONS` with `Access-Control-Request-Method`, is answered `204` before the
  session and `AuthGuard`, because a browser sends it with no credential. It starts no
  session. It grants the methods and headers to a listed origin alone. The network gate
  still runs first, so a client outside the networks the app serves is refused as it is for
  any route.
- `ApiCors::EXPOSED_HEADERS` lists the headers a page on another origin may read, such as
  `X-Request-Id`, `Location`, and `Retry-After`. A header the API adds later joins it, or the
  browser hides it.
- Every `/api/v1/` answer carries `Vary: Origin` while the list holds an origin, so a cache
  in front never hands one origin's answer to another.
- `/hooks/`, `/api/health`, and the UI's routes never answer an origin. The hooks are called
  by servers, which need no CORS, and the UI is same-origin.

`Cross-Origin-Resource-Policy: same-origin` stays on every answer but the brand icons. A browser applies it to a
`no-cors` read such as an `<img>`, and a CORS read is governed by the headers above, so the
two do not meet. The app's own pages keep `connect-src 'self'`, which governs what they call
and not who calls the app.

With sign-in off, a browser on the local network reaches `/api/v1/` with no token, as it
reaches every page. A listed origin's page can then read the API's answers from such a
browser. Listing an origin trusts that site's pages with what the app answers there.

## The Content Security Policy, enforced

`ResponseHeaderPolicy::CSP` is the policy, and `WebKernel::handle()` sends it under
`Content-Security-Policy` on every HTML response. A violation is a refusal. Every other
response carries a policy of its own, described under "Nothing but a page runs on this
origin" below.

| Directive | Value | Why |
| --- | --- | --- |
| `default-src` | `'self'` | Anything not named below comes from this origin. |
| `script-src` | `'self'`, the request's nonce, `'wasm-unsafe-eval'` | No third-party origin and no inline script without the nonce. |
| `style-src-elem` | `'self'`, the request's nonce | A `<style>` element or a stylesheet is the app's own. |
| `style-src-attr` | `'unsafe-inline'` | Inline `style=""` attributes and CSSOM writes are layout rather than a script vector. |
| `img-src` | `'self' data: blob:` | Covers, icons, and generated previews. |
| `media-src` | `'self' data: blob:` | The player, and the `data:` subtitle tracks below. |
| `worker-src` | `'self' blob:` | The subtitle renderers' workers. |
| `connect-src` | `'self'`, and the desktop shell's own address for a page served to the shell | Every fetch is this origin's, and the desktop window's page may also call the window. |
| `font-src` | `'self'` | Every face is this origin's. |
| `object-src` | `'none'` | No plugin content. |
| `base-uri`, `form-action` | `'self'` | An injected tag cannot rebase the page's links or post a form elsewhere. |
| `frame-ancestors` | `'none'` | The CSP spelling of `X-Frame-Options: DENY`. |

A nonce is per request and per document, which decides where an inline script may live.
`WebKernel::handle()` mints one with `ResponseHeaderPolicy::mintNonce()` and threads it down
as an argument, to the view renderer as the `$cspNonce` template global and to the header.
It is never held on a long-lived object. Under FrankenPHP worker mode that would hand one
visitor's nonce to everybody after them, and a nonce read off a page somebody else was served
is no protection.

A partial HTMX fetches later is a separate request with a nonce of its own, which the page's
policy has never heard of, so a script inside one is refused however correct it looks. A
partial therefore carries no executable script at all. What such a script would do lives in
the module that owns the partial, started by a `data-on-mount` action. A
`type="application/json"` block is unaffected, because the browser never runs one.
`ViewsCarryTheCspNonceTest` walks every view and fails the build on an inline `<script>` or
`<style>` without the nonce, and on a script in a partial.

`style-src-attr` stays `'unsafe-inline'` while `style-src-elem` does not. Inline `style=""`
attributes and `.style.x = …` writes from JavaScript are not a script vector, and CSP never
blocks the second kind in the first place, so closing the attribute half would break the app
and buy nothing.

htmx's indicator styles are turned off through the `htmx-config` meta in `layout.php` and
owned in `base.css` instead. htmx otherwise appends a `<style>` element to the head at load,
which the policy counts under `style-src-elem`. Turning the injection off leaves one fewer
runtime `<style>` and a security property that does not rest on a vendor config key.

`connect-src` names the desktop shell's own address on a page served to the desktop window, and
on that page alone. The window is a Tauri webview, which sends each call its page makes to the
window as a fetch to the window's own address, `http://ipc.localhost` on Windows and
`ipc://localhost` on macOS and Linux. Under `connect-src 'self'` each such fetch is refused, and
Tauri then falls back to posting a message, so the window works while its console logs every
refusal. The window adds the word `TabularrDesktop` to its webview's user agent, and
`DesktopShellIpc::connectSource()` adds `http://ipc.localhost` to a page whose request carries that
word from a Windows window, or the scheme source `ipc:` from a macOS or Linux window, when
`LoopbackRelay::isOnThisComputer()` finds the request comes from this computer. Every other page
keeps `connect-src 'self'`:

- A browser on this computer sends no such word, and in a plain browser `http://ipc.localhost`
  is a web server on this computer like any other, so the strict policy keeps a page from
  calling it.
- A request that carries the word from another computer, or through a relay on this one that
  `LoopbackRelay` spots, is not the window's, because the window always reaches the Server on
  this computer's own loopback address and port. A relay that adds no forwarded header and passes
  the visitor's Host on unchanged, such as `netsh interface portproxy`, carries the word as it
  carries the visitor, as this computer, which "Known residual gaps" describes for every such relay.
- A browser that sends the word on purpose widens only its own page's policy, which it could
  change anyway. Browsers resolve every `.localhost` name to the loopback address, so in a browser
  `http://ipc.localhost` is port 80 on the browser's own computer. Tabularr's scripts reach it only
  through the window's own bridge, which a browser has none of, and `script-src` refuses an
  injected script, so the wider policy gives up only the limit on where an injected script could
  send what it read, and only toward that one local address.
- Every page carries `Cache-Control: no-store`, so neither a browser's cache nor a shared cache
  keeps a page served to the window and hands it to another client, which is why a page needs no
  `Vary: User-Agent`. A 304 carries no policy of its own, so a picture a cache kept keeps the
  policy it was served with.

`KernelDesktopShellPolicyTest` runs each case through the real kernel.

`media-src` takes `data:` for the subtitle tracks. The directive governs `track` as well as
`video` and `audio`, and Shaka Player gives every text stream a disabled `track` whose src is
`data:,WEBVTT`, which is how it obtains a `TextTrack` object to push cues into. Without the
grant a video reports one violation per subtitle track. A `data:` media source issues no
request and runs no script.

### Nothing but a page runs on this origin

Every response that is not a page carries a policy that keeps it from running as a document.
A library file, a cover, or a download holds bytes the app did not write, and a browser that
opens XML or SVG on its own runs the script inside it with the session of whoever opened it.
`ResponseHeaderPolicy` adds the policy to every response the kernel returns but a 304, and a
file the web server streams for the app keeps the headers PHP wrote. A 304 carries no policy and
no cache rule of its own, because a cache writes a 304's headers over the copy it kept, which then
keeps the policy it was served with.

| Response | Policy | What it allows |
| --- | --- | --- |
| Audio and video | `ResponseHeaderPolicy::MEDIA_CSP`, `default-src 'none'; media-src 'self'` | The file plays when opened on its own. A media document parses no markup. |
| Everything else that is not a page | `ResponseHeaderPolicy::CONTENT_CSP`, `default-src 'none'; sandbox` | Text, XML, images, and SVG display in an opaque origin with scripts off. |

A policy is not consulted when an `<img>`, a `<video>`, or a fetch reads the response, so the
player, the viewers, and the covers on a page work as before. Media takes its own policy
because `sandbox` or `media-src 'none'` stops a browser playing a file opened on its own.

### Nothing that runs code comes from anywhere but this server

`script-src` names no third-party origin, which is the assertion the nonce is worth having
for. An origin in `script-src` is not a grant to one library. `cdn.jsdelivr.net` serves every
npm package and every file in every GitHub repository, so anyone who can inject a single tag
writes `<script src="https://cdn.jsdelivr.net/npm/…">` and the nonce decides nothing.

Every asset a page runs or renders is vendored under `web/assets/`:

| Asset | Where it lives |
| --- | --- |
| Shaka Player, with the corrections `tools/shaka.json` lists, and the Roboto face its stylesheet names | `web/assets/shaka/` |
| libbitsub, module, and wasm together | `web/assets/js/libbitsub/` |
| JASSUB, its workers, and its wasm | `web/assets/js/jassub*`, built by `tools/build-jassub.mjs` from the packages `tools/jassub.json` pins |
| The 258 country flags of twemoji 14.0.3 | `web/assets/flags/` |
| IBM Plex Sans and IBM Plex Mono | `web/assets/fonts/ibm-plex/`, whose README names the release |
| Liberation Sans Bold, Noto Sans, and DejaVu Sans for ASS previews | `web/assets/fonts/subtitles/`, whose README names each release |

The jassub worker makes no remote font query. A font the machine does not have falls back to
the bundled Liberation Sans. `font-src 'self'` is the only source a page may load a face
from.

A third-party asset would be an outage on an install with no outbound network, and would tell
a third party what is being browsed. `PlayerVendoringTest` and `FlagIconVendoringTest` hold
the copies to what they are, and
`ResponseHeaderPolicyTest::testADirectiveThatRunsCodeNamesNoThirdPartyOrigin` fails the build
on an origin appearing in `script-src`, `style-src-elem`, `worker-src`, or `default-src`.

`'wasm-unsafe-eval'` is in `script-src`, and `'unsafe-eval'` is not. Compiling a WebAssembly
module is governed by `script-src`, so a policy with neither keyword refuses every
`WebAssembly.compile()` on the page and in its workers, and both subtitle renderers are wasm:
JASSUB draws ASS and SSA, and libbitsub draws PGS and VobSub. Without the keyword an
eight-byte module throws `CompileError` and reports `blockedURI: wasm-eval`. The keyword
admits wasm and no JavaScript string, so `eval()` and `new Function()` stay refused.

### A preset from somebody else

A column, filter, or style preset travels as a file, so its text is not the user's own. The save, the
import, and the drawing each check it. A style's color, icon, and shape reach a page only when
`StoredColor`, `StyleIcon`, and `StyleDisplay` know them, and a style attribute is escaped as well. A
filter with a rule the app cannot apply is refused, because the filter without it matches more files.
[PRESET_TEMPLATES.md](PRESET_TEMPLATES.md#preset-checks) "Preset checks" has the rules and the limits.

### Presets from the website

Online Presets brings strangers' presets in through one host, `OnlinePresetClient::HOST`, which no setting changes. It is on
until somebody turns it off. A pasted link and Send to My Tabularr ask for the one preset or collection they name with it off, because
the person asked, and keep nothing of it. An address that Send to My Tabularr opens asks the person first while it is off.

- The server asks, with `secure_transport`, so https and the certificate hold whatever Certificate Validation says. A redirect
  is an error and is never followed.
- An answer has a size and a time, must say that it is JSON, and is decoded to a depth, once its lists and objects are counted, because
  a small one takes hundreds of times its text in memory. A list above a version this app knows is refused whole.
- An answer may come packed with gzip, which `GzipText` unpacks rather than cURL, a few kilobytes at a time, so the size limit is on
  the unpacked answer and the unpacking stops as soon as it passes it. An answer packed another way, cut short, or packed twice
  under one `Content-Encoding` is refused.
- The list is read in parts of up to 8 MiB, at most 20 and 64 MiB in all, in rounds that ask only for as many parts as fit in what
  is left, so a list of any length keeps a worker of 256 MB inside its memory. After a read of the list fails, nothing asks for it
  again for a minute, `OnlinePresetListStore::pause()`, so opening Online again and again cannot use up the website's 120 requests
  a minute from this server's address.
- One request at a time asks, `OnlinePresetTurn`. Another waits a second for it and then says so, and none holds the session's lock, so a
  website that does not answer keeps one worker.
- An address holds an ID of eight hex digits and nothing else a caller or the website chose.
- An entry's texts are cut, scrubbed, and cleaned by `VisibleText`, stacked marks too, when they are read, and again when a kept list is.
- A preset passes the checks of the section above before a builder gets any of it, and again when it is saved. A card of the
  preset browser is drawn from the checked config alone, and the cards built from a kept list are kept beside it and go with it.
- A kept list is read again after a day. Only while the website cannot be asked, for a reason trying again can help, is a list up
  to 30 days old shown, and the browser says how old it is.
- Your Library runs a stranger's filter over this server's library only when the person asks in its details. Its rules pass
  `FilterRuleCheck::forImport()` first, and a style preset's come of its checked styles. Nothing of the answer leaves the server.
- A tag set passes `TagSetFileReader` before the Title Tags page gets any of it, and again when it is added. The reader refuses a set
  that carries a connection, a link, a send, a safety policy, a rule that is on, or a library or one of its folders, and an import sends
  nothing to an app. [TITLE_TAG_SYNC.md "Tag sets"](TITLE_TAG_SYNC.md#tag-sets) has the checks.
- The endpoints are posted, so another website's page cannot make the app ask.
- `GET /presets/import/{id}` and `/presets/import/collection/{id}`, which Send to My Tabularr opens, sit behind sign-in, check the ID, and
  answer a redirect to the media table with the ID after a `#`. They ask nothing and save nothing. The page asks for the preset and opens
  its review, and nothing is saved before the person's own Save, so a page that opens such an address can only show a review.
  While Online Presets is off, the page asks the person before it asks the website, so such an address by itself sends no request there.
- A pasted link gives its ID of eight hex digits and nothing else. `OnlinePresetLink` takes only `https://` on the one host, with no user or port.
- *Share…* asks nothing. The person's browser opens the website's form with the preset after a `#`, which no request carries.

A preset's author is shown as the website's word only when this server heard it there. A preview hands the browser its source with
`PresetSourceSeal`, an HMAC of it and of the config's fingerprint under a key of the runtime folder, and a save with a seal that does not hold stores what a file says.
A seal says what the website had, so a save of another config is stored as changed. The seal covers the description, category, and
search words too. A save of a saved preset keeps its stored source, except an Update whose new source this server sealed for the same ID. No backup and no support export holds the key, and a new key voids the seals
of open previews alone. A file, a pasted text,
a form field, and a settings file name an author all the same, and the builder's line says that the file says so, with the file's words in quotation marks. No key of them
sets the stored mark, and the texts are cut, cleaned, and set as text.

### The icon catalogs, served from this origin

The policy names no origin at all. The two icon catalogs are reached through a proxy on this
origin.

| Catalog | What draws it |
| --- | --- |
| `cdn.jsdelivr.net/gh/selfhst/icons/png/` | The file-type icon chosen for an extension, as an `<img>` or a CSS mask |
| `api.iconify.design` | The icon picker's preview and its search |

Neither is a set this repository could ship. Both names come from the user, from a picker
searching catalogs of thousands and from an Advanced field that takes any name, so a
vendored subset would be a guess that breaks the moment somebody picks outside it.
`App\Web\Controllers\IconProxyController` fetches a chosen icon once, keeps it under the data
root, and serves it from `'self'`, which is also the only shape that works on an install with
no outbound network.

A proxy with a session in front of it is a fetcher unless the address is fixed, so the
address is. `App\Web\Services\IconProxyUrls` owns both halves. The collection is one of the
six in `IconProxyUrls::COLLECTIONS`, and the name is the lowercase slug both catalogs use,
which admits no `/`, no `:`, no `?` and no `#`. The upstream address is therefore a template
with two constrained slots rather than a value a request steers, and a name that is not one
is refused before anything is fetched.

Six more rules sit on the fetch:

- The transport is pinned to https and a redirect is not followed, because a redirect is a
  catalog naming an address this app did not.
- The body is capped at `SettingsRegistry::ICON_PROXY_MAX_BYTES`, 256 KiB. A catalog that
  sends more has its transfer abandoned partway, and the icon is recorded as a miss. The cap
  is enforced from inside cURL's progress callback rather than by `Content-Length`, because a
  host that sends a false length or none at all is the host the cap is for.
- An answer whose type is not the one that catalog serves is recorded as a miss rather than
  passed on. An icon lands in an `<img>` or a CSS mask on this origin, and an HTML error page
  should not arrive at either.
- Every icon is served under `default-src 'none'; sandbox`. An SVG is a document format, and
  a browser that navigates to one runs the script inside it in the origin that served it, so
  third-party bytes served from `'self'` would otherwise be a cross-site scripting hole
  reachable by opening the icon's own address. A policy on an image is not consulted when
  that image loads into an `<img>` or a CSS mask, so it costs nothing where an icon is used.
- Misses are cached as well as hits. A misspelled name renders on every row of every page, so
  the answer worth remembering is the one that costs a round trip.
- A catalog that answers nothing at all is left alone for
  `SettingsRegistry::ICON_PROXY_HOST_DOWN_TTL_SECONDS`. The marker is per host, so a page
  showing dozens of icons on an install with no outbound network pays one connect timeout
  rather than one per icon. Nothing is recorded about those icons, so they arrive on their
  own once the network does. A catalog that answers a 404 is reachable and is not this.

`IconProxyUrlsTest` holds the constraint, `IconProxyControllerTest` holds the fetch rules,
and `ResponseHeaderPolicyTest::testThePolicyNamesNoExternalOrigin` fails the build on an
origin appearing anywhere in the policy.

### Checking the policy in a browser

A violation is a `securitypolicyviolation` event on the document, and it reaches neither the
console relay of the browser pane nor its script tool. `javascript_tool` evaluates through
the debugger, which is exempt from the page's policy, so `new Function('return 1')()`
answers on a page whose header grants no `'unsafe-eval'`. The probe that sees a refusal
installs a listener, presses the real control, and returns the hits:

```javascript
const hits = [];
const h = e => hits.push({directive: e.violatedDirective, blocked: e.blockedURI, sample: (e.sample || '').slice(0, 80)});
document.addEventListener('securitypolicyviolation', h);
document.querySelector('<selector of the control>').click();
await new Promise(r => setTimeout(r, 300));
document.removeEventListener('securitypolicyviolation', h);
hits
```

A violation raised while the page loads comes before any listener the probe can install. It
needs a listener in the document itself, a `<script nonce>` at the top of `layout.php`'s
`<head>` behind `development_mode`, which comes out before the change lands.

## HTML the browser builds carries an escaping rule

Almost all of the app's HTML is rendered by PHP and escaped there. `ViewEchoScanner` walks
every `echo` under `src/Web/Views` and requires it to be escaped, a literal, a numeric cast, or
`json_encode` with all four `JSON_HEX_*` flags.

The exceptions are the modules that build markup themselves, and all of them do it the same
way: a template literal assigned to `innerHTML` or `outerHTML`, or handed to
`insertAdjacentHTML`. Every `${…}` in one of those is parsed as markup, so a value from a
response or from the DOM that reaches one unescaped is stored XSS with one step and no
warning.

A value there is escaped with `escapeHtml()`, or it is named for what it is: a function or a
variable whose name ends in `Html` asserts that it is built markup. A value whose type cannot
carry markup, such as a row index, needs neither.

`tabularr/no-unescaped-html-interpolation` in `tools/eslint-rules/` refuses anything else,
and `npx eslint .` runs it with no suppressions anywhere in the tree.
[CODING_STANDARDS.md](CODING_STANDARDS.md) has the convention and the rule's one blind
spot: it reads a single template literal and therefore trusts a `*Html` helper on its name.

The stronger answer, where it is available, is not to build markup at all. The style
builder's color trigger creates a span and sets `.style.color`, which puts a user-chosen
color where nothing parses it as markup.

## A control names an action, and the module runs it

An `on*=` attribute is the reason `'unsafe-inline'` cannot be granted at all. The grant that
would let the app's own handlers run is the same grant that runs an injected `<script>`,
which is the attack the policy exists to stop. `ViewInlineHandlerScanner` holds the count of
inline handlers in the views at zero.

A control carries `data-action="namespace.verb"` instead, and the ES module that owns the
partial registers a function under that name with `registerActions()`. One delegated listener
per event type sits on `document` in `web/assets/js/app/actions.js`, so a partial HTMX swaps
in is live the moment it lands and nothing rebinds. Six more attributes cover the other
events. `data-action-enter` and `data-action-leave` are delegated through `mouseover` and
`mouseout`, because the pointer events they stand for do not bubble. `data-action-error` is
taken in the capture phase, because a failed `<img>` load reaches an ancestor nowhere else.

An action reads what it needs from the element it was handed, through `data-*` attributes,
rather than from arguments baked into markup. One modal root says which builder it is, and
every control inside it says only what it does, so the three preset builder modals share 17
action names.

`hx-on` is refused for a second reason. htmx compiles one through `new Function`, which a
nonce policy refuses without `'unsafe-eval'`, and that grant runs any string the page can be
made to hold. `allowEval` is off in the `htmx-config` element in `layout.php`, beside
`selfRequestsOnly`, which keeps an injected `hx-get` from reaching another origin with
whatever the page holds. `data-hx-before-request` and `data-hx-after-request` are the
delegated replacements, and htmx's lifecycle events bubble, so one listener answers for every
element that asks.

| Guard | What it fails on |
| --- | --- |
| `ViewsCarryTheCspNonceTest` | An `on*=` or an `hx-on` in any view |
| `ViewActionsAreRegisteredTest` | A `data-action` no module registered, which renders, accepts a click, and does nothing |
| `ScriptsCarryNoRefusedJavaScriptTest` | An inline handler in markup a module builds, and `new Function(` or `eval(` in a module |
| `tabularr/no-inline-handler-in-markup`, `no-eval`, `no-implied-eval`, `no-new-func` | The same, in `npx eslint .` |

A browser reports an inline handler when it fires and not when it parses, so only these
guards find one before a user clicks it.

`data-action` without a dot is an older per-module marker read by a listener of its own.
path-nav's crumbs, the context menu rows, and the builders' row controls carry one. A
namespaced name belongs to the registry and a bare name to the module that wrote it.
`actions.js` ignores the second kind and the scanner skips it.

## CSRF is deny-by-default in the same place

`CsrfGuard` runs in `WebKernel::dispatchRequest()`, immediately after `AuthGuard` and before
the router, so a state-changing route is checked the moment it is registered. With hundreds of
route registrations across more than a hundred controllers, an opt-in check produces a miss and
the miss is invisible. A new route that nobody classified is protected.

The guard decides four things, in this order:

1. Whether the method changes anything. `GET`, `HEAD`, and `OPTIONS` need no token, because a
   browser issues them on its own, with one exception: a GET in
   `CsrfExemptRouteRegistry::TOKEN_GET_ROUTES` starts work, writes, calls out, or asks the
   disk about a folder the caller names, so it takes the token as a POST does. A request that
   carries its own API token needs none.
2. Whether the request came from another site, on every route, an exempt one included. A
   `Sec-Fetch-Site` of `cross-site` is refused, and so is an `Origin` that is not the
   request's own host or one of the app's names under [Host names](#host-names). Chromium
   sends no fetch metadata to a plain HTTP origin, the default install, and every browser
   sends `Origin` on a cross-origin request over either. `Origin: null`, the origin of a
   sandboxed page any site can make, is refused. An address in `Origin` counts only as
   loopback or this computer's own, because any web server has an address. When `Host` carries
   a port, the origin's port must be the same, read as 80 or 443 by scheme when the origin
   names none, because another service on the same server is another port. Tabularr Address's own
   scheme, host, and port always count. A trusted proxy that sends its own `Host`, such as
   Apache without `ProxyPreserveHost On`, makes the app's own page look foreign, and the
   refusal then says to pass `Host` through or to set Tabularr Address. `X-Forwarded-Host` is read
   nowhere. A request with no `Origin` is a script or a tool and falls through.
3. Whether the route is exempt. `CsrfExemptRouteRegistry::EXEMPT_ROUTES` names the routes
   served without a token.
4. Whether the token is right. `CsrfService` reads `X-CSRF-Token` first and falls back to a
   `_csrf` body field, which is the channel a native form post and `navigator.sendBeacon()`
   have. It compares with `hash_equals()`.

The token reaches the browser three ways, and every request the app makes uses one of them.
`layout.php` puts `hx-headers` on `<body>`, which every HTMX request inherits from the live
DOM ancestry, including markup HTMX itself swapped in, and `app/csrf-recovery` sets the header
again from the current token in `htmx:configRequest`. `csrf.js` attaches it to a `fetch`. A
native `<form method="post">` carries a hidden `_csrf` field. A playback address that starts
ffmpeg carries it as `_csrf` in its query, because a media element and shaka's segment requests
send no header of the app's. `app/player-mount` and `app/audio-conversion` add it to the
playlist and the probe, `app/preview-modals` to an embedded subtitle track, and `FileStreamController` writes it onto
every segment as it serves the playlist, which keeps no token on disk. `UrlRedactor` removes it
from every logged address. A served file, `/ui/files/{id}/serve`, starts no process and needs
none, so a library file still plays in any element.

Every view form that holds a password, a key, a token, or the `_csrf` field says
`method="post"`, even when HTMX sends it, because a browser that submits the form before the
page's script has taken it sends a form without a method as a GET, and the fields then stand in
the address, in the history, and in a proxy's log. `FormsWithSecretsPostTest` reads every view,
with the files it includes, and fails on such a form without the method.

The complete allowlist, `CsrfExemptRouteRegistry` with `PublicRouteRegistry`:

| Route | Why |
| --- | --- |
| `/api/v1/*` with a Bearer token, `/hooks/*`, and `/ui/system/memory/idle-release` | Authenticated per request with an API token, which a browser attaches to nothing on its own, so a forged call arrives unauthenticated. A `/api/v1/*` request without a Bearer token is the session's and takes the CSRF check. A hook's Basic form requires the username `token` and treats only the password as the API token, so it is disjoint from browser credentials. A media manager webhook posts from its own process, and the scheduler has no cookie jar. |
| `POST /settings/validate-directory` | A validation preview, run while a path field is being typed into. Reports whether a path is a directory and writes nothing. |
| `POST /settings/validate-tool` | The same, for a tool path. |
| `POST /ui/media/selection/summary` | Counts the current selection. A POST because the ID list is too long for a query string. It writes nothing. |
| `POST /ui/media/column-presets/export` | Serializes a preset the caller names. A POST for the payload shape, not for an effect. |
| `POST /ui/media/filter-presets/export` | The same. |
| `POST /ui/media/style-presets/export` | The same. |

Every registry entry is a read, and a page on another site is refused by step 2 before it
reaches one. The same host on another port, such as another app on the server, passes step 2,
so an exempt route answers such a page as before. `RouteCsrfCoverageTest` walks the real routing table
and fails the build on a route the guard would serve that the registry does not name, on an
entry naming no live route, and on a reason too short to be one.

A refusal is `403`, never a redirect to `/login`. A request reaching this guard already
passed `AuthGuard`, so the session is live and only the token is wrong, and signing someone
out over a stale token would turn a page that needs reloading into a page that needs a
password. A navigation gets a readable page, and everything else gets JSON, because a `fetch`
handed an HTML page sees a parse error rather than the reason. Its `code` is `csrf` for a
wrong token and `csrf_cross_site` for a cross-site request, and its `error` is the sentence
the page shows when it cannot recover. A `/api/v1/` request gets the API's `csrf_failed`
problem instead.

The sign-in form is the one refusal with another answer, because `/login` is public, so the
person who sends it has no session that a reload would mend. Its token goes stale when the page
stayed open past the end of its session, or when the browser holds the form cookie of another
Tabularr on the same host. When a navigation posts it with such a token, `CsrfGuard` logs the
refusal as it logs any other and then hands the request to `ExpiredSignInPage`, which
`AuthController` implements, and that draws the sign-in page again with `403`, a fresh form
token, the user name that was sent, and the sentence "The sign-in page had expired. Sign in
again." Nothing is signed in until the new form is sent. An HTMX or `fetch` post of the sign-in
form, and a cross-site one, get the answers above.

### A stale token recovers without the user noticing

A token goes stale when the browser is handed a new session while an open page keeps the old
one. On a `csrf` refusal, `app/csrf-recovery` reads the session's token from
`GET /ui/session/csrf-token`, writes it into every copy the page holds, and sends the refused
request again once.

- A `fetch` is retried inside the fetch guard `core.js` installs, so every call site is
  covered, including one added later.
- A GET whose address carries its token, as playback's does, is asked for again with the new
  token in that address.
- An HTMX request is replayed through the `issueRequest` HTMX passes to `htmx:confirm`, so a
  confirmation is not asked twice. The refused response is withheld from every other listener.
  The function is kept by the request's own `etc` object, never by its element, because one
  element can send or queue a second request before the first is answered, and the element
  would then name the wrong request to send again.
- A second refusal, a `csrf_cross_site` refusal, and a token the server will not hand back
  reach the caller with the readable `error`.
- A signed-out session answers the token read with `401`, and the fetch guard takes the page
  to `/login`.

The endpoint gives a page nothing its own HTML does not already hold. It sits behind
`AuthGuard`, the UI's routes send no CORS headers, so no other origin can read the answer,
and a request whose `Sec-Fetch-Site` is anything but `same-origin` is refused. A
`navigator.sendBeacon()` has no response to read, so a beacon sent with a stale token before
any other request renewed it is still refused.

## How rejection looks

Three client shapes reach these routes, and each needs its own answer, or a stale session
looks like a bug rather than a sign-out. A request the network gate refuses never gets here,
and [How a refusal looks](#how-a-refusal-looks) lists its `403` shapes.

| Client | Response |
| --- | --- |
| Page navigation | `302` to `/login?returnUrl=…` |
| HTMX, `HX-Request: true` | `401` with `HX-Redirect`, because a `302` would swap the login page into a fragment target |
| `fetch` or JSON | `401` `{"ok":false,"code":"unauthenticated","login_url":"…"}` |
| `/api/v1/*` | `401` problem details with `unauthenticated`, or `503` `auth_misconfigured` |
| Basic method | `401` with `WWW-Authenticate: Basic` |
| Rate-limited | `429` with `Retry-After` and no `WWW-Authenticate`, which would tell the browser to pop the prompt again and invite the retry being refused |

The fetch guard `core.js` installs at boot takes any `401` to the login page, so every
hand-written `fetch` call site follows a sign-out, including one added later.

Only a `GET` keeps its address in `returnUrl`, because bouncing back to a POST target replays
it as a GET. `ReturnUrlSanitizer` reduces `returnUrl` to a same-origin relative path. An
absolute URL, `//evil.tld`, a backslash trick, a control character, and `/login` itself all
fall back to `/`. It checks control characters before it trims, because `trim()` strips a
trailing NUL byte. A login page that redirects wherever a query parameter says is a phishing
primitive.

## Sessions

The session cookie is named `tabularr_session_` and eight hex digits of the install, rather than
`PHPSESSID`. Cookies on a host are scoped by host and never by port, so every service sharing the
hostname sits in one jar with this app, and two of them under one name are one cookie where
whichever wrote last wins. Signing in to another PHP service on the same host, or opening another
install of the app on another port, would otherwise replace this install's session ID, and its open
pages, its playback's segment requests among them, would be refused for a stale token.
`WebKernel::sessionCookieName()` names it.

`AppDataRoot::cookieSuffix()` gives the digits, from the data root and the subscriber key of the
live updates hub, which provisioning makes at random for each install before any server starts. The
root alone is not enough, because every Docker container keeps its data in `/config` and every
Linux package in `/var/lib/tabularr`, so two of them that one browser reached through one host name
shared a cookie. The key goes through an HMAC first, so the digits say nothing of it. A root whose
`config.json` holds no key yet, which no started server has, gives the digits of the root alone.

`WebKernel::applySessionCookiePolicy()` sets two ini values before `session_start()`, because
PHP reads both there and both default the wrong way:

- `session.use_strict_mode` makes PHP refuse a session ID it never issued and mint a fresh
  one. Without it, a page on any service in the shared jar can plant an ID of its choosing,
  wait for the user to sign in, and hold a cookie for the authenticated session.
- `session.use_only_cookies` stops PHP taking a session ID out of the URL, where it would
  leak into a `Referer`, a bookmark, a shared link, and the access log.

`SessionAuthenticator` holds the session's sign-in block and enforces every lifetime on the
server:

| Rule | What it does |
| --- | --- |
| Regeneration at sign-in | `SessionAuthenticator::establish()` calls `session_regenerate_id(true)`, which closes session fixation. The CSRF token is rotated at the same moment, because the old one was issued to an anonymous visitor. |
| Session generation | Each session records the `users.session_generation` it was minted with. Changing the password or renaming the account bumps that column, which signs out every other browser at once without a session store to sweep. The column moves to the time of the change, or one past the stored value when that is later, so a change after a restored backup or on a new database never repeats a generation the replaced account had. The browser making the change is re-stamped in the same request. A rehash at sign-in goes through `UserRepository::replaceHashInPlace()`, which leaves the generation alone. |
| Idle timeout | `security.session_idle_minutes`, 0 by default for none. Its stamp moves on every signed-in request but an open page's live-update renewal, so a page left open reaches it, and a browser left polling never does. |
| Absolute lifetime | `security.session_max_age_days`, 0 by default for none. It measures age from the sign-in and nothing moves it, which bounds how long a stolen cookie is worth having. |
| Remember me | `security.remember_me_days` sets the cookie's lifetime and a deadline stamped in the session. The server enforces the stamp, because a cookie's lifetime is a hint the client controls. |

A session with no stamp for a rule is treated as fresh, so turning a timeout on does not sign
out everyone already signed in.

### A session nobody signed in to is not kept

Each session is a file, so a session per anonymous request let one client exhaust the disk's
inodes in minutes. `WebKernel` notes when it minted a session for a request, because the
request carried no cookie naming a live one, and deletes that session before the request
ends in these cases:

| Request | Why nothing is kept |
| --- | --- |
| Refused by `AuthGuard` | Nobody is signed in to it. |
| Refused by `CsrfGuard` | The request changed nothing. |
| `GET /login` | The form carries a `LoginFormToken`, not a session token. |
| `POST /login` that fails | Only a successful sign-in fills the session, and it is kept. |
| Held by `ClaimGate` for the claim | Nobody can be signed in before the claim. |

`LoginFormToken` sets a random nonce in `tabularr_login_form`, HttpOnly, SameSite Strict, and
scoped to `/login`, and the form carries an HMAC-SHA256 of it under `runtime/login-form.key`,
with a label of its own. `CsrfGuard` accepts that pair on `POST /login` alone. A pair is not
tied to a browser: anyone who loads `GET /login` holds one that works in any browser, and
another service on the host can set the cookie. A forged post is stopped by two other rules.
SameSite Strict keeps the real cookie off a post another site starts, and `CsrfGuard` refuses
a post whose `Origin` is not this app before it reads the pair. A forged sign-in would still
need the password.

A visitor the local-address exemption or a sign-in that is off lets in keeps its session as
before, because every page it uses needs the session's token. The claim page keeps its
session while the install waits, because its form's token lives there. Once the install is
claimed, `/claim` is a redirect and starts no session at all.

Sign-out is POST only, with CSRF. Any `<img>` on any page sharing this host's cookie jar can
trigger a `GET /logout`, and that jar is crowded, because cookies are scoped by host and never
by port. The sign-out control in the system menu is a small `<form method="post">`, so it
works when scripts failed to load.

## Passwords

`PasswordHasher` stores `password_hash()` with `PASSWORD_DEFAULT` and checks it with
`password_verify()`. A successful sign-in asks `password_needs_rehash()` and re-stores the
hash when the default moves, so a future PHP default migrates without a user action.

A password is at least `PASSWORD_MIN_LENGTH`, 8 characters, and at most
`PASSWORD_MAX_BYTES`, 72 bytes. bcrypt ignores everything past 72 bytes, so a longer
passphrase would authenticate on its first 72. The cap is validated and stated in the field's
help rather than hidden behind a pre-hash, so the stored value stays a plain
`PASSWORD_DEFAULT` hash.

A new password on the list of common passwords every package ships is refused, with a
sentence that says why. `CommonPasswords` reads `src/Web/Security/CommonPasswords/`, which
holds `Top304Thousand-probable-v2.txt` from Probable-Wordlists unchanged: 303,872 passwords
seen in breaches, 203,806 of them 8 to 72 bytes, under CC BY-SA 4.0 and credited in
`THIRD-PARTY-NOTICES.txt`. A match is the whole line with both sides in lower case, so
`PASSWORD123` is refused as `password123` is. Only A to Z fold, which is every letter the list
holds, so a password with another letter, such as a full-width one, is compared as it is. A check
reads the 2.8 MB list and takes about 2 ms. The check runs where
a password is set, on Settings → Security and on the database recovery page, and never at
sign-in, so an existing password keeps working until it is changed. A list that cannot be
read refuses the new password and says to reinstall, because a password set unchecked would
pass for a checked one. No password leaves the machine.

### The current password guards the account

While sign-in is on and the account has a password, these changes need the current
password in a `current_password` field. `CurrentPasswordCheck` holds the rule.

| Change | Where |
| --- | --- |
| A new password or a new username | Settings → Security |
| Turning sign-in off | Settings → Security |
| Authentication Required relaxed from `Enabled` | Settings → Security |
| A new Trusted Proxies entry while Authentication Required is `Disabled for Local Addresses` | Settings → Security |
| An encrypted settings file exported | `POST /ui/settings/export` |
| An encrypted file's Secrets or This Machine's Settings imported | `POST /ui/settings/import`, `POST /partials/settings/import` |
| A backup downloaded | `POST /ui/system/backups/{id}/download` |

A signed-in session and a visitor `Disabled for Local Addresses` lets in can each use every
page. Without this field either one could set its own password, turn sign-in off, or carry the
account's hash and the connection keys away in an encrypted file and import its own account
back. A trusted proxy names the visitor's address, so trusting a host outside the network would
let it name a local address and come in without signing in. A wrong answer counts as a failed
sign-in in the login throttle, and the throttle is asked before the password is checked, so the
field is no faster to guess than `POST /login`. The field reads the known-browser cookie as
the sign-in does, so a browser that signed in here before is counted in its own bucket. Past
the ceiling across addresses it can still change the password, and a browser that never signed
in here is refused until the window passes.

Nothing is asked while sign-in is off or no password exists. Anyone the app answers can then
use it anyway, and setting `security_authentication_method` to `none` in `config.json` stays
the way back in after a forgotten password. An import is guarded before its file is opened,
so a sealed file with no group named counts as carrying both encrypted parts.

A backup download is two requests, because a backup is the whole database and can be gigabytes.
The POST checks the current password and answers with the file's address, which carries a
`DownloadTicket`, and the browser then saves the file from that address with a GET, a piece at a
time, rather than through the page's memory. The ticket is an expiry a minute away, a nonce, and
an HMAC of both, the backup's ID, and a hash of the session ID under
`runtime/download-ticket.key`, so it opens that one backup for a minute and only in the browser
session that asked for it, and any worker checks it. Within that minute it answers every request
of that session: the GET of the browser, the HEAD a browser or a download manager can send first
to learn the file's size, and the requests a download manager sends a moment later, often several
at once that each ask for a range of bytes, as a download that resumes does. Nothing is written
when it is used. The address alone, from a history, a log, or another signed-in browser, therefore
downloads nothing, and it downloads nothing after its minute. The GET still needs a signed-in browser,
as every page does, and the file is served with `Cache-Control: no-store`. Only a finished
backup whose file is a `.db` or `.db.gz` in the backup folder and neither live database is
handed out, because a row can come from a restored database and its path alone decides nothing.

## Login throttling

Failed sign-ins are counted per address rather than per username. Keying on the username
lets an attacker lock the user out on purpose, and lets a spray across many usernames buy a
fresh allowance for each one. Ten failures in fifteen minutes return `429` with
`Retry-After`. A successful sign-in clears that address's history.

| Bucket | Counted by | Ceiling across addresses |
| --- | --- | --- |
| An IPv4 address | The address | Yes |
| An IPv6 address | Its /64, because one host holds the whole prefix | Yes |
| A known browser | The ID in its `tabularr_known_browser` cookie | No |

Past `SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD` failures in the window across every
address, a browser that never signed in here is refused from any address. A refused attempt
records no failure, so the ceiling also bounds the rows guessing adds to `login_attempts`. An
attempt the ceiling refuses records one Events sentence that names no address, so attempts
from any number of addresses fold into one row.

A successful sign-in sets `tabularr_known_browser`, a random ID with an HMAC-SHA256 signature
of that ID and the account's name and password hash, under a key in `runtime/known-browser.key`.
It is HttpOnly and lasts
`SettingsRegistry::KNOWN_BROWSER_DAYS`. The sign-in and the current password field on the
settings pages both read it, so it goes to every path. Under Forms it is SameSite Strict. Under
Basic any page can carry the sign-in, so it is SameSite Lax, as the session cookie is. Such a
browser is counted in its own bucket of ten, so guesses from its address, from a proxy every
visitor shares, or from many addresses never lock the user out, and a copied cookie buys no
more guesses than an address. A forged cookie, or one from another install, fails the
signature and counts as unknown. Losing the key turns every browser back into an unknown one.
A browser that still holds an older cookie scoped to `/login` sends it first there, so every
value the request carries is tried and the first one with a good signature counts.

Because the signature covers the account, every way the password or username changes fails each
cookie signed before: Settings → Security, a settings file, a restored backup, the database
recovery page, and a database put in place by hand. A browser that signed in with the old
password meets the ceiling again. The browser that saved the change, or imported the file, gets a
cookie for the new account in the same response, keeping its ID, under Basic as under Forms. The
other ways have no browser to give one to. A hash that sign-in re-stores for a new PHP default
counts as a change too, and the browser that signed in gets its cookie.

`POST /login` checks the throttle before it looks the account up, so the limiter is not
itself a way to time which usernames exist. A failure re-renders one generic message,
"Incorrect username or password", and never says that no such user exists.

The Basic method goes through the same limiter and the same counter as the login form.
`AuthGuard` checks it before the account lookup whenever an `Authorization: Basic` header is
presented, and records the failure when the credential is wrong. A throttle that counted only
form posts would leave the header as an unthrottled brute-force channel beside a throttled
one. The first Basic sign-in that succeeds sets the known-browser cookie, and every Basic
request reads it, so a Basic user signs in past the ceiling as a form user does. On
2026-11-22 on Debian 13, after 120 wrong guesses from 40 addresses, a Basic user whose
browser had signed in before got `429` without this rule and `200` with it, while the same
credentials without the cookie got `429` on both.

Counts live in the `login_attempts` table rather than in process memory, because FrankenPHP
runs several workers. An in-memory tally would be a per-worker tally, which multiplies the
limit and resets on every deploy. The recurring maintenance task prunes the rows after
`LOGIN_ATTEMPT_RETENTION_DAYS`.

An unknown username still costs a real bcrypt verification against a fixed dummy hash, so
response time does not disclose whether an account exists. A genuine hash takes about
150 ms and rejecting a malformed one takes about 0.2 ms, which is a username oracle readable
off a stopwatch.

### The API token check has its own bucket

`/api/v1/*` and `/hooks/*` are throttled separately from the sign-in, and each refused token is
counted twice: once for the token, by its `ApiTokenFingerprint`, and once for its address, an
IPv6 address by its /64. Ten refusals of one token in fifteen minutes, from any address, and
the next call with that token answers `429` with `Retry-After` before the token is looked up,
while a call with any other token from the same address is still answered. Fifty refusals from
one address in fifteen minutes, whatever the tokens, and every call from that address answers
`429` the same way, except a call with a token that verified in the last fifteen minutes, which
only its own count of ten holds. A stale token in an old script on the same computer as a good
caller, or behind a reverse proxy that Trusted Proxies does not name, therefore stops only
itself, fifty wrong tokens from anyone who reaches that proxy stop no webhook or script that
has called in the window, and guessing many tokens from one address stays slow, because a
guess has never verified. Whether a token verified is a success row under its fingerprint,
written at most once a minute for each token, and not while Optimize Databases compacts a database,
which replaces the token's earlier row so each
token keeps one, and it is read before the token is looked up,
for the presented token's own fingerprint only, so it tells a caller nothing about any token it
does not hold. The fingerprint is an HMAC-SHA256 of the
token under `runtime/api-token-fingerprint.key`, cut to 32 hex characters, so neither the table
nor the log holds the token or a plain hash of it. Without that key, which a runtime directory
that cannot be written leaves, the address alone is counted, at ten. The buckets share the
`login_attempts` table with the sign-in's and are told apart by its `kind` column,
`AuthAttemptKind`. Without it the API's failures would throttle the browser sign-in, and one
successful sign-in would clear an API caller's whole history.

A 256-bit random token is not guessable in ten tries or in ten billion, so this is hygiene
rather than what stands between an attacker and a valid token. A script wrong about its token
stops spending the server's time, and the attempt reads as one line rather than ten thousand.

A request carrying no token at all is not counted. An integration nobody has finished wiring
up sends none, repeatedly, and counting that would let one unconfigured client throttle every
caller sharing its address behind a reverse proxy, which on a typical install is every
caller. A token that verifies clears only the refusals of its own fingerprint, and the
address's count ages out of the window, because a working script and a guesser can share an
address, and a good call that cleared the address would keep the guesser under the address
lock for as long as the script runs. The working script passes the address lock by its own
verified token instead, and a token that has not called in the window, such as a script that
starts while the address is locked, waits for the lock to end.

The `429` carries `Retry-After` and no `WWW-Authenticate`, for the reason the login form's
does.

Every refusal is logged at warning with the client address, the method, and the route.
`ApiAuthGuard` writes it, because that is where the token-authenticated surfaces meet and a
controller would cover one. The presented token is never in the line. That holds for a
refused `?token=` too, and `Tests\Integration\Web\Api\PublicApiHardeningTest` fires a
trigger that way and then reads every log file the app wrote to prove it.

## Certificate validation

`security_certificate_validation` governs the app's outbound HTTPS to the addresses a user
types, such as a Servarr, Plex, or Lidarr connection and a self-hosted notification server.
cURL verifies by default, so the setting only ever relaxes verification, which is the
direction a self-signed Plex or Servarr on the local network needs.
`disabled_for_local_addresses` relaxes it only for a literal private IP. A hostname is not
resolved to decide this, because a name that resolves inside today can resolve anywhere
tomorrow, which would be DNS rebinding with the certificate check switched off.

The fixed internet services are verified at every level, because each carries an account
token and none presents a self-signed certificate.

| Service | Hosts, with their subdomains |
|---|---|
| TMDB | `themoviedb.org`, `tmdb.org` |
| TheTVDB | `thetvdb.com` |
| Plex | `plex.tv` |
| Discord | `discord.com`, `discordapp.com` |
| ntfy | `ntfy.sh` |

`TlsVerificationPolicy::ALWAYS_VERIFIED_DOMAINS` holds the list. A connection type whose fixed
base URL is outside it fails `ConnectionTypes::install()`. The update feed, the installer
download, the icon proxy, and Online Presets go further through `secure_transport`, which also pins https.

## Media files nobody vouches for

A library holds files from anywhere, and a scan gives each to a program that reads it. A crafted
file can hang such a program, crash it, make it write without end, or name another file for it to
open. Each of these stays with the one file.

| Limit | Value | Where it is held |
|---|---|---|
| A mediainfo or ffprobe read | 45 to 60 s, 8 MB of output | `MediaInfoReadPool`, `FfprobeCommandRunner` |
| A tool that answers a page | 45 s, 4 to 8 MB, and one CLI viewer read at a time | `FileMediaInfoController`, `MediaInfoVersionReader` |
| A tool that describes a file, such as `mkvmerge -J` | 300 s, 32 MB, or 8 MB for mediainfo | `MkvMergeProvider`, `FfprobeClient`, `ContainerLayoutReader`, `Mp4TrackTitles` |
| The check that a copy is whole | 20 s, and the last 4 MB of its output | `MediaCompletenessInspector`, `ExecCommandExecutor` |
| Any other tool a task runs | The task's own time limits, 32 MB | `CommandRunner` |
| What a tool writes to stderr | The last 4 MB are kept, and 256 MB ends it on Windows | `CommandRunner` |
| The keyframe tables of an MP4 | 64 KB at a time, 3 million entries each, and 500,000 keyframes | `Mp4BoxReader`, `Mp4KeyframeIndex`, `Mp4SyncSamples` |
| Reading the subtitles out of a video | 1 hour, 4 GB on disk | `EmbeddedTextExtractor` |
| A video preview | Three times the video and at least 64 GB on disk, and 1 GB left free | `HlsOutputDuty` |
| A tool whose output a page receives | 20 minutes without a byte, but for a whole film on Windows, and 256 MB for a subtitle track | `ToolStream`, `FileSubtitleController` |
| A subtitle file | 32 MB and 100,000 cues, or 16 MB for a page | `SubtitleBytes`, the parsing rules |
| A backup archive a restore expands | Thirty times the archive and at least 256 MB, where a backup takes about five times | `BackupStaging` |

- A limit ends the tool on Linux, on macOS, and on Windows, where it ends the tool's whole process
  tree. It is never a time limit in the tool's own arguments.
- On Linux a media tool is the first process the kernel ends when memory runs out, and a mediainfo
  read takes no more than 2 GB of address space, or half the machine's memory when that is less.
  The systemd unit has `OOMPolicy=continue`, in its drop-in `tabularr.service.d/oom-policy.conf`,
  because systemd's default stops a whole service when one of its processes is ended that way.
- A file that crashes mediainfo, or makes it write too much, is read with ffprobe, and is recorded as
  unreadable when that fails too. It is not read again until it changes.
- mediainfo opens the files a playlist, a manifest, an edit list, or an MXF file names, and no option
  turns that off. On Windows such a name can be a network share, and opening one signs in there as
  the account Tabularr runs as. So on Windows `MediaFileReferences` looks at a file first, and one of
  these kinds is not given to mediainfo, and ffprobe reads it instead. Every class that runs mediainfo
  asks, which `MediaInfoRefusalCoverageTest` checks.
- ffmpeg and ffprobe open what a playlist, a manifest, or an IMF composition list names too. So each run
  of either names the formats it may read a file as, and none of them opens another file.
  `ToolInputFormats` holds the list and `CommandLine::spawnArgv()` adds it, so no caller can leave it
  out. A command knows its tool by the setting it came from (`ToolPathResolver::commandLine()`), so a
  wrapper script of any name gets the list, and every limit above, as the tool does. An input whose command states a format or a list of its own keeps it, which is how a script task
  reads a playlist.
- A regular expression that reads a subtitle takes time in proportion to the text. PCRE's own limit
  does not count every kind of retry, so a pattern that can retry along a run is written not to, and one
  that can be tried at many places reads only so far from each (`CueTime`).
- JASSUB draws ASS and SSA in the browser, in WebAssembly in a worker, under the enforced Content Security
  Policy. Its libass is 0.17.5 or later, and `tools/jassub.json` pins every package and file of it.
- On Windows the app installs the media tools, and Settings → Status names one that is older than the
  version this build pins (`OutdatedToolHealthCheck`). Nothing is downloaded until Update is pressed.
  Elsewhere the tools are the distribution's, which patches them.

## Outbound requests

Every request the server sends is refused at an address no working setup names, and a target or
a connection is refused at this app's own port. `OutboundDestinationPolicy` holds both rules,
fixed in code with no setting.

| Destination | Notification targets, connections, the Web URL check | Every other request |
|---|---|---|
| Link-local, `169.254.0.0/16` and `fe80::/10` | Refused | Refused |
| Cloud metadata, `169.254.169.254`, `169.254.170.2`, `100.100.100.200`, `fd00:ec2::254` | Refused | Refused |
| Unspecified, `0.0.0.0/8` and `::` | Refused | Refused |
| Multicast and broadcast | Refused | Refused |
| This app's port on any address of this computer | Refused | Refused, except the app's own probe of its workers and the check code it posts to Tabularr Address before it writes Bazarr's webhook |
| Loopback and the LAN on any other port | Allowed | Allowed |
| Anywhere else | Allowed | Allowed |

- The check judges the address cURL connected to, through `CURLOPT_PREREQFUNCTION`, before
  any byte of the request is sent. It therefore holds after name resolution, on every redirect
  hop and against a name that resolves somewhere else the second time.
- An address literal in the URL is refused before anything connects.
- With `http_proxy`, `https_proxy`, or `all_proxy` set for the server, cURL connects a request
  that `no_proxy` does not name to the proxy. The check then also looks up the request's own
  host on this computer and judges every address it resolves to, on every hop. A name this
  computer cannot look up is refused, because nothing can be judged. A loopback request never
  goes through the proxy. `EnvironmentProxy` reads the variables as libcurl 8 does. Its
  `no_proxy` rules are libcurl's own: entries separated by commas, `*` only as the whole value,
  and an address entry only against an address of its own family. A request libcurl might send
  through the proxy counts as proxied, and under a libcurl older than 7.86 every request does.
- An IPv4-mapped or NAT64 IPv6 address is judged as the IPv4 address it carries.
- "This computer" is loopback, every interface address `ThisMachineNames` reads, and any
  address a connection leaves from and arrives at.
- A refusal is the request's failure, with status 0 and a sentence naming the address and the
  reason, which the deliveries page and the Test button show.
- A runtime whose libcurl predates 7.80 has no such hook, and the app then sends no request.
  The Windows, Linux, and Docker runtimes carry libcurl 8.
- Apprise and ntfy are reached like any target. What an Apprise server sends on to its own
  services is that server's request, and the app judges only its own request to it.
- PHP's own file functions read no URL. Every shipped runtime sets `allow_url_fopen` off, so
  `file_get_contents()`, `fopen()` or `getimagesize()` given an http, https, ftp, or `data:`
  address refuses it. Linux and macOS read `deploy/php.posix.ini`, which `deploy/run-app.sh`,
  the container image, the systemd unit, and the `.deb`, `.rpm`, and Arch install scripts name
  in `PHPRC`, and Windows reads the php.ini rendered from `deploy/php.windows.ini`.
  `ShippedIniRefusesUrlReadsTest` reads them all.

### Redirects and what comes back

A request and every redirect it follows take http and https alone, at most 10 hops. What the
server reads from an answer reaches the browser only in a shape the feature needs.

- A request's headers and body, where the credential travels, go only to the server it was
  addressed to. A hop stays on that server when it connects to the same address and port, or
  keeps the host name and the port, or moves from http on port 80 to https on port 443 under
  the same name. A drop from https to http is another server.
- Behind a proxy every hop connects to the proxy's address, and the proxy resolves each name
  again on its own. A hop under another name keeps the headers only when it is a Plex
  `plex.direct` name whose embedded address is the first host's address, on the same port.
  Both addresses are read from the names with no lookup, so Plex keeps its token on that
  redirect. Any other change of name behind a proxy is another server, even when this
  computer resolves the new name to the first server's address.
- A GET or a HEAD that a redirect sends to another server goes on to it without the headers,
  and the destination check still holds there. It continues the first chain, so the two
  together follow at most 10 redirects. A download written straight to a file goes on
  the same way. Any other method stops at the redirect.
- Artwork from Plex, the Jellyfin family, and Servarr, a cast photo from Plex, and an image
  from TMDB or TheTVDB are kept only when their bytes are a raster image, and each is served
  with the type its bytes have. Artwork and a cast photo may be a JPEG, PNG, GIF, WebP, or
  AVIF image, and a provider image a JPEG, PNG, or WebP image. The type the remote server wrote decides nothing.
- A connection test that is answered with a redirect fails, and says so.
- The connection dialog's finder and Setup's discovery ask a host's default ports with no
  credential, and follow a redirect on the server they asked alone. A blank host is this
  computer, at `127.0.0.1`. Setup's discovery also asks the server of each enabled Plex, Jellyfin,
  and Emby connection for its ID, with no credential.
- The Test button shows a version only when the field holds a version's characters, and a
  Jellyfin server name only when it is at most 64 printable characters.
- The Web URL check names a product only when this app declares it, and calls anything else
  another service.

### The hub's port

The server's own processes reach its Mercure hub on its port on `127.0.0.1`, carrying a signed
publisher or subscriber token and the update itself. Any account on the computer may listen on
that port while the server is down or starting, so a request to it is sent only to the server.

- `App\Core\Net\ServerPortCheck` runs as cURL's pre-request hook. After the connect and before
  any byte of the request it asks `PortHolder`, which reads the system's socket table, who
  owns the server side of the connection and every listener on the port. Each must be the
  server, or nothing is sent.
- The idle memory release sends the app's own bearer token to its web workers on the same
  port. `OutboundDestinationPolicy` runs the same check on every request that is the app
  calling itself, so that token reaches the server alone.
- On Linux an owner is the server when it is root, this process's uid or the package's
  `tabularr` user, read from `/proc/net/tcp` and `tcp6`.
- On Windows an owner is a process, read through iphlpapi. It is the server when its token
  has this process's user and carries every service identity this process's token carries,
  which on the Service shape is `NT SERVICE\tabularr`. Another program running as
  NetworkService carries its own service's identity instead. A process this account may not
  open is another account's.
- On macOS an owner is the server when it is this process's own account. macOS shows an
  account only its own processes' sockets, so `LibprocPortSocketTable` asks the kernel about
  each socket of the account's processes with `proc_pidfdinfo` through FFI, and a connection
  another account accepted has no server side among them and is refused. It asks about nothing
  but sockets, because a question about a file on a share whose server has gone silent waits
  in the kernel until macOS unmounts the share, up to ten minutes later, and `lsof`, which asks
  about every open file, is used only where FFI cannot load. `netstat` cannot stand in, because
  macOS hides every socket a process does not own from it while the ad-hoc signed server is
  among its ancestors.
- A table that cannot be read refuses the connection, and on macOS so does an `lsof` that has
  not answered within 2 seconds where `lsof` is asked.
- The Windows supervisor does not start the server into a port another program holds, and
  stops a server that came up beside another program's listener, because Windows lets the
  two share it. It reads the listeners through WMI, then through `netstat` when WMI cannot
  answer, and stops the server when neither lists them. PROCESS_LIFECYCLE.md has the start
  sequence. The desktop window asks the
  same question before it opens the Server's origin, as DESKTOP.md says.

### The Mac window trusts the Server by its signature

The Mac window opens the page on Tabularr's port, and gives it the window's commands, only when the
program that holds the port carries Tabularr's own Developer ID signature. Any program of the
person's account can listen on the port while the Server is stopped, and every folder a Mac Server
runs from, the app's copy in the data root and a Homebrew cellar, belongs to that account, so a
program put there would pass a check by folder.

- The team is read from the window's own signature with the Security framework, and the window's
  signature is checked against the same requirement before the team is trusted. The holder's running
  code is checked with `SecCodeCheckValidity` against an Apple anchor, the Developer ID intermediate
  and leaf fields, and that team as the leaf's organizational unit, so an ad hoc signature, another
  team's signature, Apple's own programs, and a certificate that does not chain to Apple are all
  refused. macOS itself refuses to run a program signed by a certificate it does not trust.
- A refused program gets the start screen, which names it and the file it runs, and says why the
  window does not open it. No request is sent to it.
- A window without a Developer ID signature, as a development build is, trusts no program on the
  port and says so. A developer gives such a build a team only when compiling it, through
  `TABULARR_DEV_TEAM_ID`, and a release build takes the team from its own signature, so no setting
  of a release widens what it trusts. A window opened with `--port=N` trusts the programs of its own
  account, as on every system, because it is a developer's window for a server of their own.
- A Homebrew Server passes because the release signs the Homebrew tarball's `frankenphp` and its
  server bundle with the same Developer ID on the build rig, `run-app.sh` runs that bundle as it is,
  and Homebrew keeps a signature as it was. `tools/prepare-release.php` refuses a tarball whose
  `frankenphp` or bundle lacks it. A Homebrew Server from before that release is refused too, and
  its start screen says to update it with `brew upgrade tabularr`, which a program put in a cellar
  cannot make into a signed one.

The signature proves that the program on the port is Tabularr's, and not that the site it serves
is. A program of the signed-in account can run the release's own signed `frankenphp` with a site of
its own, or a copy of the signed server bundle from another folder with files of its own beside it,
and the window then opens that site and gives it the window's commands. This is an accepted limit,
because that account can already do everything the commands do, such as open a file with a
program, show a folder, or pick a file, without the window. What the check stops is a program that
is not Tabularr's on the port, such as one that another account or a download started there, and
a program with another team's signature or an ad hoc one. The Linux window's start screen says the same of
the package's own FrankenPHP, which it calls a copy of Tabularr's server program rather than
another copy of Tabularr.

## SQL statements bind every value

A statement never carries a value spliced into its text. Every value is a bound parameter,
and every hole left in the SQL is an identifier through `SqlIdentifier::quote()`, an integer,
a `SqlFragment`, or a class constant. [CODING_STANDARDS.md](CODING_STANDARDS.md) "SQL &
Database Handling" states the rule, and `SqlInterpolationMustBeIdentifierOrFragmentRule` and
`MediaQueryMustBindValuesRule` enforce it.

`Tests\Integration\Web\Security\SqlInjectionFixtureTest` proves the rule against the
request-facing builders. It holds one `api_tokens` row and one `connections` row with sentinel
values, sends injection payloads through the real controllers, and fails when an answer
carries a sentinel, when `PRAGMA integrity_check` is not `ok`, or when an answer is a `500`.

## Credentials in logs

An outbound URL routinely carries a secret. Servarr accepts `?apikey=` for clients that
cannot set a header, and `ServarrCoverClient` retries that way. Plex accepts
`?X-Plex-Token=`. A sender may still put an app token in `?token=`. A log file is the one
artifact an operator pastes into a bug report unread, and `HttpClient` logs the request line,
so without redaction a live API key would reach `logs/` about fifty times per Media Table page
load.

`App\Core\Net\UrlRedactor` is the single authority for a URL that is about to be logged. It
replaces credential-bearing query values and any userinfo password with `[redacted]`, leaving
the rest byte-identical so the line still identifies the request. Redaction happens at the
sink and never at the source, because the URL on the wire must keep its credential.

The PHPStan rule `LoggedUrlMustBeRedactedRule` fails the build on a logger call or a `Result`
failure message that interpolates a URL-shaped expression without it. The rule is name-based,
because a URL is a `string` and the variable's name is the only signal the type system leaves,
which makes it a lint rather than a proof. Redacting a URL that holds no secret is a no-op, so
satisfying a false positive costs nothing.

A failure that quotes what a service answered, such as Bazarr's reason for refusing an action, takes
the request's own credentials out of those words first, with `UrlRedactor::redactHttpMessage()`.
Whatever answers at a connection's address wrote them, and a proxy's error page can repeat the
request's headers. `BazarrApi`, `PlexMetadataAgentClient`, and the Servarr clients' `firstLine()` do so,
and `BazarrApi` also takes out a form field that holds a password, a key, or a token.

An exception's trace names the calls and not their arguments, because `ErrorVisibility` turns
`zend.exception_ignore_args` on at every boot. PHP would otherwise write the first 15 characters
of each.

### The other shape: shell command lines

A detached child needs the variables its parent resolved, so every launcher hands them
forward explicitly, among them `MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_JWT`, and the background
runner's lease token. None of them is ever on a command line. Any local account reads a
process's command line from `/proc/<pid>/cmdline` or `ps`, while its environment is readable
only by its own account and root. On POSIX each launcher passes its variables as an array to
`DetachedProcess::spawnPosix()`, which starts `/bin/sh` through `proc_open()` with them layered
over its own environment, and `ProcessUtils::detachedShellCommand()` takes no environment at
all. The Windows branch passes the array to `DetachedProcess::spawnWindows()` the same way.
`DetachedSpawnCarriesNoSecretTest` finds every launcher by its `spawnPosix()` call, fails one
that composes a `NAME=value` assignment, and on Linux spawns a child that reads a variable from
its environment and not from its command line.

`App\Core\Process\CommandRedactor` is still the single authority for a command that is about to
be logged, because a command built elsewhere can carry an assignment. It masks the value of
every credential-bearing `NAME=value` assignment and passes the remaining values through
`UrlRedactor`, because `MERCURE_HUB_URL` is an address and an address here can carry a
credential. It has two limits:

- Only the leading environment prefix is touched, and everything from the program name onward
  is left byte for byte alone. A `NAME=value` out there is an argument, as in
  `mkvpropedit --set name=English`, and the arguments are file paths. `?` is legal in a
  filename on Linux, so a URL redactor run across the whole line would read
  `Who Framed Roger Rabbit? (1988)` as a query string and rewrite the path. The logged command
  is worth having because it matches what ran.
- Secret names are matched by fragment rather than by whole word, on fragments such as `key`,
  `token`, `jwt`, and `secret`, unlike `UrlRedactor`'s whole-name list. Query parameters are
  named by remote APIs this project does not control, so `key` there has to spare `sort_key`
  and `rating_key`. These variable names belong to this project, and every one containing
  those fragments is a credential, so a variable added later is covered by default.

The PHPStan rule `LoggedCommandMustBeRedactedRule` fails the build on a logger call or a
`Result` failure message that interpolates a command-shaped expression without it. It is
name-based like its URL sibling and narrowed by type. `$this->execCommand` is the injected
`CommandExecutor` whose output every media processor logs, rather than a command reaching a
log, so the rule requires the expression to be a `string`.

## Addresses in logs

A log line never carries a public address, the user's own host name, or a home folder name. A
log is pasted into a bug report as it stands, so this is decided when the line is written, the
same as for credentials, rather than when an export is built. `App\Core\Net\AddressRedactor`
is the authority. `Logger` runs every line through it before any channel sees it, `BootError`
does the same for its own file, and `EventRecorder` does it for every event, so the files, the
task logs, the live viewer, the console, and the Events page all agree.

| What the line held | What it says | Why |
|---|---|---|
| A public IPv4 address | `203.*.*.45` | Two addresses stay distinguishable, and neither identifies anyone. |
| A public IPv6 address | `2a02:*:*:9a1` | The same, for the first and last group. |
| A connection's public host | `[Sonarr]`, or `[Sonarr/Radarr/Plex]` without a port | The line still says which service it was. |
| Any other public host in a URL or UNC path | `[host]` | A name like `media.<surname>.net` identifies its owner. |
| A bare public host after a phrase that names one, such as cURL's `Could not resolve host:` | `[host]` | The same. A refused visit's name is listed under Settings → Security instead. |
| A `plex.direct` host | `203-*-*-9.[id].plex.direct` | Its first label is the server's address and the second is the server's identity. |
| The folder after `C:\Users\`, `/home/`, `/Users/`, a NAS's `/volume1/homes/` or `/share/homes/`, and a `homes` share | `[user]` | It is the account name. |

What stays as it is:

- Private, loopback, link-local, and unique-local addresses, which mean nothing outside the
  network.
- Single-label names, and names ending in a local or reserved suffix such as `.local`, `.lan`,
  `.home.arpa`, or `.test`.
- The public services the app and its connections call, such as `github.com`, `plex.tv`, and
  `themoviedb.org`, listed in `AddressRedactor::SERVICE_DOMAINS`.

The connection names come from `libraries-and-connections.json`, the copy of the libraries and
the connections beside config.json, through `ConnectionHostLabels`, which the logger reaches
through the `HostLabelSource` port. It reads the file directly and checks it for a
change at most every five seconds, because `ConnectionRegistry` reads the database and logs,
and the logger calls this for every line. A private connection host is not renamed, because it
is readable already. `BootError` writes before any configuration is loaded, so a connection
host reads `[host]` there.

A support export goes further. The address of a refused caller, which the logs and Events keep
whole, becomes a stand-in such as `[address 1]`, as
[Artifacts a user can send](#artifacts-a-user-can-send-and-the-one-they-must-not) describes.

Redacting costs about 2 µs per line, measured over the 20,000 newest lines of a real
`app.log`. Redacting a redacted line changes nothing, so the support exports run the same
redactor over logs written before it existed.

### Refused API tokens

A wrong API token is counted for the token and for its address, as
[The API token check has its own bucket](#the-api-token-check-has-its-own-bucket) says, so ten
refusals in fifteen minutes lock that token out of the API and the hooks, and fifty lock its
address for every token that has not verified in those fifteen minutes. `ApiAuthGuard` asks the limiter before it looks the token up. The warning for a locked
token names the address of the last call without a phrase a blocklist reads, because the lock
holds the token and not the address, and the warning for a locked address keeps the phrase. Each refused call records what it asked for, an
`ApiCallSubject`: a trigger address of this install, a trigger address no trigger here has, the
Bazarr connection test, another hook, or the API. The lock warning then says what the refused
calls asked for, with a count for each when there are several, and what to do about the one most
of them asked for, such as removing a call to a trigger of an earlier installation from the
program that still makes it. It never names the token or the trigger's address.

### A failed sign-in keeps the address

A failed sign-in, a lockout, and a refused API token write the client address whole, because
the address belongs to whoever tried and a blocklist such as fail2ban needs all of it. Each
line starts with one of the phrases in `AddressRedactor`, and the address right after the
phrase is the one kept:

| Phrase | Written by |
|---|---|
| `Sign-in failed from <address> for "<account>".`, or `for an unknown username.` | `AuthController`, log and event |
| `Sign-in locked for <address> after …` | `LoginRateLimiter` and `AuthController`, for a sign-in and for an address that fifty refused API tokens locked |
| `API token refused from <address>: …` | `ApiAuthGuard` |

A failed sign-in's line names the account and never the typed username, which may be a password
typed into the wrong field or text made to look like another line.

A successful sign-in has no such phrase, so its address is masked. A fail2ban filter matches
the phrases against `app.log`. It starts at the line's own start and names the classes that write
the phrases, because a file name in another line can hold the same words:

```ini
[Definition]
failregex = ^\[WARNING\]\s+\[index:\d+\]: (?:\[req=[0-9a-f]+\] )?\[(?:AuthController|LoginRateLimiter|ApiAuthGuard)\] (?:Sign-in failed from|Sign-in locked for|API token refused from) <HOST>\b
```

A failed Basic sign-in is counted by the limiter but writes no line of its own, so it reaches
fail2ban only through the lockout line.

## Artifacts a user can send, and the one they must not

Logs are redacted so they can be pasted into a bug report. The database is the other
artifact a maintainer asks for, and there the safe-looking answer is the wrong one.

| Artifact | Safe to share | Why |
|---|---|---|
| Log files | Yes | `UrlRedactor` and `CommandRedactor` scrub credentials at the sink, and `AddressRedactor` scrubs addresses. The addresses of refused callers stay whole, and a support log replaces them. |
| Settings bundle | Yes | `ConfigBundleSection` omits every `api_key` and the `mercure_*` set, a trigger travels without its token, and a notification target without its secrets. |
| Encrypted settings file | No | It carries every key, token, and the password hash for a move to a new installation, sealed with AES-256-GCM under the user's password. See [SETTINGS.md](SETTINGS.md#sealed-files). |
| System backup | No | It carries the whole config.json, keys included, on purpose. |
| Support export | Yes | A copy of the database and its task logs with the credentials stripped, and every stored key, token, and secret replaced wherever text repeats it. |

Both support exports replace, wherever text repeats it, every value `StoredSecrets` reads as the export
starts: each connection's API key, each password a person wrote into a connection's address, `base_url`,
`web_url`, or `properties_json` as the user information of a URL, each API token with the triggers' tokens, each value a notification
target stores as a secret, every value of config.json whose key names a secret (the Mercure signing
keys, `mercure_jwt`, and an `api_key` an older layout kept there), the secret part and the signing key
of the Plex provider's key file `runtime/plex-provider.json`, the claim code while one waits, and
each login token a metadata provider issued, which `runtime.db` keeps in `metadataprovider_tokens`.
Each is replaced in every form Tabularr writes it: as it is, URL-encoded both ways, escaped for JSON
with and without escaped slashes and Unicode, escaped once more for a JSON document kept as text
inside another, and escaped for HTML. A log line or a stack trace that cut a value short before
"..." or "…" loses what it kept of it, from its eighth character on. Two things are still not
searched for, so text keeps them unless their shape gives them away: a value shorter than 8
characters, because a value that short also turns up in file names and titles, and replacing it
would change ordinary text; and a key that was replaced and is no longer stored, because nothing on
the machine holds it, and keeping a copy of every old key to search for would keep the secret the
replacement retired.

A backup is not shareable. Restoring one returns the installation to what it was, so
`ConfigRestoreSection` carries every connection's API key, as Sonarr, Radarr, and Plex do with
`config.xml` and `Preferences.xml`. That makes the file a user would naturally reach for the
one file they must not send. Settings → Backups says so in a warning beside the backup
buttons.

`App\Backup\SupportExport\SupportExportService` fills that gap. It runs `VACUUM INTO` to make
a copy, hands the copy to `SupportExportSanitizer`, and gzips it into `<data root>/support`.
The `export-support-database` task launches it from the button on Settings → Backups, and each
run replaces the previous export.

An export is two files and a user sends both. `VACUUM INTO` copies one schema, and the
per-run detail a support request is usually about lives in runtime.db, attached as schema
`runtime`: `job_logs`, `job_files`, and `job_data_groups`. Exporting only `main` would ship
`jobs` rows whose log output the recipient cannot see. The runtime database is copied the
same way into `…_runtime.db.gz`, which is megabytes beside a library measured in gigabytes.
The second copy is best-effort, so a connection with the schema unattached, or a copy that
fails, costs a warning in the log and a library-only export rather than a failed run. The
runtime copy's text runs through the three redactors again, which covers lines written before
they existed. `UrlRedactor::redactText()` also matches a credential in a header, in JSON, in XML,
and in an assignment under the names the services use, a Discord webhook's path, this app's own
API tokens, and a JWT.

`SupportExportSanitizer::REDACTIONS` and `PURGED_TABLES` are the contract, in one readable
block:

| Table | What the export holds |
| --- | --- |
| `connections` | `api_key` emptied |
| `api_tokens` | `token` replaced with `redacted-` and the row ID |
| `users` | `password_hash` emptied, the username kept |
| `notification_targets` | `secrets_json` emptied, which holds each target's address, headers, tokens, and signing secret |
| `system_backups` | `config_json` and `config_settings_json` cleared, because every backup row embeds a full config.json |
| `login_attempts` | Emptied, because every row is an address that tried to sign in |
| `trigger_refusals` in runtime.db | `accepted_address` cleared, because it is where another app called from |
| `events` in runtime.db | The public address of a refused call or a failed sign-in replaced with its stand-in |
| `metadataprovider_tokens` in runtime.db | Emptied, because every row is a live login token a metadata provider issued |

The log keeps the whole address of a failed sign-in, a lockout, and a refused API token, because
fail2ban reads it, and so do the Events rows. Neither export does. `AddressRedactor::redactForSharing()`
gives each such public address a stand-in, `[address 1]`, through one `AddressStandIns` per export, so
the same caller reads the same in both files of a support export and through a support log, and
nothing links it to another export. A support log that starts inside a line drops that line, because
half an address is recognized by nothing. The live rows and `app.log` are not changed.

`MESSAGE_COLUMNS` names the columns of the library database that hold a message no log line
redacted, such as a task's error, and `HOST_COLUMNS` the columns whose value is a host: the machine a
background service runs on, the host in a dismissed relay warning, and the server of a mount inside
a library, which is in runtime.db. A host there reads `[host]` when its name is public.
`SupportExportSanitizerTest` walks the library schema for a column whose name says that it can hold
an address, and fails on one that is neither redacted nor listed with a reason. A file path keeps the
server a share names, because paths stay.

A second barrier stands behind the lists, because a credential is found by its shape only when
something around it says it is one, and a service's answer can repeat a key bare: Bazarr refused a
settings change with words that held its 32 hexadecimal key, which went into an Events row. Before
the lists clear anything, the sanitizer reads the copy's own stored secrets into `StoredSecrets`:
every connection's `api_key`, every `api_tokens.token`, which takes in the triggers' tokens, and
every string in `notification_targets.secrets_json`, with the credential after the scheme of a
header such as `Bearer` and the long parts of an address, such as a Discord webhook's token. It then
replaces each value wherever it stands in any text value of the copy, in each of the forms listed
above. The login tokens of the metadata providers come from the live `runtime.db` before either copy
is cleared, so a library row that repeats one loses it too. The runtime copy gets the same values,
and the ones the live library database holds once that copy is taken, because a key saved in between
can already be in a task log. A value shorter
than 8 characters, or a part of an address shorter than 16, is left out, because a value that short
turns up in ordinary text by chance.

The library copy of a library of 138,000 files holds about 16 million text values long enough to
hold a stored value, so its pass asks SQLite to send PHP only those and answers with one search
pattern per 200 forms. On such a copy it took about 11 seconds of an export of about 57, where
comparing each value with its replacement took about 17.

The support log export reads the same values from the live library database. When that database
cannot be read, the archive is still written, because a broken database is when the logs are needed
most, and its header and the task's closing line say that only credentials with a shape were removed.

A connection's public host in `address`, `web_url`, and `properties_json` becomes its name, as
it does in the logs, and the names come from the copy's own rows. A password written into one of
them as the user information of a URL is replaced first by its shape, so one shorter than 8
characters, which the search for stored values passes by, leaves too. Private addresses,
usernames, and the rest of `connections.properties_json` stay, because an export nobody can
debug with is not worth sending.

Three things make the redaction hold:

- The copy itself is made with `secure_delete` on for the live connection's `main` schema,
  whose setting the `VACUUM INTO` target takes whichever schema it copies, and the previous
  setting is restored after it. Without it the copy builds each page in a buffer that held
  earlier rows while its tree grew, and the unused space of a finished page keeps them, out
  of reach of anything the sanitizer clears.
  `SupportExportServiceTest::testTheArchiveHoldsNoClearedSnapshotInItsUnusedPageSpace()` seeds
  enough backup rows to split pages and searches the delivered bytes.
- `PRAGMA secure_delete=ON` runs before the writes. Clearing a large value frees its overflow
  pages with the content intact, so the file would read clean while still carrying the key in
  slack space. A closing `VACUUM` would also fix it, but the copy has just come out of
  `VACUUM INTO`: on a 5.86 GB library it reclaimed 110 KB while rewriting all 5.86 GB and
  spilling a 993 MB journal.
- `SupportExportSanitizerTest` walks the real schema of the library database and of
  runtime.db, and fails the build on any column whose name matches
  `/(token|api_?key|password|secret|credential)/i` and is neither redacted nor listed, with a
  reason, in the test's `NOT_SECRETS`. A sanitizer is only ever wrong by omission, and the
  omission arrives later in someone else's migration. `process_leases.instance_token`, a
  per-process leader-election nonce, is one such allowlisted column. A companion test walks
  `SettingsRegistry::definitions()` with the same pattern, because a secret-shaped setting
  would ship inside `app_settings` where a column-name walk cannot see it.

## Settings files and backups from somewhere else

A settings file and a restored database carry values no page checked, and either can come from
another person. The import and the restore check them, so a file cannot send this install's keys
away, start work by itself, or stop a page. [SETTINGS.md](SETTINGS.md#the-settings-bundle) holds
the import's rules in full.

- A connection keeps its stored key only while the file keeps its address, port, SSL, and base
  path. A row that moves it arrives switched off with no key, and a row that gives it another type
  is skipped. The report names both.
- A connection keeps what this install permits the app to change on it, from a settings file and
  from a backup alike, and the restore names each connection it leaves off.
- A plain file starts no work. A schedule, trigger, or tag rule it adds or changes arrives turned
  off, and so does everything that uses a task preset it changes. Import Complete lists each one. A
  schedule for a task this install lacks, or under the interval floor, is refused by name. A
  sealed file keeps its switches, because opening it takes the password it was sealed with.
- A value must fit its setting's type and bounds, and every read holds a stored number inside
  them, so a restored database cannot stop a page.
- A Web URL with a scheme other than http or https is dropped, and a title tag's color must be one
  the picker offers, because it becomes CSS. A preset passes the checks
  [A preset from somebody else](#a-preset-from-somebody-else) names.
- A tag rule whose conditions cannot be read is left out by name, and one already stored fails
  alone, so Sync Title Tags runs the rest.
- A trigger takes its ID only in the shape the app writes, and only while no trigger here holds it.
- A section that is not the list an export writes is not read, and the dialog counts everything an
  import applies.
- Backup retention deletes only a `.db` or `.db.gz` directly in the backup folder that is neither
  live database, whatever a restored row names, as
  [DATABASE_RESTORE.md](DATABASE_RESTORE.md#retention-deletes-only-backups) says.

## Secrets and git

Two generated per-machine files hold live credentials, and neither is tracked:

| File | Holds | Source of truth |
|------|-------|-----------------|
| `Caddyfile` | The Mercure publisher and subscriber JWT keys, inlined | `Caddyfile.template` with placeholders, and config.json, through `php bin/render-caddyfile.php --write` |
| `config.json` | The same Mercure keys, and every Servarr, Plex, and Jellyfin API key | Per machine, created from `src/Config/.config.json.template` |

`TrackedFilesCarryNoSecretsTest` is the ratchet. It fails the build if either path becomes
tracked, or if any tracked file carries a rendered `jwt`, `publisher_jwt`, or `subscriber_jwt`
value. It is shape-based rather than value-based, because a test that searched for the real
keys would commit the secrets it guards.

## Lockout recovery

1. Open the active config.json, which is `{data root}/config.json`, meaning
   `<app>/data/config.json` unless `TABULARR_DATA_DIR` moves the root.
   [DATA_DIRECTORY.md](DATA_DIRECTORY.md) has the rules, and the startup banner's
   `Config File:` line prints the exact path.
2. In `global_config`, set `"security_authentication_method": "none"`.
3. Save.

A restart is required. `ConfigSettingsHydrator` re-reads the file only when the `CONFIG_GLOBAL`
cache version moves, and a hand-edit does not move it. A `.deb` install still asked for a
sign-in 300 s after the edit, and stopped asking at the first request after a restart, on
2026-11-06. A config write by the app also applies the edit, but a locked-out user cannot
make one.

Then reach `/settings/security` and set a working username and password.

Authentication enabled with no account is a fail-closed state rather than an open one. The
guard refuses every request with `503` and logs the recovery procedure at error, because
falling open here would turn a typo into a public app. The Security page will not create
that state, as [Settings](#settings) says. Reaching it means config.json was hand-edited or
copied onto a new database, or `bin/restore-backup.php --new-database` built a database with
sign-in turned on, and that command prints these steps.

`App\Web\Security\SignInWithoutAccount` holds the steps once. A page navigation gets them from
`App\Web\Services\NoAccountPage`, through layout-gate.php, with a link to the guide's "If you
are locked out" and no path on the server, because anyone who reaches the address reads it. A
script or an HTMX request gets the same words as JSON. The guard's line goes through the Logger
to app.log only, so the start also writes the steps through `BootError`, with the path of the
config.json it read, once per launch under the `sign-in-without-account` launch latch. That is
the line a person finds in the system journal, a container's log, or the Windows supervisor's
log.

### The database recovery page

The account lives in the main database, so a start held at a damaged or missing database
cannot check a sign-in. `App\Web\Services\DatabaseRecoveryGate` answers instead, and only while
`Bootstrap` holds the start, so a healthy install has no such route. The network gate applies
first. A form token in the page stands in for the CSRF token. With sign-in turned on, every
choice also needs a recovery code written only to `runtime/database-recovery-code` on the
server, so making one proves the person can read the server's files. A path that passed the
network gate only because it carries its own token, such as a webhook, gets a short JSON answer
instead of the page, because the page names server paths. The page names those paths, the SQLite
error, and the log file only to a visitor `MigrationGateVisitor::mayReadDetails()` lets read them,
one on this computer, one that sign-in lets in without credentials, or one whose session signed in
before the start stopped, and a failed choice tells any other visitor only that it failed. Five wrong codes replace
the code. The code is 10 characters from 32, about 2^50 values, and the cap makes guessing
start over.

*Start New Database* with sign-in turned on asks for a new username and password.
`App\Auth\RecoveryAccount` keeps the username and the password's hash in
`runtime/database-recovery-account` with mode 0600, and `App\Auth\RecoveryAccountInstaller`
creates the account at the first web boot on the new database, before the first sign-in
check, only when the database has no account. A restore discards the file. The plaintext
password is hashed in the request and never written. The page is the full flow in
[DATABASE_RESTORE.md](DATABASE_RESTORE.md#recovery-at-startup).

### The restore offer

An older version that starts on a `tabularr.db` or a `config.json` a newer version wrote offers to
restore the backup the update made, as
[DATABASE_RESTORE.md](DATABASE_RESTORE.md#going-back-to-an-older-version) describes. The account
lives in a database this version cannot read, so `App\Web\Services\RestoreOfferGate` cannot check a
sign-in, and it accepts the two proofs the first-run claim accepts, whatever sign-in is set to:

- a browser on this computer, as `LoopbackRelay::isOnThisComputer()` decides, which a relay or a
  proxy on this computer does not pass, or
- the recovery code from `runtime/database-recovery-code`, which `DatabaseRecoveryCodes` writes only
  to the data folder and never into the page, with five wrong codes replacing it, as on the recovery
  page.

Reading the code proves the person can read the data folder, which only the account that runs
Tabularr, an administrator, or root can, and anyone who can read it can already replace the database
by hand, so the offer gives a visitor nothing they could not do. A visitor anywhere else is asked for
the code, sign-in on or off. The network rule and the host-name check apply first, the form token in
the page stands in for the CSRF token, and a confirmation also needs the box that says what is lost.
The page names the backup folder and the reason a restore failed only to a browser on this computer.
A restore moves the newer files aside and deletes nothing, so a wrong confirmation is undone by
installing the newer version and moving the files back.

### Refused by the network gate

A user refused by [Network access](#network-access) has three ways back in:

- Connect from the local network, where every device is served.
- Open an SSH tunnel to the server. It reaches the app from `127.0.0.1`, which is local, so it
  needs no edit. With the default port, run `ssh -L 7676:127.0.0.1:7676 user@server` and open
  `http://127.0.0.1:7676/`.
- Edit `global_config` in the same config.json. Add the network you connect from to
  `security_allowed_networks`, or set `"security_network_access": "anywhere"`. Anywhere serves
  a remote browser only while a password is set.

The edit reaches a running worker on the terms of the steps above.

### Refused by the host-name check

A user refused under a name the app does not know opens it by its IP address, which every
install answers, and adds the name under Settings → Security, Allowed Host Names. Without a
browser, add the name to `security_allowed_host_names` in `global_config`, comma-separated.

## The Mercure hub

The hub is not `anonymous`. The URL is a fixed and guessable path on the same origin, and task
events carry real file paths, so the login gate keeping the URL off unauthenticated pages
would not keep anybody out.

The subscriber credential works this way:

- `App\Web\Security\MercureSubscriberCookie` sets an `HttpOnly` `tabularr_mercure_<suffix>` cookie,
  scoped to the hub's path, carrying a Mercure 1 access token that grants `subscribe` and is
  signed with the issuer block's subscriber key. The Caddyfile's `cookie_name` names the same
  cookie, and both read `App\Config\Deployment\MercureHubIdentity`. The suffix is
  `AppDataRoot::cookieSuffix()`, eight hex digits of the install, as the session cookie's is,
  so two installations on one host name keep a token each. The token lives
  `SettingsRegistry::MERCURE_SUBSCRIBER_TOKEN_TTL_SECONDS`, 3,600 s. The hub ends a
  subscription when its token expires and refuses the token after, measured on 2026-11-22
  against the bundled hub, so a cookie stops working within the hour.
- An open page keeps it fresh. `app/mercure-worker` asks
  `MercureHubIdentity::RENEW_PATH`, `/ui/session/live-updates-token`, every
  `SettingsRegistry::MERCURE_SUBSCRIBER_RENEW_SECONDS`, 1,200 s, and again before each
  reconnect, and the kernel issues a fresh cookie to that signed-in request as to any other.
  A refusal, as a 401, a 403, or any redirect, closes the socket and stops
  the reconnects until a page loads again and a renewal is served before the socket reopens. A sign-out, a password change, or an ended session
  therefore stops live updates within an hour, on every browser that held the cookie. The
  renewal does not count as use of the app, so an open tab keeps no worker from its idle
  release and no session from its idle timeout.
- `WebKernel` issues it to an authenticated request only, and never from
  `WebRuntimeBootstrapper::beginRequest()`, where the other per-request globals are set. That
  runs before the gate and would hand a live subscription to an anonymous visitor.
- Passing `AuthGuard` is not the same question. `PublicRouteRegistry` names paths the guard
  allows to anybody, such as `/login`, `/api/health`, and `/api/v1/*` with a token, and none of
  them carries a session. `AuthDecision` carries `authenticated` beside `allowed` for this: a
  live session, the `none` method, and a Basic credential set it, and a public path does not.
  `KernelMercureCookieTest` asserts both directions.
- Sign-out clears it, so a signed-out tab cannot keep a subscription alive on a cookie nobody
  revoked.
- It is a cookie rather than an `Authorization` header because `EventSource` cannot set
  headers, and this is the mechanism Mercure documents for browsers.

`App\Realtime\Mercure\MercureJwtSigner` is the single authority for minting all three token
kinds, publisher, presence, and subscriber.

### Verified against a real hub

FrankenPHP bundles Caddy and runs on Windows, so the hub side is checked against a real hub on
a development machine. [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md) has the harness recipe. The
run on 2026-10-21 used FrankenPHP 1.13.2 with Mercure 1.1.4 and the rendered `mercure` block:
the issuer block with both keys, the pinned audience, the cookie name, `subscriptions`, and no
`anonymous`.

| Request | Result |
|---|---|
| Subscribe, no cookie | `401` |
| Subscribe, the hub cookie, on any host name | `200` `text/event-stream` |
| Subscribe, the token in the 0.x `mercureAuthorization` cookie | `401` |
| Subscribe, token signed with the publisher key | `401` |
| Subscribe, token with another `aud` or `iss`, no `exp`, or typed `JWT` | `401` |
| Subscribe, 0.x `topic=` parameter | `400` |
| Publish, publisher token | `200` |
| Publish, subscriber token | `401` |
| Presence API, `/subscriptions/exact/{topic}`, subscriber token | `200`, lists the live subscriber |

A task launched from a page in headless Edge 155 delivered its four events to that page
through the SharedWorker, authorized by the cookie alone. The wrong-key and wrong-audience
rows make the rest meaningful. Without them a `200` would not tell a hub that validated the
token from a hub that waves everything through.

A cross-origin hub is the exception. A cookie reaches a same-origin hub only. If
`mercure_subscribe_url` points somewhere else the cookie is not attached, and the hub needs
`anonymous` or another mechanism. `MercureSubscriberCookie` logs a warning rather than
claiming to have secured something.

## The container starts as root, and the app never runs as one

The Docker image declares no `USER`, so PID 1, which is tini, is root for the life of the
container. That is the price of `PUID` and `PGID`. Adopting the uid an operator's storage
already uses means editing `/etc/passwd` and taking ownership of the data root, and a process
that has already dropped can do neither. `docker exec` without `-u` therefore lands as root,
and anything written into `/data` that way is root-owned and cannot be rewritten by the app.

Four things bound the privileged window:

- `deploy/docker/entrypoint.sh` spends its prologue privileged, validating the IDs, refusing
  `PUID=0`, remapping the account, and chowning the data root. It then re-execs itself under
  `setpriv --reuid --regid --inh-caps=-all --bounding-set=-all --no-new-privs`, with
  `--clear-groups` or with the groups `--group-add` gave the container. Everything below that
  line, the app and every worker included, is unprivileged with an empty capability bounding
  set, and that survives into every child. A re-executed entrypoint that is still root stops
  with a fatal error.
- The `HEALTHCHECK` drops the same way, because Docker runs it as the image's user rather
  than the entrypoint's.
- `PUID=0` is refused. A prologue whose license to be privileged is that it ends in a drop
  must not be handed root as the thing to drop to.
- The check that matters is which uid owns the server process, read with
  `stat -c %u /proc/<pid>`, rather than whether the image sets `USER`. `verify-install.sh` T22
  to T24 read it out of `/proc`.

The alternative is supported and is the stricter posture. `user:` or `--user`, or a NAS "Run
As" field, starts the container as that uid with no privileged window at all, at the cost of
the data root having to arrive owned by it, which is T21.

## The server's admin endpoint is a socket only its owners open

Caddy's admin endpoint loads a whole configuration into the running server and stops it. It
listens on `runtime/admin.sock` in the data root, a Unix socket with mode 0600, and on no TCP
port. A TCP listener on loopback answers every account on the computer and every request the
app sends, so the endpoint never has one.

- On Linux and macOS the socket belongs to the service account, and mode 0600 refuses every
  other account.
- On Windows the socket takes its ACL from the data root, which is SYSTEM, Administrators, and
  the service's own account on the Service shape, so a standard account is refused.
- `frankenphp stop --config` and `frankenphp reload --config` read the socket from the
  Caddyfile, which is how `deploy/run-app.ps1` and the systemd unit reach it.
- A data root whose socket path would pass 103 bytes, the longest every platform accepts,
  renders `admin off`. A reload then restarts the server and a stop ends its process.

`CaddyfileRendererTest` pins the rendered line, and `verify-install.ps1` checks it on an
installed machine.

## The Windows service runs without administrator rights

A new Service-shape install runs as `NT AUTHORITY\NetworkService`. The web server, the task
workers, and every tool they start hold no administrator rights, so a request that reaches code
on the server cannot change the program folder, another user's files, or Windows itself.

- `post-install.ps1` passes the account to `install-service.ps1` for a service it registers
  new. The script turns on the service's own SID and grants that identity,
  `NT SERVICE\tabularr`, the data root, Modify on each local folder `config.json` names that
  does not already let it change files, and List folder on each folder above one of those
  that refuses a listing, through `grant-library-folders.ps1`. Another program running as
  NetworkService is granted none of it, and cannot stop the service.
- A library folder whose path holds a link is granted where the path leads, as a linked data
  root is. A link a standard account made on that path stops the grant and is named in the
  install log, because that account chose the folder the service would be let into.
- A grant on a folder above lets the service read the names, sizes, and dates of what that
  folder holds, never a file's contents. Removing the service takes back every grant Setup
  recorded. NETWORK_STORAGE.md "The service's own identity" lists them.
- The account reaches a share as the machine account, as LocalSystem does.
- A service an update keeps stays on its account.
- The in-app updater cannot start an installer from this account, so it asks the tray icon of a
  signed-in person to start it, as it does for any account that is not an administrator. See
  "Updates from a service that is not an administrator".
- A local folder named after Setup ran, such as one under a user profile, refuses the
  account until Setup runs again. The app names each such folder and Setup's repair where the
  user looks, as NETWORK_STORAGE.md "The account a new service runs as" describes.

`WindowsServiceLibraryGrantTest` runs the grants and their removal on folders it makes and pins
the wiring. `WindowsServiceAccountTest` pins the identity's SID and the SID type's place
before the start.

## Only administrators change a Windows install's programs and data

Setup and the service run the scripts and programs in the program folder, and the service
reads its secrets from the data root, so no other account may change either.

- `lock-program-folder.ps1` runs from Setup's own temporary folder at the start of
  `PrepareToInstall`, before anything runs from the program folder or lands in it. A folder
  that only administrators own and change is left as it is, so a Program Files install is
  untouched. Any other folder, such as `C:\Tabularr`, which inherits the drive root's
  entries, becomes Administrators' with all it holds and gets Program Files' entries: SYSTEM
  and Administrators full control, Users and app packages read and run.
- Setup runs no installed script, and not the installed PHP for the downgrade check, from a
  folder it found open, since those files may have been changed. It installs nothing into a
  folder it cannot close.
- An open folder that holds a link, a junction, or a folder Setup cannot list is one Setup
  cannot close, and it stops with the folder unchanged. `icacls /T` follows a junction into
  the folder it names, so closing the folder would hand that folder to Administrators and
  reset its entries to its parent's.
- A folder above the program folder that another account owns, or may delete or rewrite, lets
  that account move the program folder aside and put its own in its place. Setup writes a
  warning to its log for each one and installs anyway, so Program Files or a folder directly
  on a drive is the safe choice.
- `lock-data-root.ps1` also runs from Setup's temporary folder in `PrepareToInstall`, right
  after the program folder's check and before anything is stopped or copied. A data root that
  another account owns and that holds a link, a junction, or a folder Setup cannot list, or is
  one itself, stops Setup with the folder and each link named. That account chose where each
  link leads. So does a link a standard account made anywhere in the data root, which the
  close below would refuse after the file copy.
- The same script then runs again with `-Prepare`, last in `PrepareToInstall`, once the
  downgrade check has passed and the running app has stopped, and still before any file is
  copied. It creates the data root and its `logs` and `runtime` subfolders closed to every
  account but SYSTEM and Administrators, and closes an existing root the same way. Without it
  the root `[Dirs]` creates keeps `%ProgramData%`'s entries, which let every local account
  create files and links in it, for the whole file copy, and an Administrators-owned root then
  keeps whatever they put there. The close may remove the running app's own grant, which
  `post-install.ps1` grants again, so a Setup that stops earlier leaves the app its access. It
  refuses, creating nothing, the same links the check does, in case one was planted since the
  check.
- `post-install.ps1` runs the installed `lock-data-root.ps1 -Close`, which makes Administrators
  own a data root that another account created, with everything in it. An inheritable OWNER
  RIGHTS entry holding Read permissions alone leaves any owner of a file in the data root only
  the right to read its entries. The service owns every file it writes, so without that entry
  another program running as Network Service could rewrite the entries of `config.json` and
  read it.
- After the close, `post-install.ps1` gives local users read on `runtime\startup`, the one
  folder in the data root anyone else may open, and on what it holds. It holds the startup
  problem the installer and the supervisor write, which the tray, the window, and Start read as
  whoever is signed in. A report written there inherits that entry, so no writer changes an
  entry. OWNER RIGHTS refuses that change to the Desktop shape's own account, which writes the
  report there. A link in that place is left as it is. Any of those accounts may hold the
  report open, which keeps it from being replaced or removed, so the supervisor writes a
  `served` marker beside it once the server binds, and every reader ignores a report older
  than the marker.
- The close works folder by folder and never with `icacls /T`. A folder's own items are named
  by icacls's wildcard, which changes a link itself and never what it names, and a folder is
  listed only after its items are closed, so no other account can swap one of them for a link
  first. The root's own owner, inheritance, and grant calls pass `/L`, which acts on the root's
  entry and never a link's target, and the close tests the root for a link once more right
  before it reads what the root holds, so a root swapped for a link mid-close is left untouched.
- `-Prepare` and `-Close` leave a data root an earlier close finished as it is. SYSTEM or
  Administrators own it, it inherits nothing, and it holds only the close's entries and the
  grant of the app being installed: `NT SERVICE\tabularr` full control, or Modify for the
  Desktop shape's account. Only those accounts can change an entry in it, and the close,
  which rewrites the entries of every file, takes minutes with a large artwork cache. The
  close makes the root's OWNER RIGHTS entry inherit only once it has reset every item, through
  a call that writes the root alone. A Setup stopped in the middle of its walk leaves a root
  the next close walks. So does a root with another account's grant, or with an item directly
  in it that has entries of its own or none. Setup writes a grant a folder already carries no
  second time, because that rewrites every file too. An item directly in the root with an entry
  for an account the root gives nothing, which one moved in from another folder keeps, has the
  root closed again as well. Windows drops an OWNER RIGHTS entry when a folder's owner changes,
  so a root another account owned meanwhile has lost the mark.
- A link another account made, as the root or anywhere below it, stops the close with the link
  and that account named and nothing changed, because the service would otherwise use it.
- A link to a folder an administrator made below the root, such as `databases` as a junction to
  `D:\TabularrDatabases`, has the folder it leads to closed as the root is, and refused for the
  same reasons as the folder a data root link leads to. A link in that folder counts as one
  below the root. A finished folder is left as it is on an update, and the service's own
  identity and the Desktop shape's account are granted it. A link that leads back into the data
  root has nothing more to close, and one to a folder that holds the data root stops Setup.
  Nothing outside the folder changes. The link itself stays, and so does a symbolic link to a
  file, with the file it names.
- Where a link below the root leads to a library, to a folder that holds one, or to a folder
  inside one, Setup changes no entry, and logs it. It closes nothing there, grants the data root's
  entries to no account there, and lists nothing below it. The link's own entries are closed with
  the root's, as every link's are. The libraries are the paths `config.json` names, each compared
  as it is written and where it leads. A link that leads nowhere is compared by the folder it
  names, so a library on an unplugged drive stops nothing. With a `config.json` that cannot be
  read nothing shows where the libraries are, so every linked folder is left. A library folder
  keeps the grant every library gets, and a folder Tabularr stores data in there has whatever
  permissions the library has. A link a standard account made is refused as before.
- A data root that is a link an administrator made, such as a junction to `D:\TabularrData`,
  is the folder it leads to, read by the final path Windows opens, when that folder carries the
  entries an earlier close gave it: SYSTEM or Administrators own it, it inherits nothing, both hold
  all rights, and OWNER RIGHTS holds Read permissions alone. The link's owner alone does not show who
  chose where it leads. A folder without those entries stops Setup, also on a first install. To keep the data
  elsewhere, let Setup make the folder, stop the app, move it with its permissions, as `robocopy /E
  /COPYALL` does, and make the link. The close gives the link itself to SYSTEM and Administrators,
  and lets Users read it, so it leads there until an administrator changes it. The app's account
  looks the link up on the way to every file. The check, `-Prepare`, and
  `-Close` treat that folder as the data root: a link a standard account made in it stops
  Setup with each link named, and the close gives it the root's entries. A folder on a second
  NTFS volume otherwise keeps the volume's own entries, which give Authenticated Users Modify.
  The service's own identity and the Desktop shape's account are granted that folder too,
  since a grant on the link itself reaches nothing in it.
  A link a standard account made on the way to that folder stops Setup too, because that
  account chooses where the root leads. A link to the root of a drive or share stops Setup,
  since closing it would close everything on it. So does a drive mounted in a folder, as the
  data root or behind a link, whose own permissions Windows does not show under that folder's
  path. A folder Windows keeps for every program, such as `C:\Windows` or `C:\ProgramData`, stops
  Setup too.
- A folder above the one a data root link leads to, or above a link on the way, stops Setup
  when another account owns it or may move it. Moving it takes the right to delete it, to
  delete what it holds, to change its permissions, or to take ownership. That account could
  otherwise rename the folder while the app is stopped and make its own, with its own
  `config.json`, where the link leads. The top level of a drive or share cannot be renamed,
  so the right to delete it does not count there. A folder whose permissions Setup cannot
  read counts as one such, and so does a drive that keeps none, such as exFAT. Setup names
  each folder and account, and asks for a folder directly on the drive, such as
  `D:\TabularrData`, or for that right to be taken away. A second drive's default permissions
  let every signed-in account rename a folder such as `D:\Apps`, but not `D:\TabularrData`
  once Setup has closed it. A drive mounted in a folder above is checked as the top level of a
  drive too.
- A link that leads nowhere stops Setup too, because another account could make the folder it
  names once Setup has finished. A folder on an unplugged or locked drive counts as nowhere.
- Every refusal above but a link planted after the first check comes before Setup stops the
  app. A refusal after that starts the service again. Setup writes each one, the program
  folder's and the downgrade check's included, to the file the in-app updater names, and the
  update task and the update card show it.
- The program folder only gets a warning for the same folder above it. Setup refuses a data
  root there because it would otherwise close another account's folder and start the app on it.
- Inno Setup's RedirectionGuard keeps Setup and what it starts out of a junction a standard
  account made, on Windows 10 22H2 and Windows 11. Earlier Windows 10 has no such guard, and
  `post-install.ps1` run by hand as SYSTEM has none either, so the scripts do not rely on it.

`WindowsProgramFolderLockTest` closes program folders it makes and pins the wiring, and
`WindowsDataRootLockTest` does the same for data roots.

### Deleting all data on Windows

`deploy/windows/installer/delete-data-root.ps1` deletes the data root for the maintenance page and
the uninstaller, elevated, once the app is gone.

- It deletes a file whose folder and name are Tabularr's, from one table, and a folder only once it
  is empty. The table is the list of the data root's names, `AppDataRoot::NAMES`, which every writer
  takes its name from and `php tools/data-root-names.php` writes into the script, so a new name
  reaches the deletion with the writer that adds it. Anything else stays, so a data root that leads to a folder other programs use loses
  nothing of theirs. `tasks` and `scripts` are the user's. A log is Tabularr's by its name and how
  its first line starts, also in a compressed one, and a tool folder by the record its install
  wrote.
- It follows the data root's own link, and a link in place of one of the folders in that table.
  An administrator must own the link, and the folder it leads to must carry the entries Setup's
  close writes, OWNER RIGHTS with Read permissions alone among them, which no other program writes.
- A link made since the last Setup leads to a folder without those entries. It is followed only when
  nobody but administrators and the app could have changed it, it leads there without another link,
  and it stands for `databases`, `logs`, `backups`, `library-lists`, `watch-history`, `exports`, or
  `support`. There only names of Tabularr's alone go, an empty folder stays, and a database folder must hold
  `tabularr.db`. Any other such link is named.
- It follows no other link, and not to the root of a drive or to a folder Windows keeps. A followed
  link goes once the folder it leads to is empty and gone. A folder where a library is carries none
  of Setup's entries, so a link there is followed under the second rule or named.
- Every folder is opened without following a link, and each thing in it through that folder's
  handle. A link's owner, entries, and target are read through one handle to the link, and Setup's
  entries through the handle the deletion then works with, so nothing swapped meanwhile leads
  anywhere else. A linked folder must still be at the final path the link led to.
- Each thing left is named with its path, and more than five in one folder by the folder. A folder
  the settings place outside the data root is named and not deleted. The message says that
  everything is gone only when the script says so and the data root no longer exists.

### Deleting all data on Linux

`deploy/delete-data-root.sh` deletes what Tabularr stored in `/var/lib/tabularr` when a person
runs the command a removal of the `.deb`, the `.rpm`, or the Arch package names. The removal copies it
to `/var/lib/tabularr-removed`, which only root can write, before the program files go.

- It deletes a file whose folder and name are Tabularr's, from the same table as the Windows script,
  which `php tools/data-root-names.php` writes into it, and a folder only once it is empty. Anything
  else stays and is named, and more than five such things in one folder are named by the folder.
- Root runs it, and it runs its deletions as the tabularr account through `runuser`, because the
  account owns everything in the data root and could replace any folder there with a link, so root
  deletes nothing below the data root. When the account is gone, it runs them as the user and group
  that own the data root through `chroot --userspec`, which takes the numbers of an account that no
  longer has a name, so root still deletes nothing below the data root when another account is later
  given those numbers. Root then deletes the data root once it is empty, with `rmdir`, which deletes no
  link, and the copy of the script, which it finds by its whole path, so a run started by a path
  relative to the current folder deletes as the account too.
- It follows no link. A link in the data root stays and is named, and a data root that is a link is
  left whole. A folder the settings place outside the data root is named, as the Windows script names
  it, and nothing in it is touched.
- A path it names shows each control character, such as a new line or an escape, as a question mark,
  so a file name cannot add a line to what it prints or change the terminal it runs in.

`LinuxDataDeletionTest` runs it on data roots it makes.

## The Linux service runs inside a systemd sandbox

`deploy/linux/tabularr.service` is one file, installed by both the `.deb` and the `.rpm`. It
runs the app as `tabularr` and sets the hardening directives this workload can afford:

| Directive | What it takes away |
|---|---|
| `NoNewPrivileges=yes` | A child can never gain a privilege the service did not start with, setuid binaries included. |
| `PrivateTmp=yes` | The service gets its own `/tmp`, so nothing it writes there is readable by another service and nothing another service left there is readable by it. |
| `ProtectKernelTunables=yes` | `/proc/sys` and friends become read-only. |
| `ProtectKernelModules=yes` | Module loading is refused. |
| `ProtectControlGroups=yes` | `/sys/fs/cgroup` becomes read-only. |
| `RestrictRealtime=yes` | Realtime scheduling is refused, so a runaway worker cannot starve the machine. |
| `LockPersonality=yes` | The execution domain is fixed, which closes a class of emulation tricks. |
| `SystemCallArchitectures=native` | Only the native syscall ABI is allowed, and a 64-bit server binary uses no other. |
| `UMask=0027` | A file the service creates in the data root is `0640` and a directory `0750`. |

The readings the runtime takes from `/proc/sys` and `/sys/fs/cgroup` still work, because
those two directives make them read-only rather than absent.

`SystemdHardeningDirectivesTest` asserts the set, because a hardening directive that goes
missing costs nothing visible.

Two things the service says are readable by every account on the computer, and the data root
stays closed. They are the unit's `Status:` line and `/run/tabularr/startup-issue.txt`, which the
desktop window shows. `run-app.sh` writes both from its own fixed sentences and, while a port is
held, from the port report, which names the port, its holder, and the path of `config.json`. The
output of the server and of `bin/provision.php` never goes into either, because it can quote a
setting, such as a database folder somebody wrote a password into. `LinuxWindowReasonsTest` and
`RunAppSupervisorTest` hold that. `NotifyAccess=all` lets a process of the service set the line
and the unit's other notifications, and it gives such a process nothing it did not have, because
it already runs as the account that can stop the server.

### ProtectSystem and ProtectHome are refused, with a reason

They are the two a reader reaches for first and the two this app cannot take. Media roots
live wherever the operator put them, often under `/home`, and the app writes into them. A
hidden or read-only `/home` makes a library there read as a library that vanished, and the
app reports missing media rather than a permission error, so the cause is invisible from the
symptom. The same test asserts their absence and that the unit still carries the reason.

### RestrictSUIDSGID is refused, with a reason

It refuses every `chmod` that sets the setgid bit. A group-shared library is `2775`, and a
folder the app creates in it takes that mode, so under the directive the new folder stays
`2750` and the other members of the group cannot write into it. Measured on Debian 12 with
systemd 252: `chmod 2775` on the new folder failed with "Operation not permitted", and
`chmod 0775` cleared the bit. `NoNewPrivileges=yes` still keeps a setuid file from raising the
service's own privileges. `SystemdHardeningDirectivesTest` asserts its absence too.

### UMask=0027 and library folders

The umask decides the mode of what the service creates in the data root, where the logs and
`config.json`'s hub keys and Servarr credentials live. Those stay `0640` files and `0750`
folders. A container's entrypoint sets the same umask, and closes the logs an earlier version
left `0644`, as PACKAGING.md "What a container's files allow" says. The databases, their `-wal` and `-shm`, and the backups are `0600` whatever the umask,
as [DATA_DIRECTORY.md](DATA_DIRECTORY.md) "Databases and backups" says.

A library is governed by its folders instead. What the app writes outside the data root takes
the group of the folder it lands in, a new folder takes that folder's mode, and a new file
takes the mode without the execute bits. A file the app replaces keeps the mode and group of
the file it replaces. `App\Core\Files\InheritedPermissions` is the rule and `FileTransfer`
applies it. A group or mode the service account cannot set is named in the task log and does
not stop the write.

| Library folder | What the app creates there |
|---|---|
| `2775`, group `media` | `2775` folders and `0664` files in group `media` |
| `0755`, owned by `tabularr` | `0755` folders and `0644` files |
| Any, replacing a file | The replaced file's mode and group |

The other apps that share a library therefore never join the `tabularr` group, and the umask
is never loosened. The service joins the library's group instead, with
`sudo usermod -aG <group> tabularr` and a restart, as the README's "Give Tabularr your media"
says.

## The update feed is signed

What an install is offered, and what Windows runs to install it, comes from one file on the
website. The app uses that file only when a release key signed it, so whoever changes it there, or
at any point on the way, chooses nothing.

- `UpdateFeedVerifier` checks the signature with OpenSSL against the two keys the build carries, and
  anything but a yes is a refusal. A build with no keys refuses every feed.
- A feed older than one already accepted from the same key is refused, so an old list cannot be
  served again to bring back a release that was withdrawn. The record is in the main database, no
  settings import writes it, and a feed is not used while it cannot be read or written.
- A key is shut out on each install once a feed signed by a newer one was accepted there.
- A refused feed offers and downloads nothing. The update card and a health issue say why.
- The installer's SHA-256 is inside the signed list, and `UpdateInstaller` checks it before the file
  has a name anything would run. The Mac app's update script also refuses an app that is not signed
  by the installed app's Developer ID team or that Gatekeeper does not accept as notarized.
- A Linux install that does not use the package repository gets commands from the update card,
  `HostPackageManager::appUpdate()`, that compare the download with the SHA-256 the signed list
  names before the package manager installs it. They start with `cd "$(mktemp -d)"`, because the
  file is checked and installed by its name, so the folder that holds it must be one no other
  account can write to, which keeps the checked file the installed one.
- The private keys are in no repository and no build, and each is locked by a passphrase.
  [PACKAGING.md](PACKAGING.md#the-release-signing-key) says where they are and how one is replaced.

Every download has a checksum in a signed list, and the guide
[Check a download](../site/content/guides/getting-started/check-a-download.md) says how to check one.
`UpdateFeedVerifierTest`, `UpdateServiceTest`, and `UpdateSigningKeysTest` hold this section.

### The root updater

A Linux package installs a program that runs as root, `deploy/tabularr-update.php`, so that the
app, which runs under the `tabularr` account, can have its package updated without holding any
right to change the program. The account can only ask.

- `tabularr-update.path` starts it when `/run/tabularr/update-request` appears. That folder is the
  runtime folder of `tabularr.service`, owned by the account with mode 0755, so only the account
  and root can write a request there.
- The request is read for a channel name and a random token, each held to a short pattern, and
  nothing else. A request that is not a plain file of a few bytes is refused, and the updater
  moves it out of the account's reach before it reads it.
- The updater asks nothing of the app. It reads the feed from the address `updates.feed_url` in
  `config.json` names, refuses while that is `off`, refuses an address that is not HTTPS,
  verifies the feed with the release keys the package installed and its own record of accepted
  feeds under `/var/lib/tabularr-update`, and installs only the channel's release, only when it is
  newer than the installed package. The worst a request can do is install the newest signed
  release on a channel, which is what Install Update offers anyway.
- The download goes into `/var/cache/tabularr-update`, mode 0700, so no other account can change
  the file between its SHA-256 check and the install. A mismatch deletes it and installs nothing.
  A release the package repository offers is installed from the repository, which the package
  manager checks with the repository's own key.
- The outcome is written into `/run/tabularr-update`, which only root can write, so the account
  cannot forge an answer, and it carries the request's token, so the app never reads an earlier
  answer as this one's.
- The task census stays in the app, as on Windows, because the root updater reads no database.
  An account that writes the request itself skips that check, which it could equally skip by
  stopping its own tasks, and the package's own scripts still take the backup before the update.

`RootUpdaterTest` and `LinuxRootUpdateTest` hold this section.

### Updates from a service that is not an administrator

A Windows service whose account is not an administrator, NetworkService among them, runs in session
0, where Windows shows no administrator prompt, so it cannot start Setup. The Tabularr tray icon
runs in each signed-in person's session and starts it there, with that person's Yes.

- The service downloads the installer and checks its SHA-256 against the signed feed, as every
  route does, into `runtime\updates` in the data root, and writes `runtime\updates\tray\request.txt`.
  post-install.ps1 lets INTERACTIVE read the update folder and create files in the `tray` folder,
  each of which only its creator, the service, and administrators may change, so a person can
  answer and can neither change the installer nor the request. A folder that is a link gets no grant.
- The tray reads names from the request, each held to a pattern, and joins them to the data root
  it was started with, so the request can point it at no other file. It opens the installer so
  nobody can change or remove it, checks it with the program folder's own `php.exe`, run with no
  php.ini because the data root's is the service's to change, `deploy/windows/check-update-file.php`, the
  release keys, and the certificate list, and starts it through the prompt while still holding it.
  The check takes the feed's address from the request, and passes only a feed one of the program's
  release keys signed that lists that version on that channel, newer than the installed one, with a
  Windows installer of that SHA-256. So the service's account can make a tray start nothing but a
  signed newer release, which is what Install Update offers anyway.
- The trays of two people ask one at a time, through a claim file only the first can create. Only
  a tray whose session is on a screen creates it, which is the session at the computer's own screen
  or a remote session that is connected, and not while it is locked, because a notification in a
  session that is disconnected or locked passes unseen. A tray in such a session answers that it
  waits, and asks once its person is back while the service still waits for answers. A tray whose
  session leaves the screen or is locked after it offered the installer and before its person's click
  takes the offer back within 5 seconds, closes the installer, and lets its claim go, so a tray on a
  screen asks next. Windows deletes the claim when the tray that holds it ends, so a person who signs
  out or closes the icon does not keep the next one from being asked. The 10 minutes the service
  waits count from its request, whoever asks.
- A click within the last moments of the 10 minutes is not lost. The tray writes `prompted` before it
  looks whether the request is still there, and the service takes the request away before it reads
  the answers a last time. So the click starts nothing, or the service waits up to 3 minutes more for
  Windows' prompt, which closes by itself after 2, and the task never says that nobody answered
  while Setup starts.
- An answer names the account that wrote it, and another account signed in at the computer could
  write a file that claims another name. The answers only tell the card what happened, and Setup
  starts only with a Yes at Windows' own prompt, so a false answer changes what the card says and
  nothing else.

`WindowsTrayUpdateTest`, `SetupFileCheckTest`, `TrayStartsUpdateTest`, and `TrayAsksOnAScreenTest`
hold this section.

## Dependency advisories are checked by one command

`composer security` runs `composer audit`, then `npm audit --audit-level=high`, then the same
npm audit over `tools/lint`, the lint toolchain with its own lockfile, and then
`tools/audit-desktop-crates.php` over `desktop/Cargo.lock`, the desktop window's crates. Composer
stops the list at the first non-zero exit and returns that status, so a PHP advisory hides the
reports after it until it is dealt with.

The crate audit fails on a vulnerable, unsound, or yanked crate and prints an unmaintained one. A
machine without cargo-audit, one that cannot fetch the advisories or ask crates.io about every crate,
and one with a cargo-audit configuration of its own fails it too, so a lockfile nothing read never
looks clean. The script lists the advisories a reading found out of reach, each
with its reason. Tauri publishes some advisories only in its own GitHub repositories, where
cargo-audit never reads them, so `DesktopCrateAudit::FIXES_OUTSIDE_RUSTSEC` names each one with the
first release of its crate that holds the fix, and a crate the lockfile resolves to an older
release fails the audit as well. A listed crate the lockfile does not name fails it too, because a
lockfile read wrong in part would otherwise pass that fix, so an entry leaves the list when its
crate leaves the window. An advisory of Tauri, wry, tao, or a plugin the lockfile names joins that
list when it is published.

It is not part of `tools/gate.php`. The PHP and JS audits fetch an advisory database, so on a machine
with no network they report nothing found, which looks the same as a clean result, and a gate
that answers clean while checking nothing is worse than no gate. `roave/security-advisories`
is a separate mechanism and does not replace it. That package refuses to install a
known-vulnerable PHP dependency, and it says nothing about the front-end tree.

## Known residual gaps

- On Linux and macOS mediainfo opens a local file that a media file names. What it reads there
  reaches nobody but the user, as the media info of the file that named it.
- A conversion, a join, or an extraction a task runs can fill the disk with its output until the task's
  time limit, or until the disk is full, when the tool fails and its output is deleted.
- On macOS and Windows no limit holds the memory of a media tool. Its time limit ends it.
- A host that goes on serving the last signed update feed, or serves none, hides a newer release. The
  card shows when the last check was, and the feed has no expiry.
- A database restored from a backup brings that backup's record of accepted update feeds, so a feed
  signed after the backup and withdrawn since would be accepted once more if the host served it.
- `/assets/*` is served by Caddy's `file_server` rather than by PHP, so it is public by
  design. Nothing secret belongs under `web/`, which is why the HTML design prototypes live
  under `docs/`. `web/` holds `index.php`, `router.php`, and `assets/` alone, and
  `WebRootHoldsNoNotesTest` fails on a note placed beside them.
- Under Local Network Only a remote client still reaches what Caddy answers without PHP.
  `/assets/*` answers `200` and the Mercure hub answers `401`, so a scanner can tell that this
  app listens on the port, although it gets no page, no form, and no data. Moving the address
  rule into the Caddyfile would make every save of the Security page a render and a reload.
- A browser keeps its Mercure subscription after it leaves the local network, until its
  token expires. The cookie's token is valid for 3,600 s from the request that issued it, and
  the hub checks the token and not the address. On 2026-10-25 a client given the cookie on the
  LAN subscribed from a public address and received the events of a task launched on the LAN,
  while the same client without the cookie got `401`. Task events carry file paths, so the gap
  shows more than progress. It is accepted. The cookie reaches only a device that was served
  on the local network, it lapses within the hour, and a renewal from outside the local
  network is refused under Local Network Only. Closing it entirely needs the hub to check the
  address, which moves access rules into the Caddyfile.
- A container runtime that relays connections from a private address makes the gate serve
  every client it relays. The shipped compose file and quadlet avoid both setups that do it,
  and [The address a container sees](#the-address-a-container-sees) lists them for a
  container started another way.
- With script tasks on, a signed-in user can switch on any file already in the tasks folder. The
  master switch is the decision to trust the people who can sign in with that.
- A folder listed under `tools.trusted_folders` runs whatever is in it, and a folder an administrator
  adds to PATH is trusted the same way. If the app's account can write that folder, so can a request
  through a task. Listing it is that decision.
- A Script notification target runs a file from the scripts folder whatever the master switch says.
  Only someone with access to the server adds a file there, and no web login can.
- A process on the same machine as a connected Plex, or a relay there, reaches the Plex metadata
  provider from that Plex's address, so a caller that runs there and holds the secret part shares that
  Plex's allowance and its rows in Recent Requests. A Plex on the machine Tabularr runs on shares them
  with anything else on this machine, and with a relay on this host that adds no forwarded header.
- A relay on this host that adds no forwarded header, such as `netsh interface portproxy` or
  `socat`, makes every visitor it carries read as this machine. Settings → Status warns with
  `security.loopback_relay` once a visitor asks for a host or port that is not this computer's
  own, which a relay to another port or from another machine does, or for one of its network
  addresses. A relay whose visitors ask for this computer's host name and the app's port raises
  nothing, and neither does a relay to the app in a container. The desktop opener refuses a
  visitor through a relay `LoopbackRelay` spots. Through one it cannot spot, the opener opens a
  library file on this desktop for a remote visitor who is signed in. It opens only a
  folder or a media, subtitle, image, or text file, so what plays is a media file in the user's
  own player. Put a proxy that sends a forwarded header in front of the app, and list it in
  Trusted Proxies.
- Source NAT on a router, also called NAT loopback or hairpin NAT, hands the app the router's
  LAN address for every visitor it forwards, so each one reads as local. Nothing in the request
  marks it, so no warning can. The guides name it beside the port forward.
- Under Local Network Only with Disabled for Local Addresses, a visitor through a relay on this
  host that adds no forwarded header, such as `socat`, `ssh -R`, or `netsh interface portproxy`,
  reads as this computer when it writes `Host: localhost` or this computer's name with the
  app's port. The relay warning sees nothing, and the visitor skips sign-in. A browser cannot
  write that header, and a script can. No code can tell such a visitor from a program on this
  computer. Run no such relay to the app's port, or put a proxy that sends a forwarded header
  in front of it and list it in Trusted Proxies.
- On Windows a folder field that names a share on another computer, such as `//nas/media`,
  makes the server sign in to that computer as the account it runs as when it reads the path.
  Under the Desktop shape that is the signed-in user's account. A library path, a Copy, Move,
  or extraction destination, and a work folder can each name one, and each shows a warning
  that names the computer. Naming a share is the decision to trust the computer that holds it.
- FFmpeg and ffprobe open a library file with their own defaults, which refuse a playlist,
  concat list, or reference movie that points at a file outside it, and read it only as one of
  the formats `ToolInputFormats` lists. The app passes no option that loosens them, and
  `MediaToolSafeDefaultsTest` keeps it so. MediaInfo follows what a file names, which the first
  gap above covers. A flaw in a tool itself is fixed by updating the tool from Media Tools.
- Loopback and the LAN stay reachable from a notification target and a connection, because
  Servarr, Plex, Apprise, and ntfy on the same host or the LAN are the ordinary setup. A
  signed-in user therefore reaches any service on this computer or the LAN on a port other than
  the app's own.
- A reverse proxy on this computer that serves the app on another port is reachable through
  loopback on that port, because the app cannot tell the proxy from another local service.
- In a container, the app's port published on the host is reached through the host's address,
  which the container does not know as its own.
- Behind a proxy set for the server, the check judges the addresses this computer resolves a
  name to, and the proxy resolves the name again on its own. A name that resolves differently
  for the proxy, through its own DNS or a record that changes between the two lookups, reaches
  what the proxy resolved.
- The check runs once the connection is made, so a refused address receives the connection and
  no request byte.
- A CLI script an administrator runs by hand on Linux or macOS reads no php.ini, so PHP's URL
  reads are on in it unless `PHPRC` names `deploy/php.posix.ini`. The supervisor, the systemd
  unit's reload, and the `.deb`, `.rpm`, and Arch install scripts each name it.
- The Test button and the deliveries page say whether an address on this computer or the LAN
  answered, refused, or timed out, so a signed-in user can tell which of those ports are open.
  The outcome of a test is what the button is for.
- The `bin/*` CLI scripts authenticate nothing. Anyone with a shell on the machine runs tasks
  as the app user, and shell access is already everything.
- The refusals that answer before the network rule can be read reach a remote client too: the
  startup failure page, a config.json from a newer version, and a database under its old file
  name. They name no folder except to a browser on this computer that asks for a loopback name, as
  `LoopbackRelay::isOnThisComputerBeforeSettings()` decides, and they carry no form.
- A wrong claim code counts toward the sign-in ceiling across addresses, and a fresh install
  knows no browser, so 100 failed sign-ins or claim codes in 15 minutes stop every claim until
  the window passes. A fresh install answers only the local network, so only a client there can
  keep it waiting.
- A junction on a file server whose target lies outside the share is followed by the server, so
  the client sees the folder behind it as a plain folder of the share, under the link's own
  path. No check on the client can tell, and an edit in place there lands outside the share.
  Whoever can create a junction on the server can already write where it points.
- On Windows a reload in the desktop window, or a page navigation to the app, during the gap
  while the server restarts and another program holds its port sends its request to that
  program with the session cookie. WebView2 sends it about 5 ms before the window refuses the
  navigation, so the window loads nothing from that program and gives it no command, and that
  program's account receives a session for the app. A browser tab reloading in the gap sends the
  same request, which no app can stop. It matters on a computer other accounts use.
- An API token never expires unless its maker chose a date, and it is stored and shown again as
  it is, as [API tokens are stored in plaintext, deliberately](#api-tokens-are-stored-in-plaintext-deliberately)
  says. Each token's card shows when it was last used, so an unused one can be revoked.
- A token with `tasks:manage` and `tasks:run` can start an extraction that writes outside every
  library, as a signed-in user can. A token starts no Import Files, Copy, or Move, and the folders
  that run programs at sign-in are refused to it as to everyone.
- The desktop window's drag out and clipboard copy take any path the page names, outside every
  library too, and a paste hands the page the paths of the files the person copied. Only the
  Server's own pages on the window's own port reach these commands.
- On Windows, Setup closes the data root's top level. Entries a trusted account made below it,
  and what another account put there while an administrator had opened the root by hand, stay
  until Setup next walks the root. A link put there is still refused.
- On Windows a program folder outside Program Files whose folder above another account may move
  gets a warning in Setup's log, not a refusal, as
  [Only administrators change a Windows install's programs and data](#only-administrators-change-a-windows-installs-programs-and-data)
  says.
- When a request to Jellyfin or Emby fails, the app's log names its address, which holds the IDs
  of the account and the items, and no name.
- The icon catalog proxy and the provider poster answer an image request a page on another site
  makes, because an `<img>` sends no token. Each fetches from a fixed image host, and the request
  it makes carries no token of this install.
- A canceled Sign In with Plex leaves its device listed on plex.tv until it is removed there. The
  app keeps no token of it.
- The desktop window links glib 0.18, which carries the advisory RUSTSEC-2024-0429 for
  `VariantStrIter`. Nothing the window links uses that type, and the crate audit leaves out this
  one advisory with its reason. glib 0.20 comes with GTK 4.
- The Linux build runs the `composer.phar` the build machine holds, which nothing checks against a
  pinned hash. It stages the package's `vendor/`, so whoever can change that file on the build
  machine changes the package.
