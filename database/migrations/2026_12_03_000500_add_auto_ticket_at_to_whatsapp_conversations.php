<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $t) {
            // Quando o assistente abriu chamado sozinho neste atendimento (zera ao encerrar).
            $t->timestamp('auto_ticket_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $t) {
            $t->dropColumn('auto_ticket_at');
        });
    }
};
