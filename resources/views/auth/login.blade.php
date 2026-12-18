@extends('layouts.app', ['title' => 'Log in'])

@section('content')
    <form class="card" method="POST" action="{{ route('login.store') }}">
        @csrf
        <h1>{{ config('app.name') }}</h1>

        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">

        <label for="password">Password</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">

        @error('email')
            <p class="error">{{ $message }}</p>
        @enderror

        <p><button class="primary" type="submit">Log in</button></p>
    </form>
@endsection
