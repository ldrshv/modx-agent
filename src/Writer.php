<?php

namespace ModxAgent;

/**
 * Запуск штатных процессоров MODX от имени пользователя modx_agent.user в контексте mgr.
 * Процессоры сами проверяют права, вызывают события плагинов и сбрасывают кеш.
 * Способ перенесён из ai-editor (ProcessorRunner).
 */
class Writer
{
    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Выполняет процессор и возвращает его объект (для создания и изменения).
     */
    public function run(string $action, array $data): array
    {
        return (array) $this->execute($action, $data)->getObject();
    }

    /**
     * Выполняет процессор и возвращает его ответ целиком (для списков и произвольных процессоров).
     */
    public function full(string $action, array $data): array
    {
        $response = $this->execute($action, $data)->getResponse();

        return is_array($response) ? $response : ['output' => (string) $response];
    }

    /**
     * При ошибке процессора бросает AgentException.
     * Пользователь и контекст запроса возвращаются в любом случае.
     *
     * @return \modProcessorResponse
     */
    private function execute(string $action, array $data)
    {
        $user = $this->user();
        $previousUser = $this->modx->user;
        $previousContext = $this->modx->context ? (string) $this->modx->context->get('key') : 'web';

        // До переключения: switchContext() проверяет право load на mgr от текущего пользователя
        $this->modx->user = $user;

        if ($previousContext !== 'mgr') {
            $this->modx->switchContext('mgr');
        }

        // После переключения: MODX подставляет пользователя сессии для нового контекста (анонима)
        $this->modx->user = $user;

        try {
            $context = $this->modx->context ? (string) $this->modx->context->get('key') : '';

            if ($context !== 'mgr') {
                throw new AgentException('CONTEXT_ERROR', 'Не удалось переключиться в контекст mgr', 500);
            }

            $this->loadLexicon();

            $response = $this->modx->runProcessor($action, $data);

            if (!$response) {
                throw new AgentException('PROCESSOR_NOT_FOUND', 'Процессор ' . $action . ' не найден', 500);
            }

            if ($response->isError()) {
                $parts = [$this->translate((string) $response->getMessage())];

                foreach ((array) $response->getFieldErrors() as $error) {
                    $parts[] = $error->field . ': ' . $this->translate((string) $error->message);
                }

                $message = implode('; ', array_filter($parts, 'strlen'));

                throw new AgentException('PROCESSOR_ERROR', $message !== '' ? $message : 'Процессор вернул ошибку', 422);
            }

            return $response;
        } finally {
            // Возвращаем контекст, пока в $modx->user наш пользователь, потом пользователя запроса
            $this->modx->user = $user;

            if (!$this->modx->context || (string) $this->modx->context->get('key') !== $previousContext) {
                $this->modx->switchContext($previousContext);
            }

            $this->modx->user = $previousUser;
        }
    }

    /**
     * Пользователь из системной настройки modx_agent.user.
     */
    private function user(): \modUser
    {
        $username = trim((string) $this->modx->getOption('modx_agent.user', null, ''));

        if ($username === '') {
            throw new AgentException('CONFIG_ERROR', 'Не настроен пользователь modx_agent.user', 500);
        }

        /** @var \modUser|null $user */
        $user = $this->modx->getObject('modUser', ['username' => $username, 'active' => 1]);

        if (!$user) {
            throw new AgentException('CONFIG_ERROR', 'Пользователь ' . $username . ' не найден или не активен', 500);
        }

        return $user;
    }

    private function loadLexicon(): void
    {
        if (!$this->modx->lexicon) {
            $this->modx->getService('lexicon', 'modLexicon');
        }

        if ($this->modx->lexicon) {
            $this->modx->lexicon->load('core:default', 'core:resource', 'core:chunk', 'core:element');
        }
    }

    /**
     * Без загруженного лексикона процессор отдаёт ключ, например permission_denied_processor.
     */
    private function translate(string $message): string
    {
        if ($message !== '' && $this->modx->lexicon && $this->modx->lexicon->exists($message)) {
            return (string) $this->modx->lexicon($message);
        }

        return $message;
    }
}
