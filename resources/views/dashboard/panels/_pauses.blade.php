@php
    $reasons = [
        '401' => 'Invalid or revoked API key',
        '403' => 'Subscription or permission issue',
        '413' => 'Payload too large: client bug, investigate',
        '422' => 'Request body rejected as malformed: client bug, investigate',
        '429' => 'Rate limited, auto-resumes',
        '500' => 'Ranetrace backend error',
        \Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob::UNRECOGNISED => 'The answers did not come from the Ranetrace API',
    ];
    $global = $status['pauses']['global'] ?? null;
    $featurePauses = array_filter($status['pauses']['features'] ?? [], fn ($p): bool => $p !== null);

    $describe = function (?array $pause) use ($reasons): array {
        $reason = (string) ($pause['reason'] ?? '');

        return [
            'label' => $reasons[$reason] ?? ($reason !== '' ? "Reason {$reason}" : 'Paused'),
            'remaining' => \Ranetrace\Laravel\Dashboard\DashboardData::formatDuration((int) ($pause['time_remaining_seconds'] ?? 0)),
        ];
    };
@endphp
<section class="rt-panel">
    <div class="rt-panel__head">
        <h2 class="rt-panel__title">Pauses</h2>
    </div>
    <div class="rt-panel__body">
        @if (! $global && empty($featurePauses))
            <div class="rt-kv">
                <span class="rt-kv__key">Status</span>
                <span class="rt-kv__val"><span class="rt-pill rt-pill--ok">No active pauses</span></span>
            </div>
        @else
            @if ($global)
                @php($info = $describe($global))
                <div class="rt-kv">
                    <span class="rt-kv__key">
                        <span class="rt-pill rt-pill--bad">Global</span>
                        {{ $info['label'] }}
                    </span>
                    <span class="rt-kv__val">{{ $info['remaining'] }}</span>
                </div>
            @endif

            @foreach ($featurePauses as $feature => $pause)
                @php($info = $describe($pause))
                <div class="rt-kv">
                    <span class="rt-kv__key">
                        <span class="rt-pill rt-pill--{{ ($pause['paused'] ?? false) ? 'bad' : 'warn' }}">{{ $feature }}</span>
                        {{ $info['label'] }}
                    </span>
                    <span class="rt-kv__val">{{ $info['remaining'] }}</span>
                </div>
            @endforeach

            <p class="rt-hint">Clear manually with <code>php artisan ranetrace:pause-clear</code>.</p>
        @endif
    </div>
</section>
