<?php
namespace ModxAgent;

final class RequestPolicy
{
    private const READ = [
        'list_tables','describe_table','select_rows',
        'search_elements',
        'list_snippets','get_snippet','list_plugins','get_plugin',
        'ping','list_resources','get_resource','list_chunks','get_chunk','list_templates','get_template',
        'list_tvs','get_tv','list_files','get_file','get_files','search_files','list_products','get_product',
        'list_product_images','list_product_options','get_product_option','list_category_options','list_option_values',
    ];
    private const WRITE = [
        'create_resource'=>'content.write','update_resource'=>'content.write','set_tv_value'=>'content.write',
        'create_product'=>'content.write','update_product'=>'content.write',
        'upload_image'=>'images.upload','upload_tv_image'=>'images.upload',
        'upload_product_image'=>'images.upload','upload_product_images'=>'images.upload',
        'create_chunk'=>'elements.write','update_chunk'=>'elements.write',
        'create_file'=>'files.write','update_file'=>'files.write','edit_file'=>'files.write',
        'run_processor'=>'processors.run','batch'=>'content.write',
    ];

    public static function check(Access $access, string $action, array $params): void
    {
        if (in_array($action, self::READ, true)) return;
        self::permit($access, $action, $params);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new AgentException('METHOD_NOT_ALLOWED', 'POST required', 405);
        }
        if ($action !== 'batch') return;
        $ops = $params['operations'] ?? null;
        if (!is_array($ops) || !$ops) throw new AgentException('BAD_REQUEST', 'Invalid batch', 400);
        foreach ($ops as $op) {
            if (!is_array($op)) throw new AgentException('BAD_REQUEST', 'Invalid operation', 400);
            self::permit($access, Agent::text($op, 'action'), $op);
        }
    }

    private static function permit(Access $access, string $action, array $params): void
    {
        if (!$access->allows(self::WRITE[$action] ?? '') || (!empty($params['clear_cache']) && $access->role() !== 'developer')) {
            throw new AgentException('ACCESS_DENIED', 'Недостаточно прав', 403);
        }
    }
}
