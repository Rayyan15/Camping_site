{{--
    Sound alert for new panel notifications. Each account only receives notifications meant for its role,
    so the sound follows role access by itself. Browsers block audio until the user clicks once, hence the
    one-time card. ponytail: every open panel tab polls and rings; one shared leader tab if owners complain.
--}}
<script>
    document.addEventListener('alpine:init', () => {
        Alpine.store('notifSound', {
            enabled: localStorage.getItem('hh-notif-sound') === 'on',
            asked: localStorage.getItem('hh-notif-sound') !== null,
            ctx: null,
            lastId: localStorage.getItem('hh-notif-last-id'),

            init() {
                // Audio may only start after a user gesture, so a returning user's first click unlocks it.
                document.addEventListener('pointerdown', () => this.unlock(), { once: true })
                this.poll()
                setInterval(() => this.poll(), 10000)
            },

            unlock() {
                if (! this.enabled) return
                this.ctx ??= new (window.AudioContext || window.webkitAudioContext)()
                this.ctx.resume()
            },

            async enable() {
                this.enabled = true
                this.asked = true
                localStorage.setItem('hh-notif-sound', 'on')
                this.unlock()
                this.ring()
                if ('Notification' in window && Notification.permission === 'default') {
                    await Notification.requestPermission()
                }
            },

            disable() {
                this.enabled = false
                this.asked = true
                localStorage.setItem('hh-notif-sound', 'off')
            },

            // Three loud two-tone bursts, like a cashier bell, so it carries across a noisy front desk.
            ring() {
                if (! this.ctx) return
                const start = this.ctx.currentTime
                for (let i = 0; i < 3; i++) {
                    [880, 1320].forEach((freq, j) => {
                        const at = start + i * 0.45 + j * 0.16
                        const osc = this.ctx.createOscillator()
                        const gain = this.ctx.createGain()
                        osc.type = 'square'
                        osc.frequency.value = freq
                        gain.gain.setValueAtTime(0.35, at)
                        gain.gain.exponentialRampToValueAtTime(0.001, at + 0.15)
                        osc.connect(gain).connect(this.ctx.destination)
                        osc.start(at)
                        osc.stop(at + 0.16)
                    })
                }
            },

            async poll() {
                let latest
                try {
                    const response = await fetch(@js(route('admin.notifications.pulse')), { headers: { Accept: 'application/json' } })
                    if (! response.ok) return
                    latest = await response.json()
                } catch {
                    return
                }
                if (! latest?.id) {
                    // An empty inbox is a baseline too, so the very first notification of a new account still rings.
                    if (this.lastId === null) {
                        this.lastId = ''
                        localStorage.setItem('hh-notif-last-id', '')
                    }
                    return
                }
                if (latest.id === this.lastId) return

                // The first answer on a fresh browser only sets the baseline; old notifications stay silent.
                const isNew = this.lastId !== null
                this.lastId = latest.id
                localStorage.setItem('hh-notif-last-id', latest.id)
                if (! isNew || ! this.enabled) return

                this.ring()
                if ('Notification' in window && Notification.permission === 'granted') {
                    new Notification(latest.title, { body: latest.body, icon: @js(asset('favicon-32.png')) })
                }
            },
        })
    })
</script>

<div
    x-data
    x-show="! $store.notifSound.asked"
    x-cloak
    role="dialog"
    aria-labelledby="hh-notif-sound-title"
    x-on:keydown.escape="$store.notifSound.disable()"
    class="hh-notif-card"
>
    <p id="hh-notif-sound-title" class="hh-notif-card-title">Nyalakan suara notifikasi?</p>
    <p class="hh-notif-card-body">Bunyi setiap ada booking lunas atau pesanan makanan baru, selama panel ini terbuka. Browser akan meminta izin notifikasi.</p>
    <div class="hh-notif-card-actions">
        <x-filament::button x-on:click="$store.notifSound.enable()">Nyalakan suara</x-filament::button>
        <x-filament::button color="gray" outlined x-on:click="$store.notifSound.disable()">Nanti saja</x-filament::button>
    </div>
</div>

<style>
    /* Raised above the page on purpose: it asks for one decision and then leaves. */
    .hh-notif-card {
        position: fixed;
        right: 1rem;
        bottom: 1rem;
        left: 1rem;
        z-index: 40;
        max-width: 24rem;
        margin-left: auto;
        padding: 1rem;
        border: 1px solid var(--hh-sand);
        border-radius: 0.75rem;
        background: #ffffff;
        box-shadow: 0 10px 30px rgb(31 42 34 / 0.16);
    }

    .dark .hh-notif-card {
        border-color: rgb(255 255 255 / 0.12);
        background: var(--hh-forest-950);
    }

    .hh-notif-card-title {
        font-weight: 600;
        color: var(--hh-ink);
    }

    .hh-notif-card-body {
        margin-top: 0.25rem;
        font-size: 0.875rem;
        line-height: 1.45;
        color: var(--hh-ink-soft);
    }

    .dark .hh-notif-card-title {
        color: #ffffff;
    }

    .dark .hh-notif-card-body {
        color: rgb(255 255 255 / 0.78);
    }

    .hh-notif-card-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem;
        margin-top: 0.75rem;
    }

    .hh-notif-card-actions .fi-btn {
        min-height: 44px;
    }
</style>
