<?php
namespace Omeka\Permissions\Assertion;

use Omeka\Entity\ItemSet;
use Laminas\Permissions\Acl\Acl;
use Laminas\Permissions\Acl\Assertion\AssertionInterface;
use Laminas\Permissions\Acl\Resource\ResourceInterface;
use Laminas\Permissions\Acl\Role\RoleInterface;

class ItemSetIsOpenAssertion implements AssertionInterface
{
    public function assert(Acl $acl, ?RoleInterface $role = null,
        ?ResourceInterface $resource = null, $privilege = null
    ) {
        if (!$resource instanceof ItemSet) {
            return false;
        }
        return $resource->isOpen();
    }
}
