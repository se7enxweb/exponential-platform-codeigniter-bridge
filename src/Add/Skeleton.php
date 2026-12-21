<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Add;

use Symfony\Component\Filesystem\Filesystem;

/** File edits `kernel:add codeigniter` makes to a CodeIgniter 4 application. */
final class Skeleton
{
    /**
     * The application starter from the framework package (app/, public/, writable/), with Paths
     * pointing at the platform's copy of the framework: an in-process application has no vendor/.
     */
    public static function copyStarter(Filesystem $fs, string $framework, string $app): void
    {
        foreach (['app', 'public', 'writable'] as $dir) {
            $fs->mirror($framework . '/' . $dir, $app . '/' . $dir);
        }
        $paths = $app . '/app/Config/Paths.php';
        $code = (string) file_get_contents($paths);
        $code = (string) preg_replace('#public string \\$systemDirectory = [^;]+;#', 'public string $systemDirectory = ' . var_export(rtrim($framework, '/') . '/system', true) . ';', $code);
        $fs->dumpFile($paths, $code);
    }

    /** Registers the companion as a global before filter in app/Config/Filters.php; idempotent. */
    public static function registerFilter(string $filters): string
    {
        if (false !== strpos($filters, 'VerifyExponentialIdentity')) {
            return $filters;
        }
        $filters = (string) preg_replace('/(public array \$aliases = \[)/', "$1\n        'expmkb' => \\\\App\\\\Filters\\\\VerifyExponentialIdentity::class,", $filters, 1);

        return (string) preg_replace("/(public array \\\$globals = \\[\\s*'before' => \\[)/", "$1\n            'expmkb',", $filters, 1);
    }

    /** Removes what registerFilter() added. */
    public static function unregisterFilter(string $filters): string
    {
        return (string) preg_replace(["/\n\\s*'expmkb' => \\\\App\\\\Filters\\\\VerifyExponentialIdentity::class,/", "/\n\\s*'expmkb',/"], '', $filters);
    }
}
