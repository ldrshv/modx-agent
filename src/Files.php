<?php

namespace ModxAgent;

/**
 * Файлы сайта: чтение и изменение. Только внутри корня сайта, только текстовые типы.
 * Закрыты: скрытые файлы и папки (.git, .env, .htaccess), config.core.php, config.inc.php,
 * папки core/config, core/cache, core/packages.
 * Для записи дополнительно закрыты: папка самого агента, core/model, core/xpdo, manager, connectors.
 */
class Files
{
    private const MAX_SIZE = 524288;
    private const MAX_ENTRIES = 500;
    private const DENIED_NAMES = ['config.core.php', 'config.inc.php'];
    private const TEXT_EXTENSIONS = [
        'php', 'tpl', 'html', 'htm', 'css', 'scss', 'less', 'js', 'ts', 'vue',
        'json', 'xml', 'svg', 'txt', 'md', 'yml', 'yaml',
    ];

    /** @var string */
    private $root;

    /** @var string[] */
    private $denied = [];

    /** @var string[] */
    private $writeDenied = [];

    public function __construct()
    {
        $root = defined('MODX_BASE_PATH') ? realpath(MODX_BASE_PATH) : false;

        if ($root === false) {
            throw new AgentException('SERVER_ERROR', 'Не определён корень сайта', 500);
        }

        $this->root = rtrim($root, DIRECTORY_SEPARATOR);

        foreach (['config', 'cache', 'packages'] as $dir) {
            $path = realpath(MODX_CORE_PATH . $dir);

            if ($path !== false) {
                $this->denied[] = $path;
            }
        }

        $writeDenied = [
            dirname(__DIR__),
            MODX_CORE_PATH . 'model',
            MODX_CORE_PATH . 'xpdo',
            defined('MODX_MANAGER_PATH') ? MODX_MANAGER_PATH : '',
            defined('MODX_CONNECTORS_PATH') ? MODX_CONNECTORS_PATH : '',
        ];

        foreach ($writeDenied as $dir) {
            $path = $dir !== '' ? realpath($dir) : false;

            if ($path !== false) {
                $this->writeDenied[] = $path;
            }
        }
    }

    /**
     * Содержимое папки, без вложенных.
     * Параметры: path (от корня сайта, пусто — корень).
     */
    public function all(array $params): array
    {
        $dir = $this->resolve(Agent::text($params, 'path'));

        if (!is_dir($dir)) {
            throw new AgentException('NOT_A_DIRECTORY', 'Это не папка', 400);
        }

        $items = [];
        $truncated = false;

        foreach ((array) scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $full = realpath($dir . DIRECTORY_SEPARATOR . $name);

            if ($full === false || !$this->allowed($full)) {
                continue;
            }

            if (count($items) >= self::MAX_ENTRIES) {
                $truncated = true;
                break;
            }

            $isDir = is_dir($full);

            $items[] = [
                'name' => $name,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : (int) filesize($full),
                'modified' => date('c', (int) filemtime($full)),
            ];
        }

        return ['path' => $this->relative($dir), 'truncated' => $truncated, 'items' => $items];
    }

    /**
     * Текст одного файла и его hash (sha1) для проверки перед записью.
     * Параметры: path (от корня сайта).
     */
    public function one(array $params): array
    {
        $file = $this->textFile($params);
        $content = $this->read($file);

        return [
            'path' => $this->relative($file),
            'size' => strlen($content),
            'modified' => date('c', (int) filemtime($file)),
            'hash' => sha1($content),
            'content' => $content,
        ];
    }

    /**
     * Заменяет содержимое существующего файла. Новые файлы не создаёт, ничего не удаляет.
     * Параметры: path, content, expected_hash (необязательно: hash из get_file; если файл
     * с тех пор изменился, запись отклоняется).
     * В ответе before — прежнее содержимое: копий на сайте агент не хранит.
     */
    public function update(array $params): array
    {
        if (!isset($params['content']) || !is_string($params['content'])) {
            throw new AgentException('BAD_REQUEST', 'Нужен content (строка)', 400);
        }

        $content = $params['content'];
        $file = $this->textFile($params);

        foreach ($this->writeDenied as $denied) {
            if ($file === $denied || strpos($file, $denied . DIRECTORY_SEPARATOR) === 0) {
                throw new AgentException('FORBIDDEN_PATH', 'Запись в эту папку закрыта', 403);
            }
        }

        if (strlen($content) > self::MAX_SIZE) {
            throw new AgentException('TOO_LARGE', 'Содержимое больше 512 КБ', 413);
        }

        if ($content !== '' && preg_match('//u', $content) !== 1) {
            throw new AgentException('NOT_TEXT', 'Содержимое не в UTF-8', 415);
        }

        if (!is_writable($file)) {
            throw new AgentException('NOT_WRITABLE', 'У PHP нет прав на запись в этот файл', 403);
        }

        // Прежнее содержимое должно читаться: иначе его нечем будет вернуть
        $before = $this->read($file);
        $expected = strtolower(Agent::text($params, 'expected_hash'));

        if ($expected !== '' && !hash_equals(sha1($before), $expected)) {
            throw new AgentException('CONFLICT', 'Файл изменился после чтения, запись отклонена', 409);
        }

        $written = file_put_contents($file, $content, LOCK_EX);

        if ($written === false || $written !== strlen($content)) {
            throw new AgentException('WRITE_FAILED', 'Не удалось записать файл', 500);
        }

        clearstatcache(true, $file);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return [
            'path' => $this->relative($file),
            'size' => strlen($content),
            'hash' => sha1($content),
            'before' => ['size' => strlen($before), 'hash' => sha1($before), 'content' => $before],
        ];
    }

    /**
     * Существующий файл разрешённого текстового типа по параметру path.
     */
    private function textFile(array $params): string
    {
        $path = Agent::text($params, 'path');

        if ($path === '') {
            throw new AgentException('BAD_REQUEST', 'Нужен path', 400);
        }

        $file = $this->resolve($path);

        if (!is_file($file)) {
            throw new AgentException('NOT_A_FILE', 'Это не файл', 400);
        }

        $extension = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));

        if (!in_array($extension, self::TEXT_EXTENSIONS, true)) {
            throw new AgentException('UNSUPPORTED_TYPE', 'С этим типом файла работать нельзя', 415);
        }

        return $file;
    }

    /**
     * Содержимое файла: не больше 512 КБ и только UTF-8.
     */
    private function read(string $file): string
    {
        if ((int) filesize($file) > self::MAX_SIZE) {
            throw new AgentException('TOO_LARGE', 'Файл больше 512 КБ', 413);
        }

        $content = file_get_contents($file);

        if ($content === false) {
            throw new AgentException('READ_FAILED', 'Не удалось прочитать файл', 500);
        }

        if ($content !== '' && preg_match('//u', $content) !== 1) {
            throw new AgentException('NOT_TEXT', 'Файл не в UTF-8', 415);
        }

        return $content;
    }

    /**
     * Полный путь по пути от корня сайта. Символические ссылки раскрываются до проверки.
     */
    private function resolve(string $path): string
    {
        if (strpos($path, "\0") !== false) {
            throw new AgentException('BAD_REQUEST', 'Недопустимый путь', 400);
        }

        $full = realpath($this->root . '/' . ltrim(str_replace('\\', '/', $path), '/'));

        if ($full === false) {
            throw new AgentException('NOT_FOUND', 'Путь не найден', 404);
        }

        if (!$this->allowed($full)) {
            throw new AgentException('FORBIDDEN_PATH', 'Доступ к этому пути закрыт', 403);
        }

        return $full;
    }

    private function allowed(string $full): bool
    {
        if ($full !== $this->root && strpos($full, $this->root . DIRECTORY_SEPARATOR) !== 0) {
            return false;
        }

        foreach (explode(DIRECTORY_SEPARATOR, substr($full, strlen($this->root))) as $segment) {
            if ($segment !== '' && $segment[0] === '.') {
                return false;
            }
        }

        if (in_array(basename($full), self::DENIED_NAMES, true)) {
            return false;
        }

        foreach ($this->denied as $denied) {
            if ($full === $denied || strpos($full, $denied . DIRECTORY_SEPARATOR) === 0) {
                return false;
            }
        }

        return true;
    }

    private function relative(string $full): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', ltrim(substr($full, strlen($this->root)), DIRECTORY_SEPARATOR));
    }
}
