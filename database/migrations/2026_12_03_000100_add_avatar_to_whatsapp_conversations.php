<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            // Foto de perfil do WhatsApp, baixada e guardada no portal (o link do WhatsApp expira).
            $table->string('avatar_path')->nullable()->after('contact_name');
            $table->timestamp('avatar_checked_at')->nullable()->after('avatar_path');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropColumn(['avatar_path', 'avatar_checked_at']);
        });
    }
};
