<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? config('app.name') }}</title>
    @if (request()->boolean('auto'))
        <meta http-equiv="refresh" content="5">
    @endif
    <style>
        :root { --fg: #1f2328; --muted: #656d76; --line: #d0d7de; --bg: #f6f8fa; --accent: #0969da; --bad: #cf222e; --ok: #1a7f37; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 14px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--fg); background: #fff; }
        header { display: flex; align-items: center; gap: 1rem; padding: .75rem 1.5rem; border-bottom: 1px solid var(--line); background: var(--bg); }
        header strong { margin-right: auto; }
        main { padding: 1.5rem; max-width: 1400px; margin: 0 auto; }
        a { color: var(--accent); text-decoration: none; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: .4rem .6rem; border-bottom: 1px solid var(--line); vertical-align: top; }
        th { font-weight: 600; color: var(--muted); font-size: 12px; text-transform: uppercase; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .muted { color: var(--muted); }
        .error { color: var(--bad); }
        form.inline { display: inline; margin: 0; }
        button { font: inherit; padding: .3rem .8rem; border: 1px solid var(--line); border-radius: 6px; background: #fff; cursor: pointer; }
        button.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
        input { font: inherit; padding: .4rem .6rem; border: 1px solid var(--line); border-radius: 6px; width: 100%; }
        label { display: block; margin: .75rem 0 .25rem; font-weight: 600; }
        .pagination { display: flex; gap: .5rem; list-style: none; padding: 0; }
        .pagination .disabled { color: var(--muted); }
        .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
        .panel { border: 1px solid var(--line); border-radius: 8px; padding: 1rem; }
        .panel h3 { margin: 0 0 .5rem; }
        .panel dl { display: grid; grid-template-columns: auto 1fr; gap: .15rem 1rem; margin: 0; }
        .panel dt { color: var(--muted); }
        .panel dd { margin: 0; font-variant-numeric: tabular-nums; }
        .badge { display: inline-block; padding: 0 .45rem; border-radius: 999px; font-size: 12px; font-weight: 600; background: var(--bg); border: 1px solid var(--line); }
        .badge.ok { color: var(--ok); border-color: var(--ok); }
        .badge.bad { color: var(--bad); border-color: var(--bad); }
        .badge.wait { color: #9a6700; border-color: #d4a72c; }
        .status { padding: .6rem 1rem; border-radius: 6px; background: #ddf4ff; margin-bottom: 1rem; }
        .toolbar { display: flex; gap: .75rem; align-items: center; margin-bottom: 1rem; }
        .toolbar input { max-width: 320px; }
        pre { background: var(--bg); padding: 1rem; border-radius: 6px; overflow: auto; max-height: 480px; }
        .card { max-width: 360px; margin: 4rem auto; padding: 1.5rem; border: 1px solid var(--line); border-radius: 8px; }
    </style>
</head>
<body>
    @auth
        <header>
            <strong>{{ config('app.name') }}</strong>
            <a href="{{ route('profiles.index') }}">Profiles</a>
            <a href="{{ url(config('horizon.path')) }}">Horizon</a>
            <form class="inline" method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit">Log out</button>
            </form>
        </header>
    @endauth
    <main>
        @if (session('status'))
            <p class="status">{{ session('status') }}</p>
        @endif
        @yield('content')
    </main>
</body>
</html>
