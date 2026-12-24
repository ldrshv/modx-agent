<?php
namespace ModxAgent;

final class Access
{
    private const LEVELS = ['read' => 0, 'content' => 1, 'developer' => 2];
    private const REQUIRED = [
        'files.read' => 0, 'database.read' => 0, 'elements.read' => 0,
        'content.write' => 1, 'images.upload' => 1,
        'files.write' => 2, 'elements.write' => 2, 'processors.run' => 2,
    ];

    private $level;

    public static function fromModx(\modX $modx): self
    {
        return new self(
            $modx->getOption('modx_agent.access', null, 'read'),
            $modx->getOption('modx_agent.connection_access', null, 'read')
        );
    }

    public function __construct($siteRole = null, $connectionRole = null)
    {
        $this->level = min(self::rank($siteRole), self::rank($connectionRole));
    }

    private static function rank($role): int
    {
        return is_string($role) ? (self::LEVELS[$role] ?? 0) : 0;
    }

    public function role(): string
    {
        return array_search($this->level, self::LEVELS, true);
    }

    public function allows(string $permission): bool
    {
        return isset(self::REQUIRED[$permission]) && $this->level >= self::REQUIRED[$permission];
    }
}
