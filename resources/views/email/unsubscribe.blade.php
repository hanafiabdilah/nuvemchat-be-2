@php($t = fn (string $key, array $r = []) => __('email_campaigns.'.$key, $r, $locale))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>{{ $t('page_title') }}</title>
    <style>
        *{box-sizing:border-box;margin:0;padding:0}
        body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;background:#f4f5f7;color:#1f2328;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}
        .card{background:#fff;border:1px solid #e3e5e8;border-radius:14px;max-width:460px;width:100%;padding:36px 32px;text-align:center}
        h1{font-size:22px;margin-bottom:12px}
        p{color:#57606a;font-size:15px;line-height:1.6}
        .addr{font-weight:600;color:#1f2328}
        button{margin-top:24px;background:#1f2328;color:#fff;border:0;border-radius:8px;padding:12px 22px;font-size:15px;cursor:pointer}
    </style>
</head>
<body>
<div class="card">
    @if (! $found)
        <h1>{{ $t('invalid_title') }}</h1>
        <p>{{ $t('invalid_body') }}</p>
    @elseif ($done)
        <h1>{{ $t('done_title') }}</h1>
        <p>{{ $t('done_body', ['sender' => $sender ?: '—']) }}</p>
    @else
        <h1>{{ $t('confirm_title') }}</h1>
        <p>{!! $t('confirm_body', ['sender' => e($sender ?: '—'), 'address' => '<span class="addr">'.e($address).'</span>']) !!}</p>
        <form method="POST" action="{{ $action }}">
            <button type="submit">{{ $t('confirm_button') }}</button>
        </form>
    @endif
</div>
</body>
</html>
