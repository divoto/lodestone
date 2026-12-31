# The chat

A ready-made chat that searches one of your indexes and shows the closest pieces. It does not write answers of its own, so it needs no chat model and cannot make things up. It is plain CSS and JavaScript, with nothing to build.

## Switch it on

List the indexes it may search in `config/lodestone.php`:

```php
'chat' => [
    'indexes' => ['help'],
    'middleware' => ['web', 'throttle:30,1'],
],
```

> Whoever gets past that middleware can read everything in those indexes, not only on the pages where you show the chat. Add `auth` for signed-in users only.

[Configuration](configuration.md) has the other settings.

## Put it in a page

```blade
{{-- In the page, where you want it --}}
<x-lodestone::chat index="help" />

{{-- A round + button at the bottom right that opens the chat --}}
<x-lodestone::chat index="help" floating />

{{-- The same, as a directive --}}
@lodestoneChat('help', floating: true)
```

| Option | Default | |
| --- | --- | --- |
| `index` | | The index to search. Required. |
| `floating` | `false` | A button in a corner instead of the chat itself |
| `position` | `bottom-right` | Of the button. Or `bottom-left`. |
| `title` | Shown only when floating: "Ask a question" | The heading |
| `welcome` | "What would you like to know?" | The text before the first question |
| `placeholder` | "Type your question" | In the empty input |
| `examples` | None | Questions to start with: `:examples="['How do I pay?']"` |

`class`, `id` and other attributes go on the outer element.

With your own icon and welcome:

```blade
<x-lodestone::chat index="help" floating title="Help">
    <x-slot:icon><img src="/icons/help.svg" alt="" width="24"></x-slot:icon>

    <p>Ask about orders, <b>refunds</b> or opening hours.</p>
</x-lodestone::chat>
```

You can have several chats on one page. Escape closes the floating one.

## Style it

Set any of these variables on the chat, or on anything above it such as `:root`:

```css
.my-chat {
    --lodestone-chat-accent: #0f766e;
    --lodestone-chat-radius: 4px;
}
```

```blade
<x-lodestone::chat index="help" class="my-chat" />
```

| Variable | Default | |
| --- | --- | --- |
| `--lodestone-chat-accent` | `#2563eb` | Buttons, links and questions |
| `--lodestone-chat-on-accent` | White | Text on the accent colour |
| `--lodestone-chat-background` | White or near black | The window |
| `--lodestone-chat-surface` | Light or dark grey | Results and examples |
| `--lodestone-chat-text` | Near black or near white | |
| `--lodestone-chat-muted` | Grey | Less important text |
| `--lodestone-chat-border` | Grey | |
| `--lodestone-chat-radius` | `12px` | Corners |
| `--lodestone-chat-font` | That of the page | As in the CSS `font` property |
| `--lodestone-chat-height` | `32rem` | |
| `--lodestone-chat-width` | `24rem` | Of the floating window |
| `--lodestone-chat-offset` | `1.25rem` | From the button to the edges of the screen |
| `--lodestone-chat-z-index` | `1000` | Of the floating chat |

Dark colours are used when the page says so with `color-scheme: dark`, or with `light dark` and a visitor who prefers dark.

Every part also has a class: `.lodestone-chat__window`, `__header`, `__messages`, `__welcome`, `__example`, `__question`, `__answer`, `__result`, `__result-title`, `__result-text`, `__result-link`, `__notice`, `__wait`, `__form`, `__input`, `__send`, `__toggle` and `__plus`.

To change the HTML, publish the views to `resources/views/vendor/lodestone`:

```bash
php artisan vendor:publish --tag=lodestone-views
```

Keep the classes and `data-` attributes, because the script uses them. The texts go through Laravel's `__()`, so you can translate them in `lang/xx.json`.

## What it finds and shows

These methods of your index are yours to change. They only matter for the chat.

### Only what a visitor may read

```php
use Illuminate\Database\Query\Builder;

public function narrow(Builder $query): void
{
    $query->where('metadata->lang', app()->getLocale());
}
```

If the index stores into [your own model](indexes.md#your-own-model), its global scopes count too. Rows that are soft-deleted stay hidden.

### The title, text and link

```php
public function chatResult(object $row): ChatResult
{
    return new ChatResult(title: $row->title, text: $row->body, url: route('articles.show', $row->id));
}
```

By default the title is the last heading, the `title` in the metadata or the file name, and the link is the `url` in the metadata. The text is shown as Markdown. HTML in it is shown as text and never runs, and its links and pictures are left out. Links are only accepted to web addresses and to paths on your site.

### Models that treat questions differently

Some embedding models want to be told that a text is a question:

```php
public function embedQuestion(string $question): array
{
    return $this->embedder()->embed(["search_query: {$question}"])[0];
}
```

Then the documents need their own prefix, `search_document: ` for `nomic-embed-text`, which you add in an embedder of your own. [Here is one](offline.md#models-that-want-a-prefix).

### Weak matches

Without `chat.min_similarity` the closest pieces are shown, even when none of them answers the question. Good values differ by model, so try some questions that your documents do not answer and see how close they come.

## Security policies

The script and the style come from your own site, and there is no inline code. `script-src 'self'; style-src 'self'; connect-src 'self'` is enough.
