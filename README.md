# pan

PHP manual pages for your terminal, built from the official PHP manual source
([php/doc-en](https://github.com/php/doc-en)).

```
pan array_reverse
pan DateTime::add        # also DateTime->add, datetime.add, date_add
pan -k "reverse"         # search names and one-line summaries
pan -u                   # pull the latest pages
```

## Install

```sh
git clone https://github.com/woodyednin/pan ~/pan
ln -s ~/pan/pan ~/.local/bin/pan     # or anywhere on your PATH
```

Updating is `pan -u`, which runs `git pull --ff-only` in the clone.

The pages are in section 3, in `man3/`. They're deliberately **not** meant to
go on your `MANPATH`: names like `printf`, `sleep`, `sort` and `exit` would clash
with the C library's man pages. `pan` looks pages up in its own index.

`pan` displays pages with `man -l` (Linux), or with `mandoc` or `groff` if those
are what you have.

## What's covered

About 4,300 pages: every function and method page in the manual (`refentry`
pages), with aliases (e.g. `date_add` → `DateTime::add`) in the index.

Sections are converted directly from the manual's DocBook source, so the text
is the official text: synopsis, description, parameters, return values,
errors, changelog, examples, notes and see also.

Known gaps:

- About 260 pages are marked "currently not documented" in the manual itself
  (mostly `intl` and some SPL iterators). Those give a signature only.
- Class overview pages (`pan DateTime`) aren't built yet; only the method pages are.
- A few shared snippets pulled in with `xi:include` are skipped. These are mostly
  class synopses.
- User-contributed notes from php.net aren't included. They aren't in the
  manual's source.

## Unofficial notes

Put a plain-text file at `notes/<page>.txt` (e.g. `notes/array_reverse.txt`,
`notes/datetime.add.txt`) and the build appends it as a clearly labelled
**PAN NOTES (UNOFFICIAL)** section. Paragraphs are separated by blank lines;
lines indented two spaces are shown as code.

## Rebuilding

```sh
git clone --depth 1 https://github.com/php/doc-en.git /tmp/doc-en
php tools/build.php /tmp/doc-en .
```

A GitHub Action (`.github/workflows/rebuild.yml`) does this weekly and commits
only when the manual has changed. `SOURCE` records which doc-en commit the
pages came from.

## License

The PHP Manual is © the PHP Documentation Group and licensed under
[CC BY 3.0](https://creativecommons.org/licenses/by/3.0/). Every generated page
credits it in its SOURCE section.
