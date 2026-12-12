---
title: Home Assistant
description: A sensor in Home Assistant reads Tabularr's health every minute, and an automation alerts you when it is not ok.
order: 5
where: ['Settings → Security', 'Settings → Status']
covers:
  - route:/system/health
  - page:Settings.Security
  - page:Settings.Status
---

## Choose the address

The blocks on this page reach Tabularr at `http://tabularr:7676`. Replace `tabularr` with the address Home Assistant reaches Tabularr at, which depends on where Home Assistant runs.

| Home Assistant runs | Address |
|---|---|
| As Home Assistant OS, on its own computer or virtual machine | The address of the computer that runs Tabularr, such as `http://192.168.1.20:7676` |
| In a container on host networking, on the computer that runs Tabularr | `http://localhost:7676` |
| In a container on another computer | The address of the computer that runs Tabularr, such as `http://192.168.1.20:7676` |

A virtual machine counts as a computer of its own, so `localhost` there is the virtual machine itself. [Choose the address](uptime-monitors.md#choose-the-address) lists every other case, and [The computer's address](uptime-monitors.md#the-computers-address) says how to find it.

## Create a token

Open {page:Settings.Security} and choose *New Token* under *API Tokens*. Name it Home Assistant. Every permission starts checked, so uncheck all of them but *Read* under *System*, which is all the sensor needs. The new token's row has a *Copy to clipboard* button for the next step.

## Open Home Assistant's configuration folder

Home Assistant reads three files in its configuration folder: `configuration.yaml`, `secrets.yaml`, and `automations.yaml`. Each step below adds a block to one of them.

<!-- tabs -->
<!-- tab Home Assistant OS -->

Install the File editor app from Settings → Apps in Home Assistant, and open it. It opens the files of the configuration folder in your browser. Save each file before you leave it.

<!-- tab Container -->

The folder is the one before `:/config` in the `volumes` of Home Assistant's compose file. The container writes the files as root, so open each one with `sudo`, with your folder in place of `/path/to/config`:

```console title="Terminal"
$ sudo nano /path/to/config/configuration.yaml
```

`sudo` shows nothing as you type your password. Ctrl+Shift+V pastes in a terminal, and Ctrl+O, Enter, and Ctrl+X save and leave `nano`.

<!-- /tabs -->

## Give Home Assistant the token

Add this line to `secrets.yaml`, with your token in place of `your-token`. Keep `Bearer` and the space after it, because Tabularr reads the word as the kind of token that follows.

```yaml title="secrets.yaml"
tabularr_token: "Bearer [[your-token]]"
```

`!secret tabularr_token` in the next block reads this line, so the token stays out of `configuration.yaml`.

## Add the sensor

Paste this block at the end of `configuration.yaml`, with the address from [Choose the address](#choose-the-address). If the file already has a line that reads `rest:`, leave that line out, and paste the rest of the block under the lines already there.

```yaml title="configuration.yaml"
rest:
  - resource: http://[[tabularr]]:7676/api/v1/system/health
    scan_interval: 60
    headers:
      Authorization: !secret tabularr_token
    sensor:
      - name: Tabularr health
        unique_id: tabularr_health
        value_template: "{{ value_json.data.status }}"
        json_attributes_path: "$.data"
        json_attributes:
          - issues
```

<!-- fold Why does the indentation matter? -->
YAML reads the spaces at the start of each line as structure, so a line indented under another belongs to it. Paste the block as it is, and indent with spaces rather than tabs. A line that is one space off makes Home Assistant refuse the whole file, and the next step's check names the line.
<!-- /fold -->

The sensor asks Tabularr for its health every 60 seconds and reads `ok`, `not_checked`, `warning`, or `error`. It reads `not_checked` when a check of {page:Settings.Status} could not run and no problem was found, so the automation below tells you about that too, because nobody knows then that all is well. It keeps the list of issues {page:Settings.Status} shows as its `issues` attribute.

## Add the automations

Paste this block into `automations.yaml`. A new install's file holds only `[]`, so replace the `[]` with the block. If the file already holds automations, paste the block after them.

```yaml title="automations.yaml"
- id: tabularr_needs_attention
  alias: Tabularr needs attention
  triggers:
    - trigger: state
      entity_id: sensor.tabularr_health
      not_to: ok
      for:
        minutes: 2
  actions:
    - action: persistent_notification.create
      data:
        notification_id: tabularr_health
        title: Tabularr needs attention
        message: >-
          Health is {{ states('sensor.tabularr_health') }}.
          {{ (state_attr('sensor.tabularr_health', 'issues') or [])
             | map(attribute='title') | join('. ') }}

- id: tabularr_healthy_again
  alias: Tabularr is healthy again
  triggers:
    - trigger: state
      entity_id: sensor.tabularr_health
      to: ok
  actions:
    - action: persistent_notification.dismiss
      data:
        notification_id: tabularr_health
```

The first automation posts a notification once the sensor has read anything but `ok` for two minutes, so one missed answer stays quiet. The second removes the notification when the sensor reads `ok` again. Both appear in Home Assistant under Settings → Automations & scenes, where you can edit them like your own.

## Check and restart

Open Settings → Tools in Home Assistant and choose its YAML tab. Choose Check configuration, and wait for "Configuration will not prevent Home Assistant from starting!". A mistake in a file shows its name and line there instead. Then choose Restart, because Home Assistant reads a new `rest:` block only when it starts. The window that opens offers Quick reload and Restart Home Assistant, so choose Restart Home Assistant and confirm with Restart.

Once it is back, the States tab of Settings → Tools lists `sensor.tabularr_health` with Tabularr's health as its state.

## What the alert shows

The notification appears under Notifications in Home Assistant's sidebar, titled "Tabularr needs attention". Its text names the health and the title of each issue, such as "Health is warning. A library folder does not exist". {page:Settings.Status} explains each issue and what to do about it.

| The sensor reads | Because |
|---|---|
| `ok` | Every check of {page:Settings.Status} ran and it lists no problem, though it may list a reminder, such as no password set |
| `not_checked` | {page:Settings.Status} lists no problem, but a check could not run, so nobody knows that all is well. The page lists that check in gray |
| `warning` or `error` | {page:Settings.Status} lists a problem, and this is the worst of them |
| `unknown` | Tabularr answered without its health, such as `401` when the token is wrong. Home Assistant's log names the status |
| `unavailable` | Tabularr did not answer, because it is stopped or the address is wrong |

Each row but the first counts as not `ok`, so the alert also fires when a check could not run and when Tabularr stops answering. A new install with no password reads `ok`, because no password set is a reminder rather than a problem, as [Uptime monitors](uptime-monitors.md) explains.

> [!NOTE]
> **Tabularr can send its own notifications too.** It tells Discord, ntfy, or a script about a failed task or a new health issue, as [Notifications](notifications.md) says. Only a monitor such as this sensor can tell you that Tabularr itself stopped.
