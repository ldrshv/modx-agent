<?php

namespace ModxAgent;

/**
 * Чтение ресурсов MODX.
 */
class Resources
{
    private const LIST_FIELDS = [
        'id', 'pagetitle', 'longtitle', 'alias', 'uri', 'parent', 'template', 'published', 'deleted',
        'hidemenu', 'isfolder', 'menuindex', 'context_key', 'class_key', 'editedon',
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
        $id = Agent::number($params, 'id');

        if ($id === null) {
            throw new AgentException('BAD_REQUEST', 'Нужен id ресурса', 400);
        }

        $resource = $this->modx->getObject('modResource', $id);

        if (!$resource) {
            throw new AgentException('NOT_FOUND', 'Ресурс не найден', 404);
        }

        $data = $resource->toArray();
        $tvs = [];

        foreach ((array) $resource->getTemplateVars() as $tv) {
            $tvs[$tv->get('name')] = $tv->get('value');
        }

        $data['tvs'] = $tvs;

        return $data;
    }
}
