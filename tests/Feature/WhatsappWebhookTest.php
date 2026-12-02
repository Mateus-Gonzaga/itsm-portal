<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Recebimento pelo webhook da Evolution API e envio das respostas (Evolution simulada). */
class WhatsappWebhookTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'tokenDeTeste1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'whatsapp.webhook_token' => $this->token,
            'whatsapp.evolution.url' => 'http://evolution:8080',
            'whatsapp.evolution.api_key' => 'chave-teste',
            'whatsapp.evolution.instance' => 'fourline',
        ]);
    }

    private function upsert(string $id, string $texto, bool $fromMe = false, string $jid = '5561988887777@s.whatsapp.net'): array
    {
        return [
            'event' => 'messages.upsert',
            'instance' => 'fourline',
            'data' => [
                'key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => $id],
                'pushName' => 'Ana Loja',
                'message' => ['conversation' => $texto],
                'messageType' => 'conversation',
                'messageTimestamp' => now()->getTimestamp(),
            ],
        ];
    }

    public function test_token_errado_responde_404(): void
    {
        $this->postJson('/webhooks/whatsapp/tokenErradoErrado1234', $this->upsert('A1', 'oi'))->assertNotFound();
        $this->assertSame(0, WhatsappConversation::count());
    }

    public function test_mensagem_do_cliente_cria_conversa_sem_duplicar(): void
    {
        $url = '/webhooks/whatsapp/'.$this->token;
        $this->postJson($url, $this->upsert('A1', 'O caixa parou'))->assertOk();
        $this->postJson($url, $this->upsert('A1', 'O caixa parou'))->assertOk(); // reenvio da Evolution

        $c = WhatsappConversation::firstOrFail();
        $this->assertSame('5561988887777', $c->phone);
        $this->assertSame('Ana Loja', $c->contact_name);
        $this->assertSame('aguardando', $c->status);
        $this->assertSame(1, $c->unread);
        $this->assertSame(1, WhatsappMessage::count());
        $this->assertSame('cliente', WhatsappMessage::first()->author);
    }

    public function test_grupos_sao_ignorados_e_resposta_pelo_celular_entra_como_equipe(): void
    {
        $url = '/webhooks/whatsapp/'.$this->token;
        $this->postJson($url, $this->upsert('G1', 'msg de grupo', false, '120363000000@g.us'))->assertOk();
        $this->assertSame(0, WhatsappConversation::count());

        $this->postJson($url, $this->upsert('B1', 'Oi Ana, já vou ver', true))->assertOk();
        $m = WhatsappMessage::firstOrFail();
        $this->assertSame('out', $m->direction);
        $this->assertSame('equipe', $m->author);
    }

    public function test_conversa_encerrada_reabre_quando_cliente_volta(): void
    {
        WhatsappConversation::create(['phone' => '5561988887777', 'status' => 'encerrada']);
        $this->postJson('/webhooks/whatsapp/'.$this->token, $this->upsert('C1', 'Voltou a dar problema'))->assertOk();
        $this->assertSame('aguardando', WhatsappConversation::first()->status);
    }

    public function test_envio_pela_evolution_e_status_de_leitura(): void
    {
        config(['whatsapp.connected' => true]);
        Http::fake(['evolution:8080/message/sendText/*' => Http::response(['key' => ['id' => 'WA123']], 201)]);
        $c = WhatsappConversation::create(['phone' => '5561988887777', 'status' => 'aguardando']);
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);

        $this->actingAs($gestor)->post('/whatsapp/'.$c->id.'/enviar', ['body' => 'Olá!'])->assertRedirect();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/message/sendText/fourline') && $r['number'] === '5561988887777' && $r['text'] === 'Olá!');
        $msg = WhatsappMessage::where('author', 'equipe')->firstOrFail();
        $this->assertSame('enviada', $msg->delivery);
        $this->assertSame('WA123', $msg->wa_message_id);

        // Evolution avisa que foi lida
        $this->postJson('/webhooks/whatsapp/'.$this->token, ['event' => 'messages.update', 'data' => ['keyId' => 'WA123', 'status' => 'READ']])->assertOk();
        $this->assertSame('lida', $msg->fresh()->delivery);
    }

    public function test_falha_no_envio_fica_marcada(): void
    {
        config(['whatsapp.connected' => true]);
        Http::fake(['evolution:8080/*' => Http::response(['error' => 'down'], 500)]);
        $c = WhatsappConversation::create(['phone' => '5561988887777', 'status' => 'equipe']);
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);

        $this->actingAs($gestor)->post('/whatsapp/'.$c->id.'/enviar', ['body' => 'Teste'])->assertRedirect()->assertSessionHas('error');
        $this->assertSame('falhou', WhatsappMessage::firstOrFail()->delivery);
    }
}
