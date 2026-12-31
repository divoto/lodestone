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

    /** The real one frees native memory when it is destroyed, so a second destruction crashes PHP. */
    class LoadedModel
    {
        public static int $destroyed = 0;

        public function __invoke(array $texts, string $pooling): array
        {
            return array_map(fn (string $text) => [strlen($text), 1.0, 0.0], $texts);
        }

        public function __destruct()
        {
            self::$destroyed++;
        }
    }

    function pipeline(string $task, ?string $model = null): callable
    {
        Transformers::$calls[] = [$task, $model];

        return new LoadedModel;
    }
}
