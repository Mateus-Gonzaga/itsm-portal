<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\GruposConfig;
use App\Services\Whatsapp\Lembrete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Lembrete das 12h e 18h no grupo interno: uma vez por horário, só com WhatsApp conectado. */
class LembreteTest extends TestCase
{
    use RefreshDatabase;

    private string $interno = '120363000000000002@g.us';

    private string $cliente = '120363000000000001@g.us';

    private string $estado = 'open';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.connected' => true, 'whatsapp.webhook_token' => 'tokenDeTeste1234567890',
            'whatsapp.evolution.url' => 'http://evolution:8080', 'whatsapp.evolution.api_key' => 'k']);
        AppSetting::put(GruposConfig::CHAVE, ['equipe' => [], 'grupos' => [
            ['jid' => $this->cliente, 'nome' => 'TI Demandas Drogaria', 'tipo' => 'cliente', 'remetentes' => []],
            ['jid' => $this->interno, 'nome' => 'Demandas Four Line', 'tipo' => 'interno', 'remetentes' => ['61955556666']],
        ]]);
        Http::fake([
            '*/instance/connectionState/*' => fn () => Http::response(['instance' => ['state' => $this->estado]]),
            '*/message/sendText/*' => Http::response(['key' => ['id' => 'L1']]),
            '*/group/fetchAllGroups/*' => Http::response([]),
        ]);
    }

    private function rodarEm(string $quando): void
    {
        $this->travelTo($quando);
        $this->artisan('whatsapp:lembrete')->assertSuccessful();
    }

    private function enviados(): int
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/message/sendText/'))->count();
    }

    public function test_envia_as_12_e_as_18_uma_vez_cada_no_grupo_interno(): void
    {
        $this->rodarEm('2026-12-18 11:59:00');
        $this->assertSame(0, $this->enviados());

        $this->rodarEm('2026-12-18 12:00:00');
        Cache::flush(); // deploy no meio não pode repetir
        $this->rodarEm('2026-12-18 12:01:00');
        $this->assertSame(1, $this->enviados());

        $this->rodarEm('2026-12-18 18:00:00');
        $this->rodarEm('2026-12-19 12:00:00'); // sábado também
        $this->assertSame(3, $this->enviados());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendText/') && $r['number'] === $this->interno
            && str_contains($r['text'], 'atualizem os chamados'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sendText/') && $r['number'] === $this->cliente);
    }

    public function test_desconectado_tenta_por_30_minutos_e_desiste(): void
    {
        $this->estado = 'close';
        $this->rodarEm('2026-12-18 12:00:00');
        $this->assertSame(0, $this->enviados());
        $this->estado = 'open';
        $this->rodarEm('2026-12-18 12:10:00');
        $this->assertSame(1, $this->enviados());

        $this->rodarEm('2026-12-19 12:31:00');
        $this->assertSame(1, $this->enviados());
    }

    public function test_eco_do_lembrete_nao_vira_mensagem_da_equipe(): void
    {
        $l = app(Lembrete::class);
        $l->enviar(Lembrete::grupo(), 'Atualizem os chamados', 'manual');
        foreach (['Atualizem os chamados' => 0, 'Outra fala pelo celular' => 1] as $texto => $esperado) {
            $this->postJson('/webhooks/whatsapp/tokenDeTeste1234567890', ['event' => 'messages.upsert', 'data' => [
                'key' => ['remoteJid' => $this->interno, 'fromMe' => true, 'id' => 'E'.$esperado],
                'message' => ['conversation' => $texto], 'messageTimestamp' => now()->getTimestamp(),
            ]])->assertOk();
            $this->assertSame($esperado, WhatsappMessage::count());
        }
    }

    public function test_tela_salva_envia_e_recusa_grupo_de_cliente(): void
    {
        $g = User::factory()->create(['role' => UserRole::Gestor]);
        $dados = ['ligado' => 1, 'jid' => $this->interno, 'horarios' => ['18:30', '', '09:00'], 'dias' => [1, 2], 'texto' => 'Atualizem!', 'resumo' => 0];

        $this->actingAs($g)->get('/configuracoes/whatsapp-grupos')->assertOk()->assertSee('Lembrete para atualizar')->assertSee('12:00');
        $this->put('/configuracoes/whatsapp-grupos/lembrete', ['jid' => $this->cliente] + $dados)->assertSessionHasErrors('jid');
        $this->put('/configuracoes/whatsapp-grupos/lembrete', $dados)->assertSessionHasNoErrors();
        $this->assertSame(['09:00', '18:30'], Lembrete::config()['horarios']);

        $this->post('/configuracoes/whatsapp-grupos/lembrete/enviar')->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendText/') && $r['text'] === 'Atualizem!');

        $t = User::factory()->create(['role' => UserRole::Tecnico]);
        $this->actingAs($t)->post('/configuracoes/whatsapp-grupos/lembrete/enviar')->assertForbidden();
    }
}
