<?php
namespace OmekaTest\Controller\Admin;

use Omeka\Entity\User;
use Omeka\Permissions\Exception\PermissionDeniedException;
use Omeka\Test\AbstractHttpControllerTestCase;

class SystemInfoControllerTest extends AbstractHttpControllerTestCase
{
    public static function roles()
    {
        return [
            ['global_admin', true],
            ['site_admin', false],
            ['editor', false],
            ['reviewer', false],
            ['author', false],
            ['researcher', false],
        ];
    }

    protected function signIn($role)
    {
        $services = $this->getApplicationServiceLocator();
        $em = $services->get('Omeka\EntityManager');
        $user = new User;
        $user->setEmail('system-info@example.com');
        $user->setName('System information test');
        $user->setRole($role);
        $user->setIsActive(true);
        $em->persist($user);
        $em->flush();
        $services->get('Omeka\AuthenticationService')->getStorage()->write($user);
    }

    public function tearDown(): void
    {
        $this->reset(true);
        $em = $this->getApplicationServiceLocator()->get('Omeka\EntityManager');
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'system-info@example.com']);
        if ($user) {
            $em->remove($user);
            $em->flush();
        }
        parent::tearDown();
    }

    /**
     * @dataProvider roles
     */
    public function testSystemInfoAccess($role, $allowed)
    {
        $this->signIn($role);
        try {
            $this->dispatch('/admin/system-info');
        } catch (PermissionDeniedException $e) {
            // The test framework rethrows the exception behind the 403 response.
        }
        $this->assertResponseStatusCode($allowed ? 200 : 403);
    }

    /**
     * @dataProvider roles
     */
    public function testSystemInfoFooterLink($role, $allowed)
    {
        $this->signIn($role);
        $this->dispatch('/admin');
        $this->assertResponseStatusCode(200);
        $this->assertQueryCount('footer a[href$="/admin/system-info"]', $allowed ? 1 : 0);
    }
}
