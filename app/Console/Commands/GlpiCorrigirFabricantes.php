<?php

namespace App\Console\Commands;

use App\Repositories\Glpi\ApiGlpiInventoryRepository;
use App\Repositories\Glpi\Support\GlpiCache;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;

/**
 * Correção pontual de cadastro no GLPI (pedido de 15/12/2026):
 * grafias erradas da Intelbras → INTELBRAS (itens transferidos, grafia errada
 * apagada) e RACK-CX-ADAL sem fabricante. Pode rodar de novo sem efeito.
 */
class GlpiCorrigirFabricantes extends Command
{
    protected $signature = 'glpi:corrigir-fabricantes {--simular : Só mostra o que faria}';

    protected $description = 'Corrige INLTEBRASS/INLTELBRASS para INTELBRAS e tira o fabricante do RACK-CX-ADAL';

    private const ERRADOS = ['INLTEBRASS', 'INLTELBRASS'];

    private const CERTO = 'INTELBRAS';

    private const SEM_FABRICANTE = ['Rack' => ['RACK-CX-ADAL']];

    public function handle(): int
    {
        $sim = (bool) $this->option('simular');
        $api = $this->api();
        $fabs = collect($api->get('/Manufacturer', ['range' => '0-2000'])->throw()->json() ?: []);

        $certo = $fabs->first(fn ($m) => strcasecmp(trim($m['name'] ?? ''), self::CERTO) === 0);
        $errados = $fabs->filter(fn ($m) => in_array(strtoupper(trim($m['name'] ?? '')), self::ERRADOS, true))->values();

        if (! $certo && $errados->isNotEmpty()) {
            $certo = $errados->shift();
            $this->line("Renomeando fabricante #{$certo['id']} \"{$certo['name']}\" para ".self::CERTO);
            $sim || $api->put("/Manufacturer/{$certo['id']}", ['input' => ['id' => $certo['id'], 'name' => self::CERTO]])->throw();
        }

        foreach ($errados as $e) {
            foreach (array_keys(ApiGlpiInventoryRepository::TYPES) as $tipo) {
                foreach ($this->itens($api, $tipo) as $it) {
                    if ((int) ($it['manufacturers_id'] ?? 0) === (int) $e['id']) {
                        $this->line("  {$tipo} #{$it['id']} {$it['name']}: \"{$e['name']}\" → ".self::CERTO);
                        $sim || $api->put("/{$tipo}/{$it['id']}", ['input' => ['id' => $it['id'], 'manufacturers_id' => $certo['id']]])->throw();
                    }
                }
            }
            $this->line("Apagando fabricante #{$e['id']} \"{$e['name']}\"");
            $sim || $api->delete("/Manufacturer/{$e['id']}", ['force_purge' => true])->throw();
        }

        foreach (self::SEM_FABRICANTE as $tipo => $nomes) {
            foreach ($this->itens($api, $tipo) as $it) {
                if (in_array($it['name'] ?? '', $nomes, true) && (int) ($it['manufacturers_id'] ?? 0) !== 0) {
                    $this->line("{$tipo} #{$it['id']} {$it['name']}: fabricante removido");
                    $sim || $api->put("/{$tipo}/{$it['id']}", ['input' => ['id' => $it['id'], 'manufacturers_id' => 0]])->throw();
                }
            }
        }

        GlpiCache::flush('inventory');
        $this->info($sim ? 'Simulação concluída (nada foi alterado).' : 'Correção concluída.');

        return self::SUCCESS;
    }

    /** @return list<array<string, mixed>> */
    private function itens(PendingRequest $api, string $tipo): array
    {
        $r = $api->get("/{$tipo}", ['range' => '0-5000', 'expand_dropdowns' => 'false']);

        return $r->successful() && is_array($r->json()) ? $r->json() : [];
    }

    private function api(): PendingRequest
    {
        $url = (string) config('glpi.api.url');
        $app = (string) config('glpi.api.app_token');
        $token = GlpiCache::serviceToken($url, (string) config('glpi.api.user'), (string) config('glpi.api.password'), $app, entity: 0, recursive: true);

        return GlpiCache::client($url, $app, $token);
    }
}
