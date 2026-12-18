@if ($profile->claim_token !== null)
    <span class="badge wait">pending</span>
@elseif ($profile->last_failed_at !== null && ($profile->last_refreshed_at === null || $profile->last_failed_at->gt($profile->last_refreshed_at)))
    <span class="badge bad">failing</span>
@elseif ($profile->last_refreshed_at === null)
    <span class="badge">never refreshed</span>
@else
    <span class="badge ok">ok</span>
@endif
