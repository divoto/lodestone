<?php

namespace Divoto\Lodestone\View;

use Divoto\Lodestone\Chat\ChatSearch;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;
use InvalidArgumentException;

/** <x-lodestone::chat index="help" floating /> */
class Chat extends Component
{
    public const POSITIONS = ['bottom-right', 'bottom-left'];

    /**
     * @param  string  $index  One of chat.indexes in config/lodestone.php.
     * @param  bool  $floating  A round button in a corner that opens the chat, instead of the chat itself.
     * @param  string  $position  Of the button: bottom-right or bottom-left.
     * @param  list<string>  $examples  Questions to start with.
     */
    public function __construct(
        ChatSearch $search,
        public string $index,
        public bool $floating = false,
        public string $position = 'bottom-right',
        public ?string $title = null,
        public ?string $welcome = null,
        public ?string $placeholder = null,
        public array $examples = [],
    ) {
        if (! $search->allows($index)) {
            throw new InvalidArgumentException("The chat may not search [{$index}]. Add it to 'indexes' under 'chat' in config/lodestone.php.");
        }

        if (! in_array($position, self::POSITIONS, true)) {
            throw new InvalidArgumentException("The chat cannot be placed at [{$position}]. Use ".implode(' or ', self::POSITIONS).'.');
        }
    }

    /** For the @lodestoneChat directive. */
    public static function show(string $index, mixed ...$options): string
    {
        return app('blade.compiler')->renderComponent(app(self::class, ['index' => $index, ...$options]));
    }

    public function asset(string $name): string
    {
        $file = __DIR__.'/../../resources/dist/chat.'.($name === 'script' ? 'js' : 'css');

        return route("lodestone.chat.{$name}", ['v' => substr((string) md5_file($file), 0, 8)], absolute: false);
    }

    public function render(): View
    {
        return view('lodestone::chat');
    }
}
