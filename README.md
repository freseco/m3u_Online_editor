# Fast Web M3U Online Editor

A lightweight, zero-dependency, client-side web editor and cleaner for IPTV `.m3u` / `.m3u8` playlists, built by **freseco**. Includes a standalone single-file editor ([editor.html](editor.html)), an installable Progressive Web App ([pwa/](pwa/)), and an optional hardened PHP proxy ([proxy.php](proxy.php)) for loading CORS-protected URLs and checking stream availability.

> **Disclaimer:** This project is a client-side editing tool. It does not provide, host, or sell any IPTV playlists or paid channels.

---

## Features

### Playlist Loading & Parsing
- **Local file upload:** Open `.m3u` and `.m3u8` files directly in the browser — files never leave your device.
- **Remote URL loading:** Load playlists from `http://` / `https://` URLs through `proxy.php` (with direct `fetch` fallback when allowed by CORS).
- **Non-blocking parser:** An inline Web Worker parses large playlists without freezing the UI.
- **Directive support:** Handles `#EXTINF` metadata (`group-title`, `tvg-logo`, `tvg-id`), `#EXTGRP`, `#EXTVLCOPT`, `#KODIPROP`, and bare stream URLs (`http`, `https`, `rtmp`, `rtmps`, `rtsp`, `mms`, `udp`, `rtp`).

### Group Management & Ordering
- Live search/filter across groups and select-all toggle for visible groups.
- Create, rename, and delete individual groups.
- Bulk delete **marked** groups or **unmarked** groups.
- Full group ordering:
  - Sort **A–Z** or **Z–A**.
  - **Drag-and-drop** handle (mouse and touch via Pointer Events) with visual drop indicators and edge auto-scroll.
  - Clickable **`1..N` position badge** to jump a group directly to a target position.
  - **`▲` / `▼` step buttons** to nudge a group up or down one position.
  - Move checked groups to the **top (`⏫`)** or **bottom (`⏬`)** while preserving their relative order.

### Channel Management & Ordering
- Live search/filter by channel name or stream URL.
- Infinite-scroll pagination (**50 channels per page**) for smooth browsing on large playlists.
- Full in-group channel ordering (preserving other groups untouched):
  - Sort **A–Z** or **Z–A**.
  - **Drag-and-drop** handle (mouse and touch via Pointer Events) with drop indicators, edge auto-scroll, and automatic loading of paginated rows while dragging downward.
  - Clickable **`1..N` position badge** to jump a channel directly to a target position.
  - **`▲` / `▼` step buttons** (automatically disabled at the first and last positions).
  - Move checked channels to the **top (`⏫`)** or **bottom (`⏬`)** of the group.
- Channel editing & actions:
  - Rename channel.
  - Edit EPG identifier (`tvg-id`).
  - Copy stream URL to clipboard.
  - Open `.m3u8` streams in an external HLS web player (`hls-js.netlify.app`).
  - Check stream reachability (`Online` / `Offline` HTTP status via `proxy.php`).
  - Move single or multiple selected channels to another group, `[None]`, or create a new group on the fly.
  - Delete single or selected channels.
- Preserves scroll position and checked checkboxes across ordering updates.

### Export
- **Full playlist (`lista_editada_completa.m3u`):** Exports all groups and channels in their exact customized order, rewriting `group-title` (or removing it for ungrouped channels) while preserving `tvg-id` and `#EXTVLCOPT` / `#KODIPROP` lines.
- **Selected channels only (`canales_seleccionados.m3u`):** Exports only the currently checked channels.

### Interface & PWA
- Instant **Spanish (`ES`) / English (`EN`)** language toggle.
- **Light / Dark** theme toggle persisted in `localStorage`.
- Responsive layout for desktop, mobile portrait, and mobile landscape.
- Installable **Progressive Web App** in `pwa/` with offline asset caching via Service Worker.

---

## Project Structure

```text
.
├── editor.html        # Standalone single-file web editor
├── proxy.php          # Optional SSRF-hardened PHP proxy (fetch & stream check)
├── pwa/
│   ├── index.html     # PWA version of the editor (registers Service Worker)
│   ├── manifest.json  # Web app manifest
│   ├── sw.js          # Cache-first Service Worker (excludes proxy.php)
│   ├── proxy.php      # Identical copy of proxy.php for standalone pwa/ deployment
│   ├── icon-192.png   # PWA icon (192x192)
│   └── icon-512.png   # PWA icon (512x512)
├── .gitignore
└── README.md
```

---

## Getting Started & Deployment

### Option 1 — Local Files Only (No Server)
Open [editor.html](editor.html) directly in any modern browser.
- Local `.m3u`/`.m3u8` upload, editing, ordering, and export work completely offline.
- Remote CORS-protected URLs and stream reachability checks require hosting with PHP (`proxy.php`).

### Option 2 — Local Development Server (PHP)
From the repository root, start PHP's built-in server:

```bash
php -S 127.0.0.1:8080
```

Then open:
- Standalone editor: `http://127.0.0.1:8080/editor.html`
- PWA version: `http://127.0.0.1:8080/pwa/`

### Option 3 — Web Server / Shared Hosting
Upload the files to any Apache/Nginx server running **PHP 7.4+ or 8.x**:
- The **cURL** PHP extension is recommended; `allow_url_fopen` is supported as a fallback transport.
- Many shared hosts block outbound connections on ports other than `80` and `443`. If loading an IPTV URL fails with a port-unreachable error, download the `.m3u` file in your browser and open it with **Select local file**.

### PWA Deployment Notes
- Serve `pwa/` over **HTTPS** (or `localhost`) so the browser can register `pwa/sw.js` and offer installation.
- `pwa/sw.js` uses a cache-first strategy for static assets while always bypassing cache for `proxy.php`.
- **Whenever you update `pwa/index.html` or manifest assets**, bump `CACHE_NAME` in [pwa/sw.js](pwa/sw.js) (currently `m3u-editor-v7`) so returning users receive the latest version.

---

## `proxy.php` API & Security

`proxy.php` accepts `POST` (JSON or form-encoded) and `GET` requests (plus `OPTIONS` preflight for CORS).

### Parameters
| Parameter | Required | Default | Description |
| --- | --- | --- | --- |
| `url` | Yes | — | Target public `http://` or `https://` URL |
| `action` | No | `fetch` | `fetch` to download the playlist, or `check` to probe reachability |

### Actions
- **`action=fetch`**
  - Returns the normalized UTF-8 playlist text (`Content-Type: text/plain; charset=utf-8`).
  - Automatically rotates User-Agent headers (`VLC`, `IPTVSmartersPlayer`, `Chrome`) for IPTV/Xtream URLs (`get.php`, `player_api.php`, `type=m3u`, `output=...`) and tries `Chrome` then `VLC` for general URLs.
- **`action=check`**
  - Sends a lightweight request (5 s connect timeout, 8 s total timeout) and returns JSON:
    ```json
    { "http_code": 200 }
    ```

### Security & Reliability Controls
- **SSRF protection:** Allows only `http` and `https`; blocks `localhost`, `.localhost`, `.local`, `.internal`, and private/reserved IPv4 and IPv6 ranges.
- **DNS pinning:** Resolves the hostname first, validates all returned IPs, and pins cURL connections via `CURLOPT_RESOLVE`.
- **Redirect validation:** Disables automatic redirects and manually follows up to 5 hops, re-validating every redirect target against the SSRF rules.
- **Size & content checks:** Enforces a **150 MB** maximum playlist size (`TOO_LARGE`) and rejects binary streams (`BINARY_STREAM`) instead of loading them into memory.
- **Encoding normalization:** Detects and converts UTF-16 (LE/BE) and invalid UTF-8 / Windows-1252 chunks to clean UTF-8 on the fly.

---

## Architecture Notes
- **Zero build step:** Pure HTML, CSS, and vanilla JavaScript — open or deploy directly with no bundler or package manager.
- **Single-source editing workflow:** `editor.html` and `pwa/index.html` share the same core logic and translations; keep both files in sync when adding features (and keep `proxy.php` and `pwa/proxy.php` identical).
- **In-place ordering:** Reordering channels inside a group mutates only that group's slots within the `tracks` array, keeping all other groups and export ordering consistent.
- **Pointer Events drag-and-drop:** Uses `pointerdown` / `pointermove` / `pointerup` with `setPointerCapture` so drag reordering works consistently across mouse, trackpad, and touch devices.
