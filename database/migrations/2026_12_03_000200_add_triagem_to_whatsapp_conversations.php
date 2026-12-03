<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $t) {
            $t->json('triagem')->nullable();          // última sugestão do assistente
            $t->timestamp('triagem_em')->nullable();  // quando foi analisada
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $t) {
            $t->dropColumn(['triagem', 'triagem_em']);
        });
    }
};
