<?php
declare(strict_types=1);

// Run after composer install: php tests/subdirectory.php
// Exercise an actual Composer proxy, not a vendor symlink in the application.
require dirname(__DIR__) . '/vendor/autoload.php';

use DorsetDigital\SSDeploy\Application;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function runCommand(array $command, string $cwd): string
{
    $process = new Process($command, $cwd);
    $process->setTimeout(300);
    $process->mustRun();
    return $process->getOutput();
}

$packageRoot = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/ssdeploy-subdirectory-' . bin2hex(random_bytes(8));
mkdir($fixture);
try {
    $legacy = new Application($packageRoot);
    $gitCheck = new ReflectionMethod($legacy, 'isGitRepository');
    check(!$gitCheck->invoke($legacy, $fixture), 'Non-Git directories must remain supported');
    $output = runCommand([PHP_BINARY, $packageRoot . '/bin/ssdeploy', 'help'], $fixture);
    check(str_contains($output, 'ssdeploy'), 'Direct checkout autoloader fallback failed');

    // A custom Composer bin-dir also verifies that Deployer's location is not
    // guessed from the directory containing the deployment configuration.
    file_put_contents($fixture . '/composer.json', json_encode([
        'repositories' => [[
            'type' => 'path', 'url' => $packageRoot,
            'options' => ['versions' => ['dorsetdigital/silverstripe-deploy' => 'dev-test']],
        ]],
        'require' => ['dorsetdigital/silverstripe-deploy' => 'dev-test'],
        'config' => ['bin-dir' => 'tools'],
    ], JSON_THROW_ON_ERROR));
    runCommand(['composer', 'install', '--no-interaction', '--prefer-dist', '--no-progress', '--no-scripts'], $fixture);

    mkdir($fixture . '/astro');
    mkdir($fixture . '/cms');
    // Deliberately include an unrelated Composer autoloader: it must not
    // take precedence over the proxy's installation.
    mkdir($fixture . '/cms/vendor');
    file_put_contents($fixture . '/cms/vendor/autoload.php', '<?php throw new RuntimeException("Wrong autoloader selected");');
    file_put_contents($fixture . '/.gitignore', "/vendor/\n/tools/\n/cms/vendor/\n");

    $config = [
        'project' => ['name' => 'Nested test'],
        'server' => ['connection' => 'ssh', 'host' => 'unused.invalid', 'user' => 'ubuntu'],
        'hosts' => ['site' => ['deploy_path' => '/srv/sites/test']],
        'composer' => ['install' => false],
    ];
    foreach (['', '/astro', '/cms'] as $dir) {
        file_put_contents($fixture . $dir . '/deploy.yml', Yaml::dump($config));
    }
    runCommand(['git', 'init', '-b', 'test-branch'], $fixture);
    runCommand(['git', 'add', '.'], $fixture);
    runCommand(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-m', 'Fixture'], $fixture);

    $proxy = $fixture . '/tools/ssdeploy';
    foreach (['', '/astro', '/cms'] as $dir) {
        $cwd = $fixture . $dir;
        $output = runCommand([PHP_BINARY, $proxy, 'deploy', '--dry-run'], $cwd);
        check(str_contains($output, 'Source: ' . realpath($cwd)), 'Incorrect deployment source: ' . $dir);
        check(str_contains($output, 'Git branch: test-branch'), 'Parent Git branch not detected: ' . $dir);
        check(str_contains($output, 'Dry run: no commands executed.'), 'Expected dry-run confirmation');
    }

    // Existing root configuration with a selected application source.
    $output = runCommand([PHP_BINARY, $packageRoot . '/bin/ssdeploy', 'deploy', '--dry-run'], $fixture);
    check(str_contains($output, 'Source: ' . realpath($fixture)), 'Direct invocation lost root autoloader support');
    $config['project']['path'] = 'cms';
    file_put_contents($fixture . '/deploy.yml', Yaml::dump($config));
    $output = runCommand([PHP_BINARY, $proxy, 'deploy', '--dry-run'], $fixture);
    check(str_contains($output, 'Source: ' . realpath($fixture . '/cms')), 'project.path no longer works');
    runCommand(['git', 'checkout', '--', 'deploy.yml'], $fixture);

    $app = new Application($packageRoot, $fixture . '/tools');
    $resolve = new ReflectionMethod($app, 'resolveDeployerBinary');
    check($resolve->invoke($app, $fixture . '/astro', []) === $fixture . '/tools/dep', 'Composer bin-dir not respected');
    $prepare = new ReflectionMethod($app, 'prepareLocalBuild');
    $prepare->invoke($app, [], $fixture . '/astro');
    // A change in a sibling must still prevent a deployment of this checkout.
    file_put_contents($fixture . '/cms/deploy.yml', "# dirty\n", FILE_APPEND);
    try {
        $prepare->invoke($app, [], $fixture . '/astro');
        throw new LogicException('Dirty parent working tree accepted');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'Working tree is not clean'), 'Unexpected Git check failure');
    }

    // Direct-invocation fallbacks preserve legacy root and source layouts.
    if (!is_dir($fixture . '/vendor/bin')) mkdir($fixture . '/vendor/bin', 0777, true);
    touch($fixture . '/vendor/bin/dep');
    check($resolve->invoke($legacy, $fixture, []) === $fixture . '/vendor/bin/dep', 'Root binary fallback failed');
    unlink($fixture . '/vendor/bin/dep');
    mkdir($fixture . '/cms/vendor/bin');
    touch($fixture . '/cms/vendor/bin/dep');
    check($resolve->invoke($legacy, $fixture, ['project' => ['path' => 'cms']]) === $fixture . '/cms/vendor/bin/dep', 'Source binary fallback failed');

    echo "Subdirectory deployment smoke tests passed.\n";
} finally {
    // Do not traverse symlinked Composer path repositories.
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname());
        else rmdir($entry->getPathname());
    }
    rmdir($fixture);
}
