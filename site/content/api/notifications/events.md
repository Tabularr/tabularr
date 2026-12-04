---
title: Events
description: The JSON Tabularr posts to a Webhook target and hands a Script target, one envelope around the resource shapes this API answers.
order: 1
where: ['Settings → Notifications']
---

## The request

A Webhook target receives each event as a `POST` of `application/json` to its address. A Script target reads the same JSON on standard input. [Notifications](../../guides/monitoring/notifications.md) sets a target up.

Every event arrives in the same outer JSON object, its envelope, which the schema below describes. `data` holds the resource shapes this API answers, such as a job as `GET /jobs/{id}` answers it, so one parser reads both. Each file path is written the way the receiver sees it: first through *Client Path Translation* on {page:Settings.MediaTable}, then through the target's own *Path Rules*. A Script target gets the server's own paths.

<!-- api:envelope -->

A receiver ignores a field it does not know, because v1 adds fields and event types without a version change.

## The answer

Any `2xx` delivers the event, and the body is ignored. A `4xx` other than `408`, `425`, and `429` fails the event at once. Any other answer, or none within 15 seconds, is tried again after 1 minute, 5 minutes, 30 minutes, 2 hours, and 6 hours. A `429` or `503` with `Retry-After` is tried again no sooner than it says, up to an hour.

Each target receives its events in order, one at a time. An event waits while the one before it is retried, and a delivery older than 24 hours is dropped.

## Check the signature

Each request is signed the Standard Webhooks way, with the target's *Signing Secret*, which starts `whsec_`. Three headers carry it.

| Header | Holds |
|---|---|
| `webhook-id` | The delivery's id, such as `msg_3f1c9a…`, the same on every retry |
| `webhook-timestamp` | When this attempt was sent, in Unix seconds |
| `webhook-signature` | `v1,` and the base64 HMAC-SHA256 of `id.timestamp.body`, keyed with the secret's bytes after `whsec_` |

```python title="Check a request"
import base64, hashlib, hmac, time

def verify(secret, headers, body):
    key = base64.b64decode(secret.removeprefix("whsec_"))
    signed = f"{headers['webhook-id']}.{headers['webhook-timestamp']}.".encode() + body
    expected = base64.b64encode(hmac.new(key, signed, hashlib.sha256).digest()).decode()
    fresh = abs(time.time() - int(headers["webhook-timestamp"])) < 300
    return fresh and any(
        hmac.compare_digest(expected, part.split(",", 1)[1])
        for part in headers["webhook-signature"].split()
    )
```

A receiver that skips a `webhook-id` it has already handled never acts on one event twice, because a retry after a lost answer sends the same id. The envelope's `id` names the event, and is the same for every target it reaches.

## Every type

<!-- api:notifications -->
