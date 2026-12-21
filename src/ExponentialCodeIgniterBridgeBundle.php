<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter;

use Exponential\MultiKernel\CodeIgniter\Add\CodeIgniterAddSteps;
use Exponential\MultiKernel\CodeIgniter\Kernel\CodeIgniterKernelFactory;
use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/** CodeIgniter 4 for the Multi-Kernel Bridge. Installed only by `exponential:kernel:add codeigniter`. */
final class ExponentialCodeIgniterBridgeBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->register(CodeIgniterKernelFactory::class)
            ->addTag(ExponentialMultiKernelExtension::FACTORY_TAG, ['priority' => 10]);
        $container->register(CodeIgniterAddSteps::class)
            ->setArguments([new Reference(ComposerRunnerInterface::class)])
            ->addTag(ExponentialMultiKernelExtension::ADD_STEP_TAG);
        $container->register(Run\CodeIgniterRunProvider::class)
            ->addTag(ExponentialMultiKernelExtension::RUN_TAG);
        $container->register(Remove\CodeIgniterRemoveSteps::class)->addTag(ExponentialMultiKernelExtension::REMOVE_STEP_TAG);
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
