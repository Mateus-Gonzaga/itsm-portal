<?php

namespace App\Services\Whatsapp;

use App\Models\WhatsappConversation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Foto de perfil nativa do WhatsApp. O link que a Evolution devolve expira em
 * poucos dias, então a imagem é baixada e guardada no portal (disco local,
 * fora da pasta pública) e conferida de novo a cada 7 dias.
 */
class Avatar
{
    private const VALIDADE_DIAS = 7;

    private const MAX_BYTES = 1_500_000;

    public function __construct(private EvolutionClient $evolution) {}

    /** Atualiza a foto se estiver vencida. Nunca lança erro (foto é cosmética). */
    public function atualizarSeVencida(WhatsappConversation $c, bool $forcar = false): void
    {
        if ($c->isGroup() || ! config('whatsapp.connected') || ! $this->evolution->configured()) {
            return;
        }
        if (! $forcar && $c->avatar_checked_at && $c->avatar_checked_at->gt(now()->subDays(self::VALIDADE_DIAS))) {
            return;
        }

        try {
            $url = $this->evolution->profilePictureUrl($c->phone);
            $path = null;
            if ($url) {
                $img = Http::timeout(8)->get($url);
                $tipo = (string) $img->header('Content-Type');
                if ($img->successful() && str_starts_with($tipo, 'image/') && strlen($img->body()) <= self::MAX_BYTES) {
                    $path = 'whatsapp/avatars/'.$c->id.'.jpg';
                    Storage::disk('local')->put($path, $img->body());
                }
            }
            if (! $path && $c->avatar_path) {
                Storage::disk('local')->delete($c->avatar_path); // contato removeu/ocultou a foto
            }
            $c->forceFill(['avatar_path' => $path, 'avatar_checked_at' => now()])->save();
        } catch (\Throwable) {
            // Sem foto agora; tenta de novo em 1 dia.
            $c->forceFill(['avatar_checked_at' => now()->subDays(self::VALIDADE_DIAS - 1)])->save();
        }
    }
}
