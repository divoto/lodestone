<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Closure;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Record;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use LogicException;
use Smalot\PdfParser\Parser;

/** Text, Markdown, HTML and PDF files in a folder of a Storage disk. The key is the path inside the folder. */
final class FilesystemSource implements Source
{
    use OpensFiles;

    /** @var (Closure(Record): (Record|null))|null */
    private ?Closure $map = null;

    public function __construct(private readonly string $folder, private readonly string $glob, private readonly ?string $disk, private readonly string $prefix) {}

    /** @param  string  $glob  "*" stays inside a folder, "**" crosses folders, "{md,txt}" is a choice. */
    public static function make(string $folder = '', string $glob = '**/*.{md,txt,html,htm,pdf}', ?string $disk = null, string $prefix = ''): self
    {
        return new self(trim($folder, '/'), $glob, $disk, $prefix);
    }

    /** @param  Closure(Record): (Record|null)  $map  Change a record, or return null to leave the file out. */
    public function map(Closure $map): self
    {
        $this->map = $map;

        return $this;
    }

    /** @return LazyCollection<int, Record> */
    public function records(): LazyCollection
    {
        return new LazyCollection(function () {
            $disk = Storage::disk($this->disk);

            foreach ($disk->allFiles($this->folder) as $file) {
                $path = $this->folder === '' ? $file : substr($file, strlen($this->folder) + 1);

                if (! preg_match($this->pattern(), $path)) {
                    continue;
                }

                $record = new Record($this->prefix.$path, $this->read($disk, $file), ['path' => $path]);
                $record = $this->map === null ? $record : ($this->map)($record);

                if ($record !== null) {
                    yield $record;
                }
            }
        });
    }

    private function pattern(): string
    {
        $pattern = strtr(preg_quote($this->glob, '~'), [
            '\*\*/' => '(?:.*/)?',
            '\*\*' => '.*',
            '\*' => '[^/]*',
            '\?' => '[^/]',
        ]);

        $pattern = preg_replace_callback('~\\\\\{([^{}]*)\\\\\}~', fn (array $match) => '(?:'.str_replace(',', '|', $match[1]).')', $pattern);

        return "~^{$pattern}$~iu";
    }

    private function read(Filesystem $disk, string $file): string
    {
        $contents = (string) $disk->get($file);

        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'pdf' => $this->toUtf8($this->pdfText($contents)),
            'html', 'htm' => $this->htmlText($this->toUtf8($contents)),
            default => $this->toUtf8($contents),
        };
    }

    private function pdfText(string $contents): string
    {
        if (! class_exists(Parser::class)) {
            throw new LogicException('Reading PDF files needs a parser: composer require smalot/pdfparser');
        }

        return (new Parser)->parseContent($contents)->getText();
    }

    private function htmlText(string $html): string
    {
        $html = (string) preg_replace('~<(script|style|noscript|template|head)\b.*?</\1\s*>~is', ' ', $html);
        $html = (string) preg_replace('~<(?:br|/?(?:p|div|li|ul|ol|h[1-6]|tr|table|section|article|blockquote|pre|header|footer|nav))\b[^>]*>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace(['~[^\S\n]+~u', '~ *\n *~', '~\n{3,}~'], [' ', "\n", "\n\n"], $text));
    }
}
