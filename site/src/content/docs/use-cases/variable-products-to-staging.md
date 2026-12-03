---
title: "Variable products to staging"
description: "A store's variable products moved with their global attributes — Color, Size — so every variation can be chosen and bought on the other site."
---

## The scenario

The local store sells a T-shirt as a variable product: the global attributes **Color** (Red, Blue) and **Size** (Small, Large), set up in **Products → Attributes**, make four variations, each with its own price, SKU and stock. WooCommerce keeps those attributes in a table of its own, not in posts or terms, so a WXR alone doesn't hold them: on a site without them, the importer drops their terms and the product arrives without options to choose — its variations are there, but nobody can buy them.

## The steps

1. On the local site, **Tools → Export**: check **Products** (all of them, or the T-shirt alone: its variations come with it).
2. **Export**, and on staging import the file (**Tools → Import → WordPress**, the Copies screen, an agent through the `eizport/import` ability, or `wp eizport import`).

## What the file carries

- The product and every variation, with their prices, SKUs, stock and images.
- The terms of each global attribute the products use (*Red*, *Blue*, *Small*, *Large*), with each attribute's definition: its name (*Color*), type, default sort order and whether it has archives.

On staging, the attributes the site lacks are created before the terms and the products are imported, however the import runs — a Playground .zip too, where Eizport isn't installed. The product page offers the options again, and each combination adds its variation to the cart.

## What it doesn't

- An attribute staging already has (same slug, *pa_color*) is used as it is: its name and settings aren't overwritten.
- A plain WXR made by another exporter names the attributes only through their slug: they're created with the slug as their name (*color*), to rename in **Products → Attributes**.
