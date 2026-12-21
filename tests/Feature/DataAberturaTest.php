<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Repositories\Glpi\GlpiTicketRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Edição da data de abertura do chamado: só equipe, com limites coerentes. */
class DataAberturaTest extends TestCase
{
    use RefreshDatabase;

    private function como(UserRole $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role, 'glpi_id' => 21]));
    }

    private function aberto(int $id): string
    {
        return app(GlpiTicketRepositoryInterface::class)->find($id)->createdAt->format('Y-m-d H:i');
    }

    public function test_equipe_altera_e_ve_o_campo(): void
    {
        $nova = now()->subDays(10)->setTime(9, 30);
        $this->como(UserRole::Tecnico)->get('/tickets/3')->assertOk()->assertSee('name="opened_at"', false);
        $this->post('/tickets/3/abertura', ['opened_at' => $nova->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();

        $this->assertSame($nova->format('Y-m-d H:i'), $this->aberto(3));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket.opened_at']);
    }

    public function test_recusa_futuro_e_depois_da_solucao_ou_do_prazo(): void
    {
        $this->como(UserRole::Gestor);
        $casos = [[3, now()->addHour()], [4, now()->subDays(2)->subHours(12)], [2, now()->subDay()]];
        foreach ($casos as [$id, $data]) {
            $antes = $this->aberto($id);
            $this->post("/tickets/{$id}/abertura", ['opened_at' => $data->format('Y-m-d\TH:i')])->assertSessionHasErrors('opened_at');
            $this->assertSame($antes, $this->aberto($id));
        }
    }

    public function test_cliente_nao_altera(): void
    {
        $this->como(UserRole::Cliente)->post('/tickets/3/abertura', ['opened_at' => '2026-01-01T10:00'])->assertForbidden();
    }
}
