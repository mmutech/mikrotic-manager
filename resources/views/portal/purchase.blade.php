<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Purchase Status | NetPilot</title>
    <style>
        :root{font-family:Inter,system-ui,-apple-system,sans-serif;color:#0f172a;background:#f4f6fb}
        *{box-sizing:border-box}body{margin:0;min-height:100vh;padding:24px}
        .wrap{max-width:760px;margin:0 auto}.card{background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:24px;box-shadow:0 16px 40px rgb(15 23 42 / 5%)}
        .eyebrow{font-size:12px;font-weight:800;color:#2563eb;text-transform:uppercase;letter-spacing:.08em}
        h1{margin:8px 0 4px;font-size:clamp(26px,6vw,34px);letter-spacing:-.04em}.muted{color:#64748b;line-height:1.55}
        .badge{display:inline-block;margin-top:16px;padding:6px 10px;border-radius:999px;font-size:12px;font-weight:800;background:#e2e8f0;color:#334155}
        .ok{background:#dcfce7;color:#166534}.bad{background:#fee2e2;color:#991b1b}.warn{background:#fef3c7;color:#92400e}
        .message{margin-top:14px}.voucher{margin-top:14px;padding:16px;border:1px solid #dbeafe;border-radius:14px;background:#f8fbff}
        .voucher h2{margin:0 0 12px;font-size:15px}.label{font-size:12px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:.06em}
        .code{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:11px 12px;margin:5px 0 12px;word-break:break-all;font-size:16px;font-weight:700}
        .btn{display:inline-block;padding:12px 16px;border-radius:12px;background:#2563eb;color:#fff;text-decoration:none;font-weight:800;border:0;cursor:pointer;font:inherit}
        .btn.secondary{background:#0f172a}.btn.ghost{background:#e2e8f0;color:#0f172a}.actions{margin-top:20px;display:flex;gap:10px;flex-wrap:wrap}
        .support{margin-top:16px;font-size:13px}.ref{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;word-break:break-all}
    </style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <div class="eyebrow">NetPilot Wi-Fi</div>
        <h1>Payment status</h1>
        <div class="muted">{{ $purchase->router?->name }} · {{ $purchase->plan?->name }} · {{ $purchase->currency }} {{ number_format((float) $purchase->total_amount, 2) }}</div>

        <div>
            @php $state = $status['state']; @endphp
            <span id="stateBadge" class="badge {{ in_array($state, ['ready'], true) ? 'ok' : (in_array($state, ['failed', 'provisioning_failed', 'fulfillment_failed'], true) ? 'bad' : 'warn') }}">{{ strtoupper(str_replace('_', ' ', $state)) }}</span>
        </div>

        <div id="statusMessage" class="muted message">
            @if ($state === 'ready')
                Your voucher is ready. Copy it below, then connect to Wi-Fi.
            @elseif ($state === 'provisioning')
                Payment received. Your voucher is being generated and provisioned. This page refreshes automatically.
            @elseif ($state === 'provisioning_failed')
                Payment received, but the voucher could not be provisioned. Contact support with the purchase reference below.
            @elseif ($state === 'fulfillment_failed')
                Payment received, but voucher generation failed. Contact support with the purchase reference below.
            @elseif ($state === 'failed')
                Payment was not completed, so no voucher was generated. You can try again.
            @else
                Waiting for payment confirmation. Complete checkout in the payment window or refresh this page.
            @endif
        </div>

        <div id="voucherBox" style="{{ count($status['vouchers']) > 0 ? '' : 'display:none' }}">
            @foreach ($status['vouchers'] as $index => $voucher)
                <div class="voucher">
                    <!-- <h2>Voucher {{ $index + 1 }}</h2> -->
                    <div class="label">Voucher code</div>
                    <div class="code">{{ $voucher['username'] }}</div>
                    <!-- <div class="label">Password</div>
                    <div class="code">{{ $voucher['password'] }}</div> -->
                    <div class="muted">{{ $voucher['provisioning_label'] }} · {{ $voucher['lifecycle_label'] }}</div>
                </div>
            @endforeach
        </div>

        <div class="actions">
            @if ($status['connect_url'])
                <a class="btn" id="connectLink" href="{{ $status['connect_url'] }}">Connect to Wi-Fi</a>
            @else
                <a class="btn" id="connectLink" href="#" style="display:none">Connect to Wi-Fi</a>
            @endif
            <a class="btn secondary" href="{{ route('portal.show', $purchase->router?->public_id) }}">Buy another package</a>
            <button class="btn ghost" type="button" onclick="location.reload()">Refresh status</button>
        </div>

        @if ($status['failure_reason'])
            <p class="muted support">Reason: {{ $status['failure_reason'] }}</p>
        @endif

        <p class="muted support">Purchase reference: <span class="ref">{{ $status['purchase_public_id'] }}</span></p>
    </div>
</div>
<script>
const statusUrl = @json($statusUrl);
const terminalStates = ['ready', 'failed', 'provisioning_failed', 'fulfillment_failed'];
const stateClasses = {
    ready: 'ok',
    failed: 'bad',
    provisioning_failed: 'bad',
    fulfillment_failed: 'bad',
    provisioning: 'warn',
    pending: 'warn',
};

function messageFor(state) {
    if (state === 'ready') return 'Your voucher is ready. Copy it below, then connect to Wi-Fi.';
    if (state === 'provisioning') return 'Payment received. Your voucher is being generated and provisioned. This page refreshes automatically.';
    if (state === 'provisioning_failed') return 'Payment received, but the voucher could not be provisioned. Contact support with the purchase reference below.';
    if (state === 'fulfillment_failed') return 'Payment received, but voucher generation failed. Contact support with the purchase reference below.';
    if (state === 'failed') return 'Payment was not completed, so no voucher was generated. You can try again.';
    return 'Waiting for payment confirmation. Complete checkout in the payment window or refresh this page.';
}

function renderVouchers(vouchers) {
    const box = document.getElementById('voucherBox');
    box.innerHTML = '';

    if (!Array.isArray(vouchers) || vouchers.length === 0) {
        box.style.display = 'none';
        return;
    }

    vouchers.forEach((voucher, index) => {
        const card = document.createElement('div');
        card.className = 'voucher';

        // const heading = document.createElement('h2');
        // heading.textContent = 'Voucher ' + (index + 1);

        const codeLabel = document.createElement('div');
        codeLabel.className = 'label';
        codeLabel.textContent = 'Voucher code';

        const code = document.createElement('div');
        code.className = 'code';
        code.textContent = voucher.username || '';

        // const passwordLabel = document.createElement('div');
        // passwordLabel.className = 'label';
        // passwordLabel.textContent = 'Password';

        // const password = document.createElement('div');
        // password.className = 'code';
        // password.textContent = voucher.password || '';

        const meta = document.createElement('div');
        meta.className = 'muted';
        meta.textContent = [voucher.provisioning_label, voucher.lifecycle_label].filter(Boolean).join(' · ');

        card.append(heading, codeLabel, code, passwordLabel, password, meta);
        box.append(card);
    });

    box.style.display = 'block';
}

function applyStatus(status) {
    const state = String(status.state || 'pending');
    const badge = document.getElementById('stateBadge');
    badge.className = 'badge ' + (stateClasses[state] || 'warn');
    badge.textContent = state.replace(/_/g, ' ').toUpperCase();
    document.getElementById('statusMessage').textContent = messageFor(state);
    renderVouchers(status.vouchers);

    const link = document.getElementById('connectLink');
    if (status.connect_url) {
        link.href = status.connect_url;
        link.style.display = '';
    } else {
        link.style.display = 'none';
    }

    document.querySelectorAll('[data-live-reason]').forEach((el) => el.remove());

    if (status.failure_reason) {
        const reason = document.createElement('p');
        reason.className = 'muted support';
        reason.dataset.liveReason = '1';
        reason.textContent = 'Reason: ' + status.failure_reason;
        document.querySelector('.support')?.before(reason);
    }

    if (terminalStates.includes(state)) {
        clearInterval(window.__portalPoll);
    }
}

async function poll() {
    try {
        const response = await fetch(statusUrl, {headers: {'Accept': 'application/json'}});
        if (!response.ok) return;
        applyStatus(await response.json());
    } catch (error) {
        // A transient network failure should not stop the polling loop.
    }
}

window.__portalPoll = setInterval(poll, 4000);
</script>
</body>
</html>
