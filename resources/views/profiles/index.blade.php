@extends('layouts.app', ['title' => 'Profiles'])

@section('content')
    <h1>Profiles</h1>

    <table>
        <thead>
            <tr>
                <th>Username</th>
                <th>Account</th>
                <th class="num">Likes</th>
                <th>Last refreshed</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($profiles as $profile)
                <tr>
                    <td>{{ $profile->username }}</td>
                    <td>{{ $profile->account->name }}</td>
                    <td class="num">{{ $profile->likes === null ? '—' : number_format($profile->likes) }}</td>
                    <td>{{ $profile->last_refreshed_at?->diffForHumans() ?? 'never' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">No profiles yet.</td></tr>
            @endforelse
        </tbody>
    </table>

    {{ $profiles->links('pagination::simple-bootstrap-5') }}
@endsection
