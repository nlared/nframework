<?php
/**
 * Notificaciones push (nfPush): la colección endpoints guardaba la suscripción con _id = id de sesión y sin
 * usuario, así que no se podía enviar a una persona. Ahora cada documento es un dispositivo (_id = sha256 del
 * endpoint) ligado al usuario. Las viejas se convierten si su sesión pertenece a un usuario; las demás (invitados,
 * sesiones cerradas o datos inválidos) se borran: el navegador las vuelve a registrar al abrir el sitio.
 */
// nframework/test.php aplica las migraciones antes de cargar include.php (sin el autoload del framework).
require_once __DIR__ . '/../includes/class.nfPush.php';

return [
    'version' => '2026.5',
    'description' => 'Notificaciones push: suscripciones en endpoints ligadas al usuario (nfPush)',
    'up' => function (MongoDB\Database $db, callable $log): void {
        $typeMap = ['root' => 'array', 'document' => 'array', 'array' => 'array'];
        $converted = 0;
        $removed = 0;
        foreach ($db->endpoints->find(['user' => ['$exists' => false]], ['typeMap' => $typeMap]) as $doc) {
            $old = $doc['_id'];
            // Formato anterior: {_id: session_id, endpoint: {endpoint, expirationTime, keys: {p256dh, auth}}}.
            $raw = is_array($doc['endpoint'] ?? null) ? $doc['endpoint'] : $doc;
            $sub = nfPush::normalizeSubscription($raw);
            $owner = is_string($old) && $old !== ''
                ? $db->users->findOne(['sessions' => $old], ['projection' => ['_id' => 1], 'typeMap' => $typeMap])
                : null;
            if ($sub !== null && $owner !== null) {
                $now = new MongoDB\BSON\UTCDateTime();
                $db->endpoints->updateOne(['_id' => nfPush::id($sub['endpoint'])], [
                    '$set' => $sub + ['user' => $owner['_id'], 'session' => $old, 'agent' => '', 'updated_at' => $now],
                    '$setOnInsert' => ['created_at' => $now],
                ], ['upsert' => true]);
                $converted++;
            } else {
                $removed++;
            }
            if ($old !== nfPush::id($sub['endpoint'] ?? '')) {
                $db->endpoints->deleteOne(['_id' => $old]);
            }
        }
        if ($converted + $removed > 0) {
            $log("endpoints: {$converted} suscripción(es) ligadas a su usuario, {$removed} borradas (invitados o sesiones cerradas)");
        }
        $db->endpoints->createIndex(['user' => 1, 'updated_at' => -1]);
        $db->endpoints->createIndex(['session' => 1]);
    },
    'code' => [
        [
            'description' => '/getPayload ya no existe: la suscripción se registra con POST /account/push (op=subscribe, CSRF) o con main.js y nfPush::button()',
            'pattern' => '/getPayload/',
        ],
        [
            'description' => 'endpoints cambió de forma ({_id: sha256(endpoint), endpoint, keys, user, session}); para enviar use nfPush::send()/queue()',
            'pattern' => '/->endpoints\b|\[[\'"]endpoints[\'"]\]/',
        ],
        [
            'description' => 'El botón js-push-btn necesita data-csrf y textos data-on/data-off: imprímalo con nfPush::button()',
            'pattern' => '/js-push-btn/',
        ],
    ],
];
