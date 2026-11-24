<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Uma conversa por número de WhatsApp.
        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 32)->unique();           // só dígitos, com DDI (ex.: 5561999990000)
            $table->string('contact_name')->nullable();       // nome do perfil no WhatsApp
            $table->unsignedBigInteger('glpi_user_id')->nullable();
            $table->string('glpi_user_name')->nullable();
            $table->string('glpi_entity')->nullable();
            // assistente | aguardando | equipe | encerrada (ver config/whatsapp.php)
            $table->string('status', 20)->default('assistente')->index();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('handoff_reason')->nullable();     // por que o assistente passou para a equipe
            $table->unsignedBigInteger('last_ticket_id')->nullable();
            $table->unsignedInteger('unread')->default(0);
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 3);                   // in | out | int (nota interna)
            $table->string('author', 20);                     // cliente | assistente | equipe | nota | sistema
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body')->nullable();
            $table->string('media_type', 20)->nullable();     // image | audio | document
            $table->string('delivery', 12)->default('local');  // local (sem conexão) | enviada | entregue | lida | falhou
            $table->string('wa_message_id')->nullable()->unique();
            $table->json('meta')->nullable();                 // ex.: {"ticket": 241} quando o assistente abre chamado
            $table->timestamps();
            $table->index(['whatsapp_conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_conversations');
    }
};
