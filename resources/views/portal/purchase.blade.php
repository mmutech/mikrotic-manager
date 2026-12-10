<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Purchase Status | NetPilot</title>
    <style>
        :root{font-family:Inter,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#172033;background:#f3f6fc}
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;padding:28px 20px;background:radial-gradient(ellipse at top,#e5edff 0,transparent 48%),#f3f6fc}
        .wrap{width:min(100%,720px);margin:0 auto}
        .brand{display:flex;align-items:center;gap:12px;margin:0 4px 18px}
        .brand-mark{display:grid;place-items:center;width:42px;height:42px;border-radius:14px;background:linear-gradient(145deg,#2563eb,#1d4ed8);color:#fff;font-size:19px;font-weight:900;box-shadow:0 8px 18px rgb(37 99 235 / 22%)}
        .brand-name{font-size:15px;font-weight:850;letter-spacing:-.02em}
        .brand-caption{margin-top:2px;color:#64748b;font-size:12px}
        .card{overflow:hidden;background:#fff;border:1px solid #e2e8f0;border-radius:24px;box-shadow:0 24px 70px rgb(15 23 42 / 9%)}
        .hero{padding:28px 30px 24px;background:linear-gradient(135deg,#102a56,#1e40af 58%,#2563eb);color:#fff}
        .eyebrow{font-size:11px;font-weight:850;text-transform:uppercase;letter-spacing:.12em;color:#bfdbfe}
        h1{margin:8px 0 22px;font-size:clamp(27px,6vw,36px);line-height:1.1;letter-spacing:-.045em}
        .summary{display:grid;grid-template-columns:1.2fr 1fr 1fr;gap:12px}
        .summary-item{min-width:0;padding:12px 14px;border:1px solid rgb(255 255 255 / 18%);border-radius:14px;background:rgb(255 255 255 / 9%)}
        .summary-label{display:block;margin-bottom:5px;color:#bfdbfe;font-size:11px;font-weight:750;text-transform:uppercase;letter-spacing:.06em}
        .summary-value{display:block;overflow-wrap:anywhere;font-size:14px;font-weight:750}
        .content{padding:26px 30px 24px}
        .status-row{display:flex;align-items:center;gap:10px}
        .status-label{color:#64748b;font-size:13px;font-weight:700}
        .badge{display:inline-flex;align-items:center;min-height:28px;padding:6px 11px;border-radius:999px;background:#e2e8f0;color:#334155;font-size:11px;font-weight:850;letter-spacing:.04em}
        .ok{background:#dcfce7;color:#166534}.bad{background:#fee2e2;color:#991b1b}.warn{background:#fef3c7;color:#92400e}
        .message{margin:12px 0 20px;color:#5b667a;font-size:14px;line-height:1.6}
        .voucher-box{display:grid;gap:12px}
        .voucher{padding:18px;border:1px solid #cfe0ff;border-radius:18px;background:linear-gradient(135deg,#f8fbff,#eff6ff)}
        .label{margin-bottom:8px;color:#53627b;font-size:11px;font-weight:850;text-transform:uppercase;letter-spacing:.09em}
        .code{overflow-wrap:anywhere;padding:15px 16px;border:1px dashed #b6cbef;border-radius:12px;background:#fff;color:#102a56;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:clamp(18px,4vw,22px);font-weight:800;letter-spacing:.04em}
        .voucher-meta{margin:11px 0 0;color:#64748b;font-size:12px;line-height:1.5}
        .actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:22px}
        .btn{display:flex;align-items:center;justify-content:center;min-height:48px;padding:12px 16px;border:1px solid transparent;border-radius:13px;background:#2563eb;color:#fff;text-align:center;text-decoration:none;font:inherit;font-size:14px;font-weight:800;cursor:pointer;transition:background .15s ease,transform .15s ease}
        .btn:hover{transform:translateY(-1px)}
        .btn:focus-visible{outline:3px solid #93c5fd;outline-offset:3px}
        .btn.secondary{background:#132849}
        .btn.ghost{grid-column:1/-1;border-color:#dbe3ef;background:#fff;color:#334155}
        .support{margin:18px 0 0;color:#7a3440;font-size:13px;line-height:1.5}
        .reference{display:flex;flex-wrap:wrap;justify-content:space-between;gap:6px 12px;margin-top:22px;padding-top:16px;border-top:1px solid #edf0f5;color:#748097;font-size:12px}
        .ref{color:#475569;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;overflow-wrap:anywhere}
        @media(max-width:560px){
            body{padding:16px 12px}
            .brand{margin:0 4px 14px}
            .hero{padding:24px 20px 20px}
            .summary{grid-template-columns:1fr 1fr}
            .summary-item:first-child{grid-column:1/-1}
            .content{padding:22px 20px}
        }
        @media(max-width:360px){.actions{grid-template-columns:1fr}.btn.ghost{grid-column:auto}}
    </style>
</head>
<body>
<div class="wrap">
    <header class="brand">
        <div class="brand-mark" aria-hidden="true">N</div>
        <div>
            <div class="brand-name">NetPilot</div>
            <div class="brand-caption">Wi-Fi access</div>
        </div>
    </header>

    <main class="card">
        <section class="hero">
            <div class="eyebrow">Purchase status</div>
            <h1>Your Wi-Fi purchase</h1>
            <div class="summary">
                <div class="summary-item">
                    <span class="summary-label">Location</span>
                    <span class="summary-value">{{ $purchase->router?->name }}</span>
                </div>
                <div class="summary-item">
                    <span class="summary-label">Package</span>
                    <span class="summary-value">{{ $purchase->plan?->name }}</span>
                </div>
                <div class="summary-item">
                    <span class="summary-label">Amount</span>
                    <span class="summary-value">{{ $purchase->currency }} {{ number_format((float) $purchase->total_amount, 2) }}</span>
                </div>
            </div>
        </section>

        <section class="content">
            @php $state = $status['state']; @endphp
            <div class="status-row">
                <span class="status-label">Payment</span>
                <span id="stateBadge" role="status" class="badge {{ in_array($state, ['ready'], true) ? 'ok' : (in_array($state, ['failed', 'provisioning_failed', 'fulfillment_failed'], true) ? 'bad' : 'warn') }}">{{ strtoupper(str_replace('_', ' ', $state)) }}</span>
            </div>

            <div id="statusMessage" class="message" aria-live="polite">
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

            <div id="voucherBox" class="voucher-box" style="{{ count($status['vouchers']) > 0 ? '' : 'display:none' }}">
                @foreach ($status['vouchers'] as $voucher)
                    <div class="voucher">
                        <div class="label">Voucher code</div>
                        <div class="code">{{ $voucher['username'] }}</div>
                        <p class="voucher-meta">{{ $voucher['provisioning_label'] }} · {{ $voucher['lifecycle_label'] }}</p>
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
                <p class="support" data-live-reason="1">Reason: {{ $status['failure_reason'] }}</p>
            @endif

            <div class="reference">
                <span>Purchase reference</span>
                <span class="ref">{{ $status['purchase_public_id'] }}</span>
            </div>
        </section>
    </main>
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

    vouchers.forEach((voucher) => {
        const card = document.createElement('div');
        card.className = 'voucher';

        const codeLabel = document.createElement('div');
        codeLabel.className = 'label';
        codeLabel.textContent = 'Voucher code';

        const code = document.createElement('div');
        code.className = 'code';
        code.textContent = voucher.username || '';

        const meta = document.createElement('div');
        meta.className = 'voucher-meta';
        meta.textContent = [voucher.provisioning_label, voucher.lifecycle_label].filter(Boolean).join(' · ');

        card.append(codeLabel, code, meta);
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
        document.querySelector('.reference')?.before(reason);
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
