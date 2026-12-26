<?php

namespace Divoto\Lodestone\Chat;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** Turns found text into HTML that is safe to show, whoever wrote it. */
final class Markdown
{
    /** No links or pictures: in documents they often point to files that a website does not have. */
    private const TAGS = '<p><h1><h2><h3><h4><h5><h6><ul><ol><li><table><thead><tbody><tr><th><td><strong><em><del><code><pre><blockquote><br><hr>';

    public static function toHtml(string $text): HtmlString
    {
        return new HtmlString(strip_tags(Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]), self::TAGS));
    }
}
