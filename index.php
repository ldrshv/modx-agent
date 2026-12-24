<?php
/**
 * modx-agent: единственная точка входа.
 * Папка лежит в корне сайта (/modx-agent/). MODX находится по config.core.php.
 * Роутер, ZoomX и установка через менеджер пакетов не нужны.
 */

define('MODX_AGENT', '0.10.4');
$showAgentTrace = false;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function modx_agent_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function modx_agent_fail(int $status, string $code, string $message): void
{
    modx_agent_respond($status, ['ok' => false, 'error' => ['code' => $code, 'message' => $message]]);
}

function modx_agent_core_config(): ?string
{
    $dir = __DIR__;

    for ($i = 0; $i < 5; $i++) {
        $dir = dirname($dir);

        if (is_file($dir . '/config.core.php')) {
            return $dir . '/config.core.php';
        }
    }

    return null;
}

foreach (['AgentException', 'Agent', 'Writer', 'Resources', 'Elements', 'Files'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

try {
    $coreConfig = modx_agent_core_config();

    if ($coreConfig === null) {
        modx_agent_fail(500, 'MODX_NOT_FOUND', 'Не найден config.core.php');
    }

    require_once $coreConfig;
    require_once MODX_CORE_PATH . 'model/modx/modx.class.php';

    $modx = new modX();
    $modx->initialize('web', ['session_enabled' => false]);

    $agent = new ModxAgent\Agent($modx);
    $agent->authorize();
    $showAgentTrace = (string)$modx->getOption('modx_agent.debug_trace', null, '0') === '1';

    $body = json_decode((string) file_get_contents('php://input'), true);
    $params = array_merge($_GET, is_array($body) ? $body : []);
    $action = ModxAgent\Agent::text($params, 'action');
    require_once __DIR__ . '/src/Access.php';
    require_once __DIR__ . '/src/RequestPolicy.php';
    $access = new ModxAgent\Access(
        $modx->getOption('modx_agent.access', null, 'read'),
        $modx->getOption('modx_agent.connection_access', null, 'read')
    );
    ModxAgent\RequestPolicy::check($access, $action, $params);

    require_once __DIR__ . '/src/Database.php';
    if (in_array($action, ModxAgent\Database::ACTIONS, true)) {
        $data = (new ModxAgent\Database($modx))->run($action, $params);
        modx_agent_respond(200, ['ok' => true, 'data' => $data]);
    }
    require_once __DIR__ . '/src/CodeElements.php';
    if (isset(ModxAgent\CodeElements::ACTIONS[$action])) {
        $data = (new ModxAgent\CodeElements($modx))->run($action, $params);
        modx_agent_respond(200, ['ok' => true, 'data' => $data]);
    }

    require_once __DIR__ . '/src/Products.php';
    $products = new ModxAgent\Products($modx);
    require_once __DIR__ . '/src/Media.php';
    $media = new ModxAgent\Media($modx);
    if (in_array($action,$media->actions(),true)) {
        modx_agent_respond(200,['ok'=>true,'data'=>$media->run($action,$params)]);
    }
    require_once __DIR__ . '/src/Options.php';
    $options = new ModxAgent\Options($modx);
    if (in_array($action, ModxAgent\Options::ACTIONS, true)) {
        $data = $options->run($action, $params);
    } elseif (in_array($action, ModxAgent\Products::ACTIONS, true)) {
        $data = $products->run($action, $params);
        if ($action === 'get_product') {
            $data += $options->available($data);
        }
    } else {
        $data = $agent->run($action, $params);
        if ($action === 'ping') {
            $data['access'] = $access->role();
            foreach (['write'=>'content.write', 'file_write'=>'files.write', 'processors'=>'processors.run'] as $key => $permission) {
                $data[$key] = !empty($data[$key]) && $access->allows($permission);
            }
            $data['minishop2'] = $products->info();
            if ($data['minishop2']['installed']) $data['minishop2']['actions'] = array_merge($data['minishop2']['actions'], ModxAgent\Options::ACTIONS);
            $data['media_actions'] = $media->actions();
        }
    }
    modx_agent_respond(200, ['ok' => true, 'data' => $data]);
} catch (ModxAgent\AgentException $exception) {
    modx_agent_fail($exception->getStatus(), $exception->getErrorCode(), $exception->getMessage());
} catch (Throwable $exception) {
    $id = uniqid('ma-');
    $message = 'Внутренняя ошибка modx-agent [' . $id . ']';
    $safe = static function (string $s): string {
        return substr(preg_replace('/[^A-Za-z0-9_.:>{}-]/', '_', $s), 0, 100);
    };
    $lines = [$safe(get_class($exception)) . ' at ' . $safe(basename($exception->getFile())) . ':' . $exception->getLine()];
    $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', str_replace(dirname(__DIR__), '', $exception->getMessage()));
    $lines[] = 'message: ' . (function_exists('mb_substr') ? mb_substr($text, 0, 300) : substr($text, 0, 300));
    foreach (array_slice($exception->getTrace(), 0, 15) as $i => $frame) {
        $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
        $lines[] = '#' . $i . ' ' . $safe(basename($frame['file'] ?? 'internal')) . ':' . ($frame['line'] ?? 0) . ' ' . $safe($call) . '()';
    }
    $trace = implode("\n", $lines);
    error_log('[modx-agent ' . $id . '] ' . implode(' | ', $lines));
    modx_agent_fail(500, 'SERVER_ERROR', $showAgentTrace ? $message . "\n" . $trace : $message);
}
