<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Conversa de WhatsApp com um contato (um registro por número). */
class WhatsappConversation extends Model
{
    protected $fillable = [
        'phone', 'contact_name', 'avatar_path', 'avatar_checked_at', 'glpi_user_id', 'glpi_user_name', 'glpi_entity',
        'status', 'assigned_user_id', 'handoff_reason', 'last_ticket_id', 'unread', 'last_message_at', 'triagem', 'triagem_em', 'auto_ticket_at',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'avatar_checked_at' => 'datetime',
        'triagem' => 'array',
        'triagem_em' => 'datetime',
        'auto_ticket_at' => 'datetime',
        'unread' => 'integer',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsappMessage::class)->orderBy('id');
    }

    public function lastMessage(): HasOne
    {
        return $this->hasOne(WhatsappMessage::class)->latestOfMany();
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** URL da foto de perfil guardada no portal (null = mostrar ícone). */
    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? route('whatsapp.foto', ['conversa' => $this->id, 'v' => $this->avatar_checked_at?->getTimestamp()]) : null;
    }

    /** Nome para exibir: cliente do GLPI, senão o nome do WhatsApp, senão o número. */
    public function displayName(): string
    {
        return $this->glpi_user_name ?: ($this->contact_name ?: $this->formattedPhone());
    }

    /** 5561999990000 → +55 (61) 99999-0000 */
    /** Linha "Recebido pelo WhatsApp de ..." usada na descrição dos chamados. */
    public function origemTexto(): string
    {
        if ($this->isGroup()) {
            $m = $this->messages()->where('author', 'cliente')->reorder()->latest('id')->first();
            $quem = trim((string) ($m?->meta['nome'] ?? ''));
            $fone = (string) ($m?->meta['fone'] ?? '');
            $fone = $fone !== '' ? (new self(['phone' => $fone]))->formattedPhone() : '';
            $por = $quem !== '' ? $quem.($fone !== '' ? " ({$fone})" : '') : $fone;

            return 'Recebido no grupo "'.($this->contact_name ?: 'WhatsApp').'" do WhatsApp'.($por !== '' ? ", enviado por {$por}" : '');
        }
        $nome = trim((string) ($this->contact_name ?: $this->glpi_user_name));

        return 'Recebido pelo WhatsApp de '.($nome !== '' ? "{$nome} ({$this->formattedPhone()})" : $this->formattedPhone());
    }

    public function isGroup(): bool
    {
        return str_ends_with((string) $this->phone, '@g.us');
    }

    public function formattedPhone(): string
    {
        if ($this->isGroup()) {
            return 'Grupo do WhatsApp';
        }
        $d = preg_replace('/\D/', '', (string) $this->phone);
        if (strlen($d) === 13 && str_starts_with($d, '55')) {
            return '+55 ('.substr($d, 2, 2).') '.substr($d, 4, 5).'-'.substr($d, 9);
        }
        if (strlen($d) === 12 && str_starts_with($d, '55')) {
            return '+55 ('.substr($d, 2, 2).') '.substr($d, 4, 4).'-'.substr($d, 8);
        }

        return $d !== '' ? '+'.$d : '—';
    }

    /** Só o último nível da entidade ("Drogacei > FL 08" → "FL 08"). */
    public function shortEntity(): ?string
    {
        if (! $this->glpi_entity) {
            return null;
        }
        $parts = preg_split('/\s*[>›]\s*/u', html_entity_decode($this->glpi_entity, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [];

        return trim((string) end($parts)) ?: null;
    }

    /** @return array{label: string, icon: string, color: string} */
    public function statusInfo(): array
    {
        return config('whatsapp.status.'.$this->status) ?? ['label' => $this->status, 'icon' => 'bi-chat', 'color' => 'secondary'];
    }
}
