<?php

namespace ModxAgent;

/**
 * Чтение элементов MODX: чанки, шаблоны, TV.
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
     * Чанк и шаблон: content (для статичных — из файла). Шаблон: tvs — id привязанных TV.
     * TV: templates — id шаблонов, к которым он привязан.
     * Параметры: id или name.
     */
    public function one(string $type, array $params): array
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

        $data = $element->toArray();
        $elementId = (int) $element->get('id');

        if ($type === 'tv') {
            $data['templates'] = $this->links('tmplvarid', $elementId, 'templateid');

            return $data;
        }

        unset($data['snippet']);
        $data['content'] = (string) $element->getContent();

        if ($type === 'template') {
            $data['tvs'] = $this->links('templateid', $elementId, 'tmplvarid');
        }

        return $data;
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
