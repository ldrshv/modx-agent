<?php

namespace ModxAgent;

/**
 * Ресурсы MODX: чтение, создание и изменение.
 */
class Resources
{
    private const LIST_FIELDS = [
        'id', 'pagetitle', 'longtitle', 'alias', 'uri', 'parent', 'template', 'published', 'deleted',
        'hidemenu', 'isfolder', 'menuindex', 'context_key', 'class_key', 'editedon',
    ];

    private const WRITE_FIELDS = [
        'pagetitle', 'longtitle', 'description', 'introtext', 'menutitle', 'alias', 'content',
        'published', 'hidemenu', 'template', 'parent', 'menuindex',
    ];

    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Список ресурсов без содержимого.
     * Параметры: parent, template, context, query (поиск по pagetitle), include_deleted, limit, offset.
     */
    public function all(array $params): array
    {
        $where = [];

        $parent = Agent::number($params, 'parent');
        $template = Agent::number($params, 'template');
        $context = Agent::text($params, 'context');
        $search = Agent::text($params, 'query');

        if ($parent !== null) {
            $where['parent'] = $parent;
        }

        if ($template !== null) {
            $where['template'] = $template;
        }

        if ($context !== '') {
            $where['context_key'] = $context;
        }

        if ($search !== '') {
            $where['pagetitle:LIKE'] = '%' . $search . '%';
        }

        if (empty($params['include_deleted'])) {
            $where['deleted'] = 0;
        }

        $query = $this->modx->newQuery('modResource');
        $query->where($where);

        $total = (int) $this->modx->getCount('modResource', $query);
        list($limit, $offset) = Agent::page($params, 50, 200);

        $query->sortby('parent', 'ASC');
        $query->sortby('menuindex', 'ASC');
        $query->limit($limit, $offset);

        $items = [];

        foreach ($this->modx->getIterator('modResource', $query) as $resource) {
            $items[] = $resource->get(self::LIST_FIELDS);
        }

        return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'items' => $items];
    }

    /**
     * Один ресурс: все поля, содержимое и значения TV.
     * Параметры: id.
     */
    public function one(array $params): array
    {
        $resource = $this->find($params);
        $data = $resource->toArray();
        $tvs = [];

        foreach ((array) $resource->getTemplateVars() as $tv) {
            $tvs[$tv->get('name')] = $tv->get('value');
        }

        $data['tvs'] = $tvs;

        return $data;
    }

    /**
     * Создаёт обычный ресурс (modDocument). По умолчанию не опубликован.
     * Параметры: fields (обязательно pagetitle).
     */
    public function create(array $params): array
    {
        $fields = Agent::fields($params, self::WRITE_FIELDS);

        if (trim((string) ($fields['pagetitle'] ?? '')) === '') {
            throw new AgentException('BAD_REQUEST', 'Нужен fields.pagetitle', 400);
        }

        $context = 'web';
        $parentId = (int) ($fields['parent'] ?? 0);

        if ($parentId > 0) {
            $parent = $this->modx->getObject('modResource', $parentId);

            if (!$parent) {
                throw new AgentException('NOT_FOUND', 'Родительский ресурс не найден', 404);
            }

            $context = (string) $parent->get('context_key');
        }

        $data = array_merge(
            ['parent' => 0, 'template' => (int) $this->modx->getOption('default_template', null, 0), 'published' => 0],
            $fields,
            ['class_key' => 'modDocument', 'context_key' => $context, 'syncsite' => 1]
        );

        $object = (new Writer($this->modx))->run('resource/create', $data);
        $id = (int) ($object['id'] ?? 0);

        if ($id <= 0) {
            throw new AgentException('SERVER_ERROR', 'Процессор не вернул id нового ресурса', 500);
        }

        return ['id' => $id];
    }

    /**
     * Меняет поля обычного ресурса (modDocument). Остальные поля остаются как были.
     * Параметры: id, fields.
     */
    public function update(array $params): array
    {
        $fields = Agent::fields($params, self::WRITE_FIELDS);
        $resource = $this->find($params);
        $id = (int) $resource->get('id');

        if ((string) $resource->get('class_key') !== 'modDocument') {
            throw new AgentException('UNSUPPORTED_CLASS', 'Менять можно только обычные ресурсы (modDocument)', 400);
        }

        $before = $resource->get(array_keys($fields));

        // Процессору нужны все поля: непереданные он сбросил бы
        $data = array_merge($resource->toArray(), $fields, ['id' => $id, 'syncsite' => 1]);

        (new Writer($this->modx))->run('resource/update', $data);

        return ['id' => $id, 'changed' => array_keys($fields), 'before' => $before];
    }

    private function find(array $params): \modResource
    {
        $id = Agent::number($params, 'id');

        if ($id === null) {
            throw new AgentException('BAD_REQUEST', 'Нужен id ресурса', 400);
        }

        /** @var \modResource|null $resource */
        $resource = $this->modx->getObject('modResource', $id);

        if (!$resource) {
            throw new AgentException('NOT_FOUND', 'Ресурс не найден', 404);
        }

        return $resource;
    }
}
