<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:refresh {usernames* : One or more profile usernames}')]
#[Description('Queue a refresh for the given profiles')]
class RefreshProfileCommand extends Command
{
    public function handle(): int
    {
        $profiles = Profile::whereIn('username', $this->argument('usernames'))->get();

        foreach ($profiles as $profile) {
            RefreshProfileJob::dispatch($profile->id);
            $this->line("Queued {$profile->username}");
        }

        return self::SUCCESS;
    }
}
