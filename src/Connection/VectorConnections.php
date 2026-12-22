<?php

namespace Divoto\Lodestone\Connection;

use Illuminate\Contracts\Config\Repository;

/** Which connections get vector support. */
class VectorConnections
{
    public function __construct(private Repository $config) {}

    /** @return list<string> */
    public function names(): array
    {
        return array_values((array) $this->config->get('lodestone.connections', []));
    }

    /** @param  array<string, mixed>  $config */
    public function includes(array $config): bool
    {
        return in_array($config['name'] ?? null, $this->names(), true);
    }
}
