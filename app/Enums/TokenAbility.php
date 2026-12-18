<?php

namespace App\Enums;

enum TokenAbility: string
{
    case ReadProfiles = 'profiles:read';

    case RefreshProfiles = 'profiles:refresh';
}
