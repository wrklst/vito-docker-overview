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
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff;
            --warn-bg: #fef3c7; --warn-text: #92400e; --ok-bg: #dcfce7; --ok-text: #166534; --bad-bg: #fee2e2; --bad-text: #991b1b; --info-bg: #e0f2fe; --info-text: #075985; --row: #f4f4f5; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b;
            --warn-bg: #451a03; --warn-text: #fcd34d; --ok-bg: #052e16; --ok-text: #86efac; --bad-bg: #450a0a; --bad-text: #fca5a5; --info-bg: #082f49; --info-text: #7dd3fc; --row: #1f1f23; }
        * { box-sizing: border-box; }
        html { color-scheme: light; }
        html.dark { color-scheme: dark; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; }
        main { max-width: 1240px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 24px; font-weight: 600; letter-spacing: -0.01em; margin: 0; }
        h2 { font-size: 16px; font-weight: 600; margin: 0; }
        p { margin: 0; }
        a { color: inherit; }
        code, .mono { font: 12px ui-monospace, SFMono-Regular, Menlo, monospace; }
        .muted { color: var(--muted); }
        .head { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; justify-content: space-between; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .btn { display: inline-flex; align-items: center; height: 34px; padding: 0 14px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .btn:hover { background: var(--row); }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .btn-primary:hover { background: var(--accent); opacity: .85; }
        .btn-small { height: 28px; padding: 0 10px; font-size: 13px; }
        .btn[disabled] { opacity: .5; cursor: default; }
        .btn:focus-visible, summary:focus-visible, .tabs a:focus-visible, select:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        select { height: 34px; padding: 0 8px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-top: 24px; }
        .stat { background: var(--card); border: 1px solid var(--border); border-radius: 8px; padding: 12px 14px; }
        .stat b { display: block; font-size: 22px; font-weight: 600; font-variant-numeric: tabular-nums; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--info-bg); color: var(--info-text); }
        .tabs { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 24px; }
        .tabs a { padding: 6px 12px; border-radius: 6px; text-decoration: none; font-weight: 500; color: var(--muted); border: 1px solid transparent; }
        .tabs a[aria-current="page"] { background: var(--card); color: var(--text); border-color: var(--border); }
        .server { margin-top: 32px; }
        .server-head { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: flex-end; justify-content: space-between; }
        .server-head .facts { display: flex; flex-wrap: wrap; gap: 2px 14px; margin-top: 2px; font-size: 13px; }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; margin-top: 12px; }
        .group { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; justify-content: space-between; padding: 10px 14px; border-bottom: 1px solid var(--border); }
        .group .title { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; min-width: 0; }
        .group .title b { font-size: 15px; font-weight: 600; }
        .group .where { flex-basis: 100%; font-size: 12px; overflow-wrap: anywhere; }
        .container { border-top: 1px solid var(--border); }
        .container:first-of-type { border-top: 0; }
        .row { display: grid; grid-template-columns: minmax(150px, 1.6fr) minmax(130px, 1.5fr) minmax(90px, 1fr) minmax(96px, .9fr) minmax(70px, .7fr) minmax(110px, 1fr) minmax(90px, 1fr) minmax(120px, 1.1fr) 130px; gap: 12px; align-items: center; padding: 9px 14px; }
        .cols { font-size: 12px; font-weight: 500; color: var(--muted); border-bottom: 1px solid var(--border); background: var(--row); }
        summary { list-style: none; cursor: pointer; }
        summary::-webkit-details-marker { display: none; }
        summary:hover { background: var(--row); }
        .name { font-weight: 500; min-width: 0; overflow-wrap: anywhere; }
        .name .muted, .cell .muted { display: block; font-size: 12px; font-weight: 400; }
        .cell { min-width: 0; overflow-wrap: anywhere; }
        .num { font-variant-numeric: tabular-nums; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 500; white-space: nowrap; }
        .warn { background: var(--warn-bg); color: var(--warn-text); }
        .ok { background: var(--ok-bg); color: var(--ok-text); }
        .bad { background: var(--bad-bg); color: var(--bad-text); }
        .info { background: var(--info-bg); color: var(--info-text); }
        .plain { background: var(--row); color: var(--muted); }
        .rowtools { display: flex; gap: 6px; justify-content: flex-end; }
        .detail { padding: 4px 14px 16px; display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; }
        .detail h3, .log h3 { font-size: 12px; font-weight: 600; color: var(--muted); margin: 8px 0 4px; }
        .detail dl { margin: 0; display: grid; grid-template-columns: max-content 1fr; gap: 3px 12px; }
        .detail dt { color: var(--muted); }
        .detail dd { margin: 0; min-width: 0; overflow-wrap: anywhere; }
        .tools { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding-top: 12px; border-top: 1px solid var(--border); }
        .log { grid-column: 1 / -1; }
        .group-log { padding: 4px 14px 12px; border-bottom: 1px solid var(--border); }
        pre { margin: 4px 0 0; padding: 10px 12px; border-radius: 6px; background: var(--row); color: var(--text); font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; white-space: pre-wrap; overflow-wrap: anywhere; max-height: 260px; overflow: auto; }
        pre.full { max-height: none; margin-top: 16px; border: 1px solid var(--border); }
        .jump { flex: none; text-decoration: none; color: var(--muted); padding: 0 4px; border-radius: 4px; }
        .jump:hover, .jump:focus-visible { color: var(--text); background: var(--row); }
        .toggle.on { color: var(--ok-text); background: var(--ok-bg); border-color: transparent; }
        .toggle.off { color: var(--warn-text); background: var(--warn-bg); border-color: transparent; }
        .empty { padding: 40px 20px; text-align: center; }
        .only-narrow { display: none; }
        @media (max-width: 980px) {
            .cols { display: none; }
            .row { grid-template-columns: 1fr auto; }
            .row > .cell { display: none; }
            .only-narrow { display: block; font-size: 12px; color: var(--muted); font-weight: 400; }
        }
    </style>
</head>
