<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Add;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\AddStepProviderInterface;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Exponential\MultiKernel\System\ComposerSnapshot;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * CodeIgniter's part of `exponential:kernel:add codeigniter`.
 *
 * In-process: `composer require codeigniter4/framework --no-scripts` into the platform's project
 * (restored if it fails), the framework's application starter under codeigniter/<name> with its
 * Paths pointing at the platform's copy, an encryption key file.
 * Proxy: `composer create-project codeigniter4/appstarter --no-scripts` (its own vendor/, MKB-R02),
 * the companion filter copied into app/Filters and registered, the PHP-FPM pool and the signing
 * key file. Nothing is installed into system paths.
 */
final class CodeIgniterAddSteps implements AddStepProviderInterface
{
    /**
     * @readonly
     */
    private ComposerRunnerInterface $composer;
    /**
     * @readonly
     */
    private Filesystem $fs;

    public function __construct(ComposerRunnerInterface $composer, ?Filesystem $fs = null)
    {
        $fs ??= new Filesystem();
        $this->composer = $composer;
        $this->fs = $fs;
    }

    public function supports(string $kernel): bool
    {
        return 'codeigniter' === $kernel;
    }

    public function steps(AddContext $context): array
    {
        $name = $context->name;
        $project = rtrim($context->projectDir, '/');
        $app = $project . '/codeigniter/' . $name;
        $env = 'EXP_MKB_' . strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $name));
        $secrets = $project . '/var/multi-kernel/secrets';
        $keyFile = $secrets . '/' . $name . '-encryption-key';
        $constraint = preg_match('/^\d+$/', $context->version) ? '^' . $context->version . '.7' : $context->version;
        $composer = $this->composer;
        $fs = $this->fs;
        $steps = [];

        // CodeIgniter refuses a baseURL without scheme and host; a relative mount leaves its default.
        $public = (string) ($context->instance['public_base_url'] ?? '');
        $baseUrl = preg_match('#^https?://[^/]+#', $public) ? rtrim($public, '/') . '/' : null;
        $context->instance['root'] = $app;
        $context->instance['options'] = [
            'strip_prefix' => true,
            'env' => [
                'CI_ENVIRONMENT' => 'production',
                'encryption.key' => '%env(file:' . $env . '_ENCRYPTION_KEY_FILE)%',
                'cookie.prefix' => 'ci_' . $name . '_',
            ],
        ];

        if (null !== $baseUrl) {
            $context->instance['options']['env']['app.baseURL'] = $baseUrl;
        }

        if (!$context->isProxy()) {
            if (!$context->option('no-composer')) {
                /** @var ComposerSnapshot|null $snapshot set by the apply step, read by its rollback */
                $snapshot = null;
                $steps[] = new AddStep(
                    'composer',
                    sprintf('composer require codeigniter4/framework:%s --no-scripts', $constraint),
                    ['packages' => ['codeigniter4/framework:' . $constraint]],
                    static function () use ($composer, $project, $constraint, &$snapshot): void {
                        $taken = ComposerSnapshot::take($project);
                        $snapshot = $taken;
                        try {
                            $composer->run($project, ['require', 'codeigniter4/framework:' . $constraint, '--no-scripts']);
                        } catch (\Throwable $e) {
                            $taken->restore($composer);
                            throw $e;
                        }
                    },
                    static function () use ($composer, &$snapshot): void {
                        ($nullsafeVariable1 = $snapshot) ? $nullsafeVariable1->restore($composer) : null;
                    },
                );
            }
            $existed = is_dir($app);
            $framework = $project . '/vendor/codeigniter4/framework';
            $steps[] = new AddStep(
                'app',
                sprintf('copy the CodeIgniter application starter into %s (framework: the platform\'s vendor/)', $app),
                ['dir' => $app, 'exists' => $existed],
                static function () use ($fs, $app, $existed, $framework): void {
                    if (!$existed) {
                        Skeleton::copyStarter($fs, $framework, $app);
                    }
                },
                $existed ? null : static function () use ($fs, $app): void {
                    $fs->remove($app);
                },
            );
        } else {
            $existed = is_dir($app);
            $steps[] = new AddStep(
                'project',
                sprintf('composer create-project codeigniter4/appstarter:%s %s --no-scripts (its own vendor/)', $constraint, $app),
                ['dir' => $app, 'exists' => $existed],
                static function () use ($composer, $project, $app, $constraint, $existed): void {
                    if (!$existed) {
                        $composer->run($project, ['create-project', 'codeigniter4/appstarter:' . $constraint, $app, '--no-scripts']);
                    }
                },
                $existed ? null : static function () use ($fs, $app): void {
                    $fs->remove($app);
                },
            );
            $site = $context->site;
            $socket = FpmPoolGenerator::socketPath($site, $name);
            $user = (string) ($context->option('pool-user') ?? 'www-data');
            $keysFile = $secrets . '/' . $name . '-keys.json';
            $poolFile = $context->systemDir() . '/php-fpm-pool.conf';
            $pool = (new FpmPoolGenerator())->generate(
                FpmPoolGenerator::poolName($site, $name),
                $socket,
                $user,
                $user,
                (string) ($context->option('pool-listen-owner') ?? $user),
                [$app, $secrets, sys_get_temp_dir()],
                ['EXP_MKB_INSTANCE' => $name, 'EXP_MKB_KEYS_FILE' => $keysFile, 'EXP_MKB_USERS' => 'platform-master', 'CI_ENVIRONMENT' => 'production'],
            );
            $context->instance['options'] += array_filter(['pool_user' => $user, 'pool_php' => $context->option('pool-php')]);
            $context->instance['transport'] = ['type' => 'fastcgi', 'address' => 'unix://' . $socket, 'script_filename' => $app . '/public/index.php', 'script_name' => '/index.php'];
            $context->instance['identity'] = ['mode' => 'assertion', 'keys' => '%env(json:file:' . $env . '_KEYS_FILE)%'];
            $companion = \dirname(__DIR__, 2) . '/companion';
            $filters = $app . '/app/Config/Filters.php';
            $steps[] = new AddStep(
                'proxy',
                sprintf('write %s, the companion filter into %s/app/Filters (registered in app/Config/Filters.php), its .env and the signing key file', $poolFile, $app),
                ['pool' => $poolFile, 'socket' => $socket, 'pool_user' => $user, 'keys_file' => $keysFile, 'env' => [$env . '_KEYS_FILE' => $keysFile]],
                static function () use ($fs, $poolFile, $pool, $app, $companion, $keysFile, $filters, $user, $keyFile, $baseUrl, $name): void {
                    $fs->dumpFile($poolFile, $pool);
                    foreach (['VerifyExponentialIdentity', 'AssertionCheck'] as $class) {
                        $code = (string) file_get_contents($companion . '/' . $class . '.php');
                        $fs->dumpFile($app . '/app/Filters/' . $class . '.php', str_replace('namespace Exponential\\MultiKernel\\CodeIgniter\\Companion;', 'namespace App\\Filters;', $code));
                    }
                    if (is_file($filters)) {
                        $fs->dumpFile($filters, Skeleton::registerFilter((string) file_get_contents($filters)));
                    }
                    if (!is_file($keysFile)) {
                        $fs->dumpFile($keysFile, (string) json_encode(['k' . date('Ymd') => base64_encode(random_bytes(32))]));
                        $fs->chmod($keysFile, 0640);
                    }
                    if (!is_file($keyFile)) {
                        $fs->dumpFile($keyFile, 'hex2bin:' . bin2hex(random_bytes(32)));
                        $fs->chmod($keyFile, 0640);
                    }
                    // The application's own settings: CodeIgniter reads .env from its root.
                    $fs->dumpFile($app . '/.env', sprintf("CI_ENVIRONMENT = production\n%sencryption.key = %s\ncookie.prefix = 'ci_%s_'\n", null === $baseUrl ? '' : "app.baseURL = '" . $baseUrl . "'\n", trim((string) file_get_contents($keyFile)), $name));
                    $fs->chmod($app . '/.env', 0640);
                    if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
                        @chgrp($keysFile, $user);
                        @chgrp($app . '/.env', $user);
                    }
                },
                static function () use ($fs, $poolFile, $filters): void {
                    $fs->remove($poolFile);
                    if (is_file($filters)) {
                        $fs->dumpFile($filters, Skeleton::unregisterFilter((string) file_get_contents($filters)));
                    }
                },
            );
        }

        $steps[] = new AddStep(
            'encryption-key',
            sprintf('write a new encryption key to %s (0640)', $keyFile),
            ['file' => $keyFile, 'env' => [$env . '_ENCRYPTION_KEY_FILE' => $keyFile]],
            static function () use ($fs, $keyFile): void {
                if (!is_file($keyFile)) {
                    $fs->dumpFile($keyFile, 'hex2bin:' . bin2hex(random_bytes(32)));
                    $fs->chmod($keyFile, 0640);
                }
            },
        );

        return $steps;
    }
}
