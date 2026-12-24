---
title: Delete Provider Details
description: Delete Provider Details deletes the keywords, companies, releases, and the other details a TMDB or TVDB connection kept, after you set its Details to Keep to Standard.
order: 20
covers:
  - task:5e7bdd12
  - src/Tasks/System/DeleteProviderDetailsSystemTask.php
  - src/MetadataProvider/MetadataProviderDetailsSwitch.php
  - src/MetadataProvider/MetadataProviderDetailPurge.php
  - src/Web/Services/ProviderDetailsChange.php
help:
  - task:5e7bdd12
---

## When to use it

You never start it yourself. Saving a TMDB or TVDB connection after you set its *Details to Keep* from *Detailed* to *Standard*, in its dialog on {page:Settings.Connections}, starts it.

## What it does

While a connection's *Details to Keep* is *Detailed*, Tabularr keeps more of each answer:

- a title's keywords
- its companies, with their roles
- its ratings in every country
- the official lists TVDB puts it on
- every release of a movie
- its trailers and awards
- the country, the language, or the type of each of its other names
- its official site and social pages
- the people credited as Creator, Showrunner, Executive Producer, or Host

They are the columns of the TMDB Details and TVDB Details groups, and the detail beside each name in the *Other Names* column. *Standard* keeps none of them, so this task deletes what the connection kept. Before you save, the dialog says how many rows go and asks whether to go on.

## How it works

<!-- task:summary 5e7bdd12 -->

1. It waits for a running scan or fetch to end, and holds back the next ones until it is done.
2. For every TMDB or TVDB connection whose *Details to Keep* is *Standard*, it deletes the connection's links from titles to keywords, companies, ratings, and official lists, a range of titles at a time, so the rest of Tabularr goes on working.
3. It then deletes each keyword, company, rating, and list that no connection links to any more.
4. Last, it deletes the connection's releases, trailers, awards, links, and four kinds of credits, and empties the country, the language, and the type of each other name, a range of titles at a time.

### Undo

Set *Details to Keep* to *Detailed* again. Tabularr then asks the provider again about every title over the next 60 days, a share each day, and keeps the details again.

## What it needs

<!-- task:needs 5e7bdd12 -->

It does not contact TMDB or TVDB.

## Options

<!-- task:options 5e7bdd12 -->

## What it skips

<!-- task:skips 5e7bdd12 -->

Everything else the connection fetched stays: the titles, their plots, genres, and ratings, the seasons and episodes, the cast and crew, and the matches you confirmed. A connection whose *Details to Keep* is still *Detailed* keeps its details.

## What overrides it

<!-- task:overrides 5e7bdd12 -->

Nothing overrides it. A run that you cancel leaves the rest, and the next fetch of each title keeps no details either, so a title's details go then at the latest.

## Pitfalls and quirks

### The database file stays the same size

Tabularr reuses the freed space, and gives it back to the disk after *Optimize* on {page:Settings.Database}.

## Examples

A TMDB connection that kept the details of a large library's movies and series held about 23 MB of them, about 5 MB for every 10,000 titles. After you set its *Details to Keep* to *Standard* and save, the dialog says how many rows go, and this task deletes them a range of titles at a time.
