# html-editor — a tiny landing page editor

**English** | [Русский](README.ru.md)

A single PHP file that turns any static HTML page into an editable one: text,
images and links are edited right on the page, and every save creates a version
you can roll back to. No database, no dependencies, no user accounts — just one
password.

## Features

- **Edit right on the page**: text, images, links. A formatting toolbar
  (bold, italic, lists, links, undo/redo) and saving with `Ctrl+S`.
- **Works with any page.** Blocks marked with the `editable` attribute are
  editable, and on a page without markup the free mode finds text blocks and
  images by itself.
- **Markup mode**: pin down the set of editable blocks by clicking on the page.
- **Source editor**: edit the whole HTML file right from the admin panel.
- **Versions**: a snapshot on every save, preview, rollback and a line-by-line
  diff between any two versions.
- **Surgical saves**: only the edited fragments change, the rest of the file
  stays byte-for-byte identical.
- **Subdirectories**: every HTML file of the site is editable, not just the
  ones in the root.
- **English and Russian interface**: picked from the browser settings and
  switchable on any admin page.

## Quick start

Try it locally (requires PHP 7.1+ or Docker):

```bash
git clone https://github.com/toliklunev/html-editor.git
cd html-editor

php -S localhost:8080
# or without a local PHP:
docker run --rm -it -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" -p 8080:8080 \
  php:8.3-cli php -S 0.0.0.0:8080
```

Open <http://localhost:8080/editor.php>, set a password and try the demo pages:

- `index.html` — a landing page marked up with `editable` attributes;
- `plain.html` — a plain page without any markup, to try free mode and
  markup mode;
- `ru/index.html` and `ru/plain.html` — the same pages in Russian (they also
  show how pages in subdirectories are handled).

## Installing on a site

1. Put `editor.php` in the site root, next to `index.html`.
2. Optionally mark editable elements with the `editable` attribute:

   ```html
   <h1 editable>Heading</h1>
   <p editable>A paragraph, may contain <strong>markup</strong> inside.</p>
   <img editable src="photo.jpg" alt="…">          <!-- click to replace the image -->
   <a class="cta" href="#order" editable>Button</a> <!-- text + link address -->
   ```

   Markup is not required: the editor opens such a page in free mode, and the
   **Mark up** button in the admin panel helps pin down the set of blocks.

3. Open `https://your-site/editor.php` — on the first run the editor asks you to
   set a password (stored as a hash in `lp-data/config.json`).

Requirements: PHP 7.1 or newer (tested on every release from 7.1 to 8.5), write access
to the site directory. No extensions beyond the default ones are needed: `mbstring`,
`ctype` and `fileinfo` are used when available but are not required.
Visitors notice nothing: browsers ignore the `editable` attribute, and the page
remains plain static HTML served without PHP.

## Usage

- **Dashboard** (`editor.php`): HTML files in the directory and its
  subdirectories, their versions, password change.
- **Language**: the interface follows the browser language (Russian for
  Russian-speaking browsers, English otherwise). The English · Русский switch at
  the top of every admin page overrides it; the choice is remembered in a cookie.
- **Edit** opens the page in editing mode: editable blocks
  are outlined with a dashed line, text is edited on click, an image is replaced
  by clicking on it (uploads go to `uploads/`). The toolbar provides bold,
  italic, underline, strikethrough, lists, links (create, change, remove —
  `Ctrl+K`), clear formatting, undo/redo. Save with the button or `Ctrl+S`
  (works with the Russian keyboard layout too).

  A page **without markup** opens in **free mode**: the editor finds text blocks
  and images itself and makes them editable — nothing needs to be set up or
  written to the file. For a marked-up page, free mode is available via the
  **All blocks** link on the editor toolbar (or `&all=1` in the URL) — handy
  when you need to fix a block that has no attribute.
- **Mark up** works with any page, including pages that were never prepared
  for editing: the editor heuristically suggests text blocks and images (they
  get highlighted), you add or remove blocks by clicking on the page, and
  **Save markup** writes the `editable` attributes into the HTML file (with a
  version snapshot, so the markup is easy to roll back). Entering the mode again
  lets you change the markup — deselected blocks lose the attribute.
- **Code** opens the HTML source editor right in the admin panel: full file
  editing, `Ctrl+S`, conflict protection and the same versioning. Also handy
  for placing `editable` by hand where the heuristic falls short.
- **Versions**: on every save (including markup and source edits)
  the previous state of the file goes to `lp-data/versions/<file>/` (up to 50
  versions are kept). Any version can be previewed and restored; before a
  rollback the current state is saved as a version too.
- **Version comparison**: in the version list pick two points in the "before" /
  "after" columns, the current file included, and press
  **Compare: before → after**.
  A line-by-line diff opens with line numbers: removed lines in red, added in
  green, unchanged stretches collapsed. Clicking a version's date compares it
  with the current file right away.

## How it works

On save the browser sends only the contents of editable blocks (plus the
`src`/`href` attributes), and PHP replaces exactly those fragments in the source
file. The rest of the markup — comments, scripts, formatting — stays untouched
byte-for-byte. On a marked-up page blocks are located by the `editable`
attribute; in free mode, by a "tag name + ordinal number in the document" pair
(the numbers are captured on load and recalculated after every save). If the
file on disk changed while the editor was open, saving is blocked so that
someone else's edits are not overwritten.

Interface strings are written in English right in the code; the Russian
translations live in the `ru_strings()` dictionary at the end of `editor.php`.

## Limitations

- `editable` elements must have an **explicit closing tag** (`<p>…</p>`, not `<p>…`).
- Don't put `editable` on elements created or rewritten by the page's
  JavaScript — whatever is visible at the moment of saving is what gets saved.
- `*.html` / `*.htm` files are edited in the `editor.php` directory and its
  subdirectories (up to 8 levels deep; hidden directories such as `.git` and the
  service `lp-data`/`uploads` directories are skipped). A page from a
  subdirectory is served to the editor with a `<base>` tag so that its relative
  paths to images and styles keep working; the tag never ends up in the saved file.
- The parser correctly skips the contents of `<script>`, `<style>` and HTML
  comments, but exotic cases like a `"</div>"` string inside a tag attribute
  may confuse it.
- Markup mode and free mode match blocks by the tag's ordinal number in the
  document, so on pages where JavaScript adds elements on load the addressing
  may miss — the result is visible immediately, and a version snapshot lets you
  roll back. For such pages it's more reliable to pin down the markup with
  attributes (Mark up) or place them in the source editor.

## Security

- Password login, hashed with `password_hash()`; after 5 failed attempts login
  is locked for a minute. The session cookie is `HttpOnly` and `SameSite=Lax`,
  every state-changing request is protected by a CSRF token.
- Image uploads: real MIME type check (JPEG/PNG/GIF/WebP/AVIF), 10 MB limit,
  random file names. SVG is deliberately not allowed (XSS risk).
- File paths are validated: `..`, absolute paths, hidden directories, the
  service `lp-data` directory and symlinks pointing outside the site directory
  are rejected.
- The `lp-data/` directory is closed to direct access via `.htaccess` (Apache).
  **For nginx, add to the server config:**

  ```nginx
  location ~ ^/lp-data/ { deny all; }
  ```

- Use HTTPS: over plain HTTP the password and session cookie travel unencrypted.
- Forgot the password? Delete `lp-data/config.json` and set a new one on the
  next login.

## Layout

```
site/
├── index.html        # site pages — with editable attributes or without
├── promo/…           # subdirectories are editable too
├── editor.php        # the whole editor — the only file you need to add
├── uploads/          # uploaded images (created automatically)
└── lp-data/          # service data (created automatically, block web access!)
    ├── config.json   # password hash
    └── versions/     # versions per file
```

The repository also contains the demo pages `index.html` and `plain.html`,
plus their Russian versions in `ru/`.

## License

[MIT](LICENSE) © 2026 Anatoly Lunev
