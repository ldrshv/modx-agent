<?php
namespace ModxAgent;
final class Options
{
    public const ACTIONS = ['list_product_options','get_product_option','list_category_options','list_option_values'];
    private $m;
    public function __construct(\modX $m) { $this->m = $m; }

    public function available(array $card): array
    {
        try {
            $page = $this->run('list_category_options', ['category_id'=>(int)$card['parent'],'limit'=>100]);
            $items = [];
            foreach ($page['items'] as $row) {
                $row['current'] = $card['options'][$row['key']] ?? [];
                $items[] = $row;
            }
            return ['available_options'=>$items,'available_options_more'=>$page['more']];
        } catch (\Throwable $e) {
            return ['available_options'=>null,'available_options_error'=>'CATEGORY_OPTIONS_UNAVAILABLE'];
        }
    }

    public function run(string $action, array $p): array
    {
        $m = $this->m;
        $name = trim((string)$m->getOption('modx_agent.user',null,''));
        $user = $name ? $m->getObject('modUser',['username'=>$name,'active'=>1]) : null;
        if (!$user || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new AgentException('DENIED','Нет доступа',403);
        $old = $m->user;
        $ctx = $m->context->get('key');
        try {
            $m->user = $user;
            if ($ctx !== 'mgr') $m->switchContext('mgr');
            $m->user = $user;
            if ($m->context->get('key') !== 'mgr' || !$m->hasPermission('view_document')) throw new AgentException('DENIED','Нет доступа',403);
            $path = rtrim($m->getOption('minishop2.core_path',null,MODX_CORE_PATH.'components/minishop2/'),'/').'/model/minishop2/';
            if (!is_file($path.'minishop2.class.php') || !$m->getService('miniShop2','miniShop2',$path)) throw new AgentException('UNAVAILABLE','Нет miniShop2',404);
            return $this->read($action,$p);
        } finally {
            if ($m->context && $m->context->get('key') !== $ctx) $m->switchContext($ctx);
            $m->user = $old;
        }
    }

    private function read(string $action, array $p): array
    {
        $m = $this->m;
        list($limit,$offset) = Agent::page($p,50,100);
        $q = $m->newQuery('msOption');
        if ($action === 'list_category_options') {
            $id = $p['category_id'] ?? null;
            if (!is_int($id) || $id < 1) throw new AgentException('BAD_REQUEST','Нужен ID категории',400);
            $cat = $m->getObject('modResource',['id'=>$id,'deleted'=>0,'class_key'=>'msCategory']);
            if (!$cat || !$cat->checkPolicy('view')) throw new AgentException('NOT_FOUND','Категория недоступна',404);
            $q->innerJoin('msCategoryOption','Link','Link.option_id = msOption.id');
            $q->where(['Link.category_id'=>$id,'Link.active'=>1]);
            $q->select('msOption.*, Link.required AS is_required, Link.rank AS position');
            $q->sortby('Link.rank','ASC');
        } elseif ($action === 'list_product_options') {
            $s = trim(Agent::text($p,'query'));
            if ($s !== '') $q->where(['key:LIKE'=>'%'.$s.'%','OR:caption:LIKE'=>'%'.$s.'%']);
        } else {
            $key = trim(Agent::text($p,'key'));
            $opt = $key === '' ? null : $m->getObject('msOption',['key'=>$key]);
            if (!$opt) throw new AgentException('NOT_FOUND','Опция не найдена',404);
            if ($action === 'get_product_option') return $opt->toArray();
            return $this->values($key,$limit,$offset);
        }
        $q->sortby('msOption.id','ASC');
        $q->limit($limit+1,$offset);
        $items = [];
        $more = false;
        $n = 0;
        foreach ($m->getIterator('msOption',$q) as $row) {
            if ($n++ >= $limit) { $more = true; break; }
            $item = $row->toArray();
            if ($action === 'list_category_options') $item['required'] = (bool)$row->get('is_required');
            $items[] = $item;
        }
        return compact('items','limit','offset','more') + ['next_offset'=>$more ? $offset+$limit : null,'pagination'=>'options'];
    }

    private function values(string $key, $limit, $offset): array
    {
        $q = $this->m->newQuery('msProductOption');
        $q->innerJoin('modResource','Res','Res.id = msProductOption.product_id');
        $q->where(['msProductOption.key'=>$key,'msProductOption.value:!='=>'','Res.class_key'=>'msProduct','Res.deleted'=>0]);
        $q->distinct();
        $q->select('msProductOption.value');
        $q->sortby('msProductOption.value','ASC');
        $q->limit($limit+1,$offset);
        if (!$q->prepare() || !$q->stmt->execute()) throw new AgentException('QUERY_ERROR','Не удалось прочитать значения опции',500);
        $items = $q->stmt->fetchAll(\PDO::FETCH_COLUMN);
        $more = count($items) > $limit;
        if ($more) array_pop($items);
        return compact('items','limit','offset','more') + ['next_offset'=>$more ? $offset+$limit : null,'pagination'=>'values'];
    }
}
