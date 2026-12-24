<?php
namespace ModxAgent;

final class Database
{
    public const ACTIONS = ['list_tables', 'describe_table', 'select_rows'];
    private $db;
    private $prefix;
    private $policy = [];

    public function __construct(\modX $modx)
    {
        $this->db = $modx;
        $this->prefix = (string) $modx->getOption('table_prefix', null, '');
        $policy = json_decode((string) $modx->getOption('modx_agent.db_read_map', null, '{}'), true);
        if (!is_array($policy) || !preg_match('/^[A-Za-z0-9_]*$/D', $this->prefix)) $this->fail();
        foreach ($policy as $name => $fields) {
            $this->identifier($name);
            if (!is_array($fields) || !$fields || array_values($fields) !== $fields) $this->fail();
            foreach ($fields as $field) $this->identifier($field);
            $this->policy[$name] = array_unique($fields);
        }
    }

    private function fail(): void
    {
        throw new AgentException('DATABASE_ERROR', 'Проверьте подключение и настройки чтения БД', 500);
    }

    private function identifier($value): string
    {
        if (!is_string($value) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $value)) $this->fail();
        return '`' . $value . '`';
    }

    private function rows($sql, array $args): array
    {
        try {
            $stmt = $this->db->prepare($sql);
            if (!$stmt || !$stmt->execute($args)) $this->fail();
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) { $this->fail(); }
    }

    private function check($ok): void
    {
        if (!$ok) throw new AgentException('BAD_REQUEST', 'Недопустимые параметры выборки', 400);
    }

    public function run(string $action, array $p): array
    {
        $this->check(in_array($action, self::ACTIONS, true));
        $keys = ['action','site','table'];
        if ($action === 'select_rows') $keys = array_merge($keys, ['columns','where','order_by','direction','limit','offset']);
        $this->check(!array_diff(array_keys($p), $keys));
        $scope = 'TABLE_SCHEMA=DATABASE()';
        if ($action === 'list_tables') {
            $items = [];
            foreach ($this->policy as $key => $fields) {
                if ($this->rows("SELECT 1 FROM information_schema.TABLES WHERE $scope AND TABLE_NAME=? AND TABLE_TYPE='BASE TABLE'", [$this->prefix.$key])) $items[] = $key;
            }
            return ['items'=>$items,'total'=>count($items)];
        }
        $key = $p['table'] ?? null;
        if (!is_string($key) || !isset($this->policy[$key])) throw new AgentException('FORBIDDEN_TABLE','Таблица не разрешена',403);
        $table = $this->prefix.$key;
        $where = "$scope AND TABLE_NAME=?";
        if (!$this->rows("SELECT 1 FROM information_schema.TABLES WHERE $where AND TABLE_TYPE='BASE TABLE'", [$table])) throw new AgentException('NOT_FOUND','Таблица не найдена',404);
        $columns = [];
        foreach ($this->rows("SELECT COLUMN_NAME AS field, DATA_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE $where ORDER BY ORDINAL_POSITION", [$table]) as $col) {
            if (in_array($col['field'],$this->policy[$key],true)) $columns[$col['field']] = $col;
        }
        if (!$columns) $this->fail();
        $indexes = [];
        foreach ($this->rows("SELECT INDEX_NAME AS idx, COLUMN_NAME AS field, NON_UNIQUE AS nu FROM information_schema.STATISTICS WHERE $where ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $row) {
            $idx = $row['idx'];
            if (!isset($indexes[$idx])) $indexes[$idx] = ['name'=>$idx,'unique'=>!(int)$row['nu'],'fields'=>[]];
            $indexes[$idx]['fields'][] = $row['field'];
        }
        foreach ($indexes as $idx=>$index) if (array_diff($index['fields'],array_keys($columns))) unset($indexes[$idx]);
        if ($action === 'describe_table') return ['table'=>$key,'columns'=>array_values($columns),'indexes'=>array_values($indexes)];
        $field = function ($name) use ($columns) {
            $this->check(is_string($name) && isset($columns[$name]));
            return $this->identifier($name);
        };
        $selected = $p['columns'] ?? array_keys($columns);
        $this->check(is_array($selected) && $selected && array_values($selected) === $selected);
        $sql = 'SELECT '.implode(', ',array_map($field,$selected)).' FROM '.$this->identifier($table);
        $filters = $p['where'] ?? [];
        $this->check(is_array($filters));
        $conditions = $args = [];
        foreach ($filters as $name=>$value) {
            $this->check(is_scalar($value) || $value === null);
            $conditions[] = $field($name).($value === null ? ' IS NULL' : ' = ?');
            if ($value !== null) $args[] = is_bool($value) ? (int)$value : $value;
        }
        if ($conditions) $sql .= ' WHERE '.implode(' AND ',$conditions);
        $direction = $p['direction'] ?? 'ASC';
        $this->check(in_array($direction,['ASC','DESC'],true));
        $order = $indexes['PRIMARY']['fields'] ?? array_keys($columns);
        if (isset($p['order_by'])) { $field($p['order_by']); array_unshift($order,$p['order_by']); }
        $sql .= ' ORDER BY '.implode(' '.$direction.', ',array_map($field,array_unique($order))).' '.$direction;
        $limit = $p['limit'] ?? 50;
        $offset = $p['offset'] ?? 0;
        $this->check(is_int($limit) && $limit>=1 && $limit<=200 && is_int($offset) && $offset>=0 && $offset<=PHP_INT_MAX-201);
        $rows = $this->rows($sql.' LIMIT '.($limit+1).' OFFSET '.$offset,$args);
        $more = count($rows)>$limit;
        if ($more) array_pop($rows);
        return ['table'=>$key,'items'=>$rows,'limit'=>$limit,'offset'=>$offset,'next_offset'=>$more ? $offset+$limit : null];
    }
}
