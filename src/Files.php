<?php
namespace ModxAgent;

class Files
{
    private const EXT = ['php','tpl','html','htm','css','scss','less','js','ts','vue','json','xml','svg','txt','md','yml','yaml'];
    private $root;
    private $core;
    private $protected = [];

    public function __construct()
    {
        $this->root = defined('MODX_BASE_PATH') ? realpath(MODX_BASE_PATH) : false;
        $this->core = defined('MODX_CORE_PATH') ? realpath(MODX_CORE_PATH) : false;
        foreach ([$this->root, $this->core] as $dir) {
            if (!$dir || !is_dir($dir) || dirname($dir) === $dir) throw new AgentException('SERVER_ERROR','Invalid MODX root',500);
        }
        if ($this->inside($this->root, $this->core)) throw new AgentException('SERVER_ERROR','Invalid root layout',500);
        foreach ([dirname(__DIR__), defined('MODX_MANAGER_PATH') ? MODX_MANAGER_PATH : '', defined('MODX_CONNECTORS_PATH') ? MODX_CONNECTORS_PATH : ''] as $dir) {
            if ($dir !== '' && realpath($dir)) $this->protected[] = realpath($dir);
        }
    }

    private function inside($path, $base): bool
    {
        return $path === $base || strpos($path, $base . DIRECTORY_SEPARATOR) === 0;
    }

    private function relative($path): string
    {
        $core = $this->inside($path, $this->core);
        $tail = str_replace('\\','/',substr($path, strlen($core ? $this->core : $this->root)));
        return $core ? '@core' . $tail : ltrim($tail,'/');
    }

    private function allowed($path): bool
    {
        $name = basename($path);
        if ($name[0] === '.' || in_array(strtolower($name), ['config.core.php','config.inc.php'], true)) return false;
        if (!$this->inside($path, $this->core)) return $this->inside($path, $this->root);
        if ($path === $this->core) return true;
        $first = explode(DIRECTORY_SEPARATOR, substr($path, strlen($this->core)+1))[0];
        return in_array($first, ['app','components'], true);
    }

    private function resolve(string $path, bool $create = false): string
    {
        if (strpos($path, chr(0)) !== false) throw new AgentException('BAD_REQUEST','Invalid path',400);
        $parts = array_values(array_filter(explode('/',str_replace('\\','/',$path)), 'strlen'));
        $first = $parts[0] ?? '';
        $full = $this->root;
        if ($first === '@core' || ($first === 'core' && !file_exists($this->root . '/core'))) {
            $full = $this->core;
            array_shift($parts);
        } elseif ($first === '@base') {
            array_shift($parts);
        }
        foreach ($parts as $part) {
            $full .= DIRECTORY_SEPARATOR . $part;
            if ($part[0] === '.' || is_link($full) || !$this->allowed($full)) throw new AgentException('FORBIDDEN_PATH','Доступ к пути закрыт',403);
        }
        if (!$create && realpath($full) !== $full) throw new AgentException('NOT_FOUND','Путь не найден',404);
        return $full;
    }

    private function children($dir): iterable
    {
        foreach ((array) scandir($dir) as $name) {
            if (!$name || $name[0] === '.') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (!is_link($path) && $this->allowed($path) && realpath($path) === $path) yield $path;
        }
    }

    private function directory(array $params): string
    {
        $dir = $this->resolve(Agent::text($params,'path'));
        if (!is_dir($dir)) throw new AgentException('NOT_A_DIRECTORY','Это не папка',400);
        return $dir;
    }

    private function walk($dir, $depth): iterable
    {
        foreach ($this->children($dir) as $path) {
            yield $path;
            if ($depth > 1 && is_dir($path)) yield from $this->walk($path, $depth-1);
        }
    }

    public function all(array $params): array
    {
        $dir = $this->directory($params);
        $depth = max(1,min(4,Agent::number($params,'depth') ?? 1));
        $items = [];
        $truncated = false;
        foreach ($this->walk($dir,$depth) as $file) {
            if (count($items) >= 500) { $truncated = true; break; }
            $folder = is_dir($file);
            $items[] = ['name'=>basename($file),'path'=>$this->relative($file),'type'=>$folder ? 'dir' : 'file','size'=>$folder ? null : (int) filesize($file),'modified'=>date('c',(int) filemtime($file))];
        }
        return ['path'=>$this->relative($dir),'depth'=>$depth,'truncated'=>$truncated,'items'=>$items];
    }

    private function file(array $params, bool $write = false, bool $create = false): string
    {
        $path = Agent::text($params,'path');
        if ($path === '') throw new AgentException('BAD_REQUEST','Нужен path',400);
        $file = $this->resolve($path,$create);
        if (!$create && !is_file($file)) throw new AgentException('NOT_A_FILE','Это не файл',400);
        if (!in_array(strtolower(pathinfo($file,PATHINFO_EXTENSION)),self::EXT,true)) throw new AgentException('UNSUPPORTED_TYPE','Недопустимый тип файла',415);
        if ($write) {
            foreach ($this->protected as $base) {
                if ($this->inside($file,$base)) throw new AgentException('FORBIDDEN_PATH','Запись закрыта',403);
            }
            if (!$create && !is_writable($file)) throw new AgentException('NOT_WRITABLE','Нет прав записи',403);
        }
        return $file;
    }

    private function valid($content): void
    {
        if (!is_string($content)) throw new AgentException('BAD_REQUEST','Нужен content (строка)',400);
        if (preg_match('//u',$content) !== 1) throw new AgentException('NOT_TEXT','Содержимое не в UTF-8',415);
    }

    private function read($file): string
    {
        $content = file_get_contents($file);
        if ($content === false) throw new AgentException('READ_FAILED','Не удалось прочитать файл',500);
        $this->valid($content);
        return $content;
    }

    private function meta($content): array
    {
        return ['size'=>strlen($content),'hash'=>sha1($content)];
    }

    public function one(array $params): array
    {
        $file = $this->file($params);
        $content = $this->read($file);
        return ['path'=>$this->relative($file),'modified'=>date('c',(int) filemtime($file)),'content'=>$content] + $this->meta($content);
    }

    public function many(array $params): array
    {
        $paths = $params['paths'] ?? null;
        if (!is_array($paths) || !$paths || count($paths)>20) throw new AgentException('BAD_REQUEST','Нужно от 1 до 20 путей',400);
        $files = [];
        foreach ($paths as $raw) {
            $path = is_scalar($raw) ? trim((string)$raw) : '';
            try { $files[] = $this->one(['path'=>$path]); }
            catch (AgentException $e) { $files[] = ['path'=>$path,'error'=>['code'=>$e->getErrorCode(),'message'=>$e->getMessage()]]; }
        }
        return ['files'=>$files];
    }

    public function search(array $params): array
    {
        $query = is_scalar($params['query'] ?? null) ? (string)$params['query'] : '';
        if ($query === '') throw new AgentException('BAD_REQUEST','Нужен query',400);
        $dir = $this->directory($params);
        $raw = $params['extensions'] ?? null;
        $ext = self::EXT;
        if ($raw !== null && $raw !== '' && $raw !== []) {
            $ext = [];
            foreach (is_array($raw) ? $raw : explode(',',(string)$raw) as $item) {
                $key = ltrim(strtolower(trim((string)$item)),'.');
                if (in_array($key,self::EXT,true)) $ext[] = $key;
            }
            if (!$ext) throw new AgentException('BAD_REQUEST','Нет разрешённых расширений',400);
        }
        $limit = max(1,min(200,Agent::number($params,'limit') ?? 50));
        $find = !empty($params['case_sensitive']) ? 'strpos' : (function_exists('mb_stripos') ? 'mb_stripos' : 'stripos');
        $matches = [];
        $scanned = 0;
        $truncated = false;
        foreach ($this->walk($dir,PHP_INT_MAX) as $file) {
            if (!is_file($file) || !in_array(strtolower(pathinfo($file,PATHINFO_EXTENSION)),$ext,true)) continue;
            $content = @file_get_contents($file);
            if ($content === false || preg_match('//u',$content) !== 1) continue;
            $scanned++;
            if ($find($content,$query) === false) continue;
            foreach (preg_split('/\r\n|\r|\n/',$content) as $index=>$line) {
                if ($find($line,$query) === false) continue;
                if (count($matches) >= $limit) { $truncated = true; break 2; }
                $text = trim($line);
                if (strlen($text)>300) $text = (function_exists('mb_substr') ? mb_substr($text,0,300,'UTF-8') : substr($text,0,300)) . '...';
                $matches[] = ['path'=>$this->relative($file),'line'=>$index+1,'text'=>$text];
            }
        }
        return ['path'=>$this->relative($dir),'query'=>$query,'files_scanned'=>$scanned,'truncated'=>$truncated,'matches'=>$matches];
    }

    private function save($file,$content,$create): array
    {
        $this->valid($content);
        if ($create) {
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)) throw new AgentException('WRITE_FAILED','Ошибка создания папки',500);
            if (realpath($dir) !== $dir) throw new AgentException('FORBIDDEN_PATH','Invalid directory',403);
            $handle = @fopen($file,'xb');
            if (!$handle) {
                if (file_exists($file)) throw new AgentException('ALREADY_EXISTS','Файл уже существует',409);
                throw new AgentException('WRITE_FAILED','Ошибка создания файла',500);
            }
            try { $written = fwrite($handle,$content); } finally { fclose($handle); }
        } else {
            $written = file_put_contents($file,$content,LOCK_EX);
        }
        if ($written !== strlen($content)) throw new AgentException('WRITE_FAILED','Ошибка записи',500);
        clearstatcache(true,$file);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($file,true);
        return ['path'=>$this->relative($file)] + $this->meta($content);
    }

    public function create(array $params): array
    {
        return $this->save($this->file($params,true,true),$params['content'] ?? null,true);
    }

    private function previous($file,$params): string
    {
        $before = $this->read($file);
        $hash = strtolower(Agent::text($params,'expected_hash'));
        if ($hash !== '' && !hash_equals(sha1($before),$hash)) throw new AgentException('CONFLICT','Файл изменился после чтения',409);
        return $before;
    }

    public function update(array $params): array
    {
        $file = $this->file($params,true);
        $before = $this->previous($file,$params);
        return $this->save($file,$params['content'] ?? null,false) + ['before'=>$this->meta($before) + ['content'=>$before]];
    }

    public function edit(array $params): array
    {
        $search = $params['search'] ?? null;
        $replace = $params['replace'] ?? null;
        if (!is_string($search) || $search === '' || !is_string($replace)) throw new AgentException('BAD_REQUEST','Нужны search и replace',400);
        $file = $this->file($params,true);
        $before = $this->previous($file,$params);
        $count = substr_count($before,$search);
        if (!$count) throw new AgentException('NOT_FOUND','Фрагмент не найден',422);
        if ($count>1 && empty($params['replace_all'])) throw new AgentException('AMBIGUOUS','Несколько совпадений: '.$count,409);
        return $this->save($file,str_replace($search,$replace,$before),false) + ['replacements'=>$count,'before'=>$this->meta($before)];
    }
}
