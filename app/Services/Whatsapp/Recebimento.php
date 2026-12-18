<?php

namespace App\Services\Whatsapp;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Trata os eventos que a Evolution API envia ao webhook do portal:
 * mensagens novas (do cliente ou enviadas pelo celular da FL), status de
 * entrega/leitura e estado da conexão. Grupos só os cadastrados (GruposConfig);
 * números da equipe no privado são ignorados.
 */
class Recebimento
{
    public const CACHE_ESTADO = 'whatsapp:estado';

    public const CACHE_MUDANCA = 'whatsapp:ultima_mudanca';

    /** @param array<string, mixed> $payload */
    public function processar(array $payload): void
    {
        $evento = strtolower(str_replace('_', '.', (string) ($payload['event'] ?? '')));
        $data = (array) ($payload['data'] ?? []);

        match ($evento) {
            'messages.upsert' => $this->mensagem($data),
            'messages.update' => $this->status($data),
            'connection.update' => Cache::put(self::CACHE_ESTADO, (string) ($data['state'] ?? 'close'), now()->addDay()),
            default => null,
        };
    }

    /** @param array<string, mixed> $data */
    private function mensagem(array $data): void
    {
        $key = (array) ($data['key'] ?? []);
        $jid = (string) ($key['remoteJid'] ?? '');

        // Status e transmissões ficam fora do CRM.
        if ($jid === '' || str_ends_with($jid, '@broadcast') || str_contains($jid, 'status@')) {
            return;
        }
        $deMim = (bool) ($key['fromMe'] ?? false);
        $cfgG = GruposConfig::atual();
        $grupo = null;
        $autorNome = null;
        $autorFone = null;
        $papel = $deMim ? 'equipe' : 'cliente';

        if (str_ends_with($jid, '@g.us')) {
            // Grupo: só os cadastrados; quem escreveu vem em participant (ou participantAlt se for @lid).
            $grupo = GruposConfig::grupo($jid, $cfgG);
            if ($grupo === null) {
                return;
            }
            $part = (string) ($key['participant'] ?? $data['participant'] ?? '');
            if (str_ends_with($part, '@lid')) {
                $part = (string) ($key['participantAlt'] ?? $key['participantPn'] ?? $data['participantPn'] ?? $part);
            }
            $autorFone = GruposConfig::digitos(strstr($part, '@', true) ?: $part);
            $autorNome = $deMim ? null : (GruposConfig::nome($autorFone, $cfgG) ?? $data['pushName'] ?? null);
            if (! $deMim) {
                $papel = GruposConfig::papelNoGrupo($grupo, $autorFone, $cfgG);
                if ($papel === null) {
                    return; // grupo interno: só os remetentes escolhidos (ex.: o chefe)
                }
            }
            $phone = $jid; // a conversa é o grupo
        } else {
            // Contas novas do WhatsApp usam "@lid": o número real vem em remoteJidAlt / senderPn.
            if (str_ends_with($jid, '@lid')) {
                $jid = (string) ($key['remoteJidAlt'] ?? $key['senderPn'] ?? $data['senderPn'] ?? '');
            }
            $phone = preg_replace('/\D/', '', strstr($jid, '@', true) ?: $jid);
            if (! $deMim && GruposConfig::daEquipe($phone, $cfgG)) {
                return; // número da equipe no privado não é demanda
            }
        }
        $waId = (string) ($key['id'] ?? '');
        if ($phone === '' || $waId === '') {
            return;
        }
        if (WhatsappMessage::where('wa_message_id', $waId)->exists()) {
            return; // já gravada (ex.: enviada pelo próprio portal)
        }

        [$texto, $midia] = $this->conteudo((array) ($data['message'] ?? []), (string) ($data['messageType'] ?? ''));
        if ($grupo && $deMim && Lembrete::ehEco($phone, $texto)) {
            return; // o próprio lembrete voltando pelo webhook: não é resposta da equipe
        }
        if ($texto === null && $midia === null) {
            return; // reações, mensagens apagadas, protocolo…
        }

        $quando = isset($data['messageTimestamp']) ? Carbon::createFromTimestamp((int) $data['messageTimestamp'], config('app.timezone')) : now();

        $conversa = WhatsappConversation::firstOrCreate(['phone' => $phone], [
            'contact_name' => $grupo ? ($grupo['nome'] ?: 'Grupo') : ($deMim ? null : ($data['pushName'] ?? null)),
            'status' => 'aguardando',
        ]);
        if ($grupo && $grupo['nome'] && $conversa->contact_name !== $grupo['nome']) {
            $conversa->contact_name = $grupo['nome'];
        } elseif (! $grupo && ! $deMim && ! $conversa->contact_name && ! empty($data['pushName'])) {
            $conversa->contact_name = (string) $data['pushName'];
        }

        $meta = $deMim ? ['origem' => 'celular'] : null;
        if ($grupo && ! $deMim) {
            $meta = array_filter(['origem' => $papel === 'equipe' ? 'grupo' : null, 'nome' => $autorNome, 'fone' => $autorFone]);
        }
        $deEquipe = $papel === 'equipe';
        WhatsappMessage::create([
            'whatsapp_conversation_id' => $conversa->id,
            'direction' => $deEquipe ? 'out' : 'in',
            'author' => $deEquipe ? 'equipe' : 'cliente',  // fromMe = respondido pelo celular da FL
            'body' => $texto,
            'media_type' => $midia,
            'delivery' => $deEquipe ? 'enviada' : 'local',
            'wa_message_id' => $waId,
            'meta' => $meta,
        ])->forceFill(['created_at' => $quando])->save();

        $conversa->last_message_at = $quando;
        if (! $deEquipe) {
            $conversa->unread = $conversa->unread + 1;
            // Cliente voltou a falar numa conversa encerrada: reabre para a equipe.
            if ($conversa->status === 'encerrada') {
                $conversa->status = 'aguardando';
                $conversa->assigned_user_id = null;
            }
        }
        $conversa->save();
        Cache::put(self::CACHE_MUDANCA, now()->getTimestamp(), now()->addDay());

        // Foto de perfil: busca depois de responder ao webhook (não atrasa o recebimento).
        $id = $conversa->id;
        if ($grupo) {
            return;
        }
        dispatch(function () use ($id) {
            if ($c = WhatsappConversation::find($id)) {
                app(Avatar::class)->atualizarSeVencida($c);
            }
        })->afterResponse();
    }

    /** Status de entrega/leitura das mensagens enviadas. @param array<string, mixed> $data */
    private function status(array $data): void
    {
        $id = (string) ($data['keyId'] ?? Arr::get($data, 'key.id', ''));
        $status = strtoupper((string) ($data['status'] ?? ''));
        $novo = match ($status) {
            'READ', 'PLAYED' => 'lida',
            'DELIVERY_ACK' => 'entregue',
            'SERVER_ACK' => 'enviada',
            'ERROR' => 'falhou',
            default => null,
        };
        if ($id === '' || $novo === null) {
            return;
        }
        $ordem = ['local' => 0, 'falhou' => 0, 'enviada' => 1, 'entregue' => 2, 'lida' => 3];
        $msg = WhatsappMessage::where('wa_message_id', $id)->first();
        // Nunca regride (ex.: "entregue" chegando depois de "lida").
        if ($msg && ($ordem[$novo] ?? 0) >= ($ordem[$msg->delivery] ?? 0)) {
            $msg->update(['delivery' => $novo]);
            Cache::put(self::CACHE_MUDANCA, now()->getTimestamp(), now()->addDay());
        }
    }

    /**
     * Texto e tipo de mídia de uma mensagem do WhatsApp.
     *
     * @param  array<string, mixed>  $m
     * @return array{0: ?string, 1: ?string}
     */
    private function conteudo(array $m, string $tipo): array
    {
        if (isset($m['conversation'])) {
            return [(string) $m['conversation'], null];
        }
        if (isset($m['extendedTextMessage']['text'])) {
            return [(string) $m['extendedTextMessage']['text'], null];
        }
        $midias = [
            'imageMessage' => 'image', 'videoMessage' => 'video', 'audioMessage' => 'audio',
            'documentMessage' => 'document', 'documentWithCaptionMessage' => 'document', 'stickerMessage' => 'sticker',
        ];
        foreach ($midias as $campo => $midia) {
            if (isset($m[$campo]) || $tipo === $campo) {
                $node = (array) ($m[$campo] ?? []);
                $legenda = $node['caption'] ?? Arr::get($node, 'message.documentMessage.caption') ?? $node['fileName'] ?? null;

                return [$legenda !== null ? (string) $legenda : null, $midia];
            }
        }
        if (isset($m['locationMessage'])) {
            return ['📍 Localização enviada', null];
        }
        if (isset($m['contactMessage'])) {
            return ['👤 Contato: '.($m['contactMessage']['displayName'] ?? ''), null];
        }

        return [null, null];
    }
}
