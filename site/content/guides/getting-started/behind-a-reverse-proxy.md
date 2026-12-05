---
title: Behind a reverse proxy
description: Give Tabularr a name of its own with HTTPS through Caddy, nginx, Traefik, or Nginx Proxy Manager, with sign-in, live updates, and health checks working through it.
order: 17
steps: true
where: ['Settings → Security', 'Settings → Status']
facts:
  Tested on: Caddy 2.11, nginx 1.26, Traefik 3.7, and Nginx Proxy Manager 2.16
covers:
  - page:Settings.Security
  - page:Settings.Status
  - setting:security_trusted_proxies
  - setting:security_network_access
  - setting:security_authentication_required
  - src/Config/Deployment/CaddyfileSettingsFactory.php
  - src/Web/Security/ClientAddress.php
  - src/Web/Security/ForwardedProto.php
  - src/Web/Security/UntrustedProxyHealthCheck.php
  - src/Web/Security/MercureSubscriberCookie.php
  - src/Web/Security/ResponseHeaderPolicy.php
  - src/Web/Services/HealthResponse.php
  - src/Web/Controllers/UploadController.php
  - src/Realtime/Mercure/MercureSettings.php
  - Caddyfile.template
---

A reverse proxy lets you open Tabularr as `https://tabularr.example.com` from anywhere, with the proxy taking care of HTTPS. [Sign in and secure it](sign-in-and-secure-it.md#reach-it-from-outside-your-network) explains what a reverse proxy is and the other ways to reach Tabularr from outside. Each configuration below works on Debian 13 with Tabularr's package or its Docker image, and sign-in, live updates, and the health check all work through it.

## Get ready

Set a password first, as [Sign in and secure it](sign-in-and-secure-it.md#set-a-password) describes, and then set {setting:security_network_access} to *Anywhere* on {page:Settings.Security}. Until then Tabularr refuses every visitor from outside your network, proxy or not.

You also need a name, such as `tabularr.example.com`, that leads to your home's public address, and a router that passes ports 80 and 443 to the computer that runs the proxy. Use your own name everywhere this page writes `tabularr.example.com`.

<!-- fold Where does a name like this come from? -->

You buy a domain from a registrar, or take a free one from a dynamic DNS service such as Duck DNS. In its settings you point the name at your home's public address, which your router's status page shows. A dynamic DNS service also follows that address when your internet provider changes it.

<!-- /fold -->

<!-- fold What does passing a port mean? -->

Your router stands between the internet and every device at home, and it turns away anything nobody asked for. Port forwarding tells it to send visitors on one port to one computer. Ports 80 and 443 are the ones browsers use for web pages, and the setting is usually called Port Forwarding or Virtual Servers in the router's own page.

Some routers also replace each visitor's address with the router's own, which router pages call source NAT, NAT loopback, hairpin NAT, or masquerading. The proxy then reports the router as the visitor, and Tabularr takes everyone for a device on your network. Turn it off for this forward.

<!-- /fold -->

Tabularr serves its pages and files from the root of its name, so it needs a name of its own. `tabularr.example.com` works, and a path such as `example.com/tabularr` does not. Tabularr keeps listening on port 7676, and the proxy reaches it there.

## Set up the proxy

Choose the proxy you run already. If you have none, Caddy takes the fewest steps.

<!-- tabs -->
<!-- tab Caddy -->

Install Caddy as [its own instructions](https://caddyserver.com/docs/install) describe for your system, on the computer that runs Tabularr. Then open its configuration file:

```console title="Terminal"
$ sudo nano /etc/caddy/Caddyfile
```

`sudo` asks for your password and shows nothing as you type it. Delete what the file holds and paste this in its place with Ctrl+Shift+V. Save with Ctrl+O and Enter, and leave with Ctrl+X.

```text title="/etc/caddy/Caddyfile"
[[tabularr.example.com]] {
	reverse_proxy 127.0.0.1:7676 {
		health_uri /api/health
	}
}
```

Caddy keeps its own control port, 2019, and Tabularr's built-in web server takes its controls through a file in its data folder rather than a port, so both run on the same computer as they come. Then restart Caddy:

```console title="Terminal"
$ sudo systemctl restart caddy
```

<!-- tab nginx -->

On Debian and Ubuntu, install nginx and open a new file for Tabularr:

```console title="Terminal"
$ sudo apt install nginx
$ sudo nano /etc/nginx/sites-available/tabularr
```

`sudo` asks for your password and shows nothing as you type it. Paste this with Ctrl+Shift+V, save with Ctrl+O and Enter, and leave with Ctrl+X.

```text title="/etc/nginx/sites-available/tabularr"
server {
    listen 80;
    server_name [[tabularr.example.com]];

    client_max_body_size 16m;

    location / {
        proxy_pass http://127.0.0.1:7676;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

`client_max_body_size` lets an upload through. Tabularr sends a file in 4 MB pieces, and nginx refuses anything over 1 MB unless told otherwise. `proxy_set_header Host $host` passes on the name from the address bar, which Tabularr compares every saved form against. Caddy, Traefik, and Nginx Proxy Manager pass it on by themselves. Turn the file on, check it, and load it:

```console title="Terminal"
$ sudo ln -s /etc/nginx/sites-available/tabularr /etc/nginx/sites-enabled/
$ sudo nginx -t
$ sudo systemctl reload nginx
```

`nginx -t` answers `test is successful` when the file is right. On Fedora and Rocky, write the file as `/etc/nginx/conf.d/tabularr.conf` instead, which nginx reads there, and leave out the `ln` line. Arch Linux's nginx reads that folder only once you add the line `include /etc/nginx/conf.d/*.conf;` inside the `http` block of `/etc/nginx/nginx.conf`, which `sudo nano /etc/nginx/nginx.conf` opens, so add it and write the file there as on Fedora.

<!-- tab Traefik -->

Traefik fits an app that runs in Docker, as [Install with Docker](install-with-docker.md) sets it up. Open that compose file and add the `labels` to Tabularr and the `traefik` service below it. Keep the `PUID`, `PGID`, and library folder you set there. Put your own name in the `Host` rule and your email address in place of `you@example.com`, which Let's Encrypt writes to before a certificate runs out.

```yaml title="compose.yaml"
services:
  tabularr:
    image: [[<the image from the download page>]]
    container_name: tabularr
    ports:
      - "0.0.0.0:7676:7676"
    # user: "568:568"
    volumes:
      - tabularr-data:/data
      - [[/srv/media]]:/media
    stop_grace_period: 45s
    restart: unless-stopped
    environment:
      TABULARR_STAY_DOWN: "1"
      PUID: "[[1000]]"
      PGID: "[[1000]]"
      # Remove the # on the next line to ask for a claim code.
      # TABULARR_CLAIM_CODE: "1"
    init: false
    labels:
      - traefik.enable=true
      - traefik.http.routers.tabularr.rule=Host(`[[tabularr.example.com]]`)
      - traefik.http.routers.tabularr.entrypoints=websecure
      - traefik.http.routers.tabularr.tls.certresolver=letsencrypt
      - traefik.http.services.tabularr.loadbalancer.server.port=7676
      - traefik.http.services.tabularr.loadbalancer.healthcheck.path=/api/health

  traefik:
    image: traefik:v3.7
    container_name: traefik
    command:
      - --providers.docker=true
      - --providers.docker.exposedbydefault=false
      - --entrypoints.web.address=:80
      - --entrypoints.web.http.redirections.entrypoint.to=websecure
      - --entrypoints.websecure.address=:443
      - --certificatesresolvers.letsencrypt.acme.tlschallenge=true
      - --certificatesresolvers.letsencrypt.acme.email=[[you@example.com]]
      - --certificatesresolvers.letsencrypt.acme.storage=/letsencrypt/acme.json
    ports:
      - "80:80"
      - "443:443"
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock:ro
      - ./letsencrypt:/letsencrypt
    restart: unless-stopped

volumes:
  tabularr-data:
```

The two `volumes` lines at the end stay below the `traefik` service, because they make the volume `tabularr-data` that keeps Tabularr's settings and databases.

<!-- fold What do the other lines of Tabularr's part do? -->

| Line | What it does |
|---|---|
| `container_name: tabularr` | Names the container `tabularr`, the name Docker's commands take |
| `# user: "568:568"` | Names the account Tabularr runs as, in place of `PUID` and `PGID`. The `#` keeps it off |
| `tabularr-data:/data` | Shows the volume `tabularr-data`, a folder that Docker keeps, to Tabularr as `/data`, so the data stays when the container is removed |
| `init: false` | Tells Docker to add no starting program of its own, because the image starts one already |

<!-- /fold -->

Start both from the folder that holds the file:

```console title="Terminal"
$ docker compose up -d
```

Traefik passes nothing to Tabularr until Docker reports Tabularr healthy, which takes up to half a minute after each start. Until then the name answers `404 page not found`.

<!-- tab Nginx Proxy Manager -->

Nginx Proxy Manager runs in Docker and is set up in its own web page, on port 81. Open Hosts → Proxy Hosts there, choose Add Proxy Host, and fill in its Details tab:

| Field | Value |
|---|---|
| Domain Names | `tabularr.example.com` |
| Scheme | `http` |
| Forward Hostname / IP | The address of the computer that runs Tabularr |
| Forward Port | `7676` |
| Block Common Exploits | On |

Leave the other switches as they are, and save. The forward address is the one your network knows the computer by, as [The computer's address](../monitoring/uptime-monitors.md#the-computers-address) shows how to find. `localhost` and `127.0.0.1` do not work there, because inside the container they mean the proxy itself, and the name answers `502 Bad Gateway`.

<!-- /tabs -->

## Trust the proxy

Every visit through the proxy reaches Tabularr from the proxy's address. Until you list that address, Tabularr counts each of those visits as coming from outside your network, so the proxy's visitors get the *Local Network Only* page. To list it:

1. Open Tabularr at its own address on port 7676 from a computer at home.
2. Open {page:Settings.Security} and turn on *Show advanced* in the page header.
3. Put the proxy's address in {setting:security_trusted_proxies}, and choose *Save*.

| Where the proxy runs | What to list |
|---|---|
| On the computer that runs Tabularr's package, such as Caddy or nginx above | `127.0.0.1` |
| In Docker, such as Traefik or Nginx Proxy Manager | The address block of the proxy's Docker network, such as `172.18.0.0/16` |
| On another computer | That computer's address |

The Windows installer's *In My Windows Account* and the Mac app answer only their own computer at first. A proxy in Docker or on another computer reaches them once {setting:server.listen} is *Any Device on the Network*, as [Use it from another device](sign-in-and-secure-it.md#use-it-from-another-device) shows.

A proxy in Docker gets a new address each time its container is made again, so you list its whole network rather than one address. The network is named after the folder that holds the proxy's compose file, followed by `_default`. For a compose file in `~/tabularr`, this command prints the block:

```console title="Terminal"
$ docker network inspect tabularr_default --format '{{range .IPAM.Config}}{{.Subnet}}{{end}}'
172.18.0.0/16
```

<!-- fold What does `/16` in `172.18.0.0/16` mean? -->

It writes a range of addresses in one line. `/16` keeps the first two numbers fixed and lets the last two take any value, so `172.18.0.0/16` covers every address from `172.18.0.0` to `172.18.255.255`. Docker hands its containers addresses from that range.

<!-- /fold -->

If you are unsure which address to list, visit the name once through the proxy and open {page:Settings.Status}. Its *A proxy is not in Trusted Proxies* issue names the address the proxy's visits came from.

A listed proxy reports the visitor in `X-Forwarded-For` or in the standard `Forwarded` header, and Tabularr reads either. A visit whose visitor the proxy does not name, such as `Forwarded: for=unknown`, counts as coming from outside the local network. So does a visit whose headers name two different visitors, which happens when a proxy sets only `X-Real-IP` and passes on an `X-Forwarded-For` the visitor wrote. Set `X-Forwarded-For` as the examples above do.

> [!CAUTION]
> **A proxy on the computer that runs Tabularr must send `X-Forwarded-For`.** Its visits reach Tabularr from `127.0.0.1`, so a visit that names no visitor looks like a browser on that computer, which may open pages that only that computer sees, such as the claim page and the details of a database that cannot be opened. nginx sends no `X-Forwarded-For` unless its configuration has the `proxy_set_header X-Forwarded-For` line above, so keep that line in every `location` block that passes visits to Tabularr.

> [!CAUTION]
> **List the proxy, never a network your visitors come from.** Tabularr believes the visitor's address that a listed proxy reports, and decides from it whether a visit comes from your local network. Under *Anywhere* every visitor still signs in, even with {setting:security_authentication_required} at *Disabled for Local Addresses*.

## Turn on HTTPS

Each proxy fetches a free certificate from Let's Encrypt for your name, once the name leads to your public address and ports 80 and 443 reach the proxy.

<!-- tabs -->
<!-- tab Caddy -->

Caddy fetches the certificate by itself the first time the name is opened, and sends plain HTTP visits on to HTTPS. The Caddyfile above needs nothing more.

<!-- tab nginx -->

Certbot fetches the certificate and adds HTTPS to the file above. It asks for your email address and for your agreement to Let's Encrypt's terms.

```console title="Terminal"
$ sudo apt install certbot python3-certbot-nginx
$ sudo certbot --nginx -d [[tabularr.example.com]]
```

Certbot changes `listen 80` into a `listen 443 ssl` block and adds a second block that sends plain HTTP visits on to HTTPS. It renews the certificate by itself.

<!-- tab Traefik -->

The compose file above has it already. Traefik fetches the certificate at the first visit, keeps it in the `letsencrypt` folder beside the compose file, and sends plain HTTP visits on to HTTPS.

<!-- tab Nginx Proxy Manager -->

Open the proxy host again and go to its SSL tab. Under SSL Certificate choose Request a new Certificate, turn on Force SSL and HTTP/2 Support, and save. Leave HSTS Enabled off, because Tabularr sends that header itself.

<!-- /tabs -->

<!-- fold What is a certificate? -->

A certificate is a signed note that proves to a browser that the site it reached is the one it asked for. Let's Encrypt signs one for free once it can see that you control the name. It lasts 90 days, and each of these proxies renews it before then.

<!-- /fold -->

Over HTTPS Tabularr marks its sign-in cookie as secure and tells the browser to use HTTPS for this name from then on.

> [!CAUTION]
> **A browser that has opened the name over HTTPS refuses plain HTTP for it for a year.** Keep HTTPS on for this name once you have turned it on.

## Check it works

Use a phone with Wi-Fi turned off, so the visit comes from outside your network.

1. Open `https://tabularr.example.com`. The sign-in page opens, and the browser shows a padlock.
2. Sign in. The library opens.
3. Choose *Scan Libraries*. The task monitor counts the scan's progress without a reload, which is the live updates working.

The health check answers from any computer, with `200` at the end of the first line it prints:

```console title="Terminal"
$ curl -i https://[[tabularr.example.com]]/api/health
```

---

## Live updates through a proxy

Tabularr pushes progress and changes to every open page over one long-lived stream at `/.well-known/mercure`. A proxy that buffers it, collecting the stream into larger pieces before it passes them on, holds every update back, so pages change only when you reload them.

The configurations above need nothing for it. The stream tells nginx and Nginx Proxy Manager not to buffer it, and Caddy and Traefik pass a stream on as it arrives. Tabularr also sends a keepalive every 40 seconds, inside nginx's 60-second timeout and Nginx Proxy Manager's 90-second one, so an idle page keeps its stream.

A proxy that ignores that request, a cache, or a compression layer in front of Tabularr can still hold the stream back. Turn each of them off for `/.well-known/mercure`. In nginx that is a second `location` block in the same `server` block:

```text title="/etc/nginx/sites-available/tabularr"
    location /.well-known/mercure {
        proxy_pass http://127.0.0.1:7676;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffering off;
    }
```

## The health check

`/api/health` answers without a sign-in. It answers `200` while Tabularr serves and `503` while it waits for you, such as after a database update that failed. The Caddy and Traefik configurations above check it to know when Tabularr is up. nginx and Nginx Proxy Manager have no check of their own.

Keep `/api/health` open through the proxy. A sign-in the proxy adds in front of Tabularr, such as basic authentication, Authelia, or Authentik, or a list of allowed addresses, needs an exception for that path, or the proxy's own check and any [uptime monitor](../monitoring/uptime-monitors.md) fail. A monitor outside your network also needs {setting:security_network_access} at *Anywhere*.

While the check fails, Caddy and Traefik answer `503` for every page themselves, so the page that says what Tabularr is waiting for stays hidden. Open Tabularr at its own address on port 7676 from a computer at home to read it. After Tabularr restarts, Caddy keeps answering `503` until its next check, up to 30 seconds later.

## Pitfalls

### Every page says Local Network Only

The proxy is not in {setting:security_trusted_proxies} yet, so its visitors count as coming from outside. [Trust the proxy](#trust-the-proxy) fixes it. If it is listed, {setting:security_network_access} is still at *Local Network Only*.

### Caddy or Tabularr fails to start with address already in use

Another program holds a port it needs. Caddy needs 80, 443, and its control port 2019, and Tabularr needs 7676. `journalctl -u caddy` or `journalctl -u tabularr` names the port in its last lines. Stop the program on that port, or move Caddy's control port with an `admin 127.0.0.1:2020` line inside a `{ }` block at the top of its Caddyfile.

### Uploads fail with 413 Request Entity Too Large

nginx refuses a request over 1 MB unless told otherwise. Add `client_max_body_size 16m;` to the `server` block, as in the nginx file above.

### Traefik answers 404 page not found

Traefik waits for Docker to report Tabularr healthy, which takes up to half a minute after a start. A 404 that stays means the `Host` rule names another name than the one in the address bar, or the labels sit under the wrong service.

### Nginx Proxy Manager answers 502 Bad Gateway

Forward Hostname / IP names `localhost` or `127.0.0.1`, which inside its container mean the proxy itself. Put the computer's address on your network there instead.

### Signing in or saving says the request came through the reverse proxy under another address

The proxy sends Tabularr its own address in place of the name from the address bar, so the sign-in form and every save are refused while the pages still open. nginx does this without the `proxy_set_header Host $host` line above, and Apache does it unless its site has `ProxyPreserveHost On`. Add that line to the proxy and reload it. If the proxy cannot pass the name on, open {page:Settings.General} at Tabularr's own address on port 7676 and put the address you open through the proxy, such as `https://tabularr.example.com`, in {setting:server.app_address}.

<!-- fold What is the Host header? -->

Every request a browser sends names the site it asked for in a line called `Host`, such as `Host: tabularr.example.com`. A proxy that passes that line on lets Tabularr see the name you typed. A proxy that writes its own, such as `Host: 127.0.0.1:7676`, hides it.

<!-- /fold -->

### Pages change only when reloaded

Something between the browser and Tabularr buffers the live stream. [Live updates through a proxy](#live-updates-through-a-proxy) has the fix.
