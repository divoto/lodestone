<?php

namespace Divoto\Lodestone\Chat;

/** One found piece, as the chat shows it. */
final readonly class ChatResult
{
    /** Where to read more. Null when that is not a web address or a path on this site. */
    public ?string $url;

    /** @param  string  $text  Markdown or plain text. HTML in it is shown as text, never run. */
    public function __construct(public string $title, public string $text, ?string $url = null)
    {
        $this->url = preg_match('~^(https?://|/(?![/\\\\]))~i', (string) $url) === 1 ? $url : null;
    }
}
