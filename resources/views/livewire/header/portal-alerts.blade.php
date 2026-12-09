<li class="nav-item d-flex align-items-center"
    @if($notifyOrders || $notifyPayments || $canApprovePayments)
        wire:poll.10s.keep-alive="checkAlerts"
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
        <a class="nav-link position-relative"
           href="javascript:void(0)"
           id="jspos-alert-mute-btn"
           onclick="window.jsposToggleAlertMute && window.jsposToggleAlertMute()"
           title="Alertas sonoras activas (clic para silenciar o probar)">
            <i id="jspos-alert-mute-icon" class="fas fa-volume-up text-info"></i>
        </a>
    @endif

    @once
    <style>
        @keyframes jsposAlertSlideIn {
            from { opacity: 0; transform: translateX(40px) scale(0.96); }
            to { opacity: 1; transform: translateX(0) scale(1); }
        }
        .jspos-portal-alert-card {
            pointer-events: auto;
            border-radius: 14px;
            padding: 14px 16px;
            margin-bottom: 12px;
            color: #ffffff;
            box-shadow: 0 14px 34px rgba(15, 23, 42, 0.32);
            animation: jsposAlertSlideIn 0.28s ease-out;
            font-family: inherit;
        }
        .jspos-portal-alert-order {
            background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%);
            border-left: 6px solid #facc15;
            border-top: 1px solid rgba(255,255,255,0.18);
        }
        .jspos-portal-alert-payment {
            background: linear-gradient(135deg, #065f46 0%, #059669 100%);
            border-left: 6px solid #fde047;
            border-top: 1px solid rgba(255,255,255,0.18);
        }
    </style>
    <script>
    (function () {
        if (window.__jsposPortalAlertsInitialized) return;
        window.__jsposPortalAlertsInitialized = true;

        let sharedAudioCtx = null;
        const seenEventKeys = new Set();

        function getAudioContext() {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return null;
            if (!sharedAudioCtx || sharedAudioCtx.state === 'closed') {
                sharedAudioCtx = new AudioCtx();
            }
            return sharedAudioCtx;
        }

        function unlockAudioContext() {
            try {
                const ctx = getAudioContext();
                if (ctx && ctx.state === 'suspended') {
                    ctx.resume().catch(() => {});
                }
            } catch (e) {}
        }

        // Unlock browser audio cleanly on the very first user interaction anywhere in the POS
        ['pointerdown', 'click', 'keydown', 'touchstart'].forEach(evt => {
            document.addEventListener(evt, unlockAudioContext, { passive: true });
        });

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
                stack.style.cssText = 'position:fixed;top:66px;right:18px;z-index:10050;max-width:390px;width:calc(100% - 32px);pointer-events:none;';
                document.body.appendChild(stack);
            }
            return stack;
        }

        function renderTones(ctx, type) {
            const now = ctx.currentTime + 0.01;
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
                osc.stop(now + startOffset + duration + 0.03);
            };

            if (type === 'payment') {
                // Distinct 3-note ascending coin / cash-register chime
                playTone(659.25, 0.00, 0.18, 'sine', 0.36);
                playTone(987.77, 0.14, 0.20, 'sine', 0.36);
                playTone(1318.51, 0.28, 0.42, 'sine', 0.40);
                playTone(2637.02, 0.28, 0.25, 'sine', 0.14);
            } else {
                // Distinct 2-part doorbell / message ping for new orders
                playTone(880.00, 0.00, 0.18, 'triangle', 0.38);
                playTone(1174.66, 0.16, 0.24, 'triangle', 0.38);
                playTone(880.00, 0.46, 0.18, 'triangle', 0.34);
                playTone(1567.98, 0.62, 0.34, 'triangle', 0.38);
            }
        }

        window.jsposPlayAlertSound = function (type) {
            try {
                const ctx = getAudioContext();
                if (!ctx) return;
                if (ctx.state === 'suspended') {
                    ctx.resume().then(() => renderTones(ctx, type)).catch(() => {});
                } else {
                    renderTones(ctx, type);
                }
            } catch (e) {}
        };

        window.jsposToggleAlertMute = function () {
            const next = !isMuted();
            try { localStorage.setItem('jspos_alerts_muted', next ? '1' : '0'); } catch (e) {}
            refreshMuteIcon();
            if (!next && window.jsposPlayAlertSound) {
                window.jsposPlayAlertSound('order');
            }
        };

        function escapeHtml(str) {
            return String(str).replace(/[&<>"']/g, s => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[s]));
        }

        function showTopRightCard(payload) {
            const stack = getOrCreateStack();
            const isPay = payload.type === 'payment';
            const card = document.createElement('div');
            card.className = 'jspos-portal-alert-card ' + (isPay ? 'jspos-portal-alert-payment' : 'jspos-portal-alert-order');

            const badgeBg = isPay ? 'background:#fde047;color:#064e3b;' : 'background:#facc15;color:#1e3a8a;';
            const iconEmoji = isPay ? '💰' : '🛒';
            const ctaText = payload.cta || (isPay ? 'Ir a Pagos por Aprobar' : 'Abrir Pedidos / Ventas');

            card.innerHTML =
                '<div class="d-flex align-items-start justify-content-between">' +
                    '<div class="d-flex align-items-start" style="gap:11px; flex:1; min-width:0;">' +
                        '<div style="width:38px;height:38px;border-radius:10px;background:rgba(255,255,255,0.18);display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0;">' + iconEmoji + '</div>' +
                        '<div style="min-width:0;flex:1;">' +
                            '<span style="display:inline-block;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:800;letter-spacing:0.5px;' + badgeBg + '">' + escapeHtml(payload.badge || (isPay ? 'PAGO EN REVISIÓN' : 'NUEVO PEDIDO')) + '</span>' +
                            '<div class="font-weight-bold mt-1" style="font-size:14px;line-height:1.25;">' + escapeHtml(payload.title || 'Notificación') + '</div>' +
                            '<div class="mt-1" style="font-size:12.5px;opacity:0.95;word-break:break-word;">' + escapeHtml(payload.message || '') + '</div>' +
                            '<div class="mt-2">' +
                                '<button type="button" class="jspos-alert-cta btn btn-sm font-weight-bold" style="background:rgba(255,255,255,0.95);color:' + (isPay ? '#065f46' : '#1e3a8a') + ';border-radius:8px;padding:3px 10px;font-size:11.5px;">' + escapeHtml(ctaText) + ' →</button>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                    '<button type="button" class="jspos-alert-close close text-white ml-2" style="opacity:0.85;font-size:20px;line-height:1;" aria-label="Cerrar">&times;</button>' +
                '</div>';

            const ctaBtn = card.querySelector('.jspos-alert-cta');
            if (ctaBtn && payload.url) {
                ctaBtn.addEventListener('click', () => { window.location.href = payload.url; });
            }
            const closeBtn = card.querySelector('.jspos-alert-close');
            if (closeBtn) {
                closeBtn.addEventListener('click', (e) => { e.stopPropagation(); card.remove(); });
            }

            stack.prepend(card);
            setTimeout(() => { try { card.remove(); } catch (e) {} }, 25000);
        }

        function handleAlertEvent(rawData) {
            const payload = Array.isArray(rawData) ? (rawData[0] || {}) : (rawData || {});
            const key = payload.eventKey || ((payload.type || '') + ':' + (payload.message || '') + ':' + Math.floor(Date.now() / 3000));
            if (seenEventKeys.has(key)) return;
            seenEventKeys.add(key);
            if (seenEventKeys.size > 50) {
                const first = seenEventKeys.values().next().value;
                seenEventKeys.delete(first);
            }

            if (!isMuted()) {
                window.jsposPlayAlertSound(payload.type || 'order');
            }
            showTopRightCard(payload);
        }

        let livewireBound = false;
        function bindLivewireListener() {
            if (livewireBound) return;
            if (window.Livewire && typeof Livewire.on === 'function') {
                livewireBound = true;
                Livewire.on('portal-alert-event', handleAlertEvent);
            }
        }

        // Bind immediately if Livewire is already booted, AND on livewire:init, AND via browser CustomEvent fallback
        bindLivewireListener();
        document.addEventListener('livewire:init', bindLivewireListener);
        window.addEventListener('portal-alert-event', function (e) {
            handleAlertEvent(e.detail || {});
        });

        document.addEventListener('DOMContentLoaded', refreshMuteIcon);
        document.addEventListener('livewire:navigated', function () {
            refreshMuteIcon();
            bindLivewireListener();
        });
    })();
    </script>
    @endonce
</li>
