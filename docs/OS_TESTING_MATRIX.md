---
covers:
  - deploy/linux/verify-install.sh
  - deploy/windows/installer/verify-install.ps1
  - deploy/macos/verify-agent.sh
---

# OS testing matrix

This document is the vocabulary every per-OS test uses. One base matrix says what "tested on
an OS" means, and an overlay per family adds what only that kind of OS can prove, so a result
measured on Debian, Windows, TrueNAS, or an LXC container compares row for row.

`deploy/linux/verify-install.sh` and `deploy/windows/installer/verify-install.ps1` are the
executable form of the base matrix for the general-purpose OSes. The M-rows below are their
vocabulary lifted out of the scripts, and the last section maps the scripts' own numbering
onto them. [PACKAGING.md](PACKAGING.md) describes what the scripts install and check.

A row's result means something only under these rules:

- A quotable pass comes from a fresh clone of a clean guest.
- MANUAL is not a pass.
- SKIP names its reason.
- A reboot claim compares timestamps rather than polling.
- A count is asserted against a manifest rather than as "non-zero".

## Base matrix

Every row is phrased from the user's side of the install, through the OS's own front door:
its package manager, its app catalog, or its installer, and never a side door the OS locks.

| Row | What it proves |
|---|---|
| M1 | Install through the front door succeeds, and every prompt, warning, and validation message the OS raises is recorded verbatim. |
| M2 | Payload hygiene. The installed tree carries what it should and nothing foreign, such as another shape's build material or lab tooling, and the artifact names the commit it was cut from. |
| M3 | First start. The service, container, or task is up, the port answers, the data root appears in the documented place, and logs are visible where that OS shows logs. |
| M4 | Provisioning is correct and idempotent. Secrets are generated once, re-running provisioning touches nothing live, and a reinstall keeps or rotates identity as the policy says. |
| M5 | Usability walk. Sign-in and first-run credential setup work, the main pages render, and live updates arrive through this OS's plumbing without a manual refresh. |
| M6 | Scan of a known media set. A library pointed at real media on storage native to this OS scans to the manifest's counts, no more and no fewer. |
| M7 | A write task on real media. A rename and one processing task succeed, and a delete lands in `Trash/` on the same filesystem. |
| M8 | Ownership mismatches. With media owned by a different uid or gid, or by the platform's share-user convention, this records what the app can read and write and what it says when it cannot. |
| M9 | Filesystem watch. The per-path monitor fires on this OS's native storage. A watcher that reports active and watches nothing is the failure this row exists for. |
| M10 | Power intents. The in-app Restart and Shut down buttons are honored by the supervisor: a restart survives, and a shutdown stays down and is not resurrected. |
| M11 | Graceful stop budget. Stopping through the OS's own mechanism gives the supervisor its full polite-stop window, with no SIGKILL mid-drain. |
| M12 | Crash restart. Killing the server process, not the supervisor, has the OS's manager bring it back. |
| M13 | Reboot persistence. After an OS reboot the app is back through the OS's own autostart, proven by timestamps, with library state intact. |
| M14 | In-place upgrade. Version A to version B through the same front door keeps data and running state as the policy says, and the version page shows B. |
| M15 | Remove and purge. What the uninstall removes, what it keeps, and what a purge or erase also destroys each match the documented policy. |
| M16 | Port pre-flight. The port checker sees a held port. A checker that finds nothing passes everywhere, so the row is mutation-checked. |
| M17 | External tools per policy. FFmpeg, MediaInfo, and MKVToolNix are present, absent and reported, or guaranteed by the image, whichever this shape promises. |
| M18 | The host's own update sweep, such as an appliance config re-deploy, a distribution upgrade, or a platform minor update, leaves the app's unit or container, port, and data root standing. |
| M19 | Resource limits. Where the platform caps CPU or memory, heavy work such as a scan and a MediaInfo pass degrades cleanly rather than looping on out-of-memory kills. |
| M20 | Data root on the wrong storage. `TABULARR_DATA_DIR` on SMB or NFS is a known SQLite corruption class, and the row records the failure a user would see and whether the app warns first. |
| M21 | Uniqueness across machines. Two clean installs never share generated identity, which needs a second clean guest. |

A row applies unless the result says why it does not, the same way the harnesses print SKIP
with a reason.

## Family overlays

### General-purpose Linux, `.deb`, `.rpm`, and the Arch package

`verify-install.sh` covers this family.

- SELinux enforcing on Fedora, EL, openSUSE Leap 16, and Tumbleweed, and AppArmor on Ubuntu,
  Debian, and Leap 15, leave the service, the watcher, and the media tools working.
- T36 reaches the port the way another computer does, from a network namespace joined to the
  host by a veth pair, so firewalld and ufw judge the connection. With firewalld running on
  Fedora, Rocky, openSUSE Leap 16, Tumbleweed, Debian 13, Ubuntu 24.04, and Arch, or ufw enabled
  on Ubuntu, Debian 13, and Arch, and the port closed, it passes when the install report said
  other computers cannot reach the app yet, the commands it printed open the port, the port then
  answers, and the report then says nothing about a firewall. It closes the port again
  afterwards. With no firewall running, or the port already open, it passes when the port
  answers and the report says nothing. Where a ufw rule turns away the address's whole network,
  it passes when nothing answers and the report named a rule and printed no command, whether it said so of
  other computers or of the computers of that network. The templates carry no firewall, so a run that proves the
  closed case installs and starts firewalld, or enables ufw, first. A firewalld zone bound to
  source addresses or a ufw rule limited to one interface judges the probe by its own address
  and interface. firewalld's iptables backend, and a firewalld rule or policy that drops, rejects,
  or forwards, keep the report quiet by design. The row is then manual and a real second
  computer decides. On Arch the service starts by hand first.
- The family's packaging conventions hold. `apt install ./x.deb` installs the Recommends and
  `dpkg -i` does not. FFmpeg is absent on EL and Fedora, where it lives in RPM Fusion, and on
  openSUSE, where it lives in Packman, and is reported as absent.
- On EL8 and EL9 T17 passes with every tool missing when the install report named each one
  with its repository and a `dnf install` line, and passes outright once the report's commands
  have run. The EL8 commands were run verbatim on Rocky 8.10, and on AlmaLinux 8.10 in a
  container.
- An rpm host `HostPackageManager` has no measured install commands for, EL10 among them, reads
  differently from Fedora, EL8, and EL9. All four tools are missing, and the install report names
  each one but says Tabularr has no commands for this host instead of a `dnf install`
  line. T17 passes once the report named every missing tool and said so.
- On openSUSE the harness reinstalls and removes through zypper, and T17 reads the install
  report from `/var/log/zypp/history`. It passes with every tool missing when the install
  report named each one and the install ran with recommends off, which openSUSE's cloud images
  set with `solver.onlyRequires`.
- On Arch, `pacman -U` installs no optional dependency and starts no service. T3 checks that
  the service was left stopped and disabled with the enable command printed, then runs that
  command. T17 passes with every tool missing when the install report named each one. Both
  read only what the newest install, upgrade, or reinstall printed in `pacman.log`, so a
  reused guest cannot pass on an earlier run's lines.
- An Arch result names the template's image date, because a rolling release changes under a
  template between builds.
- The desktop entry and metainfo integrate: the menu entry exists with the right name and
  icon, and the launcher opens the window or, without WebKitGTK, the browser.

### Windows, `setup.exe`

`verify-install.ps1` covers this family, with GUI rows listed as manual steps.

- The Service shape against the Desktop shape, and switching between them. A fresh install
  preselects the Desktop shape, and an upgrade keeps the shape it finds. The script passes
  `/SHAPE=` for the shape it verifies, so the fresh default is a GUI row.
- The tray icon, the Desktop app's close behavior, the shortcuts, and the Startup entry.
- A program folder named with accented, Cyrillic, Japanese, or emoji letters. The script takes the
  folder as `-Dir`, which it passes to Setup as `/DIR=`, and reads each shortcut's target through the
  installed `startup-shortcut.ps1`, whose `IShellLinkW` keeps every letter, because `WScript.Shell`
  turns the letters the code page cannot write into question marks and so failed a shortcut that
  was right.
- ACLs on the data root, and the bundled runtime's `PHPRC` and `TABULARR_DATA_DIR` contract for CLI
  runs.
- Windows-only path traps: `MAX_PATH` and excluded port ranges.
- The program files: none of the FrankenPHP bundle's programs that Tabularr never runs is installed,
  and a signed Setup installs no `.exe`, `.dll`, or PowerShell script that Windows does not call
  validly signed. A guest without the internet still reads the signatures as Valid, because Windows
  ships the root of Microsoft's Artifact Signing chain.
- GUI rows need the guest's one interactive session, so they are planned around it.

### Container hosts, Docker, and rootless Podman

The container shapes of `verify-install.sh` cover this family.

- Named volume against bind mount ownership, including the entrypoint's refusal of a
  foreign-owned `/data`.
- Rootless specifics: linger enabled, the user socket, and the cost of materializing the image
  on first run.
- The healthcheck reports honestly, and a `stop_grace_period` or `--stop-timeout` of 45 s or
  more is present in whatever config the platform generates. That is M11 in its container
  form.
- Image hygiene is M2 against the image's own layer list.

### NAS appliances

- The app-catalog or custom-app front door with its validations and uid conventions: TrueNAS
  uid 568, and `PUID` and `PGID`, which the image adopts while `user:` and Run As still work
  beside them.
- The appliance's storage shapes: pools, datasets, OMV's `/srv/dev-disk-by-uuid-…` paths, and
  mergerfs unions, which are a known inotify hazard for M9.
- Snapshot and rollback of the dataset under a live database. Its findings become user
  guidance rather than a pass or a fail.
- The appliance's own config re-deploy, such as `omv-salt deploy run` or a platform update,
  as M18.

### LXC and VM guests

- Unprivileged idmap on bind-mounted media, the sharpest form of M8.
- inotify inside a container namespace, for M9.
- systemd-in-LXC behavior for M10 to M13, and nesting limits where the shape needs them.

### macOS, the Homebrew formula, the Mac app, and Docker Desktop

A Mac has three front doors. The Homebrew formula installs the server as a per-user launch
agent, `com.tabularr.tabularr.server`. The Mac app's `.dmg`, downloaded in Safari, installs
Tabularr.app, whose first open registers the same label on its own copy of the server.
Docker Desktop runs the container image, which the container family covers.

`verify-install.sh --shape macos` hands its rows to `deploy/macos/verify-agent.sh`, which skips
the account rows, checks the agent where Linux checks the unit, and leaves the second-machine
key check and the reboot as manual rows. In a published version folder `verify-agent.sh` sits
beside `verify-install.sh`, which runs it from there.

The base rows read like this on a Mac:

- M1 records every Gatekeeper and privacy dialog verbatim. The released Mac app is signed with
  a Developer ID and its image is notarized, so the first open of a downloaded copy asks
  "Tabularr is an app downloaded from the Internet", says "Apple checked it for malicious
  software and none was detected", and offers Open, with no Open Anyway. Each new version
  asks that once more. The first start then shows the background notice, headed App
  Background Activity on macOS 27 and Background Items Added on 15, and the question whether
  Tabularr may send notifications. A build signed ad hoc, with no Team ID, is blocked on its
  first open and opens through Open Anyway in System Settings, and every new version asks again.
- M8 includes the privacy folders. A scan of the Desktop, Documents, Downloads, a removable
  volume, or a network volume waits on a prompt that only a signed-in person can answer, and
  the row records whether the prompt appears and what it names. `/Users/Shared` and `~/Movies`
  ask nothing. The prompt names Tabularr with its icon, because the server runs from the
  bundle `run-app.sh` builds, and Allow lets the waiting scan finish with no restart. A disk image attached with `hdiutil` asks nothing, though macOS calls it removable,
  so the Removable Volumes reading needs a real external disk. A folder's `verify-path` check
  passes before any answer, because macOS lets a process stat and create in a protected folder
  and guards only listing and reading.
- M9 runs through FSEvents and fswatch on three volumes: the startup disk's APFS, a
  case-sensitive APFS disk image, and an exFAT disk image, each made and attached with
  `hdiutil`. A new folder, a rename, and a delete each reach the library as a watch scan.
- M10 to M12 are launchd's. `KeepAlive` with `SuccessfulExit` false brings a killed server
  back and leaves a Shut Down stopped until the next sign-in or `brew services restart`, and
  `ExitTimeOut` of 45 s covers `run-app.sh`'s 30 s polite stop.
- M13 needs automatic sign-in, because a per-user agent starts only when its user signs in.
  The row compares the agent's start time with the boot time.
- M14 covers both upgrade paths, `brew upgrade` and a newer `.dmg` dragged over the old app
  with a window open, and the privacy grants: a folder grant, Removable Volumes, and Network
  Volumes, each recorded as kept or asked again after the upgrade. macOS ties a folder grant
  to the program's path, and a Cellar path carries the version as the Mac app's server copy
  carries the build, so on a Mac `run-app.sh` runs `frankenphp` from a bundle it builds at
  `runtime/frankenphp/<key>.noindex/Tabularr.app` in the data root, signed ad hoc under the identifier
  `com.tabularr.tabularr.server`. A grant then survives `brew upgrade` and an app update,
  and Files & Folders lists one Tabularr. Since the release after 0.1.0-beta, the Homebrew tarball
  ships that bundle signed with the Developer ID as the app does, so a grant is keyed to the Team ID
  on both routes. Before it, Homebrew's bundle was signed ad hoc, and macOS asked again when one
  replaced the other, measured on macOS 27 with 0.1.0.19416, and at every FrankenPHP update.
  `brew upgrade` repoints the opt link and deletes the old Cellar folder without restarting
  the agent, so the supervisor watches the link and runs the new version's `run-app.sh` in
  the same process once it moves. It first stops the rest of its process group, so after the
  upgrade no runner or worker runs from the old version. An install from before that supervisor answers 404 after
  the upgrade until `brew services restart tabularr`.
- M15 for the Mac app: the agent outlives the app, so `tabularr-agent.sh` records the app that
  registered it, its folder and inode, in the server copy's `app-location`. Once that app is
  in the Trash or deleted, the copy's next start, at the latest the next sign-in, stays down
  and removes the agents that name the copy or the app, then the copy. A renamed or moved
  app is followed and the server starts. The row drags the app to the Trash and restarts the
  agent, and renames and moves it and restarts the agent. For Homebrew, `brew uninstall`
  with the service running leaves the server stopped and its plist removed within 30 s,
  and `--zap` does nothing more for a formula. What stays is the data root, with the server
  bundle `tccutil reset` needs to find `com.tabularr.tabularr.server`.
- M16's port pre-flight reads the listeners of the signed-in account's own processes from the
  kernel through libproc, and through `lsof` only where PHP has no FFI, and then binds the
  wildcards, which finds a holder of another account. It never reads `netstat`, which sees no
  socket from a process whose ancestor is signed ad hoc. Before each start `run-app.sh` connects to
  the port on `127.0.0.1` and `::1`, because the server binds the IPv6 wildcard beside a program
  that holds the IPv4 one alone.
- M17 checks Homebrew's FFmpeg, MediaInfo, MKVToolNix, and fswatch present, and each one absent
  and named with its `brew install` command.
- M18 is a macOS point update, which a rented Mac cannot schedule, so it stays MANUAL.

The Homebrew and Mac app rows also run on the oldest release the builds state, macOS 15, in a
virtual Mac on the rented one. Tart's `create --from-ipsw` builds it from Apple's own
`UniversalMac_15.*_Restore.ipsw`, so it starts with no command line tools and no Homebrew, as a
new Mac does. Docker Desktop does not run inside it, because an M2 offers no nested
virtualization. The mouse wheel does not reach the guest through Screen Sharing, so scrolling is
judged on the host. Gatekeeper, the privacy prompt, and the Finder dialogs read as on macOS 27.

The rented Mac is not a virtual machine of the lab. A fresh rental gets the command line tools,
Homebrew, the media tools, cliclick, and Rust, generated media with its manifest, and a copy of
the build. A GUI row runs through `screencapture` and `cliclick` once someone at Screen Sharing grants Screen
Recording and Accessibility to `sshd-keygen-wrapper`, and the rest need a person there.

Docker Desktop on a Mac is a container host. `verify-install.sh --shape docker` runs on the
Mac under `sudo`, with `DOCKER_HOST` naming Docker Desktop's socket in the user's
`~/.docker/run`. Docker Desktop serves every bind mount
as the signed-in user and keeps the uid and gid a container sees in the
`com.docker.grpcfuse.ownership` attribute, so the harness reads and writes ownership there.
T24 is skipped on a Mac, because the isolation it checks does not exist there. Any container uid
can write a folder the Mac user owns, whatever uid and gid the attribute records, and none can
write one another account owns.

### OSes with no shape

FreeBSD, including TrueNAS CORE, has no build shape, so no matrix applies. Adding one starts
with the packaging decision rather than a test plan.

## Adding an OS

1. Pick its family above. The overlay and the base matrix are the checklist. A new family
   needs a new overlay here, decided before any row runs.
2. Decide the front door, the install path a real user of that OS takes. When the honest path
   is locked, as on appliances, the locked path is the test rather than a bypass.
3. Give it a lab template that is never booted after conversion, and test on fresh linked
   clones.
4. Give it known media: media on native storage plus a manifest, so M6 asserts exact counts.
5. Run the base matrix, then the overlay, on fresh clones, and phrase each finding in M-row
   terms.
6. Promote what stabilizes. A row re-run on every release belongs in an executable harness,
   `verify-install.*` or a sibling, rather than in a transcript.

## Result vocabulary

The verdicts are PASS, FAIL, MANUAL, and SKIP. MANUAL means a person still owes an action and is
not a pass, and SKIP is a decision with its reason printed. A result is quoted per M-row so
efforts compare: "TrueNAS: M13 PASS (timestamps), M11 FAIL (SIGKILL at 10 s, the generated
YAML lacks grace)" tells a reader everything without the transcript.

## Row mappings

The scripts keep their own numbering, because results already quote it. This table is the
translation, and a change to either side updates it in the same branch.

`verify-install.sh` maps to the base matrix like this:

| T-row | Meaning | M-row |
|---|---|---|
| T1 | Build extension gate | M2, the build-side half |
| T2 | Artifact hygiene | M2 |
| T3 | Fresh install answers | M3 |
| T4 | Provisioning | M4 |
| T5 | Uniqueness across installations | M21 |
| T6 | Provisioning idempotency | M4 |
| T7 | The hub refuses an unauthenticated subscribe | M5, the security half of live updates |
| T8, T9 | Power intent: restart, shutdown | M10 |
| T10 | Graceful stop budget | M11 |
| T11 | Upgrade over a live install | M14 |
| T12, T13 | Remove, purge | M15 |
| T14 | Reinstall keeps the install's identity | M4 |
| T15 | Crash restart | M12 |
| T16 | Port pre-flight | M16 |
| T17 | Media tools per shape | M17 |
| T18 | Rootless linger | Container overlay |
| T19 | Reboot persistence | M13 |
| T20 | Desktop entry, metainfo, icon, and launcher | Linux overlay |
| T21 | The image runs as a uid other than its build uid | M8, container overlay |
| T22 to T28 | `PUID` and `PGID`: the default, the remap, a mismatch, a nested library mount, the Unraid pair, `PUID=0`, and an ignored `PUID` | M8, container overlay |
| T29 to T31 | The desktop binary, the WebKitGTK Recommends, and the launcher's choice | Linux overlay |
| T32 and T33 | The two polkit actions and their root helpers, and the sign-in start opening no browser | Linux overlay |
| T34 | The macOS server runs from the Tabularr bundle in the data root | M8, macOS overlay |
| T35 | The macOS agent starts through the launcher named Tabularr | M3, macOS overlay |
| T36 | Another computer reaches the port as the install report says, through firewalld or ufw | Linux overlay |

`verify-install.ps1` is check-based rather than numbered. Its checks cover M1 to M4, M10 to
M17, and the Windows overlay, and its row IDs are mapped here when it grows them.
