<?php

namespace App\Services\Whatsapp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente da Evolution API v2 (WhatsApp não oficial, via Baileys).
 * Endpoints validados na v2.3.4: instance/create, instance/connect,
 * instance/connectionState, instance/logout, message/sendText, webhook/set.
 */
class EvolutionClient
{
    public function configured(): bool
    {
        return config('whatsapp.evolution.url') !== '' && (string) config('whatsapp.evolution.api_key') !== '';
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Evolution API não configurada (EVOLUTION_URL / EVOLUTION_API_KEY).');
        }

        return Http::baseUrl(config('whatsapp.evolution.url'))
            ->withHeaders(['apikey' => (string) config('whatsapp.evolution.api_key')])
            ->acceptJson()
            ->timeout((int) config('whatsapp.evolution.timeout', 15));
    }

    private function instance(): string
    {
        return rawurlencode((string) config('whatsapp.evolution.instance'));
    }

    public function webhookUrl(): string
    {
        return config('whatsapp.webhook_base').'/webhooks/whatsapp/'.config('whatsapp.webhook_token');
    }

    /** @return string open | connecting | close | inexistente | erro */
    public function state(): string
    {
        try {
            // Curto de propósito: a tela não pode travar se a Evolution estiver reiniciando a sessão.
            $r = $this->http()->timeout(4)->connectTimeout(2)->get('/instance/connectionState/'.$this->instance());
            if ($r->status() === 404) {
                return 'inexistente';
            }

            return (string) ($r->json('instance.state') ?? 'erro');
        } catch (\Throwable) {
            return 'erro';
        }
    }

    /**
     * Garante que a instância existe (com o webhook do portal) e devolve o QR Code.
     *
     * @return array{base64: ?string, pairing_code: ?string}
     */
    public function connect(): array
    {
        if ($this->state() === 'inexistente') {
            $this->http()->post('/instance/create', [
                'instanceName' => (string) config('whatsapp.evolution.instance'),
                'integration' => 'WHATSAPP-BAILEYS',
                'qrcode' => true,
                'webhook' => $this->webhookConfig(),
            ])->throw();
        } else {
            $this->setWebhook();
        }

        $r = $this->http()->get('/instance/connect/'.$this->instance())->throw();

        return ['base64' => $r->json('base64'), 'pairing_code' => $r->json('pairingCode')];
    }

    public function setWebhook(): void
    {
        $this->http()->post('/webhook/set/'.$this->instance(), ['webhook' => ['enabled' => true] + $this->webhookConfig()])->throw();
    }

    public function logout(): void
    {
        $this->http()->delete('/instance/logout/'.$this->instance())->throw();
    }

    /**
     * Envia texto. Devolve o id da mensagem no WhatsApp.
     */
    public function sendText(string $phone, string $text): ?string
    {
        $r = $this->http()->post('/message/sendText/'.$this->instance(), [
            'number' => str_contains($phone, '@') ? $phone : preg_replace('/\D/', '', $phone),
            'text' => $text,
        ])->throw();

        return $r->json('key.id');
    }

    /** Envia uma imagem com legenda. Devolve o id da mensagem no WhatsApp. */
    public function sendImage(string $jid, string $arquivo, string $legenda = ''): ?string
    {
        $r = $this->http()->timeout(40)->post('/message/sendMedia/'.$this->instance(), [
            'number' => $jid,
            'mediatype' => 'image',
            'mimetype' => mime_content_type($arquivo) ?: 'image/png',
            'caption' => $legenda,
            'media' => base64_encode((string) file_get_contents($arquivo)),
            'fileName' => basename($arquivo),
        ])->throw();

        return $r->json('key.id');
    }

    /**
     * Grupos de que o número da FL participa.
     *
     * @return list<array{jid: string, nome: string}>
     */
    public function grupos(): array
    {
        $r = $this->http()->timeout(20)->get('/group/fetchAllGroups/'.$this->instance(), ['getParticipants' => 'false'])->throw();

        return collect((array) $r->json())->map(fn ($g) => ['jid' => (string) ($g['id'] ?? ''), 'nome' => (string) ($g['subject'] ?? '')])
            ->filter(fn ($g) => str_ends_with($g['jid'], '@g.us'))->sortBy('nome')->values()->all();
    }

    /**
     * Participantes de um grupo: id interno (@lid) → número.
     *
     * @return array<string, string>
     */
    public function numerosDoGrupo(string $jid): array
    {
        $r = $this->http()->timeout(8)->get('/group/participants/'.$this->instance(), ['groupJid' => $jid])->throw();
        $so = fn ($v) => preg_replace('/\D/', '', preg_replace('/[:@].*$/', '', (string) $v));

        return collect((array) $r->json('participants'))
            ->filter(fn ($p) => str_ends_with((string) ($p['id'] ?? ''), '@lid') && ! empty($p['phoneNumber']))
            ->mapWithKeys(fn ($p) => ['' .$so($p['id']) => $so($p['phoneNumber'])])->all();
    }

    /** Link (temporário) da foto de perfil do contato, ou null se ele não tiver/ocultar. */
    public function profilePictureUrl(string $phone): ?string
    {
        $r = $this->http()->timeout(8)->post('/chat/fetchProfilePictureUrl/'.$this->instance(), [
            'number' => preg_replace('/\D/', '', $phone),
        ])->throw();
        $url = $r->json('profilePictureUrl');

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    /** @return array<string, mixed> */
    private function webhookConfig(): array
    {
        return [
            'url' => $this->webhookUrl(),
            'byEvents' => false,
            'base64' => false,
            'events' => ['MESSAGES_UPSERT', 'MESSAGES_UPDATE', 'CONNECTION_UPDATE'],
        ];
    }
}
