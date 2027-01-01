<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Services\Whatsapp\EnvioProgramado;
use App\Services\Whatsapp\GruposConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Arte programada: na hora certa, uma vez por grupo, mesmo com queda ou falha no meio. */
class EnvioProgramadoTest extends TestCase
{
    use RefreshDatabase;

    private string $estado = 'open';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config(['whatsapp.connected' => true, 'whatsapp.webhook_token' => 'tokenDeTeste1234567890',
            'whatsapp.evolution.url' => 'http://evolution:8080', 'whatsapp.evolution.api_key' => 'k']);
        Storage::fake('local');
        Storage::disk('local')->put('envios/a.png', file_get_contents(public_path('logo-fourline.png')));
        AppSetting::put(EnvioProgramado::CHAVE, ['ligado' => true, 'quando' => '2027-01-01 00:09', 'texto' => 'Feliz 2027!', 'arte' => 'envios/a.png']);
        AppSetting::put(GruposConfig::CHAVE, ['equipe' => [], 'grupos' => collect(['1', '2', '3'])->map(fn ($n) => [
            'jid' => "{$n}@g.us", 'nome' => "Grupo {$n}", 'tipo' => 'cliente', 'remetentes' => []])->all()]);
        Http::fake([
            '*/instance/connectionState/*' => fn () => Http::response(['instance' => ['state' => $this->estado]]),
            '*/message/sendMedia/*' => fn ($r) => $r['number'] === '2@g.us' ? Http::response([], 400) : Http::response(['key' => ['id' => 'X'.$r['number']]]),
        ]);
    }

    private function rodarEm(string $quando): int
    {
        $this->travelTo($quando);
        $this->artisan('whatsapp:envio')->assertSuccessful();

        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMedia/'))->count();
    }

    public function test_envia_uma_vez_por_grupo_na_hora_marcada(): void
    {
        $this->assertSame('America/Sao_Paulo', config('app.timezone'));
        $this->assertSame(0, $this->rodarEm('2027-01-01 00:08:59'));
        $this->estado = 'close';
        $this->assertSame(0, $this->rodarEm('2027-01-01 00:09:00'));
        $this->estado = 'open';
        $this->assertSame(3, $this->rodarEm('2027-01-01 00:10:00')); // falha no 2 não impede o 3
        Cache::flush();
        $this->assertSame(3, $this->rodarEm('2027-01-01 00:11:00')); // não repete
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMedia/') && $r['mediatype'] === 'image'
            && $r['caption'] === 'Feliz 2027!' && base64_decode($r['media']) === file_get_contents(public_path('logo-fourline.png')));
    }

    public function test_nao_envia_depois_da_tolerancia(): void
    {
        $this->assertSame(0, $this->rodarEm('2027-01-01 01:09:00'));
    }

    public function test_a_propria_arte_nao_vira_conversa_no_portal(): void
    {
        $this->rodarEm('2027-01-01 00:09:00');
        $this->postJson('/webhooks/whatsapp/tokenDeTeste1234567890', ['event' => 'messages.upsert', 'data' => [
            'key' => ['remoteJid' => '1@g.us', 'fromMe' => true, 'id' => 'ECO'], 'messageType' => 'imageMessage',
            'message' => ['imageMessage' => ['caption' => 'Feliz 2027!']], 'messageTimestamp' => now()->getTimestamp()]])->assertOk();
        $this->assertSame(0, WhatsappConversation::count());
    }

    public function test_gestor_edita_mensagem_data_e_arte_pela_tela(): void
    {
        $url = '/configuracoes/whatsapp-grupos/envio';
        $this->travelTo('2026-12-31 22:00:00');
        $dados = ['envio_ligado' => '1', 'envio_quando' => '2027-01-01T00:09', 'envio_texto' => "Olá!\r\n*Feliz ano novo*"];
        $this->actingAs(User::factory()->create(['role' => UserRole::Tecnico, 'glpi_id' => 5]))->put($url, $dados)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => UserRole::Gestor, 'glpi_id' => 2]));
        $this->put($url, $dados + ['envio_arte' => UploadedFile::fake()->createWithContent('b.png', file_get_contents(public_path('Connect-01.png')))])->assertSessionHasNoErrors();
        $cfg = EnvioProgramado::config();
        $this->assertSame("Olá!\n*Feliz ano novo*", $cfg['texto']);
        Storage::disk('local')->assertMissing('envios/a.png');
        Storage::disk('local')->assertExists($cfg['arte']);
        $this->get('/configuracoes/whatsapp-grupos')->assertOk()->assertSee('Arte programada para os grupos')->assertSee('*Feliz ano novo*');
        $this->get($url.'/arte')->assertOk();

        $this->put($url, $dados)->assertSessionHasNoErrors(); // só o texto: mantém a arte
        $this->assertSame($cfg['arte'], EnvioProgramado::config()['arte']);
        $this->put($url, ['envio_quando' => '2026-12-31T21:00'] + $dados)->assertSessionHasErrors('envio_quando');
        $this->put($url, $dados + ['envio_arte' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertSessionHasErrors('envio_arte');

        $this->assertSame(3, $this->rodarEm('2027-01-01 00:09:00'));
        $this->put($url, ['envio_texto' => 'Outro'] + $dados)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->rodarEm('2027-01-01 00:12:00')); // editar depois não reenvia
    }

    public function test_desligado_ou_sem_arte_nao_envia_e_teste_vai_so_ao_interno(): void
    {
        $base = EnvioProgramado::config();
        AppSetting::put(EnvioProgramado::CHAVE, ['ligado' => false] + $base);
        $this->assertSame(0, $this->rodarEm('2027-01-01 00:09:00'));
        AppSetting::put(EnvioProgramado::CHAVE, ['arte' => ''] + $base);
        $this->assertSame(0, $this->rodarEm('2027-01-01 00:10:00'));

        AppSetting::put(EnvioProgramado::CHAVE, $base);
        $g = GruposConfig::atual();
        $g['grupos'][] = ['jid' => '9@g.us', 'nome' => 'Demandas', 'tipo' => 'interno', 'remetentes' => []];
        AppSetting::put(GruposConfig::CHAVE, $g);
        $this->actingAs(User::factory()->create(['role' => UserRole::Gestor, 'glpi_id' => 2]))
            ->post('/configuracoes/whatsapp-grupos/envio/testar')->assertSessionHasNoErrors();
        $para = Http::recorded(fn ($r) => str_contains($r->url(), '/sendMedia/'))->map(fn ($p) => $p[0]['number'])->all();
        $this->assertSame(['9@g.us'], array_values($para));
    }

    public function test_troca_so_a_mensagem_pelo_terminal(): void
    {
        $antes = EnvioProgramado::config();
        $this->travelTo('2027-01-01 00:09:00');
        $this->artisan('whatsapp:envio', ['--simular' => true, '--texto-padrao' => true])->assertSuccessful();
        $this->assertEquals(['texto' => EnvioProgramado::TEXTO] + $antes, EnvioProgramado::config());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sendMedia/'));
    }
}
