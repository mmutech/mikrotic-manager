<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Purchase Status | NetPilot</title>
    <style>
        body{font-family:Inter,system-ui,sans-serif;margin:0;background:#f4f6fb;color:#0f172a}.wrap{max-width:760px;margin:0 auto;padding:24px}
        .card{background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:24px}.muted{color:#64748b}.badge{display:inline-block;padding:6px 10px;border-radius:999px;font-size:12px;font-weight:700;background:#e2e8f0;color:#334155}
        .ok{background:#dcfce7;color:#166534}.bad{background:#fee2e2;color:#991b1b}.warn{background:#fef3c7;color:#92400e}
        .code{font-family:ui-monospace,SFMono-Regular,monospace;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px;margin-top:8px;word-break:break-all}
        .btn{display:inline-block;padding:12px 16px;border-radius:12px;background:#2563eb;color:#fff;text-decoration:none;font-weight:700;border:0;cursor:pointer}
        .btn.secondary{background:#0f172a}
    </style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <div style="font-size:12px;font-weight:700;color:#2563eb;text-transform:uppercase">NetPilot Wi-Fi</div>
        <h1 style="margin:8px 0 4px">Payment status</h1>
        <div class="muted">{{ $purchase->router?->name }} · {{ $purchase->plan?->name }} · {{ $purchase->currency }} {{ number_format((float) $purchase->total_amount, 2) }}</div>

        <div style="margin-top:16px">
            @php $state = $status['state']; @endphp
            <span id="stateBadge" class="badge {{ $state==='ready'?'ok':($state==='failed'?'bad':'warn') }}">{{ strtoupper($state) }}</span>
        </div>

        <div id="statusMessage" style="margin-top:14px" class="muted">
            @if($state==='ready') Your voucher is ready. Use the code below to connect.
            @elseif($state==='provisioning') Payment received or processing. We are generating/provisioning your voucher.
            @elseif($state==='failed') Payment was not completed. {{ $status['failure_reason'] ? 'Reason: '.$status['failure_reason'] : 'No voucher was generated.' }}
            @else Waiting for payment confirmation.
            @endif
        </div>

        <div id="voucherBox" style="margin-top:18px; {{ $status['voucher'] ? '' : 'display:none' }}">
            <div style="font-size:13px;font-weight:700">Voucher code</div>
            <div class="code" id="voucherCode">{{ $status['voucher']['username'] ?? '' }}</div>
            <div style="font-size:13px;font-weight:700;margin-top:12px">Password</div>
            <div class="code" id="voucherPassword">{{ $status['voucher']['password'] ?? '' }}</div>
            <div class="muted" id="voucherProv" style="margin-top:8px">Provisioning: {{ $status['voucher']['provisioning_label'] ?? '' }}</div>
        </div>

        <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap">
            <a class="btn secondary" href="{{ route('portal.show', $purchase->router?->public_id) }}">Buy another package</a>
            <button class="btn" onclick="location.reload()">Refresh status</button>
        </div>
    </div>
</div>
<script>
const statusUrl = @json($statusUrl);
async function poll(){
  try{
    const res = await fetch(statusUrl, {headers:{'Accept':'application/json'}});
    if(!res.ok) return;
    const s = await res.json();
    const badge = document.getElementById('stateBadge');
    badge.className = 'badge ' + (s.state==='ready'?'ok':(s.state==='failed'?'bad':'warn'));
    badge.textContent = s.state.toUpperCase();
    const msg = document.getElementById('statusMessage');
    msg.textContent = s.state==='ready' ? 'Your voucher is ready. Use the code below to connect.' : s.state==='provisioning' ? 'Payment received or processing. We are generating/provisioning your voucher.' : s.state==='failed' ? ('Payment was not completed. ' + (s.failure_reason ? 'Reason: '+s.failure_reason : 'No voucher was generated.')) : 'Waiting for payment confirmation.';
    if(s.voucher){
      document.getElementById('voucherBox').style.display='block';
      document.getElementById('voucherCode').textContent=s.voucher.username;
      document.getElementById('voucherPassword').textContent=s.voucher.password;
      document.getElementById('voucherProv').textContent='Provisioning: '+(s.voucher.provisioning_label||s.voucher.provisioning_status||'');
    }
    if(s.state==='ready' || s.state==='failed') clearInterval(window.__portalPoll);
  }catch(e){}
}
window.__portalPoll = setInterval(poll, 4000);
</script>
</body>
</html>