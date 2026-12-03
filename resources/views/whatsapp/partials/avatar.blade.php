{{-- Foto de perfil nativa do WhatsApp (guardada no portal) ou ícone. Espera $c (conversa) e opcional $lg. --}}
@php $foto = $c->avatarUrl(); @endphp
<span class="wa-avatar {{ ! empty($lg) ? 'lg' : '' }} {{ $c->glpi_user_id ? 'known' : '' }} {{ $foto ? 'has-photo' : '' }}">
    @if ($foto)
        <img src="{{ $foto }}" alt="" loading="lazy" decoding="async"
             onerror="this.remove(); this.parentNode && this.parentNode.classList.remove('has-photo')">
    @endif
    <i class="bi {{ $c->glpi_user_id ? 'bi-building' : 'bi-person' }}"></i>
</span>
