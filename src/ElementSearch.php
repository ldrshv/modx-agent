<?php
namespace ModxAgent;

final class ElementSearch
{
    private const TYPES = [
        'chunk' => ['modChunk', 'name', 'snippet'],
        'template' => ['modTemplate', 'templatename', 'content'],
        'snippet' => ['modSnippet', 'name', 'snippet'],
        'plugin' => ['modPlugin', 'name', 'plugincode'],
    ];

    private $modx;
    private $reader;

    public function __construct(\modX $modx, CodeElements $reader)
    {
        $this->modx = $modx;
        $this->reader = $reader;
    }

    public function run(array $params): array
    {
        $query = $params['query'] ?? null;
        $types = $params['types'] ?? array_keys(self::TYPES);
        if (!is_string($query) || trim($query) === '' || preg_match('//u', $query) !== 1 || strpbrk($query, "\r\n") !== false) {
            throw new AgentException('BAD_REQUEST', 'Нужна одна непустая строка query в UTF-8', 400);
        }
        if (!is_array($types) || !$types) throw new AgentException('BAD_REQUEST', 'Нужен массив types', 400);
        foreach ($types as $type) {
            if (!is_string($type) || !isset(self::TYPES[$type])) throw new AgentException('BAD_REQUEST', 'Неизвестный тип элемента', 400);
        }
        $sensitive = filter_var($params['case_sensitive'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($sensitive === null) throw new AgentException('BAD_REQUEST', 'Некорректный case_sensitive', 400);
        $pattern = '~' . preg_quote($query, '~') . ($sensitive ? 'u' : 'iu');
        if (@preg_match($pattern, '') === false) throw new AgentException('BAD_REQUEST', 'Некорректный запрос', 400);
        list($limit, $offset) = Agent::page($params, 50, 200);
        $category = Agent::number($params, 'category');
        $matches = [];
        $skipped = $scanned = $seen = 0;
        $truncated = false;
        foreach (array_unique($types) as $type) {
            list($class, $name, $field) = self::TYPES[$type];
            $q = $this->modx->newQuery($class);
            if ($category !== null) $q->where(['category' => $category]);
            $q->sortby('id', 'ASC');
            foreach ($this->modx->getIterator($class, $q) as $element) {
                $path = null;
                if ($element->get('static')) {
                    try {
                        $file = $this->reader->staticFile($element);
                        $content = $file['content'];
                        $path = $file['path'];
                        unset($file);
                    } catch (AgentException $e) {
                        $skipped++;
                        continue;
                    }
                } else {
                    $content = (string) $element->get($field);
                }
                if (preg_match('//u', $content) !== 1) { $skipped++; continue; }
                $scanned++;
                $start = $line = 0;
                $length = strlen($content);
                while ($start < $length) {
                    $line++;
                    $size = strcspn($content, "\r\n", $start);
                    $text = substr($content, $start, $size);
                    $start += $size;
                    if (substr($content, $start, 2) === "\r\n") $start++;
                    $start++;
                    $found = preg_match($pattern, $text, $hit, PREG_OFFSET_CAPTURE);
                    if ($found === false) throw new AgentException('SEARCH_FAILED', 'Ошибка поиска', 500);
                    if (!$found || $seen++ < $offset) continue;
                    if (count($matches) >= $limit) { $truncated = true; break 3; }
                    $pos = $hit[0][1];
                    $left = max(0, $pos - 100);
                    $right = min(strlen($text), $pos + strlen($hit[0][0]) + 160);
                    while ($left && (ord($text[$left]) & 192) === 128) $left--;
                    while ($right < strlen($text) && (ord($text[$right]) & 192) === 128) $right++;
                    $matches[] = [
                        'type' => $type, 'id' => (int) $element->get('id'),
                        'name' => (string) $element->get($name), 'line' => $line,
                        'text' => ($left ? '…' : '') . substr($text, $left, $right - $left) . ($right < strlen($text) ? '…' : ''),
                        'resolved_static_file' => $path,
                    ];
                }
            }
        }
        return compact('query', 'limit', 'offset', 'matches', 'scanned', 'skipped', 'truncated') + [
            'next_offset' => $truncated ? $offset + count($matches) : null,
        ];
    }
}
