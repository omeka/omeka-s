<?php
namespace Omeka\Service;

use Omeka\Mvc\Status;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

/**
 * Status object factory.
 */
class StatusFactory implements FactoryInterface
{
    /**
     * Create the status service.
     *
     * @return Status
     */
    public function __invoke(ContainerInterface $serviceLocator, $requestedName, ?array $options = null)
    {
        return new Status($serviceLocator);
    }
}
