{{-- Logo da Duetto só no login. Vai por render hook (e não por ->brandLogo()) para não trocar o nome no topo do painel. --}}
<style>
    .fi-simple-header .fi-logo { display: none; } {{-- o logo já traz o nome --}}
    html:not(.dark) .fi-simple-main { background-color: #f5e8d5; } {{-- o cartão some no fundo, junto com o logo --}}
</style>
<img src="/images/logo-duetto-redondo.png" alt="Duetto Doces" style="width: 11rem; height: 11rem; margin: 0 auto 0.5rem;">
