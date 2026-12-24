<?php
namespace ModxAgent;
class Products
{
    public const ACTIONS = ['list_products','get_product','create_product','update_product'];
    private const FIELDS = ['pagetitle','longtitle','description','introtext','content','article','price','old_price','weight','made_in'];
    private $m;
    private $path;
    private $access;
    public function __construct(\modX $m, Access $access)
    {
        $this->access = $access;
        $this->m = $m;
        $this->path = rtrim($m->getOption('minishop2.core_path', null, MODX_CORE_PATH.'components/minishop2/'), '/').'/';
    }
    public function info(): array
    {
        $installed = is_file($this->path.'model/minishop2/minishop2.class.php');
        $actions = $installed ? array_slice(self::ACTIONS, 0, 2) : [];
        if ($installed && $this->access->allows('content.write')) {
            foreach (['create','update'] as $op) {
                if (is_file($this->path.'processors/mgr/product/'.$op.'.class.php')) $actions[] = $op.'_product';
            }
        }
        return compact('installed','actions');
    }
    private function check($ok, $message = 'Некорректные параметры'): void
    {
        if (!$ok) throw new AgentException('BAD_REQUEST', $message, 400);
    }
    private function id($id): int
    {
        $this->check(is_int($id) && $id > 0, 'Нужен положительный целый ID');
        return $id;
    }
    public function run(string $action, array $p): array
    {
        $m = $this->m;
        if (!in_array($action, $this->info()['actions'], true) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new AgentException('UNAVAILABLE','Действие недоступно',403);
        $name = trim((string)$m->getOption('modx_agent.user',null,''));
        $user = $name ? $m->getObject('modUser',['username'=>$name,'active'=>1]) : null;
        if (!$user) throw new AgentException('CONFIG_ERROR','Проверьте modx_agent.user',403);
        $old = $m->user;
        $ctx = $m->context->get('key');
        try {
            $m->user = $user;
            if ($ctx !== 'mgr') $m->switchContext('mgr');
            $m->user = $user;
            if ($m->context->get('key') !== 'mgr' || !$m->hasPermission('view_document')) throw new AgentException('DENIED','Нет прав',403);
            $this->check($m->getService('miniShop2','miniShop2',$this->path.'model/minishop2/'),'miniShop2 недоступен');
            if ($action === 'list_products') return $this->listing($p);
            $create = $action === 'create_product';
            if (!$create) {
                $item = $this->find($this->id($p['id'] ?? null));
                $before = $this->card($item);
                if ($action === 'get_product') return $before;
                if (!hash_equals($before['expected_hash'], Agent::text($p,'expected_hash'))) throw new AgentException('CONFLICT','Перечитайте товар',409);
            }
            $f = $p['fields'] ?? null;
            $this->check(is_array($f) && $f && !array_diff(array_keys($f),array_merge(self::FIELDS,['options'])));
            $options = $f['options'] ?? [];
            $this->check(is_array($options) && (!array_key_exists('options',$f) || !empty($f['options'])));
            unset($f['options']);
            foreach ($f as $key=>$v) {
                if (in_array($key,['price','old_price','weight'],true)) {
                    $this->check(!is_bool($v) && is_numeric($v) && is_finite((float)$v) && $v >= 0, $key);
                } else $this->check(is_string($v), $key);
            }
            if ($create || isset($f['pagetitle'])) $this->check(trim($f['pagetitle'] ?? '') !== '', 'Нужно название');
            foreach ($options as $key=>$values) {
                $this->check(is_string($key) && $m->getCount('msOption',['key'=>$key]) && is_array($values) && array_values($values)===$values,'Нужна известная характеристика и массив значений');
                foreach ($values as $v) $this->check(is_scalar($v));
            }
            if ($create) {
                $parent = $m->getObject('modResource',['id'=>$this->id($p['parent'] ?? null),'class_key'=>'msCategory','deleted'=>0]);
                $this->check($parent && $parent->checkPolicy('add_children'),'Проверьте категорию и права');
                $data = ['parent'=>$p['parent'],'published'=>0,'context_key'=>$parent->get('context_key'),'vendor'=>0];
            } else {
                $this->check($item->checkPolicy('save'),'Нет прав на изменение');
                $data = array_merge($item->toArray(),$item->getOne('Data')->toArray(),['id'=>$p['id']]);
                unset($data['options']);
            }
            $data = array_replace($data,$f,['class_key'=>'msProduct','syncsite'=>1]);
            foreach (array_replace($before['options'] ?? [],$options) as $key=>$values) $data['options-'.$key]=$values;
            $r = $m->runProcessor('resource/'.($create?'create':'update'),$data);
            if (!$r || $r->isError()) {
                $msg = $r ? (string)$r->getMessage() : 'Нет ответа';
                foreach ($r ? (array)$r->getFieldErrors() : [] as $e) $msg .= '; '.$e->field.': '.$e->message;
                throw new AgentException('PROCESSOR_ERROR',$msg,422);
            }
            $id = $create ? (int)(((array)$r->getObject())['id'] ?? 0) : $p['id'];
            if (!$id) throw new AgentException('UNKNOWN','Проверьте каталог, не повторяйте автоматически',500);
            return ['id'=>$id,'verify_with'=>'get_product'];
        } finally {
            if ($m->context && $m->context->get('key') !== $ctx) $m->switchContext($ctx);
            $m->user = $old;
        }
    }
    private function find(int $id)
    {
        $item = $this->m->getObject('msProduct',['id'=>$id,'class_key'=>'msProduct','deleted'=>0]);
        if (!$item || !$item->checkPolicy('view') || !$item->getOne('Data')) throw new AgentException('NOT_FOUND','Товар недоступен',404);
        return $item;
    }
    private function card($item): array
    {
        $id = (int)$item->get('id');
        $row = array_merge($item->toArray(),$item->getOne('Data')->toArray());
        $card = array_intersect_key($row,array_flip(array_merge(self::FIELDS,['parent','published','vendor','image','editedon'])));
        $card['id']=$id;
        $card['options']=[];
        $q=$this->m->newQuery('msProductOption',['product_id'=>$id]);
        $q->sortby($this->m->escape('key'),'ASC');
        $q->sortby('value','ASC');
        foreach ($this->m->getIterator('msProductOption',$q) as $opt) {
            $k=$opt->get('key');
            if ($this->m->getCount('msOption',['key'=>$k])) $card['options'][$k][]=$opt->get('value');
        }
        $card['expected_hash']=hash('sha256',serialize($card));
        return $card;
    }
    private function listing(array $p): array
    {
        $m=$this->m;
        $q=$m->newQuery('msProduct');
        $q->innerJoin('msProductData','Data','Data.id = msProduct.id');
        $where=['msProduct.class_key'=>'msProduct','msProduct.deleted'=>0];
        if (isset($p['parent'])) $where['msProduct.parent']=$this->id($p['parent']);
        if (isset($p['article'])) $where['Data.article']=Agent::text($p,'article');
        if (isset($p['query'])) $where['msProduct.pagetitle:LIKE']='%'.Agent::text($p,'query').'%';
        $q->where($where);
        list($limit,$offset)=Agent::page($p,30,100);
        $q->select('msProduct.id,msProduct.pagetitle,msProduct.parent,msProduct.published,Data.article,Data.price');
        $q->sortby('msProduct.id','ASC');
        $q->limit($limit,$offset);
        $items=[];
        foreach ($m->getIterator('msProduct',$q) as $item) {
            if ($item->checkPolicy('view')) $items[]=$item->get(['id','pagetitle','parent','published','article','price']);
        }
        return compact('items','limit','offset');
    }
}
