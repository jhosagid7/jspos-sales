<li class="nav-item d-flex align-items-center"
    @if($notifyOrders || $notifyPayments || $canApprovePayments)
        wire:poll.15s="checkAlerts"
    @endif
>
    @if($canApprovePayments)
        <a class="nav-link position-relative"
           href="{{ route('payments.pending.queue') }}"
           title="Pagos en Revisión / Por Aprobar ({{ $pendingPaymentsCount }})">
            <i class="fas fa-receipt {{ $pendingPaymentsCount > 0 ? 'text-warning' : 'text-muted' }}"></i>
            @if($pendingPaymentsCount > 0)
                <span class="badge badge-danger navbar-badge">{{ $pendingPaymentsCount }}</span>
            @endif
        </a>
    @endif

    @if($notifyOrders || $notifyPayments)
        <a class="nav-link"
           href="javascript:void(0)"
           id="jspos-alert-mute-btn"
           onclick="window.jsposToggleAlertMute && window.jsposToggleAlertMute()"
           title="Silenciar / Activar alertas sonoras">
            <i id="jspos-alert-mute-icon" class="fas fa-volume-up text-info"></i>
        </a>
    @endif

    @once
    <script>
    (function () {
        if (window.__jsposPortalAlertsInitialized) return;
        window.__jsposPortalAlertsInitialized = true;

        function isMuted() {
            try { return localStorage.getItem('jspos_alerts_muted') === '1'; } catch (e) { return false; }
        }

        function refreshMuteIcon() {
            const icon = document.getElementById('jspos-alert-mute-icon');
            if (!icon) return;
            icon.className = isMuted() ? 'fas fa-volume-mute text-muted' : 'fas fa-volume-up text-info';
        }

        function getOrCreateStack() {
            let stack = document.getElementById('jspos-portal-alert-stack');
            if (!stack) {
                stack = document.createElement('div');
                stack.id = 'jspos-portal-alert-stack';
                stack.style.cssText = 'position:fixed;bottom:20px;right:20px;z-index:9999;max-width:360px;width:calc(100% - 32px);pointer-events:none;';
                document.body.appendChild(stack);
            }
            return stack;
        }

        window.jsposToggleAlertMute = function () {
            const next = !isMuted();
            try { localStorage.setItem('jspos_alerts_muted', next ? '1' : '0'); } catch (e) {}
            refreshMuteIcon();
            if (!next && window.jsposPlayAlertSound) {
                window.jsposPlayAlertSound('order');
            }
        };

        window.jsposPlayAlertSound = function (type) {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const now = ctx.currentTime;

                const playTone = (freq, startOffset, duration, wave, gainPeak) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = wave;
                    osc.frequency.setValueAtTime(freq, now + startOffset);
                    gain.gain.setValueAtTime(0.001, now + startOffset);
                    gain.gain.exponentialRampToValueAtTime(gainPeak, now + startOffset + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, now + startOffset + duration);
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start(now + startOffset);
                    osc.stop(now + startOffset + duration + 0.02);
                };

                if (type === 'payment') {
                    // Bright 3-note ascending coin/register chime
                    playTone(659.25, 0.00, 0.16, 'sine', 0.22);
                    playTone(880.00, 0.13, 0.18, 'sine', 0.22);
                    playTone(1318.51, 0.27, 0.34, 'sine', 0.25);
                } else {
                    // Distinct 2-tone message ding-dong for new orders
                    playTone(880.00, 0.00, 0.20, 'triangle', 0.22);
                    playTone(1174.66, 0.20, 0.32, 'triangle', 0.24);
                }

                setTimeout(() => { try { ctx.close(); } catch (e) {} }, 1000);
            } catch (e) {
                // Browser autoplay policy may require prior click; ignore silently
            }
        };

        function escapeHtml(str) {
            return String(str).replace(/[&<>"']/g, s => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[s]));
        }

        function showToast(payload) {
            const stack = getOrCreateStack();
            const isPay = payload.type === 'payment';
            const card = document.createElement('div');
            card.style.pointerEvents = 'auto';
            card.className = 'shadow-lg rounded mb-2 p-3 border ' + (isPay ? 'bg-success text-white border-success' : 'bg-primary text-white border-primary');
            card.innerHTML =
                '<div class="d-flex justify-content-between align-items-start">' +
                    '<div style="cursor:pointer; flex:1;" class="pr-2">' +
                        '<div class="font-weight-bold small">' + (isPay ? '💰 ' : '🔔 ') + escapeHtml(payload.title || 'Notificación') + '</div>' +
                        '<div class="small mt-1" style="opacity:0.95;">' + escapeHtml(payload.message || '') + '</div>' +
                        '<div class="mt-1" style="font-size:11px; text-decoration:underline;">Clic para abrir →</div>' +
                    '</div>' +
                    '<button type="button" class="close text-white ml-2" style="opacity:0.9;" aria-label="Cerrar">&times;</button>' +
                '</div>';

            const clickable = card.querySelector('div > div');
            if (clickable && payload.url) {
                clickable.addEventListener('click', () => { window.location.href = payload.url; });
            }
            const closeBtn = card.querySelector('button.close');
            if (closeBtn) {
                closeBtn.addEventListener('click', (e) => { e.stopPropagation(); card.remove(); });
            }

            stack.appendChild(card);
            setTimeout(() => { try { card.remove(); } catch (e) {} }, 14000);
        }

        document.addEventListener('DOMContentLoaded', refreshMuteIcon);
        document.addEventListener('livewire:navigated', refreshMuteIcon);

        document.addEventListener('livewire:init', function () {
            if (window.Livewire && typeof Livewire.on === 'function') {
                Livewire.on('portal-alert-event', function (data) {
                    const payload = Array.isArray(data) ? (data[0] || {}) : (data || {});
                    if (!isMuted()) {
                        window.jsposPlayAlertSound(payload.type || 'order');
                    }
                    showToast(payload);
                });
            }
        });
    })();
    </script>
    @endonce
</li>
