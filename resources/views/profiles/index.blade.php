@extends('layouts.app', ['title' => 'Dashboard'])

@section('content')
    <div class="toolbar">
        <h1 style="margin: 0 auto 0 0">Dashboard</h1>
        <span class="muted">Queues:
            @foreach ($queueSizes as $queue => $size)
                {{ $queue }} <strong>{{ $size }}</strong>@if (! $loop->last), @endif
            @endforeach
        </span>
        @if (request()->boolean('auto'))
            <a href="{{ request()->fullUrlWithoutQuery('auto') }}">Stop auto-refresh</a>
        @else
            <a href="{{ request()->fullUrlWithQuery(['auto' => 1]) }}">Auto-refresh (5 s)</a>
        @endif
    </div>

    <div class="cards">
        @foreach ($accounts as $metrics)
            <section class="panel">
                <h3>{{ $metrics->account->name }} <span class="badge">{{ $metrics->account->driver->value }}</span></h3>
                <dl>
                    <dt>State</dt>
                    <dd>
                        @if ($metrics->cooldownSeconds > 0)
                            <span class="badge bad">paused {{ $metrics->cooldownSeconds }} s · {{ $metrics->cooldownReason?->value }}</span>
                        @else
                            <span class="badge ok">active</span>
                        @endif
                    </dd>
                    <dt>Concurrency</dt>
                    <dd>{{ $metrics->account->max_concurrency }}</dd>
                    <dt>Pending refreshes</dt>
                    <dd>{{ $metrics->pendingRefreshes }}</dd>
                    <dt>Oldest waiting</dt>
                    <dd>{{ $metrics->oldestWaitingSeconds === null ? '—' : $metrics->oldestWaitingSeconds.' s' }}</dd>
                    <dt>Last {{ $windowMinutes }} min</dt>
                    <dd>
                        {{ $metrics->successfulRefreshes() }} successful / {{ $metrics->attempts() }} attempts
                        ({{ $metrics->attemptsPerSuccess() ?? '—' }} per success)
                    </dd>
                    @if ($metrics->outcomes !== [])
                        <dt>Outcomes</dt>
                        <dd class="muted">
                            @foreach ($metrics->outcomes as $outcome => $count)
                                {{ $outcome }} {{ $count }}@if (! $loop->last), @endif
                            @endforeach
                        </dd>
                    @endif
                    @isset($scenarios[$metrics->account->id])
                        @php($scenario = $scenarios[$metrics->account->id])
                        <dt>Fake upstream</dt>
                        <dd class="muted">
                            {{ $scenario->format->value }} format
                            @if ($scenario->blockedUntil !== null && $scenario->blockedUntil > now()->timestamp) · 429 for {{ $scenario->blockedUntil - now()->timestamp }} s @endif
                            @if ($scenario->rateLimitPerSecond !== null) · {{ $scenario->rateLimitPerSecond }} req/s @endif
                            @if ($scenario->serverErrorRatio > 0) · {{ $scenario->serverErrorRatio * 100 }}% 500s @endif
                            @if ($scenario->latencyMs > 0) · {{ $scenario->latencyMs }} ms @endif
                        </dd>
                    @endisset
                </dl>
            </section>
        @endforeach
    </div>

    <form class="toolbar" method="GET" action="{{ route('profiles.index') }}">
        <input type="search" name="search" value="{{ $search }}" placeholder="Search username or name">
        <button type="submit">Search</button>
        @if ($search !== '')
            <a href="{{ route('profiles.index') }}">Clear</a>
        @endif
    </form>

    <table>
        <thead>
            <tr>
                <th>Profile</th>
                <th>Account</th>
                <th>Status</th>
                <th class="num">Likes</th>
                <th class="num">Revision</th>
                <th>Last attempt</th>
                <th>Last success</th>
                <th>Last failure</th>
                <th>Next due</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($profiles as $profile)
                <tr>
                    <td>
                        <a href="{{ route('profiles.show', $profile) }}">{{ $profile->username }}</a>
                        @if ($profile->name !== null)
                            <div class="muted">{{ $profile->name }}</div>
                        @endif
                    </td>
                    <td>{{ $profile->account->name }}</td>
                    <td>@include('profiles._status')</td>
                    <td class="num">{{ $profile->likes === null ? '—' : number_format($profile->likes) }}</td>
                    <td class="num">{{ $profile->revision ?? '—' }}</td>
                    <td>{{ $profile->last_attempted_at?->diffForHumans() ?? '—' }}</td>
                    <td>{{ $profile->last_refreshed_at?->diffForHumans() ?? 'never' }}</td>
                    <td>
                        @if ($profile->last_failed_at !== null)
                            {{ $profile->last_failed_at->diffForHumans() }}
                            <div class="error">{{ $profile->last_failure_reason?->value }}</div>
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $profile->next_refresh_at->diffForHumans() }}</td>
                    <td>
                        <form class="inline" method="POST" action="{{ route('profiles.refresh.store', $profile) }}">
                            @csrf
                            <button type="submit">Refresh</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="10" class="muted">No profiles found.</td></tr>
            @endforelse
        </tbody>
    </table>

    {{ $profiles->links('pagination::simple-bootstrap-5') }}
@endsection
