<?php

namespace ModxAgent;

/**
 * Проверка доступа и выбор действия. Все действия только читают.
 * Настройки в системных настройках MODX: modx_agent.api_key, modx_agent.allowed_ips.
 */
class Agent
{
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
        switch ($action) {
            case 'ping':
                return $this->ping();
            case 'list_resources':
                return (new Resources($this->modx))->all($params);
            case 'get_resource':
                return (new Resources($this->modx))->one($params);
            case 'list_chunks':
                return (new Elements($this->modx))->all('chunk', $params);
            case 'get_chunk':
                return (new Elements($this->modx))->one('chunk', $params);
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
     * Проверка связи: версии агента, MODX и PHP. Содержимое сайта не читает.
     */
    private function ping(): array
    {
        $version = (array) $this->modx->getVersionData();

        return [
            'agent' => MODX_AGENT,
            'modx' => (string) ($version['full_version'] ?? ''),
            'php' => PHP_VERSION,
            'time' => date('c'),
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
