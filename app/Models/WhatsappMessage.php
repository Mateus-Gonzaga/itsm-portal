<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mensagem de uma conversa (entrada, saída ou nota interna da equipe). */
class WhatsappMessage extends Model
{
    protected $fillable = [
        'whatsapp_conversation_id', 'direction', 'author', 'user_id', 'body',
        'media_type', 'delivery', 'wa_message_id', 'meta',
    ];

    protected $casts = [
        'meta' => 'array',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversation::class, 'whatsapp_conversation_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isInternal(): bool
    {
        return $this->direction === 'int';
    }
}
