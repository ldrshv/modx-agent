<?php

namespace ModxAgent;

/**
 * Проверка доступа и действия агента.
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
        }

        throw new AgentException('UNKNOWN_ACTION', 'Неизвестное действие', 404);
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
