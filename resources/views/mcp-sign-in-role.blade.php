<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connect to {{ $server }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, sans-serif;
            background: #f5f5f5; color: #333; min-height: 100vh;
            display: flex; align-items: center; justify-content: center; padding: 16px;
        }
        .card { background: #fff; border-radius: 8px; box-shadow: 0 2px 12px rgba(0,0,0,0.1); padding: 32px; width: 100%; max-width: 440px; }
        h1 { font-size: 18px; font-weight: 600; margin-bottom: 4px; }
        p, small { font-size: 14px; color: #595959; }
        fieldset { border: 0; margin: 20px 0; }
        legend { font-size: 14px; font-weight: 600; margin-bottom: 8px; }
        label { display: flex; gap: 12px; align-items: flex-start; padding: 12px; border: 1px solid #d4d4d4; border-radius: 6px; margin-bottom: 8px; cursor: pointer; }
        label:focus-within { outline: 2px solid #333; outline-offset: 1px; }
        input { margin-top: 3px; }
        label span { min-width: 0; overflow-wrap: anywhere; }
        small { display: block; }
        button { width: 100%; min-height: 44px; border: 0; border-radius: 6px; background: #222; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
    <form class="card" method="post" action="{{ $action }}">
        <h1>Connect {{ $client }} to {{ $server }}</h1>
        <p>You are signed in as {{ $email }}.</p>
        <fieldset>
            <legend>What it may do</legend>
            @foreach ($choices as $choice)
            <label>
                <input type="radio" name="connect_as" value="{{ $choice['app_id'] }}" required @checked($loop->first)>
                <span>{{ $choice['role'] }}<small>What this role allows, with the key {{ $choice['key'] }}</small></span>
            </label>
            @endforeach
            <label>
                <input type="radio" name="connect_as" value="{{ $oneself }}" required>
                <span>Administrator<small>Everything you may do yourself</small></span>
            </label>
        </fieldset>
        <input type="hidden" name="ticket" value="{{ $ticket }}">
        <button type="submit">Connect</button>
    </form>
</body>
</html>
