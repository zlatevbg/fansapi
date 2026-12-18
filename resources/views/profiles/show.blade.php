@extends('layouts.app', ['title' => $profile->username])

@section('content')
    <div class="toolbar">
        <h1 style="margin: 0 auto 0 0">{{ $profile->name ?? $profile->username }} <span class="muted">{{ '@'.$profile->username }}</span></h1>
        <form class="inline" method="POST" action="{{ route('profiles.refresh.store', $profile) }}">
            @csrf
            <button class="primary" type="submit">Refresh</button>
        </form>
    </div>

    <div class="cards">
        <section class="panel">
            <h3>Profile</h3>
            <dl>
                <dt>Status</dt><dd>@include('profiles._status')</dd>
                <dt>Account</dt><dd>{{ $profile->account->name }} ({{ $profile->account->driver->value }})</dd>
                <dt>Upstream id</dt><dd>{{ $profile->upstream_id ?? '—' }}</dd>
                <dt>Likes</dt><dd>{{ $profile->likes === null ? '—' : number_format($profile->likes) }}</dd>
                <dt>Revision</dt><dd>{{ $profile->revision ?? '—' }}</dd>
                <dt>About</dt><dd>{{ $profile->about ?? '—' }}</dd>
            </dl>
        </section>
        <section class="panel">
            <h3>Refresh state</h3>
            <dl>
                <dt>Last attempt</dt><dd>{{ $profile->last_attempted_at ?? '—' }}</dd>
                <dt>Last success</dt><dd>{{ $profile->last_refreshed_at ?? 'never' }}</dd>
                <dt>Last failure</dt><dd>{{ $profile->last_failed_at ?? '—' }}</dd>
                <dt>Failure reason</dt><dd>{{ $profile->last_failure_reason?->value ?? '—' }}</dd>
                <dt>Failure message</dt><dd>{{ $profile->last_failure_message ?? '—' }}</dd>
                <dt>Failures in a row</dt><dd>{{ $profile->consecutive_failures }}</dd>
                <dt>Queued at</dt><dd>{{ $profile->queued_at ?? '—' }}</dd>
                <dt>Next due</dt><dd>{{ $profile->next_refresh_at }}</dd>
            </dl>
        </section>
    </div>

    <h2>Last {{ $attempts->count() }} attempts</h2>
    <table>
        <thead>
            <tr>
                <th>Started</th>
                <th>Outcome</th>
                <th class="num">HTTP</th>
                <th class="num">Revision</th>
                <th class="num">Duration</th>
                <th class="num">Job attempt</th>
                <th>Job</th>
                <th>Error</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($attempts as $attempt)
                <tr>
                    <td>{{ $attempt->started_at->format('Y-m-d H:i:s.v') }}</td>
                    <td>
                        <span @class(['badge', 'ok' => $attempt->outcome?->isSuccessfulRefresh(), 'bad' => $attempt->outcome !== null && ! $attempt->outcome->isSuccessfulRefresh()])>
                            {{ $attempt->outcome?->value ?? 'in progress' }}
                        </span>
                    </td>
                    <td class="num">{{ $attempt->http_status ?? '—' }}</td>
                    <td class="num">{{ $attempt->revision ?? '—' }}</td>
                    <td class="num">{{ $attempt->duration_ms === null ? '—' : $attempt->duration_ms.' ms' }}</td>
                    <td class="num">{{ $attempt->job_attempt }}</td>
                    <td class="muted">{{ $attempt->job_uuid }}</td>
                    <td class="error">{{ $attempt->error }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No attempts yet.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Last accepted payload</h2>
    <pre>{{ json_encode($profile->raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '—' }}</pre>
@endsection
