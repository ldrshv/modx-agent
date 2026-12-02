<?php

namespace ModxAgent;

/**
 * Проверка доступа и выбор действия.
 * Настройки в системных настройках MODX: modx_agent.api_key, modx_agent.allowed_ips, modx_agent.user,
 * modx_agent.allow_write, modx_agent.allow_file_write, modx_agent.allow_processors.
 */
class Agent
{
    private const WRITE_ACTIONS = [
        'create_resource', 'update_resource', 'create_chunk', 'update_chunk',
        'create_file', 'update_file', 'edit_file', 'batch', 'run_processor',
    ];

    private const BATCH_ACTIONS = [
        'create_file', 'update_file', 'edit_file',
        'create_chunk', 'update_chunk',
        'create_resource', 'update_resource',
    ];

    private const FILE_WRITE_ACTIONS = ['create_file', 'update_file', 'edit_file'];
    private const MAX_BATCH_OPS = 20;

    /**
     * Процессоры, которые через агент не запускаются: файловый менеджер (в обход ограничений Files),
     * пользователи и права, пакеты, источники файлов.
     */
    private const DENIED_PROCESSORS = ['browser/', 'security/', 'workspace/', 'source/'];

    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Проверяет ключ и IP. Без настроенного ключа агент закрыт.
     */
    public function authorize(): void
    {
        $expected = trim((string) $this->modx->getOption('modx_agent.api_key', null, ''));

        if ($expected === '') {
            throw new AgentException('UNAUTHORIZED', 'Ключ modx_agent.api_key не настроен', 401);
        }

        $token = $this->bearerToken();

        if ($token === null || !hash_equals($expected, $token)) {
            throw new AgentException('UNAUTHORIZED', 'Неверный ключ доступа', 401);
        }

        $allowed = array_filter(array_map(
            'trim',
            explode(',', (string) $this->modx->getOption('modx_agent.allowed_ips', null, ''))
        ));

        if ($allowed !== [] && !in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $allowed, true)) {
            throw new AgentException('FORBIDDEN_IP', 'Доступ с этого IP запрещён', 403);
        }
    }

    public function run(string $action, array $params): array
    {
        if (in_array($action, self::WRITE_ACTIONS, true)) {
            $this->assertWritable();
        }

        switch ($action) {
            case 'ping':
                return $this->ping();
            case 'list_resources':
                return (new Resources($this->modx))->all($params);
            case 'get_resource':
                return (new Resources($this->modx))->one($params);
            case 'create_resource':
                return (new Resources($this->modx))->create($params);
            case 'update_resource':
                return (new Resources($this->modx))->update($params);
            case 'list_chunks':
                return (new Elements($this->modx))->all('chunk', $params);
            case 'get_chunk':
                return (new Elements($this->modx))->one('chunk', $params);
            case 'create_chunk':
                return (new Elements($this->modx))->createChunk($params);
            case 'update_chunk':
                return (new Elements($this->modx))->updateChunk($params);
            case 'list_templates':
                return (new Elements($this->modx))->all('template', $params);
            case 'get_template':
                return (new Elements($this->modx))->one('template', $params);
            case 'list_tvs':
                return (new Elements($this->modx))->all('tv', $params);
            case 'get_tv':
                return (new Elements($this->modx))->one('tv', $params);
            case 'list_files':
                return (new Files())->all($params);
            case 'get_file':
                return (new Files())->one($params);
            case 'get_files':
                return (new Files())->many($params);
            case 'search_files':
                return (new Files())->search($params);
            case 'create_file':
                return $this->writeFile($params, 'create');
            case 'update_file':
                return $this->writeFile($params, 'update');
            case 'edit_file':
                return $this->writeFile($params, 'edit');
            case 'batch':
                return $this->batch($params);
            case 'run_processor':
                return $this->runProcessor($params);
        }

        throw new AgentException('UNKNOWN_ACTION', 'Неизвестное действие', 404);
    }

    /**
     * Строковый параметр запроса. Массивы и объекты считаются пустым значением.
     */
    public static function text(array $params, string $key): string
    {
        return isset($params[$key]) && is_scalar($params[$key]) ? trim((string) $params[$key]) : '';
    }

    /**
     * Числовой параметр запроса или null, если не передан.
     */
    public static function number(array $params, string $key): ?int
    {
        return isset($params[$key]) && is_numeric($params[$key]) ? (int) $params[$key] : null;
    }

    /**
     * Параметры limit и offset с ограничением сверху.
     *
     * @return int[] [limit, offset]
     */
    public static function page(array $params, int $default, int $max): array
    {
        $limit = self::number($params, 'limit');
        $offset = self::number($params, 'offset');

        return [
            max(1, min($max, $limit === null ? $default : $limit)),
            max(0, $offset === null ? 0 : $offset),
        ];
    }

    /**
     * Параметр fields для записи: только разрешённые поля, только простые значения.
     *
     * @param string[] $allowed
     */
    public static function fields(array $params, array $allowed): array
    {
        $fields = $params['fields'] ?? null;

        if (!is_array($fields) || $fields === []) {
            throw new AgentException('BAD_REQUEST', 'Нужен непустой объект fields', 400);
        }

        $unknown = array_diff(array_keys($fields), $allowed);

        if ($unknown !== []) {
            throw new AgentException('BAD_REQUEST', 'Эти поля менять нельзя: ' . implode(', ', $unknown), 400);
        }

        foreach ($fields as $value) {
            if (!is_scalar($value)) {
                throw new AgentException('BAD_REQUEST', 'Значения полей должны быть строками, числами или true/false', 400);
            }
        }

        return $fields;
    }

    /**
     * Запись разрешена только запросом POST и только при modx_agent.allow_write = Да.
     */
    private function assertWritable(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            throw new AgentException('METHOD_NOT_ALLOWED', 'Запись только запросом POST', 405);
        }

        if (!$this->modx->getOption('modx_agent.allow_write', null, false)) {
            throw new AgentException('WRITE_DISABLED', 'Запись выключена: modx_agent.allow_write', 403);
        }
    }

    /**
     * Создание или изменение файла (create, update, edit). Нужен отдельный выключатель modx_agent.allow_file_write.
     * Параметр clear_cache сбрасывает кеш MODX после записи.
     */
    private function writeFile(array $params, string $method): array
    {
        if (!$this->modx->getOption('modx_agent.allow_file_write', null, false)) {
            throw new AgentException('FILE_WRITE_DISABLED', 'Запись файлов выключена: modx_agent.allow_file_write', 403);
        }

        $files = new Files();

        if ($method === 'create') {
            $result = $files->create($params);
        } elseif ($method === 'edit') {
            $result = $files->edit($params);
        } else {
            $result = $files->update($params);
        }

        $result['cache_cleared'] = false;

        if (!empty($params['clear_cache'])) {
            $this->modx->getCacheManager()->refresh();
            $result['cache_cleared'] = true;
        }

        return $result;
    }

    /**
     * Пакетное выполнение нескольких операций записи (файлы, чанки, ресурсы) за один запрос.
     * Параметры: operations (массив до 20 операций с полем action), clear_cache (сбросить кеш один раз в конце).
     */
    private function batch(array $params): array
    {
        $operations = $params['operations'] ?? null;

        if (!is_array($operations) || $operations === []) {
            throw new AgentException('BAD_REQUEST', 'Нужен непустой массив operations', 400);
        }

        if (count($operations) > self::MAX_BATCH_OPS) {
            throw new AgentException('BAD_REQUEST', 'В одном пакете не больше ' . self::MAX_BATCH_OPS . ' операций', 400);
        }

        $needsFileWrite = false;

        foreach ($operations as $index => $op) {
            if (!is_array($op)) {
                throw new AgentException('BAD_REQUEST', 'Операция #' . ($index + 1) . ' должна быть объектом', 400);
            }

            $opAction = self::text($op, 'action');

            if (!in_array($opAction, self::BATCH_ACTIONS, true)) {
                throw new AgentException('BAD_REQUEST', 'Операция #' . ($index + 1) . ': недопустимое действие ' . $opAction, 400);
            }

            if (in_array($opAction, self::FILE_WRITE_ACTIONS, true)) {
                $needsFileWrite = true;
            }
        }

        if ($needsFileWrite && !$this->modx->getOption('modx_agent.allow_file_write', null, false)) {
            throw new AgentException('FILE_WRITE_DISABLED', 'Запись файлов выключена: modx_agent.allow_file_write', 403);
        }

        $files = new Files();
        $elements = new Elements($this->modx);
        $resources = new Resources($this->modx);
        $results = [];

        foreach ($operations as $index => $op) {
            $opAction = self::text($op, 'action');

            try {
                switch ($opAction) {
                    case 'create_file':
                        $data = $files->create($op);
                        break;
                    case 'update_file':
                        $data = $files->update($op);
                        break;
                    case 'edit_file':
                        $data = $files->edit($op);
                        break;
                    case 'create_chunk':
                        $data = $elements->createChunk($op);
                        break;
                    case 'update_chunk':
                        $data = $elements->updateChunk($op);
                        break;
                    case 'create_resource':
                        $data = $resources->create($op);
                        break;
                    case 'update_resource':
                        $data = $resources->update($op);
                        break;
                    default:
                        throw new AgentException('BAD_REQUEST', 'Неизвестное действие ' . $opAction, 400);
                }

                $results[] = ['index' => $index, 'action' => $opAction, 'ok' => true, 'data' => $data];
            } catch (AgentException $exception) {
                $results[] = [
                    'index' => $index,
                    'action' => $opAction,
                    'ok' => false,
                    'error' => ['code' => $exception->getErrorCode(), 'message' => $exception->getMessage()],
                ];
            }
        }

        $cacheCleared = false;

        if (!empty($params['clear_cache'])) {
            $this->modx->getCacheManager()->refresh();
            $cacheCleared = true;
        }

        return [
            'count' => count($results),
            'cache_cleared' => $cacheCleared,
            'results' => $results,
        ];
    }

    /**
     * Запуск процессора ядра MODX от имени modx_agent.user: то же, что делает админка.
     * Нужен отдельный выключатель modx_agent.allow_processors. Границы задают права пользователя.
     * Параметры: processor (например element/template/update), data (объект с параметрами процессора).
     */
    private function runProcessor(array $params): array
    {
        if (!$this->modx->getOption('modx_agent.allow_processors', null, false)) {
            throw new AgentException('PROCESSORS_DISABLED', 'Процессоры выключены: modx_agent.allow_processors', 403);
        }

        $processor = trim(self::text($params, 'processor'), '/');

        if (preg_match('#^[a-z0-9_]+(/[a-z0-9_]+)+$#', $processor) !== 1) {
            throw new AgentException('BAD_REQUEST', 'Нужен processor вида element/template/update', 400);
        }

        foreach (self::DENIED_PROCESSORS as $prefix) {
            if (strpos($processor, $prefix) === 0) {
                throw new AgentException('FORBIDDEN_PROCESSOR', 'Этот раздел процессоров закрыт: ' . $prefix, 403);
            }
        }

        $data = $params['data'] ?? [];

        if (!is_array($data)) {
            throw new AgentException('BAD_REQUEST', 'data должен быть объектом', 400);
        }

        // Настройки самого агента (ключ, выключатели) через агент не меняются
        if (strpos($processor, 'setting') !== false && stripos((string) json_encode($data), 'modx_agent.') !== false) {
            throw new AgentException('FORBIDDEN_PROCESSOR', 'Настройки modx_agent.* меняются только в админке', 403);
        }

        return [
            'processor' => $processor,
            'response' => (new Writer($this->modx))->full($processor, $data),
        ];
    }

    /**
     * Проверка связи: версии агента, MODX и PHP, что включено. Содержимое сайта не читает.
     */
    private function ping(): array
    {
        $version = (array) $this->modx->getVersionData();
        $write = (bool) $this->modx->getOption('modx_agent.allow_write', null, false);

        return [
            'agent' => MODX_AGENT,
            'modx' => (string) ($version['full_version'] ?? ''),
            'php' => PHP_VERSION,
            'time' => date('c'),
            'write' => $write,
            'file_write' => $write && (bool) $this->modx->getOption('modx_agent.allow_file_write', null, false),
            'processors' => $write && (bool) $this->modx->getOption('modx_agent.allow_processors', null, false),
        ];
    }

    private function bearerToken(): ?string
    {
        $header = '';

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key])) {
                $header = (string) $_SERVER[$key];
                break;
            }
        }

        if ($header === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }

        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches) !== 1) {
            return null;
        }

        return trim($matches[1]);
    }
}
