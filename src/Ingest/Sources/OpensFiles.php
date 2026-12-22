<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

trait OpensFiles
{
    /** @return resource */
    private function open(string $path, ?string $disk)
    {
        $local = array_find([$path, base_path($path)], fn (string $file) => is_file($file));
        $stream = $disk === null && $local !== null ? fopen($local, 'r') : Storage::disk($disk)->readStream($path);

        return is_resource($stream) ? $stream : throw new RuntimeException("Cannot open [{$path}].");
    }

    /** Embedding APIs and JSON need valid UTF-8. Anything else is most likely from Windows. */
    private function toUtf8(string $text): string
    {
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;

        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
