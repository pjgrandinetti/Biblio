# BibTeX Manager

A lightweight, self-hosted web app for managing BibTeX references. Built for small research groups who want shared, browser-accessible bibliography management without database dependencies.

## Features

- **DOI/arXiv Lookup** — Auto-fetch metadata from CrossRef (with Semantic Scholar fallback) or arXiv
- **Smart Title Formatting** — Automatic LaTeX notation for isotopes (`17O` → `{$^{17}$O}`), subscripts, and chemical formulas
- **Journal Abbreviations** — ~4,700 abbreviations from JabRef database with custom overrides
- **Import/Export** — Merge existing .bib files with duplicate detection; download anytime
- **Single-User Session Lock** — Prevents concurrent editing conflicts; auto-expires after 30 min
- **Bulk Operations** — Refresh all DOIs, clean all titles
- **Sync Check** — Compare any `.bib` file with the database to see what is missing, extra, or different
- **Cited Subset Export** — Download only the entries a manuscript cites, from its `.aux` file or a list of keys
- **Key Aliases** — A renamed entry remembers its former keys, so older manuscripts can still be matched
- **LaTeX Checks on Save** — Warns about characters that will not compile, with suggested replacements
- **Change Log** — Who added, changed, renamed, or deleted which entry, and when

## Tech Stack

- **Frontend:** Vanilla HTML/CSS/JS (no build step)
- **Backend:** PHP 8.0+ (standard on shared hosting)
- **Storage:** Plain `.bib` file (direct LaTeX compatibility)
- **Auth:** HTTP Basic Auth via `.htaccess`

## Quick Start

1. Upload the `public/` folder to your web server
2. Configure HTTP Basic Auth:
   ```bash
   mv .htaccess.example .htaccess
   # Edit AuthUserFile path, then:
   htpasswd -c .htpasswd username
   ```
3. Visit the URL and log in

### Shared Hosting (Bluehost, HostGator, GoDaddy, etc.)

Most shared hosts use cPanel:

1. **Upload files:** cPanel → File Manager → navigate to `public_html` (or a subdirectory like `public_html/biblio`) → Upload the contents of the `public/` folder
2. **Set permissions:** Right-click `refs.bib` → Permissions → set to 644
3. **Enable password protection:** cPanel → Directory Privacy (or "Password Protect Directories") → select the folder → enable protection and create a username/password
4. **Test:** Visit `yourdomain.com` (or `yourdomain.com/biblio`) and log in

No database setup, no SSH access, no composer install required.

## Usage

| Action | How |
|--------|-----|
| Add entry | "Add by DOI", "Add by arXiv", or "Add Manually" |
| Edit/Delete | Click a row's **Edit** button or its citekey |
| Check a manuscript's .bib | Tools → Compare .bib (Sync Check) |
| Export cited entries only | Tools → Export Cited Subset |
| See recent changes | Tools → Change Log |
| Bulk refresh | Tools → Refresh from DOIs |
| Clean titles | Tools → Clean Titles |
| Import | Tools → Import .bib |
| Export | "Download .bib" button |
| Logout | Releases session lock; close browser to clear credentials |

## Configuration

**Custom journal abbreviations:** Edit `journal-abbrevs-custom.json`:
```json
{
  "journal of magnetic resonance": "J. Magn. Reson."
}
```

**Citation key format:** Auto-generated as `journalabbr_volume_page_year`

## Keeping Manuscripts in Sync

The database is the single source of truth. Do not edit a manuscript's copy of the `.bib` file directly:
make every addition and correction here, then download the file again and replace the manuscript's copy.

- **Compare .bib** reports entries only in the file, only in the database, and entries whose fields differ.
  An entry that is in the file under a different key is matched by former key, DOI, or title.
- **Former keys (aliases).** When a citekey changes, by hand or through Deduplicate & Rekey, the old key is
  kept in the entry's `ids` field. Search, import, compare, and subset export all recognize former keys.
  Biber reads `ids` natively, so a manuscript citing an old key still resolves; BibTeX ignores the field.
- **LaTeX checks.** Saving an entry warns about text that will stop a LaTeX build, and offers a
  replacement where a safe one exists. A banner on the main page counts the entries that still have such
  text, and Tools → Validate Entries lists them. The checks cover:
  - unescaped `&`, `%`, `#`, and Unicode symbols, Greek letters, and private-use characters that pdfLaTeX
    cannot typeset (accented Latin letters are accepted);
  - HTML left over from publishers' metadata: entities such as `&amp;`, tags such as `<sub>`, and
    `[sup 7]`-style markup;
  - math mode: an unbalanced `$` (a literal dollar sign must be written `\$`), nested math such as
    `$_{$\pi$}$`, a double subscript or superscript, a text command inside math (`\textendash`), a
    non-ASCII character inside math, a math command outside math (`\alpha`, `\bar`), and `_` or `^`
    outside math.

  Formulas set entirely in math mode, such as `{$(Na_{2}O)$}`, compile but print in italics; they are
  reported as a style note, not as an error. The structural checks apply to the fields BibTeX typesets
  (author, title, journal, and so on), not to abstracts or links. The same checks run in the browser
  (`app.js`) and on the server (`api.php`); keep the two in step when changing either.

## Scripted Access (API)

All requests go to `api.php`. The actions below only read the database; they need no `session_id` and do
not take the single-user session lock. Send JSON with `Content-Type: application/json`.

| Action | Input | Returns |
|--------|-------|---------|
| `find` | any of `doi`, `citekey` (matches former keys), `author`, `title`, `year`, `q` (free text), `limit` | matching entries, each with `matchedBy` and `aliases` |
| `status` | — | entry count, SHA-256 and modification time of the file, number of entries with LaTeX problems |
| `diff` | `bibtex` (text) or a `file` upload | `inSync`, `onlyInDatabase`, `onlyInOther`, `different` |
| `export_subset` | `keys` (list or text), or `aux` (text) or a `file` upload | `bibtex`, `missing`, `renamed` |
| `changelog` | `limit`, `since` (ISO time) | change records, newest first |
| `validate_entry` | `entry` | LaTeX issues with suggested fixes |
| `validate_bibtex` | — | LaTeX issues for every entry |

`GET api.php?action=download` returns the whole file. Its SHA-256 equals the one `status` reports, so
`shasum -a 256 refs.bib` on a local copy shows whether that copy is current.

```bash
curl -u USER -H 'Content-Type: application/json' -d '{"action":"find","doi":"10.1016/0009-2614(85)80446-2"}' https://yourdomain.com/api.php
```

### Optional read-only token

By default the API is reached with the same HTTP Basic Auth login as the site. For scripts that should
not hold that password, a read-only token can be enabled. It is **off unless you set it up**:

1. Put a long random string (24 characters or more) in a file named `.api_token` next to `api.php`:
   `openssl rand -hex 32 > .api_token`
2. Enable the token block in `.htaccess` (see `.htaccess.example`), which lets requests that carry an
   `X-Biblio-Token` header reach `api.php`, and only `api.php`, without Basic Auth.
3. Send the token in that header: `curl -H "X-Biblio-Token: $TOKEN" ...`

A request with a token can download the file and use the read-only actions above. It can never add,
change, or delete entries. Anyone who holds the token can read the whole bibliography, so treat it like
a password, and delete `.api_token` to turn the feature off.

## Local Development

Requires PHP 8.0+. Auth is bypassed when running locally.

```bash
cd public && php -S localhost:8000
```

Then open http://localhost:8000

## Limitations

- Single-user access (session lock prevents conflicts, but no real-time collaboration)
- Metadata-only (no PDF attachments)
- The entry form keeps only the fields it shows; saving an edit drops others (for example `issn`, `month`)
- Upstream data quality varies—manual review recommended for critical entries

## Development

This project was "vibe coded" with AI assistance (GitHub Copilot / Claude).

## License

MIT
