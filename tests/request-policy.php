<?php
if (PHP_SAPI !== 'cli') exit;
use ModxAgent\Access;
use ModxAgent\RequestPolicy;
use ModxAgent\AgentException;
foreach (['AgentException','Agent','Access','RequestPolicy'] as $class) require_once __DIR__.'/../src/'.$class.'.php';
$groups = [
    'ping list_resources get_resource list_chunks get_chunk list_templates get_template list_tvs get_tv list_files get_file get_files search_files list_products get_product list_product_images list_product_options get_product_option list_category_options list_option_values list_snippets get_snippet list_plugins get_plugin search_elements list_tables describe_table select_rows',
    'create_resource update_resource set_tv_value create_product update_product upload_image upload_tv_image upload_product_image',
    'create_file update_file edit_file create_chunk update_chunk run_processor',
];
$tests=0;
function verifyPolicy($access,$action,$params,$method,$expected) {
    global $tests;
    $_SERVER['REQUEST_METHOD']=$method;
    $actual='OK';
    try { RequestPolicy::check($access,$action,$params); }
    catch (AgentException $e) { $actual=$e->getErrorCode(); }
    if ($actual!==$expected) throw new RuntimeException($access->role().' '.$method.' '.$action.' expected '.$expected.' got '.$actual);
    $tests++;
}
foreach (['read','content','developer'] as $level=>$role) {
    $access=new Access($role,$role);
    foreach ($groups as $min=>$names) foreach (explode(' ',$names) as $action) {
        verifyPolicy($access,$action,[], 'POST',$level >= $min ? 'OK':'ACCESS_DENIED');
        if ($min && $level >= $min) verifyPolicy($access,$action,[],'GET','METHOD_NOT_ALLOWED');
    }
    verifyPolicy($access,'unknown',[],'POST','ACCESS_DENIED');
    $ops=[['action'=>'update_resource']];
    verifyPolicy($access,'batch',['operations'=>$ops],'POST',$level ? 'OK':'ACCESS_DENIED');
    $ops[]=['action'=>'edit_file'];
    verifyPolicy($access,'batch',['operations'=>$ops],'POST',$level===2?'OK':'ACCESS_DENIED');
    verifyPolicy($access,'update_resource',['clear_cache'=>true],'POST',$level===2?'OK':'ACCESS_DENIED');
}
verifyPolicy(new Access(),'edit_file',['access'=>'developer'],'POST','ACCESS_DENIED');
echo "RequestPolicy: $tests OK\n";
