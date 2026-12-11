<?php

namespace App\Console\Commands;

use App\Services\LeaveTeacherStageService;
use Illuminate\Console\Command;

class EscalateLeaveCases extends Command
{
    protected $signature = 'leave:escalate';

    protected $description = '#6224: escalate stuck teacher-stage leave cases to the director (every 15 min)';

    public function handle(LeaveTeacherStageService $stage): int
    {
        $this->info('Escalated ' . $stage->escalateDue() . ' leave case(s).');

        return Command::SUCCESS;
    }
}
