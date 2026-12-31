<?php

namespace Divoto\Lodestone\Extension;

final readonly class CheckResult
{
    public function __construct(
        public string $check,
        public bool $passed,
        public string $detail = '',
        public string $fix = '',
        public bool $warning = false, // Passed, but the user should look at it.
    ) {}
}
