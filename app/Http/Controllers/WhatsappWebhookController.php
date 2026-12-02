<?php

namespace App\Http\Controllers;

use App\Services\Whatsapp\Recebimento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook chamado pela Evolution API (rede interna do Docker).
 * Protegido pelo token no caminho; sem token configurado ou token errado = 404.
 */
class WhatsappWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, Recebimento $recebimento): JsonResponse
    {
        $esperado = (string) config('whatsapp.webhook_token');
        abort_if($esperado === '' || ! hash_equals($esperado, $token), 404);

        try {
            $recebimento->processar($request->all());
        } catch (\Throwable $e) {
            // Responde 200 mesmo assim: a Evolution repetiria o evento várias vezes.
            Log::warning('WhatsApp webhook: '.$e->getMessage());
        }

        return response()->json(['ok' => true]);
    }
}
