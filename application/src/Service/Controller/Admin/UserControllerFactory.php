<?php
namespace Omeka\Service\Controller\Admin;

use Psr\Container\ContainerInterface;
use Omeka\Controller\Admin\UserController;
use Laminas\ServiceManager\Factory\FactoryInterface;

class UserControllerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new UserController(
            $services->get('Omeka\EntityManager')
        );
    }
}
