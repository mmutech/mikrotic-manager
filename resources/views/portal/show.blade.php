<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Buy Wi-Fi Access | {{ $router->name }}</title>
    <style>
        body{font-family:Inter,system-ui,sans-serif;margin:0;background:#f4f6fb;color:#0f172a}.wrap{max-width:860px;margin:0 auto;padding:24px}
        .hero{background:linear-gradient(135deg,#1d4ed8,#2563eb);color:#fff;border-radius:20px;padding:28px;margin-bottom:20px}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px}.card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:18px}
        .price{font-size:28px;font-weight:800;margin:8px 0}.muted{color:#64748b;font-size:14px}.btn{display:inline-block;width:100%;padding:12px 14px;border:0;border-radius:12px;background:#2563eb;color:#fff;font-weight:700;cursor:pointer}
        input,select{width:100%;padding:11px 12px;border:1px solid #cbd5e1;border-radius:10px;margin-top:6px;margin-bottom:12px;font:inherit}
        label{font-size:13px;font-weight:600;color:#334155}.alert{background:#fee2e2;color:#991b1b;padding:12px;border-radius:10px;margin-bottom:14px}
    </style>
</head>
<body>
<div class="wrap">
    <div class="hero">
        <div style="font-size:12px;font-weight:700;letter-spacing:.08em;opacity:.85;text-transform:uppercase">NetPilot Wi-Fi</div>
        <h1 style="margin:8px 0 6px;font-size:30px">{{ $router->name }}</h1>
        <div style="opacity:.9">Choose a package, pay securely, and get your voucher instantly after successful payment.</div>
        @if ($hotspot)
            <a href="{{ $hotspot['login_url'] }}" style="display:inline-block;margin-top:14px;color:#fff;font-size:13px;font-weight:700">I already have a voucher — return to Wi-Fi sign-in</a>
        @endif
    </div>

    @if ($errors->any())
        <div class="alert">{{ $errors->first() }}</div>
    @endif

    <div class="grid">
        @forelse ($plans as $plan)
            <div class="card">
                <div style="font-size:13px;font-weight:700;color:#2563eb;text-transform:uppercase">{{ $plan->name }}</div>
                <div class="price">{{ $plan->currency }} {{ number_format((float) $plan->price, 2) }}</div>
                <div class="muted">{{ $plan->quotaLabel() }}@if($plan->validityLabel()) · {{ $plan->validityLabel() }}@endif @if($plan->connectedTimeLabel()) · {{ $plan->connectedTimeLabel() }}@endif</div>
                <form method="POST" action="{{ route('portal.checkout', $router->public_id) }}" style="margin-top:14px">
                    @csrf
                    <input type="hidden" name="plan_public_id" value="{{ $plan->public_id }}">
                    @if ($hotspot)
                        <input type="hidden" name="hotspot_login_url" value="{{ $hotspot['login_url'] }}">
                        <input type="hidden" name="hotspot_orig_url" value="{{ $hotspot['orig_url'] ?? '' }}">
                    @endif
                    <label>Name<input name="name" required value="{{ old('name') }}"></label>
                    <label>Email (optional)<input name="email" type="email" value="{{ old('email') }}"></label>
                    <label>Phone (optional)<input name="phone" value="{{ old('phone') }}"></label>
                    <label>Quantity<input name="quantity" type="number" min="1" max="10" value="{{ old('quantity', 1) }}"></label>
                    <button class="btn" type="submit">Pay with Topify</button>
                </form>
            </div>
        @empty
            <div class="card"><strong>No packages available right now.</strong><div class="muted" style="margin-top:6px">Please contact staff at this location.</div></div>
        @endforelse
    </div>
</div>
</body>
</html>