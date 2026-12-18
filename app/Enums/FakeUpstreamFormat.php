<?php

namespace App\Enums;

enum FakeUpstreamFormat: string
{
    /** Likes at the top level: { likes, revision, ... } */
    case Legacy = 'legacy';

    /** Likes inside a profile object: { revision, profile: { likes, ... } } */
    case Profile = 'profile';
}
