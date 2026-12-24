<?php
namespace ModxAgent;

final class CodeElements
{
    public const ACTIONS = [
        'search_elements' => ['search', false],
        'list_snippets' => ['modSnippet', true],
        'get_snippet' => ['modSnippet', false],
        'list_plugins' => ['modPlugin', true],
        'get_plugin' => ['modPlugin', false],
    ];

    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function run(string $action, array $params): array
    {
        if ($action === 'search_elements') {
            require_once __DIR__ . '/ElementSearch.php';
            return (new ElementSearch($this->modx, $this))->run($params);
        }
        list($class, $list) = self::ACTIONS[$action];
        $plugin = $class === 'modPlugin';
        $fields = ['id', 'name', 'description', 'category', 'static', 'static_file'];
        if ($plugin) $fields[] = 'disabled';
        if ($list) {
            $query = $this->modx->newQuery($class);
            $name = Agent::text($params, 'query');
            $category = Agent::number($params, 'category');
            if ($name !== '') $query->where(['name:LIKE' => '%' . $name . '%']);
            if ($category !== null) $query->where(['category' => $category]);
            $total = (int) $this->modx->getCount($class, $query);
            list($limit, $offset) = Agent::page($params, 100, 500);
            $query->sortby('name', 'ASC');
            $query->limit($limit, $offset);
            $items = [];
            foreach ($this->modx->getIterator($class, $query) as $element) {
                $items[] = $element->get($fields);
            }
            return compact('total', 'limit', 'offset', 'items');
        }

        $id = Agent::number($params, 'id');
        $name = Agent::text($params, 'name');
        if ($id === null && $name === '') throw new AgentException('BAD_REQUEST', 'Нужен id или name', 400);
        $element = $this->modx->getObject($class, $id !== null ? ['id' => $id] : ['name' => $name]);
        if (!$element) throw new AgentException('NOT_FOUND', 'Элемент не найден', 404);
        $data = $element->get($fields);
        if ($element->get('static')) {
            $file = $this->staticFile($element);
            $data['content'] = $file['content'];
            $data['resolved_static_file'] = $file['path'];
        } else {
            $data['content'] = (string) $element->get($plugin ? 'plugincode' : 'snippet');
        }
        if ($plugin) {
            $data['disabled'] = (bool) $element->get('disabled');
            $data['events'] = [];
            $query = $this->modx->newQuery('modPluginEvent');
            $query->where(['pluginid' => (int) $element->get('id')]);
            $query->sortby('event', 'ASC');
            foreach ($this->modx->getIterator('modPluginEvent', $query) as $link) {
                $data['events'][] = [
                    'name' => (string) $link->get('event'),
                    'priority' => (int) $link->get('priority'),
                    'propertyset' => (int) $link->get('propertyset'),
                ];
            }
        }
        return $data;
    }

    public function staticFile($element): array
    {
        $source = is_callable([$element, 'getSourceFile']) ? (string) $element->getSourceFile() : '';
        foreach (['@core/' => MODX_CORE_PATH, '@base/' => MODX_BASE_PATH] as $alias => $root) {
            $base = realpath($root);
            if ($base && strpos($source, $base . DIRECTORY_SEPARATOR) === 0) {
                return (new Files())->one(['path' => $alias . substr($source, strlen($base) + 1)]);
            }
        }
        throw new AgentException('FORBIDDEN_PATH', 'Статический файл недоступен', 403);
    }
}
