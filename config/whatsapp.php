<?php

/*
|--------------------------------------------------------------------------
| Atendimento por WhatsApp (CRM + Evolution API)
|--------------------------------------------------------------------------
| WHATSAPP_CONNECTED=false: o CRM funciona sem enviar nada (respostas ficam
| gravadas como "não enviadas"). true: envia e recebe pela Evolution API.
*/

return [
    'connected' => filter_var(env('WHATSAPP_CONNECTED', false), FILTER_VALIDATE_BOOLEAN),

    'evolution' => [
        'url' => rtrim((string) env('EVOLUTION_URL', ''), '/'), // vista de dentro do contêiner do portal
        'api_key' => env('EVOLUTION_API_KEY', ''),               // só no .env
        'instance' => env('EVOLUTION_INSTANCE', 'fourline'),
        'timeout' => (int) env('EVOLUTION_TIMEOUT', 15),
    ],

    // Segredo no caminho do webhook: /webhooks/whatsapp/{token}. Vazio = webhook desligado (404).
    'webhook_token' => env('WHATSAPP_WEBHOOK_TOKEN', ''),
    // Endereço que a Evolution usa para chamar o portal (rede interna do Docker).
    'webhook_base' => rtrim((string) env('WHATSAPP_WEBHOOK_BASE', 'http://laravel.test'), '/'),

    // Número da FL (só exibição), com DDI: 5561999990000.
    'numero' => env('WHATSAPP_NUMERO', ''),

    // Horário de atendimento humano.
    'horario' => env('WHATSAPP_HORARIO', 'segunda a sexta, das 8h às 18h'),

    // Situações de uma conversa.
    'status' => [
        'assistente' => ['label' => 'Assistente', 'icon' => 'bi-robot', 'color' => 'info'],
        'aguardando' => ['label' => 'Aguardando equipe', 'icon' => 'bi-hourglass-split', 'color' => 'warning'],
        'equipe' => ['label' => 'Em atendimento', 'icon' => 'bi-headset', 'color' => 'success'],
        'encerrada' => ['label' => 'Encerrada', 'icon' => 'bi-check2-circle', 'color' => 'secondary'],
    ],
];
