<?php

namespace App\Services\Upstream;

use App\DTO\ProfileSnapshot;
use App\Exceptions\UpstreamException;
use App\Models\Profile;

interface ProfileSource
{
    /**
     * Fetch one profile with exactly one upstream HTTP call.
     *
     * @throws UpstreamException
     */
    public function fetch(Profile $profile): ProfileSnapshot;
}
