<?php

namespace Divoto\Lodestone\Ingest\Sources;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Uri;
use RuntimeException;

/** A JSON API, page by page. */
final class HttpSource extends RowSource
{
    private string $url = '';

    private ?string $items = null;

    private ?string $next = null;

    private ?string $cursorParameter = null;

    /** @var (Closure(PendingRequest): PendingRequest)|null */
    private ?Closure $configure = null;

    /**
     * @param  string|list<string>  $content
     * @param  list<string>  $metadata
     */
    public static function make(string $url, ?string $key = null, string|array $content = [], array $metadata = [], ?string $embedding = null, string $prefix = ''): self
    {
        $source = new self($key, $content, $metadata, $embedding, $prefix);
        $source->url = $url;

        return $source;
    }

    /** Where the items are in the response. Default: "data" if there is one, else the whole response. */
    public function items(string $path): self
    {
        $this->items = $path;

        return $this;
    }

    /**
     * Where the response names the next page: a URL, or a cursor to send as $parameter.
     */
    public function paginate(string $path, ?string $parameter = null): self
    {
        [$this->next, $this->cursorParameter] = [$path, $parameter];

        return $this;
    }

    /** @param  Closure(PendingRequest): PendingRequest  $configure  Add tokens, headers or a timeout. */
    public function request(Closure $configure): self
    {
        $this->configure = $configure;

        return $this;
    }

    protected function rows(): iterable
    {
        $number = 1;
        $visited = [];

        for ($url = $this->url; $url !== null; $url = $this->nextUrl($page, $url)) {
            if (isset($visited[$url])) {
                throw new RuntimeException("The API sent the page [{$url}] twice, so reading it would never end.");
            }

            $visited[$url] = true;
            $request = Http::acceptJson()->timeout(30)->retry([500, 2000, 8000]);
            $page = ($this->configure === null ? $request : ($this->configure)($request))->get($url)->throw()->json();
            $items = data_get($page, $this->items ?? (is_array($page) && array_key_exists('data', $page) ? 'data' : null));

            if (! is_array($items) || ! array_is_list($items)) {
                throw new RuntimeException("The response from [{$url}] has no list of items. Say where it is with items().");
            }

            foreach ($items as $item) {
                yield $number++ => (array) $item;
            }
        }
    }

    private function nextUrl(mixed $page, string $current): ?string
    {
        $next = $this->next === null ? null : data_get($page, $this->next);

        if ($next === null || $next === '' || $next === false) {
            return null;
        }

        if ($this->cursorParameter !== null) {
            return (string) Uri::of($current)->withQuery([$this->cursorParameter => (string) $next]);
        }

        $here = Uri::of($current);
        if (str_starts_with((string) $next, '?')) {
            return strtok($current, '?').$next;
        }

        $origin = fn (Uri $uri) => [$uri->scheme(), $uri->host(), $uri->port()];
        $next = str_starts_with((string) $next, '/') && ! str_starts_with((string) $next, '//')
            ? $here->scheme().'://'.$here->host().($here->port() === null ? '' : ':'.$here->port()).$next
            : (string) $next;

        // The request may carry a token, which must not follow a link to another server.
        return $origin(Uri::of($next)) === $origin($here)
            ? $next
            : throw new RuntimeException("The next page [{$next}] is on another server than [{$current}]. If the next field holds a cursor, name its parameter in paginate().");
    }
}
