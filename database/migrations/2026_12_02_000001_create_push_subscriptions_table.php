<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // Notificaciones push del navegador (Web Push). Cada fila es UN dispositivo
    // —un navegador o la app instalada— de un usuario: el mismo asesor tiene una
    // por el PC y otra por el teléfono. Ver docs/arquitectura.md §7.1.
    //
    // Sin tenant_id: la suscripción es de la persona, no de la empresa, y el
    // usuario pertenece a un solo tenant. El destinatario se decide por user_id.
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // La URL del servicio push (FCM, Apple, Mozilla, WNS). Es la identidad
            // del dispositivo: si otra persona inicia sesión en el mismo navegador,
            // la fila cambia de dueño en vez de duplicarse.
            $table->text('endpoint')->unique();
            // Llaves del navegador para cifrar el contenido (RFC 8291).
            $table->string('public_key');
            $table->string('auth_token');
            $table->string('content_encoding', 20)->default('aes128gcm');
            $table->string('user_agent')->nullable();
            // Última vez que el navegador confirmó la suscripción (al abrir el panel).
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
