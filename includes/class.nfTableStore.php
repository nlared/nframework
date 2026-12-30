<?php

/**
 * Registros de una tabla administrable (Admin → nftables) desde código: leer, buscar, crear, modificar y
 * borrar con las reglas de sus campos (nfTableSchema::record()), sin pasar por el formulario. Lo comparten la
 * API (nfTableApi) y el prompt con IA (nfPrompt).
 *
 *   $clientes = nfTableStore::open('clientes', ['match' => ['empresa' => $empresaId]]);
 *   $id = $clientes->create(['nombre' => 'Ana', 'alta' => '2026-12-29']);
 *   $clientes->update($id, ['nombre' => 'Ana Ruiz']);
 *
 * Solo salen y entran los campos declarados en la tabla, menos los que por su nombre guardan credenciales. No
 * revisa permisos: hágalo antes. Los errores son nfApiException (404, 422) con un mensaje para el usuario.
 */
class nfTableStore
{
    /** @var string */
    public $name;
    /** @var string */
    public $singular;
    /** @var string */
    public $plural;
    /** @var string */
    public $description;
    /** @var list<array<string, mixed>> Campos normalizados que se pueden leer. */
    public $fields;
    /** @var array<string, mixed> Filtro obligatorio. */
    public $match;
    /** @var MongoDB\Database */
    private $db;

    /**
     * @param array<string, mixed>|object $table Documento de nftables.
     * @param MongoDB\Database $db
     * @param array{match?: array<string, mixed>} $options match = filtro que se aplica siempre; al crear, sus
     *        valores se guardan en el registro y esos campos no se pueden escribir.
     */
    public function __construct($table, $db, array $options = [])
    {
        $table = is_object($table) ? mongoToArray($table) : $table;
        $this->db = $db;
        $this->name = (string) $table['nfcollection'];
        $this->singular = (string) ($table['singular'] ?? '') ?: $this->name;
        $this->plural = (string) ($table['plural'] ?? '') ?: $this->name;
        $this->description = (string) ($table['nfdescription'] ?? '');
        $this->fields = nfTableSchema::readable(nfTableSchema::normalizeFields($table['nffields'] ?? []));
        $this->match = $options['match'] ?? [];
    }

    /**
     * Abre la tabla de una colección declarada en Admin → nftables.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $collection
     * @param array{match?: array<string, mixed>} $options
     * @return self
     * @throws nfApiException 404 si no existe o no tiene campos.
     */
    public static function open(string $collection, array $options = []): self
    {
        global $m, $config;
        $db = $m->{$config['sitedb']};
        $table = nfTableSchema::validCollection($collection) ? $db->nftables->findOne(['nfcollection' => $collection]) : null;
        $store = $table ? new self($table, $db, $options) : null;
        if ($store === null || $store->fields === []) {
            throw new nfApiException(404, 'not_found', 'No existe la tabla ' . $collection . ' o no tiene campos (Admin → nftables).');
        }
        return $store;
    }

    /**
     * Campos que se devuelven, como projection.
     *
     * @return array<string, int>
     */
    public function projection(): array
    {
        return array_fill_keys(array_column($this->fields, 'field'), 1);
    }

    /**
     * El filtro obligatorio más $filter.
     *
     * @param array<string, mixed> $filter
     * @return array<string, mixed>
     */
    public function filter(array $filter = []): array
    {
        $parts = array_values(array_filter([$this->match, $filter]));
        return count($parts) > 1 ? ['$and' => $parts] : ($parts[0] ?? []);
    }

    /**
     * Un registro.
     *
     * @param mixed $id
     * @return array<string, mixed>
     * @throws nfApiException 400 si el id no es válido, 404 si no existe.
     */
    public function find($id): array
    {
        $doc = $this->db->{$this->name}->findOne($this->filter(['_id' => $this->id($id)]), [
            'projection' => $this->projection(),
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);
        if (!$doc) {
            throw new nfApiException(404, 'not_found', 'El registro no existe en ' . $this->plural . '.');
        }
        return $doc;
    }

    /**
     * Registros y total: filtros por campo (nfTableSchema::recordFilter()), texto libre y orden.
     *
     * @param array{filter?: array<string, mixed>, q?: string, sort?: string, skip?: int, limit?: int} $query
     *        q busca en los campos de texto; sort = 'campo' o '-campo'.
     * @return array{items: list<array<string, mixed>>, total: int}
     * @throws nfApiException 400 con un filtro u orden inválido.
     */
    public function search(array $query = []): array
    {
        try {
            $filter = nfTableSchema::recordFilter($this->fields, $query['filter'] ?? []);
        } catch (InvalidArgumentException $e) {
            throw new nfApiException(400, 'invalid_filter', $e->getMessage());
        }
        $q = trim((string) ($query['q'] ?? ''));
        if ($q !== '') {
            $regex = new MongoDB\BSON\Regex(preg_quote(mb_substr($q, 0, 200)), 'i');
            $or = [];
            foreach ($this->fields as $f) {
                if (in_array($f['type'], ['inputText', 'textArea', 'Select', 'inputRadios', 'label'], true)) {
                    $or[] = [$f['field'] => $regex];
                }
            }
            $filter = array_values(array_filter([$filter, $or === [] ? ['_id' => null] : ['$or' => $or]]));
            $filter = count($filter) > 1 ? ['$and' => $filter] : $filter[0];
        }
        $sort = (string) ($query['sort'] ?? '');
        $field = ltrim($sort, '-');
        if ($sort !== '' && $field !== '_id' && !in_array($field, array_column($this->fields, 'field'), true)) {
            throw new nfApiException(400, 'invalid_sort', 'No se puede ordenar por ese campo.');
        }
        $filter = $this->filter($filter);
        $collection = $this->db->{$this->name};
        $cursor = $collection->find($filter, [
            'projection' => $this->projection(),
            'sort' => ($sort === '' ? [] : [$field => $sort[0] === '-' ? -1 : 1]) + ['_id' => -1],
            'skip' => max(0, (int) ($query['skip'] ?? 0)),
            'limit' => max(1, (int) ($query['limit'] ?? 20)),
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            'maxTimeMS' => 20000,
        ]);
        return ['items' => iterator_to_array($cursor, false), 'total' => $collection->countDocuments($filter, ['maxTimeMS' => 20000])];
    }

    /**
     * Valida y convierte sin guardar.
     *
     * @param array<string, mixed> $data
     * @param bool $partial true = modificación.
     * @return array{set: array<string, mixed>, unset: list<string>, labels: array<string, string>} labels = texto
     *         de los registros a los que apuntan los Select con colección.
     * @throws nfApiException 422 con los errores por campo en details.
     */
    public function prepare(array $data, bool $partial = false): array
    {
        $r = nfTableSchema::record($this->fields, $data, $partial);
        $errors = $r['errors'];
        foreach (array_keys($this->match) as $fixed) {
            if (array_key_exists($fixed, $r['set']) || in_array($fixed, $r['unset'], true)) {
                if (!$partial && ($r['set'][$fixed] ?? null) == $this->match[$fixed]) {
                    continue;
                }
                $errors[$fixed] = 'Lo asigna el sistema; no se puede escribir.';
            } elseif (!$partial && ($errors[$fixed] ?? '') === 'Requerido.') {
                unset($errors[$fixed]);   // lo pone create()
            }
        }
        $labels = [];
        foreach ($r['refs'] as $ref) {
            $found = $this->references($ref['field'], $ref['values']);
            if (count($found) < count($ref['values'])) {
                $errors[$ref['field']] ??= 'No existe en ' . $ref['collection'] . ': ' . implode(', ', array_diff($ref['values'], array_map('strval', array_keys($found)))) . '.';
            }
            $labels[$ref['field']] = implode(', ', $found);
        }
        if ($errors !== []) {
            throw new nfApiException(422, 'validation_failed', 'Revise los campos.', $errors);
        }
        if ($partial && $r['set'] === [] && $r['unset'] === []) {
            throw new nfApiException(422, 'validation_failed', 'No hay cambios que guardar.');
        }
        return ['set' => $r['set'], 'unset' => $r['unset'], 'labels' => $labels];
    }

    /**
     * Texto de los registros a los que apunta un Select con colección, respetando el filtro del campo.
     *
     * @param string $field
     * @param list<string> $values
     * @return array<string, string> valor => etiqueta, solo de los que existen.
     */
    public function references(string $field, array $values): array
    {
        $ajax = array_column($this->fields, 'ajax', 'field')[$field] ?? null;
        if ($ajax === null || $values === []) {
            return [];
        }
        $search = [];
        foreach ($values as $v) {
            if ($ajax['value'] === '_id') {
                $search[] = isValidObjectId($v) ? toMongoId($v) : $v;
            } else {
                // El Select guarda texto aunque el origen sea un número.
                array_push($search, $v, ...(is_numeric($v) ? [$v + 0] : []));
            }
        }
        $pipeline = array_values(array_filter(
            nfTableSchema::selectAjaxOptions($ajax, '')['pipeline'],
            fn($stage) => isset($stage['$match'])
        ));
        $pipeline[] = ['$match' => [$ajax['value'] => ['$in' => $search]]];
        $pipeline[] = ['$project' => ['_id' => 0, 'v' => ['$toString' => '$' . $ajax['value']], 'l' => nfTableSchema::labelExpression($ajax['label'])]];
        $found = [];
        foreach ($this->db->{$ajax['collection']}->aggregate($pipeline, ['maxTimeMS' => 10000]) as $doc) {
            $found[(string) $doc['v']] = (string) $doc['l'];
        }
        return $found;
    }

    /**
     * Crea un registro.
     *
     * @param array<string, mixed> $data
     * @return string _id nuevo.
     * @throws nfApiException 422 si los datos no son válidos.
     */
    public function create(array $data): string
    {
        $doc = [];
        foreach (self::matchValues($this->match) + $this->prepare($data)['set'] as $path => $value) {
            $ref = &$doc;
            foreach (explode('.', (string) $path) as $key) {
                $ref = &$ref[$key];
            }
            $ref = $value;
            unset($ref);
        }
        return (string) $this->db->{$this->name}->insertOne($doc)->getInsertedId();
    }

    /**
     * Modifica solo los campos recibidos; null o '' borra el campo.
     *
     * @param mixed $id
     * @param array<string, mixed> $data
     * @return void
     * @throws nfApiException 404 si no existe, 422 si los datos no son válidos.
     */
    public function update($id, array $data): void
    {
        $r = $this->prepare($data, true);
        $changes = array_filter(['$set' => $r['set'], '$unset' => array_fill_keys($r['unset'], '')]);
        if ($this->db->{$this->name}->updateOne($this->filter(['_id' => $this->id($id)]), $changes)->getMatchedCount() === 0) {
            throw new nfApiException(404, 'not_found', 'El registro no existe en ' . $this->plural . '.');
        }
    }

    /**
     * Borra un registro.
     *
     * @param mixed $id
     * @return void
     * @throws nfApiException 404 si no existe.
     */
    public function delete($id): void
    {
        if ($this->db->{$this->name}->deleteOne($this->filter(['_id' => $this->id($id)]))->getDeletedCount() === 0) {
            throw new nfApiException(404, 'not_found', 'El registro no existe en ' . $this->plural . '.');
        }
    }

    /**
     * Valores que el filtro obligatorio impone a un registro nuevo.
     *
     * @param array<string, mixed> $match
     * @return array<string, mixed>
     * @throws nfApiException 403 si usa operadores: no se puede saber qué valor guardar.
     */
    public static function matchValues(array $match): array
    {
        foreach ($match as $key => $value) {
            if (str_starts_with((string) $key, '$') || is_array($value) || $value instanceof MongoDB\BSON\Regex) {
                throw new nfApiException(403, 'forbidden', 'No se pueden crear registros: el filtro de la tabla no es de igualdad.');
            }
        }
        return $match;
    }

    /**
     * @param mixed $id
     * @return MongoDB\BSON\ObjectId
     * @throws nfApiException 400
     */
    private function id($id): MongoDB\BSON\ObjectId
    {
        if ($id instanceof MongoDB\BSON\ObjectId) {
            return $id;
        }
        if (!is_string($id) || !isValidObjectId($id)) {
            throw new nfApiException(400, 'invalid_id', 'Id inválido.');
        }
        return toMongoId($id);
    }
}
