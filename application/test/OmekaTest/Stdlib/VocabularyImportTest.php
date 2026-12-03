<?php
namespace OmekaTest\Stdlib;

use Omeka\Api\Exception\ValidationException;
use Omeka\Entity\User;
use Omeka\Stdlib\VocabularyImport;
use Omeka\Test\DbTestCase;

/**
 * An import's steps: its start, its file page saved or filled in, what its
 * file says, the vocabulary Omeka has, the classes and properties it would
 * add, and the import itself.
 */
class VocabularyImportTest extends DbTestCase
{
    const NAMESPACE_URI = 'http://example.org/compare#';

    /**
     * @var \Laminas\ServiceManager\ServiceManager
     */
    protected $services;

    /**
     * @var VocabularyImport
     */
    protected $vocabularyImport;

    /**
     * The tokens of the imports a test starts, ended after it, so their files
     * don't stay.
     *
     * @var string[]
     */
    protected $tokens = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->services = self::getApplication()->getServiceManager();
        $admin = $this->services->get('Omeka\EntityManager')->getRepository(User::class)
            ->findOneBy(['email' => 'admin@example.com']);
        $this->services->get('Omeka\AuthenticationService')->getStorage()->write($admin);
        $this->vocabularyImport = $this->services->get('Omeka\VocabularyImport');
    }

    public function tearDown(): void
    {
        foreach ($this->tokens as $token) {
            $this->vocabularyImport->cancel($token);
        }
        $this->services->get('Omeka\AuthenticationService')->clearIdentity();
        parent::tearDown();
    }

    /**
     * Start an import and save its file page with one of RdfImporterTest's
     * files, as a module does, then fill in its details page.
     *
     * @return array The import, as VocabularyImport::getState() gives it
     */
    protected function start($file = 'compare.ttl', array $data = ['format' => 'turtle'], array $details = [])
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->vocabularyImport->savePage($token, 'file', $data, ['file' => __DIR__ . '/_files/' . $file]);
        if ($details) {
            $this->vocabularyImport->prefillPage($token, 'details', $details);
        }
        return $this->vocabularyImport->getState($token);
    }

    /**
     * Import the file of an import as the tests' vocabulary.
     *
     * @param array $import
     * @return \Omeka\Api\Representation\VocabularyRepresentation
     */
    protected function import(array $import)
    {
        return $this->vocabularyImport->finish($import['token'], [
            'o:namespace_uri' => self::NAMESPACE_URI,
            'o:prefix' => 'compare',
            'o:label' => 'Compare',
            'o:comment' => '',
        ]);
    }

    public function testGetGivesTheToken()
    {
        $import = $this->start();
        $this->assertSame(end($this->tokens), $import['token']);
    }

    public function testStartKeepsNothingAndLeadsToTheFilePage()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->assertSame(['token' => $token, 'files' => [], 'pages' => [], 'prefill' => []], $this->vocabularyImport->getState($token));
        $this->assertSame('/admin/vocabulary/import?token=' . $token, $this->vocabularyImport->getCurrentPageUrl($token));
    }

    public function testSavePageKeepsTheFormatAndLeadsToTheDetailsPage()
    {
        $import = $this->start();
        $this->assertSame(['format' => 'turtle', 'url' => null], $import['pages']['file']);
        $this->assertFileEquals(__DIR__ . '/_files/compare.ttl', $import['files']['source']);
        $this->assertSame('/admin/vocabulary/import-details?token=' . $import['token'], $this->vocabularyImport->getCurrentPageUrl($import['token']));
    }

    public function testSavePageGuessesAFormatItDoesNotOffer()
    {
        $this->assertSame('guess', $this->start('compare.ttl', ['format' => 'n3'])['pages']['file']['format']);
    }

    public function testARefusedSaveKeepsNothing()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        try {
            $this->vocabularyImport->savePage($token, 'file', ['format' => 'turtle'], ['file' => __DIR__ . '/_files/no-terms.ttl']);
            $this->fail('A file without terms was accepted');
        } catch (ValidationException $e) {
        }
        $import = $this->vocabularyImport->getState($token);
        $this->assertArrayNotHasKey('file', $import);
        $this->assertSame([], $import['files']);
    }

    public function testSavePageRefusesNeitherAFileNorAUrl()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Choose a file or enter a URL.');
        $this->vocabularyImport->savePage($token, 'file', ['format' => 'turtle']);
    }

    public function testSavePageRefusesBothAFileAndAUrl()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->expectException(\InvalidArgumentException::class);
        $this->vocabularyImport->savePage($token, 'file', ['url' => 'http://example.org/compare.ttl'], ['file' => __DIR__ . '/_files/compare.ttl']);
    }

    public function testSavePageRefusesTheDetailsPage()
    {
        $import = $this->start();
        $this->expectException(\InvalidArgumentException::class);
        $this->vocabularyImport->savePage($import['token'], 'details', []);
    }

    public function testSavePageRefusesAnEndedImport()
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This import has ended.');
        $this->vocabularyImport->savePage('unknown', 'file', ['format' => 'turtle'], ['file' => __DIR__ . '/_files/compare.ttl']);
    }

    public function testSavingAgainReplacesTheFile()
    {
        $import = $this->start();
        $first = $import['files']['source'];
        $this->vocabularyImport->savePage($import['token'], 'file', ['format' => 'guess'], ['file' => __DIR__ . '/_files/compare.ttl']);
        $import = $this->vocabularyImport->getState($import['token']);
        $this->assertFileDoesNotExist($first);
        $this->assertSame('guess', $import['pages']['file']['format']);
    }

    public function testTheDetailsPageReadsOnlyItsOwnFieldsFromWhatWasFilledIn()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->vocabularyImport->prefillPage($token, 'details', ['o:label' => 'Handed', 'lang' => 'fr', 'format' => 'turtle']);
        $this->vocabularyImport->prefillPage($token, 'details', ['o:label' => 'Handed again']);
        $import = $this->vocabularyImport->getState($token);
        // Each value replaces any filled in before, and format, the file
        // page's, isn't one of the details page's choices.
        $fileDetails = ['label' => 'From the file', 'comment' => null, 'namespace_uri' => self::NAMESPACE_URI, 'prefix' => 'compare', 'lang' => null];
        $this->assertSame('Handed again', $this->vocabularyImport->getStartingFields($import, $fileDetails)['o:label']);
        $this->assertSame(['lang' => 'fr'], $this->vocabularyImport->getStartingChoices($import, $fileDetails, null));
        // Filling in isn't saving: the user still starts on the file page.
        $this->assertSame('/admin/vocabulary/import?token=' . $token, $this->vocabularyImport->getCurrentPageUrl($token));
    }

    public function testPrefillPageRefusesAPageTheImportDoesNotHave()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->expectException(\InvalidArgumentException::class);
        $this->vocabularyImport->prefillPage($token, 'review', []);
    }

    public function testGetFileDetailsReadsTheFile()
    {
        $details = $this->vocabularyImport->getFileDetails($this->start(), 'en_US');
        $this->assertSame(self::NAMESPACE_URI, $details['namespace_uri']);
    }

    public function testStartingFieldsAreTheFilesWithThePrefilledOnesOver()
    {
        $import = $this->start('compare.ttl', ['format' => 'turtle'], ['o:label' => 'Handed', 'o:prefix' => 'handed']);
        $fileDetails = ['label' => 'From the file', 'comment' => 'Its comment', 'namespace_uri' => self::NAMESPACE_URI, 'prefix' => 'compare'];
        $this->assertSame([
            'o:label' => 'Handed',
            'o:comment' => 'Its comment',
            'o:namespace_uri' => self::NAMESPACE_URI,
            'o:prefix' => 'handed',
        ], $this->vocabularyImport->getStartingFields($import, $fileDetails));
    }

    public function testStartingChoicesAreTheFilesLanguageThenHowTheVocabularyWasReadThenThePrefilledOnes()
    {
        $vocabulary = $this->import($this->start());
        $fileDetails = ['lang' => 'en'];
        // The file's language nearest the installation's.
        $this->assertSame(['lang' => 'en'], $this->vocabularyImport->getStartingChoices($this->start(), $fileDetails, null));
        $import = $this->start('compare.ttl', ['format' => 'turtle'], ['lang' => 'fr']);
        $this->assertSame(['lang' => 'fr'], $this->vocabularyImport->getStartingChoices($import, $fileDetails, null));
        // Read as turtle alone, so the other choices start on their defaults.
        $this->assertSame([
            'lang' => 'fr',
            'label_property' => null,
            'comment_property' => null,
        ], $this->vocabularyImport->getStartingChoices($import, $fileDetails, $vocabulary));
    }

    public function testGetImportOptionsGivesEachChoice()
    {
        $import = $this->start();
        $this->assertSame([
            'format' => 'turtle',
            'lang' => 'fr',
            'label_property' => null,
            'comment_property' => null,
        ], $this->vocabularyImport->getImportOptions($import, ['lang' => 'fr', 'format' => 'n3']));
    }

    public function testGetMembersRefusesANamespaceWithoutTerms()
    {
        $import = $this->start();
        $members = $this->vocabularyImport->getMembers($import, self::NAMESPACE_URI, ['format' => 'turtle']);
        $this->assertArrayHasKey('Thing', $members['classes']);
        $this->expectException(ValidationException::class);
        $this->vocabularyImport->getMembers($import, 'http://example.org/other#', ['format' => 'turtle']);
    }

    public function testImportEndsTheImport()
    {
        $import = $this->start();
        $vocabulary = $this->import($import);
        $this->assertSame(self::NAMESPACE_URI, $vocabulary->namespaceUri());
        $this->assertNull($this->vocabularyImport->getState($import['token']));
    }

    public function testImportRefusesAnEndedImport()
    {
        $import = $this->start();
        $this->vocabularyImport->cancel($import['token']);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This import has ended.');
        $this->import($import);
    }

    public function testFinishRefusesBeforeTheFilePageIsSaved()
    {
        $token = $this->tokens[] = $this->vocabularyImport->start();
        $this->expectException(\LogicException::class);
        $this->vocabularyImport->finish($token);
    }

    public function testCancelEndsTheImport()
    {
        $import = $this->start();
        $this->vocabularyImport->cancel($import['token']);
        $this->assertNull($this->vocabularyImport->getState($import['token']));
        $this->assertFileDoesNotExist($import['files']['source']);
    }

    public function testARefusedImportGoesOn()
    {
        $import = $this->start();
        try {
            $this->vocabularyImport->finish($import['token'], [
                'o:namespace_uri' => self::NAMESPACE_URI,
                'o:prefix' => 'not a prefix',
                'o:label' => 'Compare',
                'o:comment' => '',
            ]);
            $this->fail('The import was accepted');
        } catch (ValidationException $e) {
        }
        $this->assertNotNull($this->vocabularyImport->getState($import['token']));
    }

    public function testFindVocabularyUnderAnyForm()
    {
        $vocabulary = $this->import($this->start());
        $this->assertSame($vocabulary->id(), $this->vocabularyImport->findVocabulary('https://example.org/compare/')->id());
        $this->assertNull($this->vocabularyImport->findVocabulary('http://example.org/other#'));
        $this->assertNull($this->vocabularyImport->findVocabulary(''));
    }
}
