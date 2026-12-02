<?php

namespace ModxAgent;

/**
 * Элементы MODX: чтение чанков, шаблонов и TV, создание и изменение чанков.
 */
class Elements
{
    private const TYPES = [
        'chunk' => [
            'class' => 'modChunk',
            'name' => 'name',
            'list' => ['id', 'name', 'description', 'category', 'static', 'static_file'],
        ],
        'template' => [
            'class' => 'modTemplate',
            'name' => 'templatename',
            'list' => ['id', 'templatename', 'description', 'category', 'static', 'static_file'],
        ],
        'tv' => [
            'class' => 'modTemplateVar',
            'name' => 'name',
            'list' => ['id', 'name', 'caption', 'description', 'type', 'category'],
        ],
    ];

    private const CHUNK_FIELDS = ['name', 'description', 'category', 'content'];

    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Список элементов без содержимого.
     * Параметры: query (поиск по имени), category, limit, offset.
     */
    public function all(string $type, array $params): array
    {
        $config = self::TYPES[$type];
        $where = [];

        $search = Agent::text($params, 'query');
        $category = Agent::number($params, 'category');

        if ($search !== '') {
            $where[$config['name'] . ':LIKE'] = '%' . $search . '%';
        }

        if ($category !== null) {
            $where['category'] = $category;
        }

        $query = $this->modx->newQuery($config['class']);
        $query->where($where);

        $total = (int) $this->modx->getCount($config['class'], $query);
        list($limit, $offset) = Agent::page($params, 100, 500);

        $query->sortby($config['name'], 'ASC');
        $query->limit($limit, $offset);

        $items = [];

        foreach ($this->modx->getIterator($config['class'], $query) as $element) {
            $items[] = $element->get($config['list']);
        }

        return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'items' => $items];
    }

    /**
     * Один элемент со всеми полями.
     * Чанк и шаблон: content (для статичных — из файла) и resolved_static_file (реальный путь от корня сайта).
     * Шаблон: tvs — id привязанных TV.
     * TV: templates — id шаблонов, к которым он привязан.
     * Параметры: id или name.
     */
    public function one(string $type, array $params): array
    {
        $element = $this->find($type, $params);
        $data = $element->toArray();
        $elementId = (int) $element->get('id');

        if ($type === 'tv') {
            $data['templates'] = $this->links('tmplvarid', $elementId, 'templateid');

            return $data;
        }

        unset($data['snippet']);
        $data['content'] = (string) $element->getContent();

        $resolved = $this->resolveStaticFile($element);

        if ($resolved !== null) {
            $data['resolved_static_file'] = $resolved;
        }

        if ($type === 'template') {
            $data['tvs'] = $this->links('templateid', $elementId, 'tmplvarid');
        }

        return $data;
    }

    /**
     * Создаёт чанк.
     * Параметры: fields (обязательно name; ещё content, description, category).
     */
    public function createChunk(array $params): array
    {
        $fields = Agent::fields($params, self::CHUNK_FIELDS);

        if (trim((string) ($fields['name'] ?? '')) === '') {
            throw new AgentException('BAD_REQUEST', 'Нужен fields.name', 400);
        }

        $data = array_merge($this->chunkData($fields), ['clearCache' => 1]);
        $object = (new Writer($this->modx))->run('element/chunk/create', $data);
        $id = (int) ($object['id'] ?? 0);

        if ($id <= 0) {
            throw new AgentException('SERVER_ERROR', 'Процессор не вернул id нового чанка', 500);
        }

        return ['id' => $id];
    }

    /**
     * Меняет поля чанка. Остальные поля остаются как были.
     * Параметры: id или name, fields (name, content, description, category).
     */
    public function updateChunk(array $params): array
    {
        $fields = Agent::fields($params, self::CHUNK_FIELDS);
        $chunk = $this->find('chunk', $params);
        $id = (int) $chunk->get('id');
        $before = [];

        foreach (array_keys($fields) as $key) {
            $before[$key] = $key === 'content' ? (string) $chunk->getContent() : $chunk->get($key);
        }

        // Процессору нужны все поля: непереданные он сбросил бы
        $data = array_merge($chunk->toArray(), $this->chunkData($fields), ['id' => $id, 'clearCache' => 1]);
        unset($data['content']);

        (new Writer($this->modx))->run('element/chunk/update', $data);

        return ['id' => $id, 'changed' => array_keys($fields), 'before' => $before];
    }

    /**
     * Реальный путь статичного файла относительно корня сайта (с учётом медиаисточника).
     */
    private function resolveStaticFile(\modElement $element): ?string
    {
        if (!$element->get('static') || trim((string) $element->get('static_file')) === '') {
            return null;
        }

        if (!method_exists($element, 'getSourceFile')) {
            return null;
        }

        $sourceFile = (string) $element->getSourceFile();

        if ($sourceFile === '') {
            return null;
        }

        $root = defined('MODX_BASE_PATH') ? realpath(MODX_BASE_PATH) : false;

        if ($root === false) {
            return null;
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $real = realpath($sourceFile);
        $target = $real !== false ? $real : $sourceFile;

        if (strpos($target, $root . DIRECTORY_SEPARATOR) === 0) {
            return str_replace(DIRECTORY_SEPARATOR, '/', ltrim(substr($target, strlen($root)), DIRECTORY_SEPARATOR));
        }

        return null;
    }

    /**
     * Элемент по id или имени.
     *
     * @return \modElement
     */
    private function find(string $type, array $params)
    {
        $config = self::TYPES[$type];
        $id = Agent::number($params, 'id');
        $name = Agent::text($params, 'name');

        if ($id !== null) {
            $element = $this->modx->getObject($config['class'], $id);
        } elseif ($name !== '') {
            $element = $this->modx->getObject($config['class'], [$config['name'] => $name]);
        } else {
            throw new AgentException('BAD_REQUEST', 'Нужен id или name', 400);
        }

        if (!$element) {
            throw new AgentException('NOT_FOUND', 'Элемент не найден', 404);
        }

        return $element;
    }

    /**
     * В базе содержимое чанка лежит в поле snippet.
     */
    private function chunkData(array $fields): array
    {
        if (array_key_exists('content', $fields)) {
            $fields['snippet'] = (string) $fields['content'];
            unset($fields['content']);
        }

        return $fields;
    }

    /**
     * Связи TV и шаблонов.
     *
     * @return int[]
     */
    private function links(string $field, int $id, string $target): array
    {
        $ids = [];

        foreach ($this->modx->getIterator('modTemplateVarTemplate', [$field => $id]) as $link) {
            $ids[] = (int) $link->get($target);
        }

        return $ids;
    }
}
