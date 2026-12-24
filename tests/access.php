<?php
use ModxAgent\Access;
require_once __DIR__ . '/../src/Access.php';

$roles = ['read', 'content', 'developer'];
$groups = [['files.read', 'database.read', 'elements.read'], ['content.write', 'images.upload'], ['files.write', 'elements.write', 'processors.run']];
foreach ($roles as $i => $site) {
    foreach ($roles as $j => $connection) {
        $access = new Access($site, $connection);
        if ($access->role() !== $roles[min($i, $j)] || $access->allows('unknown')) {
            throw new RuntimeException('Invalid policy');
        }
        foreach ($groups as $rank => $permissions) {
            foreach ($permissions as $permission) {
                if ($access->allows($permission) !== ($i >= $rank && $j >= $rank)) {
                    throw new RuntimeException($site . '/' . $connection . ': ' . $permission);
                }
            }
        }
    }
}
foreach ([null, true, 2, [], '', 'admin'] as $bad) {
    if ((new Access($bad, 'developer'))->role() !== 'read' || (new Access('developer', $bad))->role() !== 'read') {
        throw new RuntimeException('Unsafe fallback');
    }
}
