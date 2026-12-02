<?php

namespace ModxAgent;

/**
 * Файлы сайта: чтение, поиск, создание и изменение. Только внутри корня сайта, только текстовые типы.
 * Закрыты: скрытые файлы и папки (.git, .env, .htaccess), config.core.php, config.inc.php,
 * папки core/config, core/cache, core/packages.
 * Для записи дополнительно закрыты: папка самого агента, core/model, core/xpdo, manager, connectors.
 */
class Files
{
    private const MAX_SIZE = 524288;
    private const MAX_ENTRIES = 500;
    private const MAX_BATCH_FILES = 20;
    private const MAX_BATCH_BYTES = 1048576;
    private const MAX_SEARCH_MATCHES = 200;
    private const MAX_SEARCH_LINE = 300;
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
     * Содержимое папки.
     * Параметры: path (от корня сайта, пусто — корень), depth (1..4, по умолчанию 1).
     */
    public function all(array $params): array
    {
        $dir = $this->resolve(Agent::text($params, 'path'));

        if (!is_dir($dir)) {
            throw new AgentException('NOT_A_DIRECTORY', 'Это не папка', 400);
        }

        $depth = Agent::number($params, 'depth');
        $maxDepth = max(1, min(4, $depth === null ? 1 : $depth));
        $items = [];
        $truncated = false;

        $this->scanDir($dir, 1, $maxDepth, $items, $truncated);

        return [
            'path' => $this->relative($dir),
            'depth' => $maxDepth,
            'truncated' => $truncated,
            'items' => $items,
        ];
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
     * Чтение нескольких файлов за один запрос.
     * Параметры: paths (массив путей, не больше 20; суммарно не больше 1 МБ).
     * Ошибка по отдельному файлу возвращается в его элементе и не прерывает остальные.
     */
    public function many(array $params): array
    {
        $paths = $params['paths'] ?? null;

        if (!is_array($paths) || $paths === []) {
            throw new AgentException('BAD_REQUEST', 'Нужен непустой массив paths', 400);
        }

        if (count($paths) > self::MAX_BATCH_FILES) {
            throw new AgentException('BAD_REQUEST', 'За один запрос можно прочитать не больше ' . self::MAX_BATCH_FILES . ' файлов', 400);
        }

        $files = [];
        $totalBytes = 0;

        foreach ($paths as $rawPath) {
            $path = is_scalar($rawPath) ? trim((string) $rawPath) : '';

            try {
                $file = $this->textFile(['path' => $path]);
                $content = $this->read($file);
                $size = strlen($content);

                if ($totalBytes + $size > self::MAX_BATCH_BYTES) {
                    throw new AgentException('TOO_LARGE', 'Превышен суммарный лимит ответа (1 МБ)', 413);
                }

                $totalBytes += $size;
                $files[] = [
                    'path' => $this->relative($file),
                    'size' => $size,
                    'modified' => date('c', (int) filemtime($file)),
                    'hash' => sha1($content),
                    'content' => $content,
                ];
            } catch (AgentException $exception) {
                $files[] = [
                    'path' => $path,
                    'error' => ['code' => $exception->getErrorCode(), 'message' => $exception->getMessage()],
                ];
            }
        }

        return ['files' => $files];
    }

    /**
     * Поиск строки по текстовым файлам в папке (аналог grep).
     * Параметры: query (обязателен), path (папка от корня), extensions (массив или строка через запятую),
     * case_sensitive (по умолчанию false), limit (по умолчанию 50, максимум 200).
     */
    public function search(array $params): array
    {
        $query = isset($params['query']) && is_scalar($params['query']) ? (string) $params['query'] : '';

        if ($query === '') {
            throw new AgentException('BAD_REQUEST', 'Нужен непустой query', 400);
        }

        $dir = $this->resolve(Agent::text($params, 'path'));

        if (!is_dir($dir)) {
            throw new AgentException('NOT_A_DIRECTORY', 'Это не папка', 400);
        }

        $extensions = $this->parseExtensions($params['extensions'] ?? null);
        $caseSensitive = !empty($params['case_sensitive']);
        $limitParam = Agent::number($params, 'limit');
        $limit = max(1, min(self::MAX_SEARCH_MATCHES, $limitParam === null ? 50 : $limitParam));

        $matches = [];
        $truncated = false;
        $filesScanned = 0;

        $this->searchDir($dir, $query, $extensions, $caseSensitive, $limit, $matches, $truncated, $filesScanned);

        return [
            'path' => $this->relative($dir),
            'query' => $query,
            'files_scanned' => $filesScanned,
            'truncated' => $truncated,
            'matches' => $matches,
        ];
    }

    /**
     * Создаёт новый текстовый файл. Если файл уже существует — 409 ALREADY_EXISTS.
     * Недостающие родительские папки создаются автоматически.
     * Параметры: path, content.
     */
    public function create(array $params): array
    {
        $rawPath = Agent::text($params, 'path');

        if ($rawPath === '' || strpos($rawPath, "\0") !== false) {
            throw new AgentException('BAD_REQUEST', 'Нужен корректный path', 400);
        }

        if (!isset($params['content']) || !is_string($params['content'])) {
            throw new AgentException('BAD_REQUEST', 'Нужен content (строка)', 400);
        }

        $content = $params['content'];
        $this->assertValidContent($content);

        $normalized = ltrim(str_replace('\\', '/', $rawPath), '/');
        $segments = array_values(array_filter(explode('/', $normalized), 'strlen'));

        if ($segments === []) {
            throw new AgentException('BAD_REQUEST', 'Нужен path файла', 400);
        }

        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..' || $segment[0] === '.') {
                throw new AgentException('FORBIDDEN_PATH', 'Недопустимый сегмент пути: ' . $segment, 403);
            }
        }

        $filename = end($segments);

        if (in_array($filename, self::DENIED_NAMES, true)) {
            throw new AgentException('FORBIDDEN_PATH', 'Создание этого файла закрыто', 403);
        }

        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        if (!in_array($extension, self::TEXT_EXTENSIONS, true)) {
            throw new AgentException('UNSUPPORTED_TYPE', 'С этим типом файла работать нельзя', 415);
        }

        $target = $this->root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);

        if (!$this->allowed($target)) {
            throw new AgentException('FORBIDDEN_PATH', 'Доступ к этому пути закрыт', 403);
        }

        foreach ($this->writeDenied as $denied) {
            if ($target === $denied || strpos($target, $denied . DIRECTORY_SEPARATOR) === 0) {
                throw new AgentException('FORBIDDEN_PATH', 'Запись в эту папку закрыта', 403);
            }
        }

        if (file_exists($target)) {
            throw new AgentException('ALREADY_EXISTS', 'Файл уже существует', 409);
        }

        $dir = dirname($target);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new AgentException('WRITE_FAILED', 'Не удалось создать папку для файла', 500);
        }

        $realDir = realpath($dir);

        if ($realDir === false || !$this->allowed($realDir)) {
            throw new AgentException('FORBIDDEN_PATH', 'Доступ к папке закрыт', 403);
        }

        $finalPath = $realDir . DIRECTORY_SEPARATOR . $filename;
        $this->writeAtomic($finalPath, $content);

        return [
            'path' => $this->relative($finalPath),
            'size' => strlen($content),
            'hash' => sha1($content),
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
        $file = $this->writableFile($params);

        $this->assertValidContent($content);

        // Прежнее содержимое должно читаться: иначе его нечем будет вернуть
        $before = $this->read($file);
        $this->assertExpectedHash($before, $params);
        $this->writeAtomic($file, $content);

        return [
            'path' => $this->relative($file),
            'size' => strlen($content),
            'hash' => sha1($content),
            'before' => ['size' => strlen($before), 'hash' => sha1($before), 'content' => $before],
        ];
    }

    /**
     * Точечная замена фрагмента в существующем файле.
     * Параметры: path, search (непустая строка), replace (строка), replace_all (по умолчанию false),
     * expected_hash (необязательно).
     */
    public function edit(array $params): array
    {
        if (!isset($params['search']) || !is_string($params['search']) || $params['search'] === '') {
            throw new AgentException('BAD_REQUEST', 'Нужна непустая строка search', 400);
        }

        if (!isset($params['replace']) || !is_string($params['replace'])) {
            throw new AgentException('BAD_REQUEST', 'Нужна строка replace', 400);
        }

        $search = $params['search'];
        $replace = $params['replace'];
        $replaceAll = !empty($params['replace_all']);

        $file = $this->writableFile($params);
        $before = $this->read($file);
        $this->assertExpectedHash($before, $params);

        $count = substr_count($before, $search);

        if ($count === 0) {
            throw new AgentException('NOT_FOUND', 'Фрагмент search не найден в файле', 422);
        }

        if ($count > 1 && !$replaceAll) {
            throw new AgentException(
                'AMBIGUOUS',
                'Фрагмент search найден несколько раз (' . $count . '). Уточните контекст или передайте replace_all: true',
                409
            );
        }

        $content = str_replace($search, $replace, $before);
        $this->assertValidContent($content);
        $this->writeAtomic($file, $content);

        return [
            'path' => $this->relative($file),
            'size' => strlen($content),
            'hash' => sha1($content),
            'replacements' => $count,
            'before' => ['size' => strlen($before), 'hash' => sha1($before)],
        ];
    }

    private function scanDir(string $dir, int $level, int $maxDepth, array &$items, bool &$truncated): void
    {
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
                return;
            }

            $isDir = is_dir($full);

            $items[] = [
                'name' => $name,
                'path' => $this->relative($full),
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : (int) filesize($full),
                'modified' => date('c', (int) filemtime($full)),
            ];

            if ($isDir && $level < $maxDepth) {
                $this->scanDir($full, $level + 1, $maxDepth, $items, $truncated);

                if ($truncated) {
                    return;
                }
            }
        }
    }

    private function searchDir(
        string $dir,
        string $query,
        array $extensions,
        bool $caseSensitive,
        int $limit,
        array &$matches,
        bool &$truncated,
        int &$filesScanned
    ): void {
        foreach ((array) scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $full = realpath($dir . DIRECTORY_SEPARATOR . $name);

            if ($full === false || !$this->allowed($full)) {
                continue;
            }

            if (is_dir($full)) {
                $this->searchDir($full, $query, $extensions, $caseSensitive, $limit, $matches, $truncated, $filesScanned);

                if ($truncated) {
                    return;
                }

                continue;
            }

            if (!is_file($full)) {
                continue;
            }

            $extension = strtolower((string) pathinfo($full, PATHINFO_EXTENSION));

            if (!in_array($extension, $extensions, true) || (int) filesize($full) > self::MAX_SIZE) {
                continue;
            }

            $content = @file_get_contents($full);

            if ($content === false || ($content !== '' && preg_match('//u', $content) !== 1)) {
                continue;
            }

            $filesScanned++;

            if (!$this->contains($content, $query, $caseSensitive)) {
                continue;
            }

            $rel = $this->relative($full);
            $lines = preg_split('/\r\n|\r|\n/', $content);

            foreach ($lines as $index => $line) {
                if (!$this->contains($line, $query, $caseSensitive)) {
                    continue;
                }

                if (count($matches) >= $limit) {
                    $truncated = true;
                    return;
                }

                $text = trim($line);

                if (strlen($text) > self::MAX_SEARCH_LINE) {
                    $text = function_exists('mb_substr')
                        ? mb_substr($text, 0, self::MAX_SEARCH_LINE, 'UTF-8') . '...'
                        : substr($text, 0, self::MAX_SEARCH_LINE) . '...';
                }

                $matches[] = [
                    'path' => $rel,
                    'line' => $index + 1,
                    'text' => $text,
                ];
            }
        }
    }

    private function contains(string $haystack, string $needle, bool $caseSensitive): bool
    {
        if ($caseSensitive) {
            return strpos($haystack, $needle) !== false;
        }

        return function_exists('mb_stripos')
            ? mb_stripos($haystack, $needle, 0, 'UTF-8') !== false
            : stripos($haystack, $needle) !== false;
    }

    /**
     * @return string[]
     */
    private function parseExtensions($raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return self::TEXT_EXTENSIONS;
        }

        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $result = [];

        foreach ($list as $item) {
            $ext = ltrim(strtolower(trim((string) $item)), '.');

            if ($ext !== '' && in_array($ext, self::TEXT_EXTENSIONS, true)) {
                $result[] = $ext;
            }
        }

        if ($result === []) {
            throw new AgentException('BAD_REQUEST', 'Нет разрешённых расширений в extensions', 400);
        }

        return array_values(array_unique($result));
    }

    private function writableFile(array $params): string
    {
        $file = $this->textFile($params);

        foreach ($this->writeDenied as $denied) {
            if ($file === $denied || strpos($file, $denied . DIRECTORY_SEPARATOR) === 0) {
                throw new AgentException('FORBIDDEN_PATH', 'Запись в эту папку закрыта', 403);
            }
        }

        if (!is_writable($file)) {
            throw new AgentException('NOT_WRITABLE', 'У PHP нет прав на запись в этот файл', 403);
        }

        return $file;
    }

    private function assertValidContent(string $content): void
    {
        if (strlen($content) > self::MAX_SIZE) {
            throw new AgentException('TOO_LARGE', 'Содержимое больше 512 КБ', 413);
        }

        if ($content !== '' && preg_match('//u', $content) !== 1) {
            throw new AgentException('NOT_TEXT', 'Содержимое не в UTF-8', 415);
        }
    }

    private function assertExpectedHash(string $before, array $params): void
    {
        $expected = strtolower(Agent::text($params, 'expected_hash'));

        if ($expected !== '' && !hash_equals(sha1($before), $expected)) {
            throw new AgentException('CONFLICT', 'Файл изменился после чтения, запись отклонена', 409);
        }
    }

    private function writeAtomic(string $file, string $content): void
    {
        $written = file_put_contents($file, $content, LOCK_EX);

        if ($written === false || $written !== strlen($content)) {
            throw new AgentException('WRITE_FAILED', 'Не удалось записать файл', 500);
        }

        clearstatcache(true, $file);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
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
