<?php

namespace Divoto\Lodestone\Index;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** The indexes listed in config/lodestone.php. */
class IndexRegistry
{
    public function __construct(private Repository $config, private Container $container) {}

    /** @return array<string, class-string<VectorIndex>> */
    public function all(): array
    {
        $indexes = [];

        foreach ($this->config->get('lodestone.indexes', []) as $name => $class) {
            $indexes[is_string($name) ? $name : Str::kebab(class_basename($class))] = $class;
        }

        return $indexes;
    }

    public function get(string $name): VectorIndex
    {
        $indexes = $this->all();
        $class = $indexes[$name] ?? throw new InvalidArgumentException($indexes === []
            ? "No indexes are defined. Add one to 'indexes' in config/lodestone.php."
            : "There is no index called [{$name}]. Defined: ".implode(', ', array_keys($indexes)).'.');
        $index = $this->container->make($class);

        return $index instanceof VectorIndex ? $index : throw new InvalidArgumentException("[{$class}] must extend ".VectorIndex::class.'.');
    }
}
