<?php

namespace ModxAgent;

class AgentException extends \Exception
{
    /** @var string */
    private $errorCode;

    /** @var int */
    private $status;

    public function __construct(string $errorCode, string $message, int $status = 400)
    {
        parent::__construct($message);

        $this->errorCode = $errorCode;
        $this->status = $status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getStatus(): int
    {
        return $this->status;
    }
}
