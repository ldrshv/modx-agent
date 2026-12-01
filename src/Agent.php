<?php

namespace ModxAgent;

/**
 * Проверка доступа и выбор действия.
 * Настройки в системных настройках MODX:
 * modx_agent.api_key, modx_agent.allowed_ips, modx_agent.allow_write, modx_agent.allow_file_write, modx_agent.user.
 */
class Agent
{
    private const WRITE_ACTIONS = ['create_resource', 'update_resource', 'create_chunk', 'update_chunk', 'update_file'];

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
            case 'update_file':
                return $this->updateFile($params);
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
     * Изменение файла. Нужен ещё и отдельный выключатель modx_agent.allow_file_write:
     * запись PHP-файла позволяет выполнить на сайте любой код.
     * Параметр clear_cache сбрасывает кеш MODX после записи.
     */
    private function updateFile(array $params): array
    {
        if (!$this->modx->getOption('modx_agent.allow_file_write', null, false)) {
            throw new AgentException('FILE_WRITE_DISABLED', 'Запись файлов выключена: modx_agent.allow_file_write', 403);
        }

        $result = (new Files())->update($params);
        $result['cache_cleared'] = false;

        if (!empty($params['clear_cache'])) {
            $this->modx->getCacheManager()->refresh();
            $result['cache_cleared'] = true;
        }

        return $result;
    }

    /**
     * Проверка связи: версии агента, MODX и PHP, включена ли запись. Содержимое сайта не читает.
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
