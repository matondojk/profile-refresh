<?php

namespace App\Services\Fetchers;

use App\Models\Profile;

interface ProfileFetcherInterface
{
    public function fetch(Profile $profile): FetchResult;
}
