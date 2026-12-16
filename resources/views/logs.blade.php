@php
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;

    $name = $container['name'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>Log of {{ $name }}</h1>
            <p class="muted" style="margin-top:4px">
                {{ $server->name }} · last {{ $lines }} lines
            </p>
        </div>
        <form class="actions" method="GET" action="{{ Urls::logs($server->id, $name) }}">
            @foreach ($keep as $key => $value)
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endforeach
            <a class="btn" href="{{ Urls::index($keep) }}">Back</a>
            <label class="muted" for="lines">Lines</label>
            <select id="lines" name="lines" onchange="this.form.submit()">
                @foreach (array_unique([50, 200, 500, 1000, 2000, $lines]) as $choice)
                    @if ($choice <= (int) config('docker-overview.log_lines_max', 2000))
                        <option value="{{ $choice }}" @selected($choice === $lines)>{{ $choice }}</option>
                    @endif
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Refresh</button>
        </form>
    </div>

    @if (! $log['ok'])
        <p class="notice" role="status">{{ $log['text'] }}</p>
    @elseif ($log['text'] === '')
        <div class="card empty" style="margin-top:16px">
            <p class="muted">The log is empty.</p>
        </div>
    @else
        <pre class="full" id="log">{{ $log['text'] }}</pre>
        <script>window.scrollTo(0, document.body.scrollHeight);</script>
    @endif
</main>
</body>
</html>
