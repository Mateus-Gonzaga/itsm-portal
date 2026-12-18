<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\GruposConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Equipe ignorada no privado; grupos só os cadastrados (cliente = quem não é da equipe; interno = só autorizados). */
class WhatsappGruposTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'tokenDeTeste1234567890';

    private string $gCliente = '120363000000000001@g.us';

    private string $gInterno = '120363000000000002@g.us';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.webhook_token' => $this->token, 'whatsapp.evolution.url' => 'http://evolution:8080', 'whatsapp.evolution.api_key' => 'k']);
        AppSetting::put(GruposConfig::CHAVE, [
            'equipe' => ['61911112222', '5561933334444'],
            'nomes' => ['61955556666' => 'Halley Santos'],
            'grupos' => [
                ['jid' => $this->gCliente, 'nome' => 'TI Drogaria X', 'tipo' => 'cliente', 'remetentes' => []],
                ['jid' => $this->gInterno, 'nome' => 'Demandas internas', 'tipo' => 'interno', 'remetentes' => ['61955556666']],
            ],
        ]);
    }

    private function enviar(string $id, string $jid, string $texto, ?string $participante = null, string $nome = 'Fulano'): void
    {
        $key = ['remoteJid' => $jid, 'fromMe' => false, 'id' => $id];
        if ($participante) {
            $key['participant'] = $participante.'@s.whatsapp.net';
        }
        $this->postJson('/webhooks/whatsapp/'.$this->token, ['event' => 'messages.upsert', 'data' => [
            'key' => $key, 'pushName' => $nome, 'message' => ['conversation' => $texto], 'messageTimestamp' => now()->getTimestamp(),
        ]])->assertOk();
    }

    public function test_numero_da_equipe_no_privado_e_ignorado_mesmo_sem_9_digito(): void
    {
        $this->enviar('P1', '556111112222@s.whatsapp.net', 'oi');   // equipe, sem o 9
        $this->enviar('P2', '5561977778888@s.whatsapp.net', 'Caixa parou');

        $this->assertSame(1, WhatsappConversation::count());
        $this->assertSame('5561977778888', WhatsappConversation::first()->phone);
    }

    public function test_grupo_de_cliente_capta_cliente_e_marca_equipe(): void
    {
        $this->enviar('G1', $this->gCliente, 'Impressora da loja 3 parou', '5561977778888', 'Ana');
        $this->enviar('G2', $this->gCliente, 'Já vou ver', '5561933334444', 'Técnico');

        $c = WhatsappConversation::firstOrFail();
        $this->assertSame($this->gCliente, $c->phone);
        $this->assertSame('TI Drogaria X', $c->contact_name);
        $this->assertTrue($c->isGroup());
        $this->assertSame(1, $c->unread);
        $m = WhatsappMessage::orderBy('id')->get();
        $this->assertSame(['cliente', 'equipe'], $m->pluck('author')->all());
        $this->assertSame('Ana', $m[0]->meta['nome']);
        $this->assertStringContainsString('grupo "TI Drogaria X"', $c->origemTexto());
        $this->assertStringContainsString('Ana', $c->origemTexto());
    }

    public function test_grupo_interno_so_capta_o_autorizado(): void
    {
        $this->enviar('I1', $this->gInterno, 'bom dia pessoal', '5561977778888');
        $this->assertSame(0, WhatsappConversation::count());

        $this->enviar('I2', $this->gInterno, 'Mateus, instala o leitor na loja 5', '5561955556666', 'Chefe');
        $this->assertSame(1, WhatsappMessage::where('author', 'cliente')->count());
        $this->assertSame('Halley Santos', WhatsappMessage::first()->meta['nome']);
    }

    public function test_reconhece_autorizado_pelo_whatsapp_web_e_por_lid(): void
    {
        Http::fake(['*/group/participants/*' => Http::response(['participants' => [
            ['id' => '999888777@lid', 'phoneNumber' => '556155556666@s.whatsapp.net'],
            ['id' => '111222333@lid', 'phoneNumber' => '5561977778888@s.whatsapp.net'],
        ]])]);
        $fala = fn (string $id, array $key) => $this->postJson('/webhooks/whatsapp/'.$this->token, ['event' => 'messages.upsert', 'data' => [
            'key' => ['remoteJid' => $this->gInterno, 'fromMe' => false, 'id' => $id] + $key,
            'pushName' => 'X', 'message' => ['conversation' => 'demanda '.$id], 'messageTimestamp' => now()->getTimestamp(),
        ]])->assertOk();

        $fala('W1', ['participant' => '5561955556666:12@s.whatsapp.net']);                                        // WhatsApp Web
        $fala('W2', ['participant' => '999888777:5@lid', 'participantAlt' => '556155556666:5@s.whatsapp.net']);   // LID com número
        $fala('W3', ['participant' => '999888777@lid']);                                                          // LID sem número
        $fala('W4', ['participant' => '111222333@lid']);                                                          // outra pessoa
        $this->assertSame(['W1', 'W2', 'W3'], WhatsappMessage::orderBy('id')->pluck('wa_message_id')->all());
        $this->assertSame('Halley Santos', WhatsappMessage::latest('id')->first()->meta['nome']);
        $this->assertSame('5561977778888', cache(\App\Services\Whatsapp\Recebimento::CACHE_IGNORADAS)[0]['fone']);
    }

    public function test_grupo_nao_cadastrado_e_ignorado(): void
    {
        $this->enviar('X1', '120363999999999999@g.us', 'qualquer coisa', '5561977778888');
        $this->assertSame(0, WhatsappConversation::count());
    }

    public function test_tela_salva_e_exige_autorizado_no_interno(): void
    {
        Http::fake(['*/group/fetchAllGroups/*' => Http::response([['id' => $this->gCliente, 'subject' => 'TI Drogaria X']])]);
        $g = User::factory()->create(['role' => UserRole::Gestor]);
        $this->actingAs($g)->get('/configuracoes/whatsapp-grupos')->assertOk()->assertSee('TI Drogaria X');

        $this->actingAs($g)->put('/configuracoes/whatsapp-grupos', [
            'equipe' => "61 91111-2222\n61911112222",
            'grupos' => [['jid' => $this->gInterno, 'nome' => 'Internas', 'tipo' => 'interno', 'remetentes' => '']],
        ])->assertSessionHasErrors('grupos');

        $this->actingAs($g)->put('/configuracoes/whatsapp-grupos', [
            'equipe' => "61 91111-2222\n61911112222",
            'grupos' => [['jid' => $this->gInterno, 'nome' => 'Internas', 'tipo' => 'interno', 'remetentes' => '61 95555-6666 Halley Santos']],
        ])->assertRedirect();
        $this->assertSame('Halley Santos', GruposConfig::nome('5561955556666'));
        $cfg = GruposConfig::atual();
        $this->assertSame(['61911112222'], $cfg['equipe']);
        $this->assertSame(['61955556666'], $cfg['grupos'][0]['remetentes']);

        $cliente = User::factory()->create(['role' => UserRole::Cliente]);
        $this->actingAs($cliente)->get('/configuracoes/whatsapp-grupos')->assertForbidden();
    }
}
