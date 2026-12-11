<?php
namespace OmekaTest\Controller\Admin;

use Laminas\Form\Element\Csrf;
use Laminas\Http\Client as HttpClient;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Entity\User;
use Omeka\Entity\Vocabulary;
use Omeka\Form\ConfirmForm;
use Omeka\Form\VocabularyForm;
use Omeka\Form\VocabularyUpdateForm;
use Omeka\Permissions\Exception\PermissionDeniedException;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Requests to update and delete vocabularies, signed in as the test
 * database's admin or as a Supervisor.
 *
 * What a request writes is committed, so each test deletes the vocabulary and
 * the user it makes.
 */
class VocabularyControllerTest extends AbstractHttpControllerTestCase
{
    const NAMESPACE_URI = 'http://example.org/review#';

    const ADMIN = 'admin@example.com';

    const SUPERVISOR = 'vocabulary-supervisor@example.com';

    /**
     * @var int
     */
    protected $vocabularyId;

    /**
     * The client answering the importer's requests in place of a server,
     * put in each request's services.
     *
     * @var HttpClient|null
     */
    protected $servedClient;

    public function setUp(): void
    {
        parent::setUp();
        $em = $this->getApplicationServiceLocator()->get('Omeka\EntityManager');
        $supervisor = new User;
        $supervisor->setEmail(self::SUPERVISOR);
        $supervisor->setName('Supervisor');
        $supervisor->setRole('site_admin');
        $supervisor->setIsActive(true);
        $em->persist($supervisor);
        $em->flush();

        $this->signIn();
        $vocabulary = $this->api()->create('vocabularies', [
            'o:namespace_uri' => self::NAMESPACE_URI,
            'o:prefix' => 'review',
            'o:label' => 'Review',
            'o:class' => [[
                'o:local_name' => 'Thing',
                'o:label' => '<i>stored class label</i>',
                'o:comment' => '<i>stored class comment</i>',
            ]],
            'o:property' => [[
                'o:local_name' => 'name',
                'o:label' => '<i>stored property label</i>',
                'o:comment' => '<i>stored property comment</i>',
            ]],
        ])->getContent();
        $this->vocabularyId = $vocabulary->id();
    }

    public function tearDown(): void
    {
        $this->reset(true);
        $this->signIn();
        if ($this->vocabularyId && $this->vocabularyExists()) {
            $this->api()->delete('vocabularies', $this->vocabularyId);
        }
        $em = $this->getApplicationServiceLocator()->get('Omeka\EntityManager');
        if ($supervisor = $em->getRepository(User::class)->findOneBy(['email' => self::SUPERVISOR])) {
            $em->remove($supervisor);
            $em->flush();
        }
        parent::tearDown();
    }

    /**
     * Sign in as a user of the test database.
     *
     * @param string $email
     */
    protected function signIn($email = self::ADMIN)
    {
        $services = $this->getApplicationServiceLocator();
        $user = $services->get('Omeka\EntityManager')->getRepository(User::class)
            ->findOneBy(['email' => $email]);
        $services->get('Omeka\AuthenticationService')->getStorage()->write($user);
    }

    /**
     * The API of the application the next request goes to.
     *
     * @return \Omeka\Api\Manager
     */
    protected function api()
    {
        return $this->getApplicationServiceLocator()->get('Omeka\ApiManager');
    }

    /**
     * Send a request as a user, keeping the session, as a browser would.
     *
     * @param string $email
     * @param string $method
     * @param string $path
     * @param array $data
     * @return int The response's HTTP status
     */
    protected function requestAs($email, $method, $path, array $data = [])
    {
        $this->reset(true);
        $this->signIn($email);
        if ($this->servedClient) {
            $services = $this->getApplicationServiceLocator();
            $services->setAllowOverride(true);
            $services->setService('Omeka\HttpClientNoPrivate', $this->servedClient);
        }
        try {
            $this->dispatch($path, $method, $data);
        } catch (PermissionDeniedException $e) {
            // The test framework rethrows what Omeka answers with 403.
        }
        return $this->getResponse()->getStatusCode();
    }

    /**
     * A form's CSRF field, as a page showing the form would give it.
     *
     * @param string $formClass
     * @return array
     */
    protected function csrfField($formClass)
    {
        $form = $this->getApplicationServiceLocator()->get('FormElementManager')->get($formClass);
        foreach ($form->getElements() as $element) {
            if ($element instanceof Csrf) {
                return [$element->getName() => $element->getValue()];
            }
        }
        $this->fail("No CSRF field in $formClass");
    }

    /**
     * Make a user the owner of the tests' vocabulary.
     *
     * @param string $email
     */
    protected function giveVocabularyTo($email)
    {
        $em = $this->getApplicationServiceLocator()->get('Omeka\EntityManager');
        $em->find(Vocabulary::class, $this->vocabularyId)
            ->setOwner($em->getRepository(User::class)->findOneBy(['email' => $email]));
        $em->flush();
    }

    /**
     * A property's label as Omeka has it now.
     *
     * @param string $term
     * @return string
     */
    protected function propertyLabel($term)
    {
        $this->reset(true);
        $this->signIn();
        return $this->api()->search('properties', ['term' => $term])->getContent()[0]->label();
    }

    /**
     * Whether a vocabulary is in Omeka now, by default the tests' vocabulary.
     *
     * @param int|null $id
     * @return bool
     */
    protected function vocabularyExists($id = null)
    {
        $this->reset(true);
        $this->signIn();
        try {
            $this->api()->read('vocabularies', $id ?? $this->vocabularyId);
            return true;
        } catch (NotFoundException $e) {
            return false;
        }
    }

    /**
     * Post the update review's form, accepting a change of a property's
     * label, as a hand-made request could.
     *
     * @param string $email
     * @param int $vocabularyId
     * @param string $localName
     * @param string $from The label Omeka has, which the change replaces
     *   with "Changed"
     * @return int The response's HTTP status
     */
    protected function postLabelChange($email, $vocabularyId, $localName, $from)
    {
        $none = ['new' => [], 'label' => [], 'comment' => []];
        $diff = [
            'classes' => $none,
            'properties' => ['label' => [$localName => [$from, 'Changed']]] + $none,
        ];
        return $this->requestAs(
            $email,
            'POST',
            sprintf('/admin/vocabulary/%s/update', $vocabularyId),
            ['diff' => json_encode($diff)] + $this->csrfField(VocabularyUpdateForm::class)
        );
    }

    public function testUpdateRefusedForPermanentVocabulary()
    {
        $dcterms = $this->api()->read('vocabularies', ['prefix' => 'dcterms'])->getContent();
        $status = $this->postLabelChange(self::ADMIN, $dcterms->id(), 'title', 'Title');
        $this->assertSame(403, $status);
        $this->assertSame('Title', $this->propertyLabel('dcterms:title'));
    }

    public function testUpdateRefusedForAnothersVocabulary()
    {
        $status = $this->postLabelChange(self::SUPERVISOR, $this->vocabularyId, 'name', '<i>stored property label</i>');
        $this->assertSame(403, $status);
        $this->assertSame('<i>stored property label</i>', $this->propertyLabel('review:name'));
    }

    public function testUpdateAppliedForOwnVocabulary()
    {
        $this->giveVocabularyTo(self::SUPERVISOR);
        $status = $this->postLabelChange(self::SUPERVISOR, $this->vocabularyId, 'name', '<i>stored property label</i>');
        $this->assertSame(302, $status);
        $this->assertSame('Changed', $this->propertyLabel('review:name'));
    }

    public function testDeleteRefusedForPermanentVocabulary()
    {
        $dcterms = $this->api()->read('vocabularies', ['prefix' => 'dcterms'])->getContent();
        $status = $this->requestAs(
            self::ADMIN,
            'POST',
            sprintf('/admin/vocabulary/%s/delete', $dcterms->id()),
            $this->csrfField(ConfirmForm::class)
        );
        $this->assertSame(403, $status);
        $this->assertTrue($this->vocabularyExists($dcterms->id()));
    }

    public function testUpdateReviewShowsTheFileAsText()
    {
        // A client, in place of a server, answers the URL with markup.ttl.
        $client = new class extends HttpClient {
            public $body;

            public function send(?Request $request = null)
            {
                return (new Response)->setStatusCode(200)->setContent($this->body);
            }
        };
        $client->body = file_get_contents(__DIR__ . '/_files/markup.ttl');
        $this->servedClient = $client;

        $status = $this->requestAs(self::ADMIN, 'POST', sprintf('/admin/vocabulary/%s/edit', $this->vocabularyId), [
            'vocabulary-info' => [
                'o:label' => 'Review',
                'o:comment' => '',
                'o:namespace_uri' => self::NAMESPACE_URI,
            ],
            'vocabulary-file' => [
                'import_type' => 'url',
                'url' => 'http://example.org/review.ttl',
                'format' => 'turtle',
            ],
            'vocabulary-advanced' => [
                'lang' => '',
                'label_property' => '',
                'comment_property' => '',
            ],
        ] + $this->csrfField(VocabularyForm::class));
        $this->assertSame(200, $status);
        $page = $this->getResponse()->getContent();
        // Changed and new terms' names, labels, and comments, from the file
        // and from Omeka, all as text.
        foreach (['file', 'stored', 'new'] as $source) {
            foreach (['class', 'property'] as $kind) {
                foreach (['label', 'comment'] as $field) {
                    $text = "<i>$source $kind $field</i>";
                    $this->assertStringContainsString(htmlspecialchars($text), $page);
                    $this->assertStringNotContainsString($text, $page);
                }
            }
        }
        $this->assertStringContainsString('<td>Fish&amp;Chips</td>', $page);
    }
}
