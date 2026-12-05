<?php
namespace Omeka\Service\ViewHelper;

use Omeka\View\Helper\UserSelect;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class UserSelectFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new UserSelect($services->get('FormElementManager'));
    }
}
