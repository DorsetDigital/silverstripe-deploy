<?php
declare(strict_types=1);

namespace DorsetDigital\SSDeploy;

final class ProjectPath
{
    /** Resolve an application directory without allowing it to escape the project root. */
    public static function resolve(string $root, array $config): string
    {
        $path = array_key_exists('path', $config['project'] ?? []) ? $config['project']['path'] : '.';
        if (!is_string($path) || $path === '' || !preg_match('~^(?:\.|[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)*)$~D', $path)
            || in_array('..', explode('/', $path), true)) {
            throw new \RuntimeException('project.path must be a relative application directory');
        }
        $base = realpath($root);
        $source = $base === false ? false : realpath($base . '/' . $path);
        if ($source === false || !is_dir($source)
            || ($source !== $base && !str_starts_with($source, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('project.path must resolve to a directory inside the project root');
        }
        return $source;
    }
}
