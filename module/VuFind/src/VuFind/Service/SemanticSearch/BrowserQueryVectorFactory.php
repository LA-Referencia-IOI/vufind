<?php

namespace VuFind\Service\SemanticSearch;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;
use VuFind\Config\ConfigManagerInterface;

class BrowserQueryVectorFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): BrowserQueryVector
    {
        $config = $container->get(ConfigManagerInterface::class)->getConfigObject('embedding');
        return new BrowserQueryVector($config->Embedding?->toArray() ?? []);
    }
}
