---
title: Template — copy me for a new screen guide
summary: Not shown in the manual. Copy this file, rename it after the screen, fill it in.
---

# Screen name

One sentence: what this screen is for, in the words the staff use.

## Before you start

- what must already be true
- for example: the term is active, the pupil exists, the fee schedule is priced

## Step by step

1. First action.
2. Second action.
3. Where the user ends up.

## What the numbers mean

| Figure | Means |
|---|---|
| **Billed** | The invoice total after any discount |
| **Collected** | Money a bursar has confirmed |

## Common mistakes

> Put warnings and "do not do this" notes in a blockquote — they render as a
> highlighted callout.

## Front matter reference

| Key | Purpose |
|---|---|
| `title` | Heading in the contents rail and on the page |
| `route` | Symfony route name(s), comma separated. Matched exact first, then longest prefix |
| `scope` | `tenant` (staff + parents), `landlord` or `agent`. Empty = shown everywhere |
| `roles` | Comma separated roles that may read the guide. Empty = any signed-in user |
| `hidden` | `1` keeps the page reachable by the "?" icon but out of the contents rail |
| `summary` | One line shown under the title |
