<?php

/*
|--------------------------------------------------------------------------
| Atendimento por WhatsApp (CRM)
|--------------------------------------------------------------------------
| Etapa atual: telas e estrutura, SEM conexão com o WhatsApp. As mensagens da
| equipe ficam gravadas no portal como "não enviadas" até a Evolution API ser
| ligada (WHATSAPP_CONNECTED=true + dados abaixo).
*/

return [
    // Liga o envio/recebimento real pela Evolution API (próxima etapa).
    'connected' => filter_var(env('WHATSAPP_CONNECTED', false), FILTER_VALIDATE_BOOLEAN),

    'evolution' => [
        'url' => rtrim((string) env('EVOLUTION_URL', ''), '/'),
        'instance' => env('EVOLUTION_INSTANCE', 'fourline'),
        // A chave (EVOLUTION_API_KEY) fica só no .env.
    ],

    // Número da FL exibido na tela de conexão.
    'numero' => env('WHATSAPP_NUMERO', ''),

    // Horário de atendimento humano (o assistente avisará fora do expediente).
    'horario' => env('WHATSAPP_HORARIO', 'segunda a sexta, das 8h às 18h'),

    // Situações de uma conversa.
    'status' => [
        'assistente' => ['label' => 'Assistente', 'icon' => 'bi-robot', 'color' => 'info'],
        'aguardando' => ['label' => 'Aguardando equipe', 'icon' => 'bi-hourglass-split', 'color' => 'warning'],
        'equipe' => ['label' => 'Em atendimento', 'icon' => 'bi-headset', 'color' => 'success'],
        'encerrada' => ['label' => 'Encerrada', 'icon' => 'bi-check2-circle', 'color' => 'secondary'],
    ],
];
