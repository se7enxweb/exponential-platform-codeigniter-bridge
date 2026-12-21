<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Remove;

use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\CodeIgniter\Add\Skeleton;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\Remove\RemoveStepProviderInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * CodeIgniter's part of `exponential:kernel:remove --purge`: its database (database.default.* in
 * the application's .env) is named in the plan and left alone; when the application is outside the
 * project, the companion filter is unregistered from app/Config/Filters.php (backed up first) and
 * its two classes move into the backup.
 */
final class CodeIgniterRemoveSteps implements RemoveStepProviderInterface
{
    /**
     * @readonly
     */
    private Filesystem $fs;

    public function __construct(?Filesystem $fs = null)
    {
        $fs ??= new Filesystem();
        $this->fs = $fs;
    }

    public function supports(string $kernel): bool
    {
        return 'codeigniter' === $kernel;
    }

    public function describe(RemoveContext $context): array
    {
        $lines = [];
        $env = $context->root() . '/.env';
        if (is_file($env) && preg_match('/^\s*database\.default\.database\s*=/m', (string) file_get_contents($env))) {
            $lines[] = 'CodeIgniter database (database.default in .env): left as it is; back it up and empty it by hand.';
        }
        if (self::companionOutside($context)) {
            $lines[] = 'CodeIgniter companion filter in ' . $context->root() . ' (outside the project)';
        }

        return $lines;
    }

    public function removeSteps(RemoveContext $context): array
    {
        if (!self::companionOutside($context)) {
            return [];
        }
        $app = $context->root();
        $backup = rtrim($context->backupDir, '/') . '/codeigniter-companion';
        $filters = $app . '/app/Config/Filters.php';
        $fs = $this->fs;

        return [new AddStep(
            'companion',
            sprintf('unregister the companion filter from %s and move its classes to %s', $filters, $backup),
            ['filters' => $filters, 'backup' => $backup],
            static function () use ($fs, $app, $filters, $backup): void {
                if (is_file($filters)) {
                    $fs->copy($filters, $backup . '/Filters.php', true);
                    $fs->dumpFile($filters, Skeleton::unregisterFilter((string) file_get_contents($filters)));
                }
                foreach (['VerifyExponentialIdentity', 'AssertionCheck'] as $class) {
                    if (is_file($app . '/app/Filters/' . $class . '.php')) {
                        $fs->rename($app . '/app/Filters/' . $class . '.php', $backup . '/' . $class . '.php', true);
                    }
                }
            },
        )];
    }

    private static function companionOutside(RemoveContext $context): bool
    {
        return !$context->insideProject($context->root()) && is_file($context->root() . '/app/Filters/VerifyExponentialIdentity.php');
    }
}
