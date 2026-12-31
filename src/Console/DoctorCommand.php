<?php

namespace Divoto\Lodestone\Console;

use Divoto\Lodestone\Extension\Doctor;
use Illuminate\Console\Command;

class DoctorCommand extends Command
{
    protected $signature = 'vector:doctor {--connection= : Check only this connection}';

    protected $description = 'Check the vector setup and print a fix for each problem';

    public function handle(Doctor $doctor): int
    {
        $failed = false;

        foreach ($doctor->run($this->option('connection') ?: null) as $result) {
            $status = match (true) {
                ! $result->passed => '<error>FAIL</error>',
                $result->warning => '<comment>WARN</comment>',
                default => '<info>PASS</info>',
            };
            $this->line("{$status} {$result->check}: {$result->detail}");

            if (! $result->passed || $result->warning) {
                $this->line("     Fix: {$result->fix}");
            }

            $failed = $failed || ! $result->passed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
