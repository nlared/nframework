<?php

/**
 * API REST de las tablas administrables (Admin → nftables), sin escribir un handler por ruta. El sitio elige
 * qué tablas publica y con qué acciones en su crouter.php:
 *
 *   $api = new nfApi('v1');
 *   nfTableApi::register($api, [
 *       'clientes' => ['read', 'create', 'update'],
 *       'pedidos' => ['read'],
 *   ]);
 *
 * Rutas: GET /api/v1/nftables (tablas), GET /nftables/{tabla}/schema, GET /nftables/{tabla} (q, filter[campo],
 * sort, page, per_page), GET|PATCH|DELETE /nftables/{tabla}/{id} y POST /nftables/{tabla}. Scopes nftables:read y
 * nftables:write; además el dueño del token debe ser de alguno de los grupos (admins o nftables, como en
 * /nftables/). Ver docs/api.php.
 */
class nfTableApi
{
    public const ACTIONS = ['read', 'create', 'update', 'delete'];

    /** @var array<string, array{actions: list<string>, match: array<string, mixed>|callable(): array<string, mixed>}> */
    private $tables;
    /** @var list<string> */
    private $groups;

    /**
     * @param array<int|string, mixed> $tables Ver normalizeTables().
     * @param array{groups?: list<string>} $options
     */
    public function __construct(array $tables, array $options = [])
    {
        $this->tables = self::normalizeTables($tables);
        $this->groups = $options['groups'] ?? ['admins', 'nftables'];
    }

    /**
     * Registra las rutas en $api.
     *
     * @param nfApi $api
     * @param array<int|string, mixed> $tables 'tabla', 'tabla' => ['read', 'create'] o 'tabla' => ['actions' => [...],
     *        'match' => [...] o función que lo devuelve (se llama ya autenticado: puede usar $user)].
     * @param array{groups?: list<string>} $options groups = grupos del dueño del token que pueden usarla (basta
     *        uno); [] = cualquier token con el scope.
     * @return self
     */
    public static function register(nfApi $api, array $tables, array $options = []): self
    {
        $t = new self($tables, $options);
        $api->scope('nftables:read', 'Leer las tablas del sitio');
        $read = ['scope' => 'nftables:read'];
        $write = ['scope' => 'nftables:write'];
        $api->get('/nftables', fn () => $t->index(), $read);
        $api->get('/nftables/[s:table]', fn (array $p) => $t->list($p['table']), $read);
        $api->get('/nftables/[s:table]/[s:id]', fn (array $p) => $p['id'] === 'schema'
            ? $t->schema($p['table']) : $t->open($p['table'], 'read')->find($p['id']), $read);
        if (array_filter($t->tables, fn ($o) => array_diff($o['actions'], ['read']) !== [])) {
            $api->scope('nftables:write', 'Crear, modificar y borrar registros de las tablas del sitio');
            $api->post('/nftables/[s:table]', function (array $p) use ($t, $api) {
                $store = $t->open($p['table'], 'create');
                $id = $store->create(nfApi::input());
                return new nfApiResult($store->find($id), 201, [], ['Location' => nfApi::path($api->version, '/nftables/' . rawurlencode($p['table']) . '/' . $id)]);
            }, $write);
            $api->patch('/nftables/[s:table]/[s:id]', function (array $p) use ($t) {
                $store = $t->open($p['table'], 'update');
                $store->update($p['id'], nfApi::input());
                return $store->find($p['id']);
            }, $write);
            $api->delete('/nftables/[s:table]/[s:id]', function (array $p) use ($t) {
                $t->open($p['table'], 'delete')->delete($p['id']);
                return null;
            }, $write);
        }
        return $t;
    }

    /**
     * Forma única de la lista de tablas; solo lectura si no se indican acciones.
     *
     * @param array<int|string, mixed> $tables
     * @return array<string, array<string, mixed>> tabla => ['actions' => [...], 'match' => ...] más las demás claves.
     * @throws InvalidArgumentException Con una acción o un nombre inválido.
     */
    public static function normalizeTables(array $tables): array
    {
        $out = [];
        foreach ($tables as $name => $options) {
            if (is_int($name)) {
                [$name, $options] = [$options, []];
            }
            $options = (array) $options;
            if (array_is_list($options)) {
                $options = $options === [] ? [] : ['actions' => $options];
            }
            $options += ['actions' => ['read'], 'match' => []];
            if (!nfTableSchema::validCollection($name) || array_diff($options['actions'], self::ACTIONS) !== []) {
                throw new InvalidArgumentException('Tabla o acción inválida: ' . json_encode($name) . '. Acciones: ' . implode(', ', self::ACTIONS));
            }
            $out[$name] = $options;
        }
        return $out;
    }

    /**
     * Tabla lista para usar si está publicada con esa acción y el usuario tiene permiso.
     *
     * @param string $table
     * @param string $action
     * @return nfTableStore
     * @throws nfApiException 403 o 404
     */
    public function open(string $table, string $action): nfTableStore
    {
        if ($this->groups !== []) {
            nfApi::requireGroup(...$this->groups);
        }
        $options = $this->tables[$table] ?? null;
        if ($options === null) {
            throw new nfApiException(404, 'not_found', 'La tabla no existe.');
        }
        if (!in_array($action, $options['actions'], true)) {
            throw new nfApiException(403, 'forbidden', 'La tabla no permite esa operación.');
        }
        return nfTableStore::open($table, ['match' => is_callable($options['match']) ? $options['match']() : $options['match']]);
    }

    /**
     * @return list<array{name: string, title: string, actions: list<string>}>
     */
    private function index(): array
    {
        $out = [];
        foreach ($this->tables as $name => $options) {
            if (!in_array('read', $options['actions'], true)) {
                continue;
            }
            $out[] = ['name' => $name, 'title' => $this->open($name, 'read')->plural, 'actions' => array_values($options['actions'])];
        }
        return $out;
    }

    /**
     * @param string $table
     * @return array<string, mixed>
     */
    private function schema(string $table): array
    {
        $store = $this->open($table, 'read');
        return ['name' => $table, 'singular' => $store->singular, 'plural' => $store->plural, 'description' => $store->description,
            'actions' => array_values($this->tables[$table]['actions']), 'fields' => nfTableSchema::describe($store->fields)];
    }

    /**
     * @param string $table
     * @return nfApiResult
     */
    private function list(string $table): nfApiResult
    {
        $pg = nfApi::pagination();
        $text = fn (string $key) => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
        $r = $this->open($table, 'read')->search([
            'filter' => is_array($_GET['filter'] ?? null) ? $_GET['filter'] : [],
            'q' => $text('q'),
            'sort' => $text('sort'),
            'skip' => $pg['skip'],
            'limit' => $pg['limit'],
        ]);
        return nfApi::paginated($r['items'], $r['total'], $pg);
    }
}
