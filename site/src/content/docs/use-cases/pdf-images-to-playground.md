---
title: "PDF images to Playground"
description: "Products whose image is a PDF — a spec sheet, a catalog page — keep showing it in a Playground demo or on a host without Ghostscript."
---

## The scenario

The store sells parts, and some products use their PDF spec sheet as the product image: in the picker, **All media items** lets you choose a PDF. The server has Imagick with Ghostscript, so WordPress made a preview of each PDF's first page (`spec-sheet-pdf.jpg` and its sizes), and the shop shows it. The products go to a WordPress Playground demo for a client.

WordPress Playground — like many hosts — has no Ghostscript. The importer makes each attachment's sizes again, can't make a PDF's preview, and the products would arrive with no image.

## The steps

1. On the store, **Tools → Export**: check **Products** (or the ones for the demo), with **Media files** on.
2. Pick the **Playground** format, export, and open the .zip in Playground (or import a bundle on the other site).

## What the file carries

- The PDF itself, and the preview WordPress made of it: `spec-sheet-pdf.jpg` and each of its sizes, next to the PDF under `uploads/`.
- On import, when the site couldn't make the preview, the bundle's goes back in its place (in Playground too, where Eizport isn't installed) and the attachment gets its sizes: the product shows the same image as on the store.

## What it doesn't

- A PDF without a preview on the store (made without Ghostscript) has none to carry: it stays a file without an image, as it was.
- A site that can make previews makes its own; the bundle's aren't used.
