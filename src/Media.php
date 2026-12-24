<?php
namespace ModxAgent;
final class Media
{
    private $m;
    private $path;
    private $access;
    public function __construct(\modX $m, Access $access)
    {
        $this->access = $access;
        $this->m=$m;
        $this->path=rtrim($m->getOption('minishop2.core_path',null,MODX_CORE_PATH.'components/minishop2/'),'/').'/';
    }
    public function actions(): array
    {
        $m=$this->m;
        $shop=is_file($this->path.'model/minishop2/minishop2.class.php');
        $a=$shop?['list_product_images']:[];
        if ($this->access->allows('content.write')) {
            $a[]='set_tv_value';
            if ($this->access->allows('images.upload') && function_exists('imagecreatefromstring')) {
                $a[]='upload_image'; $a[]='upload_tv_image';
                if ($shop && is_file($this->path.'processors/mgr/gallery/upload.class.php')) $a[]='upload_product_image';
            }
        }
        return $a;
    }
    private function ensure($ok,$msg='Проверьте параметры')
    {
        if (!$ok) throw new AgentException('MEDIA_ERROR',$msg,422);
    }
    public function run(string $a,array $p): array
    {
        $m=$this->m;
        $this->ensure(in_array($a,$this->actions(),true) && ($_SERVER['REQUEST_METHOD']??'')==='POST');
        $user=$m->getObject('modUser',['username'=>(string)$m->getOption('modx_agent.user',null,''),'active'=>1]);
        $this->ensure($user,'Нет служебного пользователя');
        $old=$m->user; $ctx=$m->context->get('key');
        try {
            $m->user=$user;
            if ($ctx!=='mgr') $m->switchContext('mgr');
            $m->user=$user;
            $this->ensure($m->context->get('key')==='mgr' && $m->hasPermission('view_document'),'Нет доступа');
            if ($a==='upload_image') {
                $this->ensure($m->hasPermission('file_upload'));
                return $this->store($p,$p['directory']??'assets/images/');
            }
            $gallery=in_array($a,['list_product_images','upload_product_image'],true);
            $id=$p[$gallery?'product_id':'resource_id']??0;
            $this->ensure(is_int($id) && $id>0);
            if ($gallery) $this->ensure($m->getService('miniShop2','miniShop2',$this->path.'model/minishop2/'));
            $r=$m->getObject($gallery?'msProduct':'modResource',['id'=>$id,'deleted'=>0]);
            $this->ensure($r && $r->checkPolicy('view') && (!$gallery || $r->get('class_key')==='msProduct'),'Объект недоступен');
            if ($a==='list_product_images') {
                $q=$m->newQuery('msProductFile',['product_id'=>$id,'parent'=>0,'type'=>'image']);
                $q->sortby('rank','ASC'); $rows=[];
                foreach ($m->getIterator('msProductFile',$q) as $f) $rows[]=$f->get(['id','url','rank','name','description']);
                return ['items'=>$rows,'main'=>$r->get('image')];
            }
            $this->ensure($r->checkPolicy('save') && $m->hasPermission('edit_document'),'Нет права записи');
            if ($gallery) return $this->gallery($id,$p);
            $tv=$m->getObject('modTemplateVar',['name'=>Agent::text($p,'tv')]);
            $this->ensure($tv && $tv->checkPolicy('save') && $m->hasPermission('edit_tv') && $m->getCount('modTemplateVarTemplate',['tmplvarid'=>$tv->get('id'),'templateid'=>$r->get('template')]),'Проверьте TV, привязку и права');
            $type=$tv->get('type');
            $read=function()use($m,$tv,$id){
                $row=$m->getObject('modTemplateVarResource',['contentid'=>$id,'tmplvarid'=>$tv->get('id')]);
                return $row?(string)$row->get('value'):'';
            };
            $before=$read();
            $this->ensure(($p['expected_value']??null)===$before,'TV изменена или нет явного значения: перечитайте ресурс');
            $file=[];
            if ($a==='upload_tv_image') {
                $this->ensure(in_array($type,['image','mixedimage'],true) && $m->hasPermission('file_upload'));
                $source=$tv->getSource($r->get('context_key'));
                $this->ensure($source instanceof \modFileMediaSource && $source->initialize() && $source->checkPolicy('create'),'Нужен локальный Media Source с правом создания');
                $base=realpath($source->getBasePath());
                $root=realpath(MODX_BASE_PATH);
                $this->ensure($base && ($base===$root || strpos($base,$root.'/assets/images/')===0 || $base===$root.'/assets/images'),'Неподдерживаемый корень Media Source');
                $dir=$base===$root?'assets/images/':substr($base,strlen($root)+1).'/';
                $props=$source->getPropertyList();
                $file=$this->store($p,$dir,$props);
                $v=substr($root.'/'.$file['path'],strlen($base)+1);
            } else {
                $v=$p['value']??null;
                $this->ensure(is_string($v) && in_array($type,['text','textarea','migx'],true) && !preg_match('/^\s*@/',$v));
                if ($type==='migx') {
                    $rows=json_decode($v);
                    $this->ensure(is_array($rows),'Ожидается JSON-массив');
                    $ids=[];
                    foreach ($rows as $row) {
                        $this->ensure(is_object($row) && isset($row->MIGX_id) && ctype_digit((string)$row->MIGX_id) && !isset($ids[$row->MIGX_id]),'Нужны уникальные MIGX_id');
                        $ids[$row->MIGX_id]=true;
                    }
                }
            }
            $this->ensure($read()===$before && $r->setTVValue($tv->get('name'),$v) && $read()===$v,'Проверьте TV и файлы вручную, не повторяйте автоматически');
            $r->clearCache();
            return $file+['resource_id'=>$id,'tv'=>$tv->get('name'),'before'=>$before,'value'=>$v];
        } finally {
            if ($m->context && $m->context->get('key')!==$ctx) $m->switchContext($ctx);
            $m->user=$old;
        }
    }
    private function memoryFor(float $bytes): void
    {
        $limit=trim((string)ini_get('memory_limit'));
        if ($limit==='-1') return;
        if (!preg_match('/^(\d+)\s*([KMG]?)$/iD',$limit,$m)) {
            throw new AgentException('CONFIG_ERROR','Не удалось определить memory_limit',500);
        }
        $units=[''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824];
        $available=(float)$m[1]*$units[strtoupper($m[2])]-memory_get_usage(true);
        if ($bytes > $available*0.8) {
            throw new AgentException('IMAGE_MEMORY','Недостаточно памяти для обработки изображения',503);
        }
    }
    private function image(array $p): array
    {
        $b=$p['image_base64']??'';
        $this->ensure(is_string($b) && $b!=='','Нужно изображение в Base64');
        $this->memoryFor(strlen($b));
        $raw=base64_decode($b,true);
        $this->ensure($raw!==false && $raw!=='','Некорректный Base64');
        $i=@getimagesizefromstring($raw);
        $ext=[1=>'gif',2=>'jpg',3=>'png',18=>'webp'][$i[2]??0]??'';
        $this->ensure($ext && $i[0]>0 && $i[1]>0,'Неподдерживаемое изображение');
        $this->memoryFor(8.0*$i[0]*$i[1]+strlen($raw));
        $image=@imagecreatefromstring($raw);
        $this->ensure($image!==false,'Ошибка декодирования изображения');
        unset($image);
        $stem=pathinfo(Agent::text($p,'filename'),PATHINFO_FILENAME) ?: 'img-'.bin2hex(random_bytes(8));
        $this->ensure(preg_match('/^[a-z0-9_-]{1,96}$/iD',$stem),'Имя: латиница, цифры, дефис, подчёркивание');
        return [$raw,$stem.'.'.$ext,$ext];
    }
    private function store(array $p,string $dir,array $props=[]): array
    {
        list($raw,$name,$ext)=$this->image($p);
        foreach (['allowedFileTypes','imageExtensions'] as $k) if (!empty($props[$k])) $this->ensure(in_array($ext,array_map('trim',explode(',',strtolower($props[$k]))),true));
        $dir=rtrim($dir,'/').'/';
        $this->ensure(preg_match('~^assets/images/(?:[a-z0-9_-]+/)*$~iD',$dir));
        $d=realpath(MODX_BASE_PATH);
        foreach (explode('/',rtrim($dir,'/')) as $part) {
            $d.='/'.$part;
            $this->ensure(!is_link($d) && (is_dir($d) || mkdir($d,0755)) && realpath($d)===$d,'Недоступная директория');
        }
        $f=@fopen($d.'/'.$name,'xb');
        $this->ensure($f,'Файл существует или нет прав');
        $size=fwrite($f,$raw); fclose($f);
        if ($size!==strlen($raw)) { unlink($d.'/'.$name); $this->ensure(false,'Неполная запись'); }
        return ['path'=>$dir.$name,'size'=>$size];
    }
    private function gallery(int $id,array $p): array
    {
        $this->ensure($this->m->hasPermission('msproductfile_save') && empty($_FILES));
        list($raw,$name)=$this->image($p);
        $dir=sys_get_temp_dir().'/ms-'.bin2hex(random_bytes(12));
        $this->ensure(mkdir($dir,0700));
        $tmp=$dir.'/'.$name;
        try {
            $this->ensure(file_put_contents($tmp,$raw)===strlen($raw));
            $r=$this->m->runProcessor('mgr/gallery/upload',['id'=>$id,'file'=>$tmp,'description'=>Agent::text($p,'description')],['processors_path'=>$this->path.'processors/']);
            $this->ensure($r && !$r->isError(),'Проверьте галерею и миниатюры до повтора');
            $file=(array)$r->getObject();
            return ['product_id'=>$id,'file_id'=>$file['id']??null,'verify_with'=>'list_product_images'];
        } finally { @unlink($tmp); @rmdir($dir); }
    }
}
