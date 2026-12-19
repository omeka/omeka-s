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
        $this->requestSystemInfo('/admin/system-info');
        $this->assertQueryCount('#system-info-table', $allowed ? 1 : 0);
        if ($allowed) {
            $this->assertResponseStatusCode(200);
            $this->assertStringContainsString('Memory Limit', $this->getResponse()->getContent());
        } else {
            $this->assertForbiddenResponse();
        }
    }

    public static function deniedVersionRequests()
    {
        foreach (self::roles() as [$role, $allowed]) {
            if (!$allowed) {
                yield [$role, 'get-php-version'];
                yield [$role, 'get-imagemagick-version'];
            }
        }
    }

    /**
     * @dataProvider deniedVersionRequests
     */
    public function testVersionAccessDenied($role, $action)
    {
        $this->signIn($role);
        $this->requestSystemInfo('/admin/system-info/' . $action);
        $this->assertForbiddenResponse();
    }

    protected function requestSystemInfo($path)
    {
        try {
            $this->dispatch($path);
        } catch (PermissionDeniedException $e) {
            // The test framework rethrows the exception behind the 403 response.
        }
    }

    protected function assertForbiddenResponse()
    {
        $this->assertResponseStatusCode(403);
        $body = $this->getResponse()->getContent();
        $this->assertStringContainsString('Forbidden', $body);
        $this->assertStringNotContainsString('Memory Limit', $body);
        $this->assertStringNotContainsString('Server Version', $body);
        $this->assertStringNotContainsString('PHP ' . PHP_VERSION, $body);
        $this->assertStringNotContainsString('Version: ImageMagick', $body);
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
