<?php

namespace App\Console\Commands;

use App\Actions\Refresh\DispatchDueProfilesAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:dispatch-due')]
#[Description('Queue a refresh for every due profile that has none pending')]
class DispatchDueProfilesCommand extends Command
{
    public function handle(DispatchDueProfilesAction $dispatchDue): int
    {
        $dispatched = $dispatchDue->execute(config('fansapi.refresh.dispatch_batch_size'));

        $this->line("Queued {$dispatched} refreshes");

        return self::SUCCESS;
    }
}
