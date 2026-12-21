<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Kernel;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelFactoryInterface;
use Exponential\MultiKernel\Kernel\KernelMode;

/**
 * In-process CodeIgniter 4 applications. Options (instances.<name>.options):
 *   env:          { CI_ENVIRONMENT: production, encryption.key: '%env(...)%', ... }
 *   strip_prefix: true to hand the application the path without the mount
 */
final class CodeIgniterKernelFactory implements KernelFactoryInterface
{
    public function supports(string $kernelType, KernelMode $mode, array $config): bool
    {
        return 'codeigniter' === $kernelType && KernelMode::InProcess === $mode;
    }

    public function create(string $name, array $config): ForeignKernelInterface
    {
        $root = rtrim((string) ($config['root'] ?? ''), '/');
        if ('' === $root) {
            throw new \LogicException(sprintf('CodeIgniter instance "%s" needs "root": the application directory (holding app/ and public/).', $name));
        }
        $options = (array) ($config['options'] ?? []);
        $mount = null;
        if (!empty($config['public_base_url'])) {
            $path = rtrim((string) parse_url((string) $config['public_base_url'], PHP_URL_PATH), '/');
            $mount = '' === $path ? null : $path;
        }

        return new CodeIgniterKernel($name, $root, array_map('strval', (array) ($options['env'] ?? [])), $mount, (bool) ($options['strip_prefix'] ?? false));
    }
}
