<?php

/** Stands in for the optional codewithkyrian/transformers, which downloads a model. It records how it is called. */

namespace Codewithkyrian\Transformers {
    class Transformers
    {
        public static array $calls = [];

        public static function setup(): self
        {
            return new self;
        }

        public function setCacheDir(?string $directory): self
        {
            self::$calls[] = $directory;

            return $this;
        }

        public function apply(): void {}
    }
}

namespace Codewithkyrian\Transformers\Pipelines {
    use Codewithkyrian\Transformers\Transformers;

    function pipeline(string $task, ?string $model = null): callable
    {
        Transformers::$calls[] = [$task, $model];

        return fn (array $texts, string $pooling) => array_map(fn (string $text) => [strlen($text), 1.0, 0.0], $texts);
    }
}
