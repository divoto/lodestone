@once
    <link rel="stylesheet" href="{{ $asset('style') }}">
    <script src="{{ $asset('script') }}" defer></script>
@endonce
@php($id = 'lodestone-chat-'.Illuminate\Support\Str::random(8))
<div {{ $attributes->class(['lodestone-chat', 'lodestone-chat--floating' => $floating, "lodestone-chat--{$position}" => $floating]) }}
    data-lodestone-chat="{{ route('lodestone.chat.ask', $index, absolute: false) }}"
    data-token="{{ csrf_token() }}"
    data-error-419="{{ __('This page has been open for a long time. Reload it and ask again.') }}"
    data-error-422="{{ __('Please ask a question of up to 500 characters.') }}"
    data-error-429="{{ __('That was a lot of questions. Wait a minute and try again.') }}"
    data-error="{{ __('Search is not available right now. Please try again in a moment.') }}">
    <div class="lodestone-chat__window" id="{{ $id }}" @if ($floating) role="dialog" hidden @else role="region" @endif aria-label="{{ $title ?? __('Ask a question') }}">
        @if ($floating || $title !== null)
            <div class="lodestone-chat__header">{{ $title ?? __('Ask a question') }}</div>
        @endif
        <div class="lodestone-chat__messages" aria-live="polite" tabindex="0">
            <div class="lodestone-chat__welcome">
                @if (isset($slot) && $slot->isNotEmpty())
                    {{ $slot }}
                @else
                    <p>{{ $welcome ?? __('What would you like to know?') }}</p>
                @endif
                @foreach ($examples as $example)
                    <button type="button" class="lodestone-chat__example" data-lodestone-example>{{ $example }}</button>
                @endforeach
            </div>
        </div>
        <form class="lodestone-chat__form">
            <input class="lodestone-chat__input" name="question" maxlength="500" required autocomplete="off" placeholder="{{ $placeholder ?? __('Type your question') }}" aria-label="{{ $placeholder ?? __('Type your question') }}">
            <button class="lodestone-chat__send">{{ __('Ask') }}</button>
        </form>
    </div>
    @if ($floating)
        <button type="button" class="lodestone-chat__toggle" aria-expanded="false" aria-controls="{{ $id }}" aria-label="{{ $title ?? __('Ask a question') }}">
            @isset($icon) {{ $icon }} @else <span class="lodestone-chat__plus" aria-hidden="true"></span> @endisset
        </button>
    @endif
</div>
