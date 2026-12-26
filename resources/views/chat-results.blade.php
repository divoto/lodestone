@forelse ($results as $result)
    <article class="lodestone-chat__result">
        <h3 class="lodestone-chat__result-title">{{ $result->title }}</h3>
        <div class="lodestone-chat__result-text">{{ Divoto\Lodestone\Chat\Markdown::toHtml($result->text) }}</div>
        @if ($result->url)
            <a class="lodestone-chat__result-link" href="{{ $result->url }}">{{ __('Read more') }}</a>
        @endif
    </article>
@empty
    <p class="lodestone-chat__notice">{{ __('I found nothing about that. Try other words.') }}</p>
@endforelse
