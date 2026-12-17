<?php
declare(strict_types=1);

// Run with: php tests/configuration.php
require dirname(__DIR__) . '/src/Application.php';

$application = new DorsetDigital\SSDeploy\Application(dirname(__DIR__));
$method = new ReflectionMethod($application, 'targets');

$single = $method->invoke($application, [
    'project' => ['name' => 'Deployment Test'],
    'hosts' => ['website' => ['prod_deploy_path' => '/mnt/nfs/sites/deployment-testing']],
], 'prod');
assert(array_keys($single) === ['website'], 'A display name containing spaces must not become a host alias');
assert($single['website']['deploy_path'] === '/mnt/nfs/sites/deployment-testing');

$multi = $method->invoke($application, [
    'project' => ['name' => 'Reflex Group'],
    'hosts' => ['logixs' => ['deploy_path' => '/mnt/nfs/sites/logixs']],
], 'prod');
assert(array_keys($multi) === ['logixs'], 'Explicit host aliases must remain unchanged');

$root = sys_get_temp_dir() . '/ssdeploy-path-' . bin2hex(random_bytes(8));
mkdir($root);
mkdir($root . '/cms');
symlink(dirname($root), $root . '/escape');
try {
    $resolve = [DorsetDigital\SSDeploy\ProjectPath::class, 'resolve'];
    if ($resolve($root, []) !== realpath($root) ||
        $resolve($root, ['project' => ['path' => 'cms']]) !== realpath($root . '/cms')) {
        throw new RuntimeException('Unexpected deployment source');
    }
    foreach (['', null, 123, '../', '/tmp', 'missing', 'escape'] as $invalid) {
        try {
            $resolve($root, ['project' => ['path' => $invalid]]);
        } catch (RuntimeException $e) {
            continue;
        }
        throw new RuntimeException('Invalid project path accepted');
    }
} finally {
    unlink($root . '/escape');
    rmdir($root . '/cms');
    rmdir($root);
}

echo "Configuration smoke tests passed.\n";
