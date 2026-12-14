# Portable Markdown (PMD) for Laravel

[![tests](https://github.com/jhuebel/laravel-pmd/actions/workflows/tests.yml/badge.svg)](https://github.com/jhuebel/laravel-pmd/actions/workflows/tests.yml)
[![license: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Read, write, validate and render [Portable Markdown](https://portablemarkdown.com/) (`.pmd`) documents in PHP and Laravel.

PMD is a plain-text document format: one UTF-8 file holds the text, styles, fonts, images, form answers and comments of a document. This package implements the **[PMD 0.1 draft](https://github.com/portable-markdown/spec/blob/main/SPEC.md)**. The format may change before 1.0, and so may this package.

```pmd
%PMD-0.1
%PMD:meta
title: Invoice 2026-0412
lang: en
%PMD:body
# Invoice 2026-0412 {#top}

::: table
:: column
:: column {name=net type=number decimals=2}

| Item  | Net     |
|:--|--:|
| Paper | 54.00   |
| Toner | 1238.00 |
| Total | 1292.00 | {is="sum(above)"}
:::
%PMD:end
```

## Requirements

PHP 8.2+ with Laravel 12, or PHP 8.3+ with Laravel 13 (Laravel 13 itself needs 8.3). (Laravel 11 is not supported: it is past its security-support window and every release has a published advisory.)

## Installation

```bash
composer require jhuebel/laravel-pmd
```

The service provider and the `Pmd` facade are discovered automatically. To change the rendering defaults:

```bash
php artisan vendor:publish --tag=pmd-config
```

## Usage

### Parse and read

```php
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Laravel\Facades\Pmd;

$doc = Pmd::parse(file_get_contents('invoice.pmd'));   // or PmdDocument::parse($source)

$doc->title();        // "Invoice 2026-0412"
$doc->authors();      // ["..."]
$doc->language();     // "en"
$doc->formValues();   // ["full-name" => "Ada Lovelace", ...]
$doc->assets;         // array<string, Asset>
$doc->blocks();       // the body as a tree
```

`parse()` throws `Jhuebel\Pmd\Exceptions\PmdException` for a file that cannot be read. Its `errorCode` is the spec's error name (`bad-indent`, `missing-end`, ...).

### Render to HTML

```php
Pmd::html($doc);                              // or Pmd::html($source)
$doc->html(['heading_offset' => 1]);
```

In Blade, a document prints as HTML, and there is a directive:

```blade
{{ $document }}
@pmd($document)
```

The renderer produces HTML that reflows. It does not apply PMD's fixed page layout; that is for a PMD viewer. Output is escaped, raw HTML cannot be written in PMD, images come only from the file's own assets, and links keep their `href` only for `http`, `https`, `mailto` and `tel` (set `allowed_schemes` to change this).

### Validate

```php
$errors = Pmd::check($source);     // list<PmdError>, empty when valid
foreach ($errors as $e) {
    echo $e->code, ': ', $e->message;   // e.g. "wrong-value: The cell holds ..."
}
```

In a form request:

```php
use Jhuebel\Pmd\Laravel\Rules\ValidPmd;

$request->validate(['document' => ['required', new ValidPmd]]);   // a string or an uploaded .pmd file
```

From the command line:

```bash
php artisan pmd:check storage/app/*.pmd
```

### Create and change documents

```php
$doc = Pmd::make("# Hello\n\nWorld.", ['title' => 'Hello', 'author' => ['Ada', 'Bo']]);
$doc = $doc->withAsset(Asset::fromBinary('logo', 'image/png', $bytes));
file_put_contents('hello.pmd', $doc->toString());

// Filling in a form changes the form section and nothing else.
$filled = $doc->withFormValues(['full-name' => 'Ada Lovelace', 'terms' => true]);
```

Documents are immutable: `with...()` methods return a copy.

### Eloquent

```php
use Jhuebel\Pmd\Laravel\Casts\AsPmd;

protected $casts = ['document' => AsPmd::class];   // text column <-> PmdDocument
```

## What is implemented

| | |
|:--|:--|
| Container (`%PMD:` sections, meta, assets, form, comments, signature kept as text) | yes |
| Body: headings, paragraphs, code, quotes, lists, rules, directives, attributes | yes |
| Inlines: emphasis, code, links, images, inline directives, escapes, hard breaks | yes |
| Tables, `table` directive, typed columns, joined cells (`<` and `^`) | yes |
| Formulas, checked with exact fractions (`wrong-value`, `bad-formula`) | yes |
| Forms and comments, including quote matching | yes |
| Layout section form (`bad-layout`, `unsupported-layout`) | yes |
| 0.2 draft, style layer: CSS subset parser, selectors and cascade, default stylesheet, integer units, `@page` and margin boxes, page labels, number display, fonts, images, form-field boxes | yes |
| 0.2 draft, `bad-style`, `reserved-name`, `bad-font`, `unknown-asset`, `no-font`, `missing-glyph`, `unsupported-script`, `unknown-meta`, `nested-columns`, `bad-image` | yes, only for files with a style section |
| 0.2 draft, layout engine: text shaping, line breaking, bidi, table sizing, pagination, columns, `stale-layout`, `overfull-*`, `unstable-reference` | **no** |
| Signatures | kept, not interpreted (the spec reserves them) |

The package is tested against the [spec repository's](https://github.com/portable-markdown/spec) own samples: every valid sample validates, and every file in `samples/invalid/` reports the error it is named after, except `stale-layout`.

To run the full-size samples yourself:

```bash
git clone https://github.com/portable-markdown/spec
PMD_SPEC_SAMPLES=$PWD/spec/samples vendor/bin/phpunit
```

### The 0.2 style layer

`Pmd::parse($text)->style()` returns the parsed style sheet (rules, `@font-face`, `@page`). The HTML renderer turns it into scoped CSS (option `'style' => 'auto'|true|false`), including embedded fonts, page size, margin boxes and formatted numbers. The classes in `Jhuebel\Pmd\Style` (`Length`, `StyleResolver`, `PageSetup`, `PageLabels`, `NumberFormat`, `FontInfo`, `ImageInfo`, `FormBoxes`) compute the values a layout engine needs, as integer units (1 unit = 1/1000 pt). The package does not lay out pages itself.

## Testing

```bash
composer install
vendor/bin/phpunit
```

## Licence

MIT. See [LICENSE](LICENSE). The PMD specification and its sample files are MIT-licensed by their authors; the fonts embedded in the spec's samples are under the SIL Open Font License and are not part of this package.
