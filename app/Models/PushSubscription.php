<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un dispositivo (navegador o app instalada) que recibe notificaciones push.
 *
 * Sin BelongsToTenant a propósito: los envíos salen desde un job de la cola,
 * donde el binding 'tenant' no es confiable (el worker reusa el container entre
 * jobs). Se consulta siempre por user_id explícito.
 */
class PushSubscription extends Model
{
    protected $fillable = [
        'user_id', 'endpoint', 'public_key', 'auth_token',
        'content_encoding', 'user_agent', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
