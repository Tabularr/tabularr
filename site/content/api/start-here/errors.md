---
title: Errors
description: Every refusal answers problem details with a stable code, so a script branches on the code rather than on the message.
order: 3
---

## The shape of a refusal

A refusal answers RFC 9457 problem details as `application/problem+json`. `code` is stable and never renamed, and `detail` is a sentence a person can read. `requestId` repeats the `X-Request-Id` header, and Tabularr's log lines for the request name the same id, so a bug report quotes one id.

```json title="A token without the scope"
{
  "type": "about:blank",
  "title": "Forbidden",
  "status": 403,
  "code": "forbidden",
  "detail": "The API token does not hold the tasks:run scope.",
  "requestId": "9a41c07e2b5d8f13"
}
```

A `validation_failed` problem adds `errors`, one entry per bad field. Its `field` is a JSON Pointer into the body, such as `/targetPaths`, or the name of a query parameter. A field, an option, or a parameter that the operation does not take is one of these, with the code `unknown_field` or `unknown_parameter`, and the request does nothing.

## Every code

<!-- api:errors -->

## Examples

Each operation lists the refusals it answers. These are the examples of each one.

<!-- api:error-examples -->
