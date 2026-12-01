<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure;

use SwooleBundle\Mercure\DependencyInjection\Compiler\MercureBundleHubPass;
use SwooleBundle\Mercure\DependencyInjection\SwooleBundleMercureExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class SwooleBundleMercureBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new MercureBundleHubPass());
    }

    public function getContainerExtension(): ?ExtensionInterface
    {
        if ($this->extension === null) {
            $this->extension = new SwooleBundleMercureExtension();
        }

        return $this->extension === false ? null : $this->extension;
    }
}
