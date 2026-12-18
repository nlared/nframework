<?php

/**
 * Trabajo en cola que envía una notificación push (lo encola nfPush::queue()). Reintenta si ningún dispositivo
 * la recibió por un error del servicio push (red, 5xx); las suscripciones vencidas no cuentan como error.
 *
 *   nfPush::queue([$id1, $id2], ['title' => 'Aviso', 'body' => 'Hay un pedido nuevo', 'url' => '/pedidos']);
 *   // worker: HTTP_HOST=www.ejemplo.com php includes/job_worker.php default
 *
 * @property array{users?: list<string>, message?: array<string, mixed>, options?: array<string, mixed>} $payload
 */
class nfPushJob extends Job
{
    /** @var int Intentos antes de marcarlo como fallido. */
    public $maxAttempts = 3;

    /**
     * @param array{users?: list<string>, message?: array<string, mixed>, options?: array<string, mixed>} $payload
     */
    public function __construct(public $payload = [])
    {
    }

    /**
     * Envía el mensaje con nfPush::deliver() a los dispositivos de los usuarios.
     *
     * @return array{sent: int, failed: int, removed: int, errors: list<string>}
     * @throws RuntimeException Nada se entregó y hubo errores que no son suscripciones vencidas.
     */
    public function handle()
    {
        // El worker entrega el payload como BSONDocument (con documentos anidados): a arreglos simples.
        $payload = json_decode((string) json_encode($this->payload), true);
        $payload = is_array($payload) ? $payload : [];
        $message = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        $result = nfPush::send(is_array($payload['users'] ?? null) ? $payload['users'] : [], $message, $options);
        if ($result['sent'] === 0 && $result['errors'] !== []) {
            throw new RuntimeException('nfPush: ' . implode(' | ', array_slice($result['errors'], 0, 3)));
        }
        return $result;
    }
}
