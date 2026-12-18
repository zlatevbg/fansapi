<?php

namespace App\Enums;

use App\Services\Upstream\FakeUpstreamClient;
use App\Services\Upstream\OnlyFansClient;
use App\Services\Upstream\ProfileSource;

enum AccountDriver: string
{
    case Fake = 'fake';
    case OnlyFans = 'onlyfans';

    /**
     * @return class-string<ProfileSource>
     */
    public function sourceClass(): string
    {
        return match ($this) {
            self::Fake => FakeUpstreamClient::class,
            self::OnlyFans => OnlyFansClient::class,
        };
    }
}
