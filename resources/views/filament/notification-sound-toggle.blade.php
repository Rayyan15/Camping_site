{{-- Speaker, not a second bell: the bell lists notifications, this only turns their sound on or off. --}}
<button
    type="button"
    x-data
    x-on:click="$store.notifSound.enabled ? $store.notifSound.disable() : $store.notifSound.enable()"
    x-bind:aria-label="$store.notifSound.enabled ? 'Matikan suara notifikasi' : 'Nyalakan suara notifikasi'"
    x-bind:aria-pressed="$store.notifSound.enabled ? 'true' : 'false'"
    x-tooltip="{ content: $store.notifSound.enabled ? 'Suara notifikasi aktif' : 'Suara notifikasi mati', theme: $store.theme }"
    class="fi-icon-btn fi-size-md"
>
    <span x-show="$store.notifSound.enabled">{{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedSpeakerWave) }}</span>
    <span x-show="! $store.notifSound.enabled" x-cloak>{{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedSpeakerXMark) }}</span>
</button>
