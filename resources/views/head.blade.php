<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if ($refresh)
        <meta http-equiv="refresh" content="6">
    @endif
    @if ($embed)
        <script>
            // Tell Vito's page around this frame that the numbers may have changed.
            window.parent !== window && window.parent.postMessage('docker-overview:changed', location.origin);
        </script>
        <style>body { background: transparent !important; } main { padding-top: 20px !important; }</style>
    @endif
    <title>{{ $title }} · {{ config('app.name', 'VitoDeploy') }}</title>
    <script>
        // Vito keeps the chosen appearance in the browser; what the server knows of it can be out of date.
        (() => {
            let mode = '{{ $appearance ?? 'system' }}';
            try { mode = localStorage.getItem('appearance') || mode; } catch (e) {}
            let dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            @if ($embed)
                // Inside Vito's page, that page decides, also when the appearance is switched while this is open.
                try {
                    const theirs = window.parent.document.documentElement;
                    dark = theirs.classList.contains('dark');
                    new MutationObserver(() => document.documentElement.classList.toggle('dark', theirs.classList.contains('dark')))
                        .observe(theirs, { attributes: true, attributeFilter: ['class'] });
                } catch (e) {}
            @endif
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <style>
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff; --row: #f4f4f5;
            --ok: #16a34a; --bad: #dc2626; --busy: #0284c7; --off: #a1a1aa; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b; --row: #27272a;
            --ok: #4ade80; --bad: #f87171; --busy: #38bdf8; --off: #71717a; }
        * { box-sizing: border-box; }
        html { color-scheme: light; }
        html.dark { color-scheme: dark; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; }
        main { max-width: 1240px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 24px; font-weight: 600; letter-spacing: -0.01em; margin: 0; }
        h2 { font-size: 14px; font-weight: 500; margin: 0 0 10px; color: var(--muted); }
        h2 a { color: inherit; text-decoration: none; }
        h2 a:hover { color: var(--text); text-decoration: underline; }
        h3 { font-size: 15px; font-weight: 600; margin: 0; flex: 1; min-width: 0; overflow-wrap: anywhere; }
        p { margin: 0; }
        form { margin: 0; }
        .muted { color: var(--muted); }
        .head { display: flex; flex-wrap: wrap; gap: 16px; align-items: center; justify-content: space-between; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .btn { display: inline-flex; align-items: center; height: 34px; padding: 0 14px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .btn:hover { background: var(--row); }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .btn-primary:hover { background: var(--accent); opacity: .85; }
        .btn-small { height: 28px; padding: 0 10px; font-size: 13px; }
        .btn[disabled], .tool[disabled] { opacity: .4; pointer-events: none; }
        .btn:focus-visible, .tool:focus-visible, summary:focus-visible, select:focus-visible, .menu button:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        select { height: 34px; padding: 0 8px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--card); }
        .server { margin-top: 28px; }
        .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 440px), 1fr)); gap: 16px; }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 10px; }
        .card header { display: flex; align-items: center; gap: 6px; min-height: 52px; padding: 8px 10px 8px 16px; border-bottom: 1px solid var(--border); }
        .card ul { list-style: none; margin: 0; padding: 4px 0; }
        .service { display: flex; align-items: center; gap: 10px; min-height: 42px; padding: 4px 10px 4px 16px; }
        .dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: var(--off); }
        .dot.ok { background: var(--ok); }
        .dot.bad { background: var(--bad); }
        .dot.busy { background: var(--busy); }
        .what { flex: 1; min-width: 0; display: flex; flex-wrap: wrap; gap: 0 8px; align-items: baseline; overflow-wrap: anywhere; }
        .what b { font-weight: 500; }
        .what .muted, .what .new { font-size: 13px; }
        .new { color: var(--busy); }
        .state { flex: none; font-size: 13px; color: var(--muted); }
        .state.bad { color: var(--bad); font-weight: 500; }
        .state.busy { color: var(--busy); }
        header .state { padding-right: 6px; }
        .tools { flex: none; display: flex; gap: 2px; }
        .tool { display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; padding: 0; border: 0; border-radius: 6px; background: none; color: var(--muted); cursor: pointer; }
        .tool:hover { background: var(--row); color: var(--text); }
        summary { cursor: pointer; }
        .menu { position: relative; }
        .menu summary { list-style: none; }
        .menu summary::-webkit-details-marker { display: none; }
        .menu > div { position: absolute; right: 0; top: 34px; z-index: 5; min-width: 200px; padding: 4px; border: 1px solid var(--border); border-radius: 8px; background: var(--card); box-shadow: 0 8px 24px rgb(0 0 0 / .14); }
        .menu button { width: 100%; padding: 7px 10px; border: 0; border-radius: 5px; background: none; color: var(--text); font: inherit; text-align: left; white-space: nowrap; cursor: pointer; }
        .menu button:hover { background: var(--row); }
        .failure { padding: 8px 16px; font-size: 13px; }
        .failure summary { color: var(--bad); }
        pre { margin: 8px 0 4px; padding: 10px 12px; border-radius: 6px; background: var(--row); color: var(--text); font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; white-space: pre-wrap; overflow-wrap: anywhere; max-height: 260px; overflow: auto; }
        pre.full { max-height: none; margin-top: 16px; border: 1px solid var(--border); background: var(--card); }
        .empty { padding: 28px 20px; text-align: center; }
    </style>
</head>
