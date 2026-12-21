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

    public function test_recusa_futuro_e_depois_da_solucao(): void
    {
        $this->como(UserRole::Gestor);
        $casos = [[3, now()->addHour()], [4, now()->subDays(2)->subHours(12)]];
        foreach ($casos as [$id, $data]) {
            $antes = $this->aberto($id);
            $this->post("/tickets/{$id}/abertura", ['opened_at' => $data->format('Y-m-d\TH:i')])->assertSessionHasErrors('opened_at');
            $this->assertSame($antes, $this->aberto($id));
        }
    }

    public function test_fechado_em_corrige_a_data_e_resolve_chamado_aberto(): void
    {
        $repo = app(GlpiTicketRepositoryInterface::class);
        $this->como(UserRole::Tecnico)->get('/tickets/4')->assertOk()->assertSee('Fechado em')->assertDontSee('name="due_date"', false);

        $quando = now()->subDays(4)->setTime(15, 20);
        $this->post('/tickets/4/fechamento', ['closed_at' => $quando->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->assertSame($quando->format('Y-m-d H:i'), $repo->find(4)->solvedAt->format('Y-m-d H:i'));

        $quando = now()->subDay();
        $this->post('/tickets/3/fechamento', ['closed_at' => $quando->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->assertSame('solved', $repo->find(3)->status->value);
        $this->assertSame($quando->format('Y-m-d H:i'), $repo->find(3)->solvedAt->format('Y-m-d H:i'));

        foreach ([now()->addHour(), now()->subDays(20)] as $ruim) {
            $this->post('/tickets/2/fechamento', ['closed_at' => $ruim->format('Y-m-d\TH:i')])->assertSessionHasErrors('closed_at');
        }
        $this->assertSame('in_progress', $repo->find(2)->status->value);
        $this->como(UserRole::Cliente)->post('/tickets/3/fechamento', ['closed_at' => '2026-01-01T10:00'])->assertForbidden();
    }

    public function test_chamado_fechado_fica_travado(): void
    {
        $repo = app(GlpiTicketRepositoryInterface::class);
        $repo->update(4, ['status' => 'closed']);
        $antes = $repo->find(4)->solvedAt->format('Y-m-d H:i');
        $this->como(UserRole::Gestor)->get('/tickets/4')->assertOk()->assertSee('Chamado Fechado não aceita');
        $this->post('/tickets/4/fechamento', ['closed_at' => now()->subHour()->format('Y-m-d\TH:i')])->assertSessionHasErrors('closed_at');
        $this->post('/tickets/4/abertura', ['opened_at' => now()->subDays(9)->format('Y-m-d\TH:i')])->assertSessionHasErrors('opened_at');
        $this->assertSame($antes, $repo->find(4)->solvedAt->format('Y-m-d H:i'));
    }

    public function test_cliente_nao_altera(): void
    {
        $this->como(UserRole::Cliente)->post('/tickets/3/abertura', ['opened_at' => '2026-01-01T10:00'])->assertForbidden();
    }
}
