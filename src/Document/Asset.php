<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Document;

/** One embedded file (`%PMD:asset <id> <media-type> <encoding>`). */
final class Asset
{
    public function __construct(
        public readonly string $id,
        public readonly string $mediaType,
        public readonly string $encoding,
        public readonly string $content,
    ) {
    }

    public static function fromBinary(string $id, string $mediaType, string $bytes): self
    {
        return new self($id, $mediaType, 'base64', chunk_split(base64_encode($bytes), 76, "\n") === '' ? '' : rtrim(chunk_split(base64_encode($bytes), 76, "\n"), "\n"));
    }

    public static function fromText(string $id, string $mediaType, string $text): self
    {
        return new self($id, $mediaType, 'utf8', $text);
    }

    /** True when a base64 asset decodes. */
    public function isValid(): bool
    {
        if ($this->encoding === 'utf8') {
            return true;
        }
        if ($this->encoding !== 'base64') {
            return false;
        }
        $clean = preg_replace('/\s+/', '', $this->content) ?? '';
        if ($clean === '' ) {
            return true;
        }
        return strlen($clean) % 4 === 0
            && preg_match('/^[A-Za-z0-9+\/]*={0,2}$/', $clean) === 1
            && base64_decode($clean, true) !== false;
    }

    /** The asset's bytes. */
    public function bytes(): string
    {
        if ($this->encoding === 'utf8') {
            return $this->content;
        }
        return (string) base64_decode(preg_replace('/\s+/', '', $this->content) ?? '', true);
    }

    public function dataUri(): string
    {
        if ($this->encoding === 'base64') {
            return 'data:' . $this->mediaType . ';base64,' . preg_replace('/\s+/', '', $this->content);
        }
        return 'data:' . $this->mediaType . ';base64,' . base64_encode($this->content);
    }
}
