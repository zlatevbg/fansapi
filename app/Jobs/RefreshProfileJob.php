<?php

namespace App\Jobs;

use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $profileId) {}

    public function handle(): void
    {
        $profile = Profile::with('account')->findOrFail($this->profileId);

        $response = Http::baseUrl(config('services.fake_upstream.url'))
            ->withToken($profile->account->credentials['token'])
            ->timeout(30)
            ->retry(3, 2000, throw: false)
            ->get("users/{$profile->username}");

        $data = $response->json() ?? [];

        $profile->update([
            'likes' => $data['likes'] ?? 0,
            'raw' => $data,
            'last_refreshed_at' => now(),
        ]);

        Log::info('Profile refreshed', ['profile_id' => $profile->id, 'likes' => $profile->likes]);
    }
}
