<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Document;

use Illuminate\Contracts\Support\Htmlable;
use Jhuebel\Pmd\Parser\BlockParser;
use Jhuebel\Pmd\Render\HtmlRenderer;
use Jhuebel\Pmd\Validation\PmdError;
use Jhuebel\Pmd\Validation\Validator;

/**
 * A parsed PMD file (SPEC section 2).
 *
 * Printing the document in a Blade template (`{{ $document }}`) renders its body as HTML.
 * Use {@see toString()} for the PMD source.
 */
final class PmdDocument implements Htmlable
{
    public const VERSION = '0.1';

    /** @var list<array<string,mixed>>|null */
    private ?array $blocks = null;
    private ?\Jhuebel\Pmd\Style\Stylesheet $parsedStyle = null;

    /**
     * @param list<array{0: string, 1: string}> $meta entries in file order
     * @param array<string,Asset> $assets
     * @param list<array{0: string, 1: string}> $form entries in file order
     * @param list<array{args: string, content: string}> $signatures
     */
    public function __construct(
        public readonly array $meta,
        public readonly string $body,
        public readonly ?string $style = null,
        public readonly array $assets = [],
        public readonly ?string $layout = null,
        public readonly array $form = [],
        public readonly ?string $comments = null,
        public readonly array $signatures = [],
        public readonly string $version = self::VERSION,
    ) {
    }

    /** Parses PMD source. @throws \Jhuebel\Pmd\Exceptions\PmdException */
    public static function parse(string $source): self
    {
        return (new \Jhuebel\Pmd\Parser\ContainerParser())->parse($source);
    }

    /** @param array<string,string|list<string>> $meta */
    public static function make(string $body, array $meta = []): self
    {
        $entries = [];
        foreach ($meta as $key => $values) {
            foreach ((array) $values as $v) {
                $entries[] = [$key, (string) $v];
            }
        }
        return new self($entries, $body);
    }

    // --- Meta ---------------------------------------------------------------

    /** @return list<string> every value of a key, in order */
    public function meta(string $key): array
    {
        $out = [];
        foreach ($this->meta as [$k, $v]) {
            if ($k === $key) {
                $out[] = $v;
            }
        }
        return $out;
    }

    public function title(): ?string
    {
        return $this->meta('title')[0] ?? null;
    }

    /** @return list<string> */
    public function authors(): array
    {
        return $this->meta('author');
    }

    public function date(): ?string
    {
        return $this->meta('date')[0] ?? null;
    }

    public function language(): ?string
    {
        return $this->meta('lang')[0] ?? null;
    }

    public function subject(): ?string
    {
        return $this->meta('subject')[0] ?? null;
    }

    /** @return list<string> */
    public function keywords(): array
    {
        return $this->meta('keyword');
    }

    // --- Form ---------------------------------------------------------------

    /** @return array<string,string> */
    public function formValues(): array
    {
        $out = [];
        foreach ($this->form as [$k, $v]) {
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * Returns a copy with other form answers. Only the form section changes (SPEC 2.3).
     *
     * @param array<string,string|bool> $values a bool is written as yes/no
     */
    public function withFormValues(array $values): self
    {
        $entries = [];
        foreach ($values as $k => $v) {
            $entries[] = [(string) $k, is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v];
        }
        return $this->copy(form: $entries);
    }

    // --- Changes ------------------------------------------------------------

    public function withBody(string $body): self
    {
        return $this->copy(body: $body);
    }

    public function withMeta(string $key, string ...$values): self
    {
        $entries = array_values(array_filter($this->meta, static fn ($e) => $e[0] !== $key));
        foreach ($values as $v) {
            $entries[] = [$key, $v];
        }
        return $this->copy(meta: $entries);
    }

    public function withAsset(Asset $asset): self
    {
        return $this->copy(assets: [...$this->assets, $asset->id => $asset]);
    }

    public function withStyle(?string $style): self
    {
        return $this->copy(style: $style);
    }

    // --- Reading the body ---------------------------------------------------

    /**
     * The blocks of the body (see {@see BlockParser}).
     *
     * @return list<array<string,mixed>>
     * @throws \Jhuebel\Pmd\Exceptions\PmdException
     */
    public function blocks(): array
    {
        return $this->blocks ??= (new BlockParser())->parse($this->body);
    }

    /**
     * The parsed style section, or null when the file has none.
     *
     * @throws \Jhuebel\Pmd\Exceptions\PmdException `bad-style`
     */
    public function style(): ?\Jhuebel\Pmd\Style\Stylesheet
    {
        return $this->style === null ? null : ($this->parsedStyle ??= (new \Jhuebel\Pmd\Style\CssParser())->parse($this->style));
    }

    /** @return list<array<string,mixed>> */
    public function commentBlocks(): array
    {
        return $this->comments === null ? [] : (new BlockParser())->parse($this->comments);
    }

    // --- Output -------------------------------------------------------------

    /** @param array<string,mixed> $options see {@see HtmlRenderer} */
    public function html(array $options = []): string
    {
        return (new HtmlRenderer($options))->render($this);
    }

    public function toHtml(): string
    {
        return $this->html();
    }

    /** The PMD source. */
    public function toString(): string
    {
        $out = "%PMD-{$this->version}\n%PMD:meta\n";
        foreach ($this->meta as [$k, $v]) {
            $out .= "$k: $v\n";
        }
        $out .= "%PMD:body\n" . ($this->body === '' ? '' : $this->body . "\n");
        if ($this->style !== null) {
            $out .= "%PMD:style\n" . ($this->style === '' ? '' : $this->style . "\n");
        }
        foreach ($this->assets as $a) {
            $out .= "%PMD:asset {$a->id} {$a->mediaType} {$a->encoding}\n" . ($a->content === '' ? '' : $a->content . "\n");
        }
        if ($this->layout !== null) {
            $out .= "%PMD:layout\n" . ($this->layout === '' ? '' : $this->layout . "\n");
        }
        if ($this->form !== []) {
            $out .= "%PMD:form\n";
            foreach ($this->form as [$k, $v]) {
                $out .= "$k: $v\n";
            }
        }
        if ($this->comments !== null) {
            $out .= "%PMD:comments\n" . ($this->comments === '' ? '' : $this->comments . "\n");
        }
        foreach ($this->signatures as $s) {
            $out .= '%PMD:signature' . ($s['args'] !== '' ? ' ' . $s['args'] : '') . "\n" . ($s['content'] === '' ? '' : $s['content'] . "\n");
        }
        return $out . "%PMD:end\n";
    }

    // --- Validation ---------------------------------------------------------

    /** @return list<PmdError> */
    public function validate(): array
    {
        return (new Validator())->validate($this);
    }

    public function isValid(): bool
    {
        return $this->validate() === [];
    }

    /**
     * @param array<string,mixed> $changes
     */
    private function copy(
        ?array $meta = null,
        ?string $body = null,
        ?array $assets = null,
        ?array $form = null,
        ?string $style = null,
    ): self {
        return new self(
            $meta ?? $this->meta,
            $body ?? $this->body,
            $style ?? $this->style,
            $assets ?? $this->assets,
            $this->layout,
            $form ?? $this->form,
            $this->comments,
            $this->signatures,
            $this->version,
        );
    }
}
