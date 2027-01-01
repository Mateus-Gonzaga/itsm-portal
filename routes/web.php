<?php

use App\Http\Controllers\AgendaController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\ClientProfileController;
use App\Http\Controllers\ClientsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardsController;
use App\Http\Controllers\DirectoryController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\KanbanController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\TechniciansController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));

// Saúde do portal para o Zabbix (protegida por token; ver HealthController).
Route::get('/saude', \App\Http\Controllers\HealthController::class)->middleware('throttle:30,1')->name('health');

// Webhook da Evolution API (WhatsApp). Sem login: protegido pelo token no caminho (404 se errado).
Route::post('/webhooks/whatsapp/{token}', \App\Http\Controllers\WhatsappWebhookController::class)
    ->where('token', '[A-Za-z0-9]{16,128}')->middleware('throttle:600,1')->name('whatsapp.webhook');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // Notificações do sino (derivadas do GLPI) — poll via AJAX.
    Route::get('/notificacoes', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notificacoes/ler', [NotificationController::class, 'markRead'])->name('notifications.read');

    // CRM do WhatsApp (equipe). Com WHATSAPP_CONNECTED=false as respostas ficam gravadas no portal.
    Route::middleware('role:tecnico,gestor')->prefix('whatsapp')->name('whatsapp.')->group(function () {
        Route::get('/', [\App\Http\Controllers\WhatsappController::class, 'index'])->name('index');
        Route::get('/atualizacoes', [\App\Http\Controllers\WhatsappController::class, 'atualizacoes'])->middleware('throttle:240,1')->name('atualizacoes');
        Route::get('/conexao', [\App\Http\Controllers\WhatsappController::class, 'conexao'])->name('conexao');
        Route::get('/conexao/estado', [\App\Http\Controllers\WhatsappController::class, 'conexaoEstado'])->middleware('throttle:120,1')->name('conexao.estado');
        Route::post('/conexao/qr', [\App\Http\Controllers\WhatsappController::class, 'conexaoQr'])->middleware(['role:gestor', 'throttle:20,1'])->name('conexao.qr');
        Route::post('/conexao/sair', [\App\Http\Controllers\WhatsappController::class, 'conexaoSair'])->middleware(['role:gestor', 'throttle:10,1'])->name('conexao.sair');
        Route::get('/{conversa}/foto', [\App\Http\Controllers\WhatsappController::class, 'foto'])->whereNumber('conversa')->name('foto');
        Route::post('/mensagens/{mensagem}/reenviar', [\App\Http\Controllers\WhatsappController::class, 'reenviar'])->middleware('throttle:30,1')->name('reenviar');
        Route::get('/contatos', [\App\Http\Controllers\WhatsappController::class, 'contatos'])->name('contatos');
        Route::put('/contatos/{conversa}', [\App\Http\Controllers\WhatsappController::class, 'atualizarContato'])->middleware('throttle:60,1')->name('contatos.update');
        Route::middleware('throttle:120,1')->group(function () {
            Route::post('/{conversa}/assumir', [\App\Http\Controllers\WhatsappController::class, 'assumir'])->name('assumir');
            Route::post('/{conversa}/devolver', [\App\Http\Controllers\WhatsappController::class, 'devolver'])->name('devolver');
            Route::post('/{conversa}/encerrar', [\App\Http\Controllers\WhatsappController::class, 'encerrar'])->name('encerrar');
            Route::post('/{conversa}/reabrir', [\App\Http\Controllers\WhatsappController::class, 'reabrir'])->name('reabrir');
            Route::post('/{conversa}/enviar', [\App\Http\Controllers\WhatsappController::class, 'enviar'])->name('enviar');
            Route::post('/{conversa}/nota', [\App\Http\Controllers\WhatsappController::class, 'nota'])->name('nota');
            Route::post('/{conversa}/vincular', [\App\Http\Controllers\WhatsappController::class, 'vincular'])->name('vincular');
            Route::post('/{conversa}/analisar', [\App\Http\Controllers\WhatsappController::class, 'analisar'])->name('analisar');
            Route::post('/{conversa}/sugestao/descartar', [\App\Http\Controllers\WhatsappController::class, 'descartarSugestao'])->name('sugestao.descartar');
            Route::get('/{conversa}/abrir-chamado', [\App\Http\Controllers\WhatsappController::class, 'abrirChamado'])->name('chamado');
        });
    });

    // Busca global (Ctrl+K) da equipe: chamados, clientes, equipamentos e telas.
    Route::get('/busca', \App\Http\Controllers\SearchController::class)->middleware(['role:tecnico,gestor', 'throttle:120,1'])->name('search');

    // Módulos futuros (placeholders — estrutura preparada / "em construção")
    Route::middleware('role:gestor')->group(function () {
        Route::get('/dashboard-analitico', [DashboardsController::class, 'index'])->name('modules.analytics');
        Route::get('/dashboard-analitico/host/{hostid}/historico', [DashboardsController::class, 'history'])->name('modules.analytics.history');
    });
    Route::get('/relatorios', ReportsController::class)->middleware('role:gestor')->name('modules.reports');
    Route::get('/relatorios/exportar', [ReportsController::class, 'export'])->middleware(['role:gestor', 'throttle:30,1'])->name('reports.export');
    Route::get('/relatorios/cliente', [ReportsController::class, 'client'])->middleware('role:gestor')->name('reports.client');
    Route::get('/clientes', ClientsController::class)->middleware('role:gestor')->name('modules.clients');

    // Perfil do Cliente (ficha vinculada à entidade do GLPI por glpi_entity_id) — equipe.
    Route::middleware('role:tecnico,gestor')->group(function () {
        Route::get('/clientes/{entity}/perfil', [ClientProfileController::class, 'show'])
            ->whereNumber('entity')->name('clients.profile.show');

        Route::middleware('throttle:60,1')->group(function () {
            Route::put('/clientes/{entity}/perfil', [ClientProfileController::class, 'update'])->whereNumber('entity')->name('clients.profile.update');
            Route::post('/clientes/{entity}/perfil/contatos', [ClientProfileController::class, 'storeContact'])->whereNumber('entity')->name('clients.profile.contacts.store');
            Route::put('/clientes/{entity}/perfil/contatos/{contact}', [ClientProfileController::class, 'updateContact'])->whereNumber('entity')->name('clients.profile.contacts.update');
            Route::delete('/clientes/{entity}/perfil/contatos/{contact}', [ClientProfileController::class, 'destroyContact'])->whereNumber('entity')->name('clients.profile.contacts.destroy');
            Route::post('/clientes/{entity}/perfil/internet', [ClientProfileController::class, 'storeInternet'])->whereNumber('entity')->name('clients.profile.internet.store');
            Route::put('/clientes/{entity}/perfil/internet/{link}', [ClientProfileController::class, 'updateInternet'])->whereNumber('entity')->name('clients.profile.internet.update');
            Route::delete('/clientes/{entity}/perfil/internet/{link}', [ClientProfileController::class, 'destroyInternet'])->whereNumber('entity')->name('clients.profile.internet.destroy');
            Route::post('/clientes/{entity}/perfil/contratos', [ClientProfileController::class, 'storeContract'])->whereNumber('entity')->name('clients.profile.contracts.store');
            Route::put('/clientes/{entity}/perfil/contratos/{contract}', [ClientProfileController::class, 'updateContract'])->whereNumber('entity')->name('clients.profile.contracts.update');
            Route::delete('/clientes/{entity}/perfil/contratos/{contract}', [ClientProfileController::class, 'destroyContract'])->whereNumber('entity')->name('clients.profile.contracts.destroy');
        });
    });
    Route::get('/mapa-clientes', fn () => view('modules.map'))->middleware('role:gestor')->name('modules.map');

    // Escrita do diretório (entidades/usuários) — gestor (+ rate limit anti-abuso)
    Route::middleware(['role:gestor', 'throttle:30,1'])->group(function () {
        Route::post('/diretorio/entidades', [DirectoryController::class, 'storeEntity'])->name('directory.entities.store');
        Route::put('/diretorio/entidades/{id}', [DirectoryController::class, 'updateEntity'])->name('directory.entities.update');
        Route::post('/diretorio/usuarios', [DirectoryController::class, 'storeUser'])->name('directory.users.store');
        Route::put('/diretorio/usuarios/{id}', [DirectoryController::class, 'updateUser'])->name('directory.users.update');
        Route::put('/diretorio/usuarios/{id}/ativo', [DirectoryController::class, 'toggleUser'])->name('directory.users.toggle');
        Route::put('/diretorio/usuarios/{id}/isolar', [DirectoryController::class, 'isolateUser'])->name('directory.users.isolate');
    });
    Route::get('/tecnicos', TechniciansController::class)->middleware('role:gestor')->name('modules.technicians');
    Route::get('/auditoria', [AuditController::class, 'index'])->middleware('role:gestor')->name('modules.audit');
    Route::get('/configuracoes', fn () => view('modules.settings'))->name('modules.settings');
    Route::middleware('role:gestor')->prefix('configuracoes/whatsapp-grupos')->name('settings.whatsapp-grupos')->group(function () {
        Route::get('/', [\App\Http\Controllers\WhatsappGruposController::class, 'edit']);
        Route::put('/', [\App\Http\Controllers\WhatsappGruposController::class, 'update'])->name('.update');
        Route::post('/novo', [\App\Http\Controllers\WhatsappGruposController::class, 'novo'])->name('.novo');
        Route::put('/lembrete', [\App\Http\Controllers\WhatsappGruposController::class, 'lembrete'])->name('.lembrete');
        Route::post('/lembrete/enviar', [\App\Http\Controllers\WhatsappGruposController::class, 'enviarLembrete'])->middleware('throttle:3,1')->name('.lembrete.enviar');
        Route::put('/envio', [\App\Http\Controllers\WhatsappGruposController::class, 'envio'])->name('.envio');
        Route::post('/envio/testar', [\App\Http\Controllers\WhatsappGruposController::class, 'testarEnvio'])->middleware('throttle:3,1')->name('.envio.testar');
        Route::get('/envio/arte', [\App\Http\Controllers\WhatsappGruposController::class, 'arte'])->name('.envio.arte');
    });
    Route::middleware('role:gestor')->prefix('configuracoes/assistente')->name('settings.assistente')->group(function () {
        Route::put('/chave', [\App\Http\Controllers\AssistenteController::class, 'chave'])->name('.chave');
        Route::get('/', [\App\Http\Controllers\AssistenteController::class, 'edit']);
        Route::put('/', [\App\Http\Controllers\AssistenteController::class, 'update'])->name('.update');
        Route::post('/simular', [\App\Http\Controllers\AssistenteController::class, 'simular'])->middleware('throttle:20,1')->name('.simular');
    });

    Route::get('/inventario', [InventoryController::class, 'index'])->name('modules.inventory');
    Route::get('/inventario/relatorio', [InventoryController::class, 'report'])->middleware('role:gestor')->name('inventory.report');
    Route::get('/inventario/ativo/{itemtype}/{id}', [InventoryController::class, 'assetDetails'])
        ->where('itemtype', '[A-Za-z0-9_]+')->whereNumber('id')->name('inventory.asset');
    Route::middleware(['role:gestor', 'throttle:60,1'])->group(function () {
        Route::post('/inventario/ativo', [InventoryController::class, 'store'])->name('inventory.store');
        Route::put('/inventario/ativo', [InventoryController::class, 'update'])->name('inventory.update');
        Route::post('/inventario/atualizar', [InventoryController::class, 'update']);
        Route::delete('/inventario/ativo', [InventoryController::class, 'destroy'])->name('inventory.destroy');
        Route::post('/inventario/mover', [InventoryController::class, 'move'])->name('inventory.move');
        Route::post('/inventario/valor', [InventoryController::class, 'setValue'])->name('inventory.value');
    });
    // Base de Conhecimento (fichas por cliente/filial) — gestor
    Route::middleware(['role:gestor', 'throttle:60,1'])->group(function () {
        Route::get('/base-conhecimento', [KnowledgeController::class, 'index'])->name('modules.kb');
        Route::post('/base-conhecimento', [KnowledgeController::class, 'store'])->name('kb.store');
        Route::put('/base-conhecimento/{artigo}', [KnowledgeController::class, 'update'])->name('kb.update');
        Route::delete('/base-conhecimento/{artigo}', [KnowledgeController::class, 'destroy'])->name('kb.destroy');
        Route::get('/base-conhecimento/anexo/{anexo}', [KnowledgeController::class, 'showAttachment'])->name('kb.attachment');
        Route::delete('/base-conhecimento/anexo/{anexo}', [KnowledgeController::class, 'destroyAttachment'])->name('kb.attachment.destroy');
    });
    Route::get('/monitoramento', fn () => view('modules.placeholder', ['title' => 'Monitoramento', 'icon' => 'bi-activity', 'desc' => 'Status de serviços e alertas em tempo real.']))->name('modules.monitoring');
    Route::get('/automacoes', fn () => view('modules.placeholder', ['title' => 'Automações', 'icon' => 'bi-robot', 'desc' => 'Regras e fluxos automáticos de atendimento.']))->name('modules.automations');

    Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
    Route::get('/meus-chamados', [TicketController::class, 'mine'])->name('tickets.mine');

    // Cliente, técnico e gestor podem abrir chamados (staff abre em nome do cliente).
    Route::middleware(['role:cliente,tecnico,gestor', 'throttle:30,1'])->group(function () {
        Route::get('/tickets/create', [TicketController::class, 'create'])->name('tickets.create');
        Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
    });

    Route::get('/tickets/{id}', [TicketController::class, 'show'])->name('tickets.show');
    Route::post('/tickets/{id}/comments', [TicketController::class, 'addComment'])->middleware('throttle:30,1')->name('tickets.comments.store');

    // Anexos do chamado (upload + exibição inline via proxy do GLPI)
    Route::post('/tickets/{id}/anexos', [TicketController::class, 'storeAttachment'])->middleware('throttle:20,1')->name('tickets.attachments.store');
    Route::get('/tickets/{id}/anexos/{docId}', [TicketController::class, 'showAttachment'])
        ->whereNumber('docId')->name('tickets.attachments.show');

    // Ações do atendimento (técnico/gestor)
    Route::middleware(['role:tecnico,gestor', 'throttle:120,1'])->group(function () {
        Route::post('/tickets/{id}/assign', [TicketController::class, 'assign'])->name('tickets.assign');
        Route::post('/tickets/{id}/cliente', [TicketController::class, 'changeClient'])->name('tickets.client');
        Route::delete('/tickets/{id}', [TicketController::class, 'destroy'])->name('tickets.destroy');
        Route::post('/tickets/{id}/status', [TicketController::class, 'updateStatus'])->name('tickets.status');
        Route::post('/tickets/{id}/sla', [TicketController::class, 'updateSla'])->name('tickets.sla');
        Route::post('/tickets/{id}/abertura', [TicketController::class, 'updateOpenedAt'])->name('tickets.opened');
        Route::post('/tickets/{id}/fechamento', [TicketController::class, 'updateClosedAt'])->name('tickets.closed');
        Route::post('/tickets/{id}/categoria', [TicketController::class, 'updateCategory'])->name('tickets.category');

        // Agenda interna (calendário de tarefas + prazos)
        Route::get('/agenda', [AgendaController::class, 'index'])->name('agenda.index');
        Route::post('/agenda/remarcar', [AgendaController::class, 'reschedule'])->name('agenda.reschedule');
        Route::post('/agenda/agendar', [AgendaController::class, 'store'])->name('agenda.store');

        // Quadro Kanban da equipe (na mesma aba da agenda)
        Route::post('/kanban', [KanbanController::class, 'store'])->name('kanban.store');
        Route::put('/kanban/{card}', [KanbanController::class, 'update'])->name('kanban.update');
        Route::post('/kanban/mover', [KanbanController::class, 'move'])->name('kanban.move');
        Route::delete('/kanban/{card}', [KanbanController::class, 'destroy'])->name('kanban.destroy');

        // Tarefas livres da equipe (PlanningExternalEvent)
        Route::post('/agenda/tarefa', [AgendaController::class, 'storeEvent'])->name('agenda.event.store');
        Route::put('/agenda/tarefa/{id}', [AgendaController::class, 'updateEvent'])->whereNumber('id')->name('agenda.event.update');
        Route::post('/agenda/tarefa/remarcar', [AgendaController::class, 'rescheduleEvent'])->name('agenda.event.reschedule');
        Route::post('/agenda/tarefa/concluir', [AgendaController::class, 'toggleEventDone'])->name('agenda.event.done');
        Route::delete('/agenda/tarefa/{id}', [AgendaController::class, 'destroyEvent'])->name('agenda.event.destroy');
        Route::delete('/agenda/tarefa/{id}/serie', [AgendaController::class, 'destroyEventSeries'])->name('agenda.event.destroySeries');
    });

    // Ações do solicitante (cliente)
    Route::middleware(['role:cliente', 'throttle:30,1'])->group(function () {
        Route::post('/tickets/{id}/approve', [TicketController::class, 'approve'])->name('tickets.approve');
        Route::post('/tickets/{id}/reopen', [TicketController::class, 'reopen'])->name('tickets.reopen');
    });
});
