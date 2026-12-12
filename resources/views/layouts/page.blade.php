<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') – {{ config('app.name') }}</title>
    <style>
        :root {
            --bg: #f4f5f7; --panel: #ffffff; --text: #1d2330; --muted: #667085; --line: #e3e6eb;
            --accent: #2f6fde; --accent-soft: #e8f0fd; --ok: #1d7a46; --ok-soft: #e4f4ea;
            --warn: #9a5b00; --warn-soft: #fdf1dc; --bad: #b42318; --bad-soft: #fde7e5;
        }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--text); background: var(--bg); }
        a { color: var(--accent); }
        .wrap { max-width: 1180px; margin: 0 auto; padding: 24px 20px 48px; }
        .top { display: flex; align-items: baseline; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
        .top h1 { margin: 0; font-size: 22px; }
        .top nav a { margin-left: 16px; }
        .muted { color: var(--muted); }
        .button { display: inline-block; border: 1px solid var(--accent); background: var(--accent); color: #fff; border-radius: 8px;
            padding: 8px 14px; font: inherit; text-decoration: none; cursor: pointer; }
        .button.secondary { background: var(--panel); color: var(--accent); }
        .button:disabled { opacity: .5; cursor: default; }
        .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 12px; }
        @yield('style')
    </style>
</head>
<body>
@yield('body')
</body>
</html>
