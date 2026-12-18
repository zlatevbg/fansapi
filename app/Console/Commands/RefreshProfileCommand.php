<?php

namespace App\Console\Commands;

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:refresh {usernames* : One or more profile usernames}')]
#[Description('Queue a refresh for the given profiles')]
class RefreshProfileCommand extends Command
{
    public function handle(RequestProfileRefreshAction $requestRefresh): int
    {
        $profiles = Profile::whereIn('username', $this->argument('usernames'))->get();

        foreach ($profiles as $profile) {
            $queued = $requestRefresh->execute($profile);
            $this->line($queued ? "Queued {$profile->username}" : "Already pending: {$profile->username}");
        }

        return self::SUCCESS;
    }
}
