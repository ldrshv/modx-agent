<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../src/Access.php';
class modX {
    public $options = [];
    public function getOption($key,$unused,$default) {
        return $this->options[$key] ?? $default;
    }
}
$m = new modX();
$roles = ['read','content','developer'];
foreach ($roles as $i=>$site) {
    foreach ($roles as $j=>$connection) {
        for ($mask=0;$mask<8;$mask++) {
            $m->options = ['modx_agent.access'=>$site, 'modx_agent.connection_access'=>$connection,
                'modx_agent.allow_write'=>(bool)($mask&1), 'modx_agent.allow_file_write'=>(bool)($mask&2), 'modx_agent.allow_processors'=>(bool)($mask&4)];
            $access = ModxAgent\Access::fromModx($m);
            $level = min($i,$j);
            if ($access->role() !== $roles[$level]) throw new RuntimeException('Wrong role');
            foreach (['files.read'=>0,'content.write'=>1,'images.upload'=>1,'files.write'=>2,'elements.write'=>2,'processors.run'=>2] as $key=>$min) {
                if ($access->allows($key) !== ($level >= $min)) throw new RuntimeException($key.' '.json_encode($m->options));
            }
        }
    }
}
$m->options = [];
if (ModxAgent\Access::fromModx($m)->role() !== 'read') throw new RuntimeException('Wrong default');
echo "Access settings OK\n";
