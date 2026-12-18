<?php

namespace App\Console\Commands;

use App\Enums\TokenAbility;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('user:token {email : The user to issue the token for} {--name=cli : Token name} {--read-only : Without the refresh ability}')]
#[Description('Issue a Sanctum API token and print it once')]
class CreateUserTokenCommand extends Command
{
    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $abilities = $this->option('read-only') ? [TokenAbility::ReadProfiles] : TokenAbility::cases();
        $token = $user->createToken($this->option('name'), array_column($abilities, 'value'));

        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
