---
title: Paging
description: Every list answers one page at a time and hands over a cursor for the next, so a script walks a library of any size at the same speed.
order: 4
---

## Read a page

A list answers `data` and `page`. `limit` sets how many items a page holds, 50 when left out and at most 500. `page.nextCursor` is the cursor of the next page, and `null` on the last one.

```json title="The first page"
{
  "data": [ … ],
  "page": {
    "limit": 50,
    "nextCursor": "eyJpZCI6ODg0MDB9"
  }
}
```

Send the cursor back as `cursor` to read the next page, of the same list. A cursor is opaque, so a script passes it on as it came and never builds one. A cursor sent to another list answers `400`, and so does one title's files cursor sent for another title's files.

This script reads every title. It takes the token from `TABULARR_TOKEN`, as [Your first request](overview.md#your-first-request) sets it, and `tabularr` stands for Tabularr's address.

```python title="Every title"
import os, requests

url = "http://[[tabularr]]:7676/api/v1/titles"
headers = {"Authorization": "Bearer " + os.environ["TABULARR_TOKEN"]}
params = {"limit": 500}
while True:
    page = requests.get(url, headers=headers, params=params).json()
    for title in page["data"]:
        print(title["id"], title["name"])
    if page["page"]["nextCursor"] is None:
        break
    params["cursor"] = page["page"]["nextCursor"]
```

A search pages the same way. Send the same body with each page's cursor, because a cursor carries the search it was issued for. A search of a saved filter preset can answer `warnings` beside `data` and `page`, with a sentence for each part of the preset that matches no file: a service it reads that has no connection, or a condition that cannot be read, such as one with no value. A search with nothing to say has no `warnings`.

## Sort

`sort` takes a comma list from the fields the list names, and a leading `-` sorts a field descending, as in `sort=-addedAt,name`. A cursor serves only the sort it was issued for.

## Count

A list whose count is cheap takes `includeTotal=true`, and its page then carries `total`. A list never offers an offset, because a read by offset slows as the library grows and a read by cursor does not.
