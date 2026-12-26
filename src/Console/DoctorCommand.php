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
            $this->line(($result->passed ? '<info>PASS</info> ' : '<error>FAIL</error> ')."{$result->check}: {$result->detail}");

            if (! $result->passed) {
                $failed = true;
                $this->line("     Fix: {$result->fix}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
