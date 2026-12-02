<?php

/**
 * Genera las llaves VAPID de las notificaciones push si el `.env` no las tiene.
 *
 * QUÉ SON
 * Un par de llaves (P-256) que identifica a ESTE servidor ante los servicios
 * push (FCM de Google, Apple, Mozilla, WNS). La pública viaja al navegador al
 * suscribirse; la privada firma cada envío. Ver docs/arquitectura.md §7.1.
 *
 * POR QUÉ EN EL DEPLOY Y NO A MANO
 * Sin llaves el push queda apagado en silencio, y "acordarse de generarlas y
 * pegarlas en el servidor" es el tipo de paso que se pierde. Corriendo en cada
 * despliegue, el primer deploy con push las crea y los siguientes no hacen nada.
 *
 * POR QUÉ NUNCA LAS REEMPLAZA
 * Cada suscripción queda atada a la llave pública con la que se creó. Cambiarla
 * deja mudos a TODOS los dispositivos hasta que cada asesor vuelva a activar
 * las notificaciones. Por eso, si ya hay llaves, no se tocan; y si hay una sola
 * de las dos, el .env está a medias y se aborta sin escribir nada.
 *
 * USO
 *   php deploy/ensure-vapid-keys.php
 *
 * ORDEN EN EL DESPLIEGUE
 * Después de `composer install` (usa la librería) y ANTES de `config:cache`
 * (que congelaría el .env sin las llaves).
 */

const ENV_PATH = __DIR__ . '/../.env';
const CLAVES = ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY'];

require __DIR__ . '/../vendor/autoload.php';

if (! is_file(ENV_PATH)) {
    fwrite(STDERR, "ensure-vapid-keys: no existe " . ENV_PATH . "\n");
    exit(1);
}

$contenido = file_get_contents(ENV_PATH);

if ($contenido === false) {
    fwrite(STDERR, "ensure-vapid-keys: no se pudo leer el .env\n");
    exit(1);
}

// Valor actual de cada clave ('' si está vacía o no existe).
$actuales = [];
foreach (CLAVES as $clave) {
    $actuales[$clave] = preg_match('/^' . $clave . '=(.*)$/m', $contenido, $m)
        ? trim($m[1], " \t\r\"'")
        : '';
}

$conValor = array_filter($actuales, fn ($v) => $v !== '');

if (count($conValor) === count(CLAVES)) {
    echo "ensure-vapid-keys: el .env ya tiene las llaves VAPID — sin cambios.\n";
    exit(0);
}

if ($conValor !== []) {
    fwrite(STDERR, "ensure-vapid-keys: el .env tiene solo " . implode(', ', array_keys($conValor))
        . ". No se generan llaves nuevas para no romper las suscripciones existentes. Revisalo a mano.\n");
    exit(1);
}

$llaves = \Minishlink\WebPush\VAPID::createVapidKeys();

// Se quitan las líneas vacías que pudieran existir (`VAPID_PUBLIC_KEY=`) y se
// agrega el bloque al final, con el salto de línea que use el archivo.
$salto = str_contains($contenido, "\r\n") ? "\r\n" : "\n";
$contenido = preg_replace('/^(?:' . implode('|', CLAVES) . ')=.*(?:\r\n|\n)?/m', '', $contenido);
$contenido = rtrim($contenido, "\r\n") . $salto . $salto
    . '# Notificaciones push (Web Push). Generadas por deploy/ensure-vapid-keys.php el ' . date('Y-m-d') . '.' . $salto
    . '# NO cambiarlas: cada dispositivo tendría que volver a activar las notificaciones.' . $salto
    . 'VAPID_PUBLIC_KEY=' . $llaves['publicKey'] . $salto
    . 'VAPID_PRIVATE_KEY=' . $llaves['privateKey'] . $salto;

// Respaldo antes de escribir. Si algo sale mal, el anterior queda a mano.
$respaldo = ENV_PATH . '.bak.' . date('Ymd-His');

if (! copy(ENV_PATH, $respaldo)) {
    fwrite(STDERR, "ensure-vapid-keys: no se pudo respaldar el .env. Abortando.\n");
    exit(1);
}

if (file_put_contents(ENV_PATH, $contenido) === false) {
    fwrite(STDERR, "ensure-vapid-keys: no se pudo escribir el .env. El respaldo está en {$respaldo}\n");
    exit(1);
}

$verificar = (string) file_get_contents(ENV_PATH);

if (! str_contains($verificar, 'VAPID_PUBLIC_KEY=' . $llaves['publicKey'])
    || ! str_contains($verificar, 'VAPID_PRIVATE_KEY=' . $llaves['privateKey'])) {
    fwrite(STDERR, "ensure-vapid-keys: la verificación falló. Respaldo en {$respaldo}\n");
    exit(1);
}

echo "ensure-vapid-keys: llaves VAPID generadas (respaldo: " . basename($respaldo) . ")\n";
exit(0);
