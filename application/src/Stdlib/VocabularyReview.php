<?php
namespace Omeka\Stdlib;

use Doctrine\ORM\EntityManager;
use Laminas\Router\RouteStackInterface;
use Omeka\Api\Adapter\VocabularyAdapter;
use Omeka\Api\Exception\ValidationException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Entity\Vocabulary;
use Omeka\File\Stager;
use Omeka\Permissions\Exception\PermissionDeniedException;

/**
 * Reviews of the changes a file would make to a vocabulary, in two pages: the
 * file, then the review of its changes. Either page may be filled in with
 * prefillPage().
 *
 * start($data) takes vocabulary_id, the vocabulary to review, which the user
 * must be allowed to change; and optionally new_namespace_uri, another form
 * of its namespace URI, such as https for http, that the file's terms use and
 * no other vocabulary has. Accepting the changes moves the vocabulary to it.
 *
 * The file page is saved with savePage($token, 'file', $data, $files):
 * - $data['format']: one of RdfImporter::FORMATS, else it's guessed
 * - $data['url']: the URL of the file, or
 * - $files['file']: the path of the file
 * A copy is staged, so the caller may delete its own, and replaces any saved
 * before. A file that can't be read, has no terms in the namespace, or has
 * terms too long to store is refused.
 *
 * The review page's choices start from what it was filled in with, else the
 * vocabulary's import options, else a guess
 * (RdfImporter::guessImportOptions()), so fill it in before saving the file
 * page to steer the guess. Its Accept calls finish($token, $data) with the
 * choices made (CHOICES); any not given are those worked out when the file
 * page was saved.
 *
 * A review, as getState() gives it:
 * - token
 * - files: source, the staged file's path
 * - vocabulary_id and new_namespace_uri
 * - pages: file, the file page's format, url, and import_options, the
 *   choices worked out when it was saved, once it's saved
 * - prefill: what each page was filled in with, by page
 */
class VocabularyReview extends AbstractWorkflow
{
    const PAGES = ['file' => 'update', 'review' => 'review'];

    const ENDED_MESSAGE = 'This review has ended.'; // @translate

    /**
     * The import options chosen on the review page. In what it's filled in
     * with, null chooses the default (First available, or the default
     * property), and "" is as if left out.
     */
    const CHOICES = ['lang', 'label_property', 'comment_property'];

    /**
     * @var RdfImporter
     */
    protected $rdfImporter;

    /**
     * @var ApiManager
     */
    protected $apiManager;

    /**
     * @var EntityManager
     */
    protected $entityManager;

    /**
     * @var RouteStackInterface
     */
    protected $router;

    /**
     * @var VocabularyAdapter
     */
    protected $vocabularyAdapter;

    public function __construct(RdfImporter $rdfImporter, Stager $stager,
        ApiManager $apiManager, EntityManager $entityManager, RouteStackInterface $router,
        VocabularyAdapter $vocabularyAdapter, WorkflowStates $workflowStates
    ) {
        parent::__construct($workflowStates, $stager);
        $this->rdfImporter = $rdfImporter;
        $this->apiManager = $apiManager;
        $this->entityManager = $entityManager;
        $this->router = $router;
        $this->vocabularyAdapter = $vocabularyAdapter;
    }

    /**
     * Get the import options to draw a review page with: those chosen, else
     * those it was filled in with, else those it started with.
     *
     * @param array $review As getState() gives it, its file page saved
     * @param array $chosen The choices made (CHOICES); other keys are ignored
     * @return array
     */
    public function getImportOptions(array $review, array $chosen = [])
    {
        // "" is as if left out (CHOICES).
        $prefilled = [];
        foreach ($this->getPrefill($review, 'review') as $key => $value) {
            if (in_array($key, self::CHOICES, true) && '' !== $value) {
                $prefilled[$key] = $value;
            }
        }
        return array_intersect_key($chosen, array_flip(self::CHOICES)) + $prefilled + $this->getPageEntries($review, 'file')['import_options'];
    }

    /**
     * Get the changes a review's file would make, read with the given import
     * options.
     *
     * @see RdfImporter::getDiff()
     * @param array $review
     * @param array $importOptions
     * @return array
     */
    public function getDiff(array $review, array $importOptions)
    {
        return $this->rdfImporter->getDiff('file', $this->getNamespaceUri($review), [
            'file' => $this->getFile($review, 'source'),
            'vocabulary_id' => $review['vocabulary_id'],
        ] + $importOptions);
    }

    /**
     * Get the classes and properties the vocabulary has that a review's file
     * doesn't.
     *
     * @see RdfImporter::getMembersNotInFile()
     * @param array $review
     * @param array $importOptions
     * @return array
     */
    public function getMembersNotInFile(array $review, array $importOptions)
    {
        return $this->rdfImporter->getMembersNotInFile('file', $this->getNamespaceUri($review), [
            'file' => $this->getFile($review, 'source'),
            'vocabulary_id' => $review['vocabulary_id'],
        ] + $importOptions);
    }

    /**
     * Get the languages of a review's file.
     *
     * @see RdfImporter::getLanguages()
     * @param array $review
     * @param array $importOptions
     * @return string[]
     */
    public function getLanguages(array $review, array $importOptions)
    {
        return $this->rdfImporter->getLanguages('file', $this->getNamespaceUri($review), [
            'file' => $this->getFile($review, 'source'),
        ] + $importOptions);
    }

    /**
     * Get the vocabulary a review is to change, first checking that the user
     * may change it, and that any new namespace URI is another form of its own
     * that no other vocabulary has.
     *
     * @param int $vocabularyId
     * @param array $options As start() is given them
     * @return \Omeka\Api\Representation\VocabularyRepresentation
     * @throws PermissionDeniedException
     * @throws \InvalidArgumentException
     * @throws ValidationException
     */
    protected function getVocabularyToReview($vocabularyId, array $options)
    {
        $vocabulary = $this->apiManager->read('vocabularies', $vocabularyId)->getContent();
        if (!$vocabulary->userMayUpdate()) {
            throw new PermissionDeniedException('User does not have permission to update this vocabulary');
        }
        $newNamespaceUri = $options['new_namespace_uri'] ?? null;
        if (null === $newNamespaceUri || $newNamespaceUri === $vocabulary->namespaceUri()) {
            return $vocabulary;
        }
        // Compared both ways: http://example.org/ns// has
        // http://example.org/ns# among its forms, but not the other way.
        if (!$this->isNamespaceUriFormOf($newNamespaceUri, $vocabulary->namespaceUri())
            && !$this->isNamespaceUriFormOf($vocabulary->namespaceUri(), $newNamespaceUri)
        ) {
            throw new \InvalidArgumentException('A review\'s new namespace URI must be another form of the vocabulary\'s.');
        }
        // Namespace URIs are unique ignoring capitals, so a change only in
        // capitals can't be another vocabulary's.
        if (strtolower($newNamespaceUri) === strtolower($vocabulary->namespaceUri())) {
            return $vocabulary;
        }
        // Refused at the start, where the caller can still say why, as the
        // API would refuse it at Accept: another vocabulary has exactly it.
        $other = $this->vocabularyAdapter->findByNamespaceUri($newNamespaceUri, $vocabulary->id());
        if ($other && strtolower($other->getNamespaceUri()) === strtolower($newNamespaceUri)) {
            $exception = new ValidationException;
            $exception->getErrorStore()->addError('o:namespace_uri', new Message(
                'The namespace URI "%s" is already taken.', // @translate
                $newNamespaceUri
            ));
            throw $exception;
        }
        return $vocabulary;
    }

    /**
     * Whether a URI is one of a namespace URI's forms
     * (Vocabulary::getNamespaceUriForms()), ignoring capitals.
     *
     * @param string $uri
     * @param string $namespaceUri
     * @return bool
     */
    protected function isNamespaceUriFormOf($uri, $namespaceUri)
    {
        $forms = array_map('strtolower', Vocabulary::getNamespaceUriForms($namespaceUri));
        return in_array(strtolower($uri), $forms, true);
    }

    /**
     * Get the import options a review starts with: as given, else as stored,
     * else as guessed.
     *
     * @param \Omeka\Api\Representation\VocabularyRepresentation $vocabulary
     * @param array $review
     * @param array $given The import options given to start the review with
     * @return array
     */
    protected function getStartingImportOptions($vocabulary, array $review, array $given)
    {
        // "" is as if left out (CHOICES).
        $importOptions = [];
        foreach ($given as $key => $value) {
            if (in_array($key, Vocabulary::IMPORT_OPTIONS, true) && '' !== $value) {
                $importOptions[$key] = $value;
            }
        }
        $stored = $vocabulary->importOptions();
        if (null !== $stored) {
            return $importOptions + $stored;
        }
        if (!array_key_exists('lang', $importOptions) || !array_key_exists('comment_property', $importOptions)) {
            $guess = $this->rdfImporter->guessImportOptions('file', $this->getNamespaceUri($review), [
                'file' => $this->getFile($review, 'source'),
                'vocabulary_id' => $vocabulary->id(),
            ] + $importOptions);
            $importOptions += $guess;
        }
        return $importOptions;
    }

    /**
     * Get the namespace URI a review reads its file with: the new one, if
     * any, else the vocabulary's.
     *
     * @param array $review
     * @return string
     */
    protected function getNamespaceUri(array $review)
    {
        return $review['new_namespace_uri']
            ?? $this->apiManager->read('vocabularies', $review['vocabulary_id'])->getContent()->namespaceUri();
    }

    /**
     * Check the vocabulary a review is about, and any new namespace URI.
     *
     * @throws PermissionDeniedException When the user may not change the
     *   vocabulary
     * @throws \InvalidArgumentException When there's no vocabulary_id, or the
     *   new namespace URI isn't a form of the vocabulary's
     * @throws ValidationException When another vocabulary has the new
     *   namespace URI
     */
    protected function getStartingState(array $data)
    {
        if (!isset($data['vocabulary_id'])) {
            throw new \InvalidArgumentException('A review starts with a vocabulary_id.');
        }
        $vocabulary = $this->getVocabularyToReview($data['vocabulary_id'], $data);
        $newNamespaceUri = $data['new_namespace_uri'] ?? null;
        return [
            'vocabulary_id' => $vocabulary->id(),
            // The vocabulary's own is no change.
            'new_namespace_uri' => $newNamespaceUri === $vocabulary->namespaceUri() ? null : $newNamespaceUri,
        ];
    }

    /**
     * The file page keeps its format, else a guess, its URL, if any, and the
     * import options the review page starts with; its staged file is refused
     * if it has no terms in the namespace or terms too long to store. The
     * review page keeps only its choices, so the format stays the file page's.
     */
    protected function validatePage($page, array $data, array $files, array $state)
    {
        if ('review' === $page) {
            return array_intersect_key($data, array_flip(self::CHOICES));
        }
        $format = $data['format'] ?? 'guess';
        if (!in_array($format, RdfImporter::FORMATS, true)) {
            $format = 'guess';
        }
        // The staged file, as getState() will give it, for the methods that
        // read it.
        $state['files'] = ['source' => $files['source']];
        $vocabulary = $this->apiManager->read('vocabularies', $state['vocabulary_id'])->getContent();
        $importOptions = $this->getStartingImportOptions($vocabulary, $state, ['format' => $format] + $this->getPrefill($state, 'review'));
        // Without terms in the namespace, every term would seem dropped from
        // the file.
        $this->rdfImporter->checkHasMembers('file', $this->getNamespaceUri($state), [
            'file' => $files['source'],
            'format' => $format,
        ]);
        // Refuses terms too long to store.
        $this->getDiff($state, $importOptions);
        $url = trim((string) ($data['url'] ?? ''));
        return [
            'format' => $format,
            'url' => '' === $url ? null : $url,
            'import_options' => $importOptions,
        ];
    }

    /**
     * Stage a copy of the file page's file, kept as source: the one at a URL,
     * fetched once, or the one at a path.
     *
     * @throws ValidationException When there's neither, or the file can't be
     *   fetched or read
     * @throws \InvalidArgumentException When there are both
     */
    protected function stageFiles($page, array $data, array $files)
    {
        $url = trim((string) ($data['url'] ?? ''));
        $filePath = $files['file'] ?? null;
        if ('' !== $url && null !== $filePath) {
            throw new \InvalidArgumentException('Give a file or a URL, not both.');
        }
        if ('' === $url && null === $filePath) {
            throw new ValidationException('Choose a file or enter a URL.'); // @translate
        }
        try {
            if ('' !== $url) {
                return ['source' => $this->stager->stageContents($this->rdfImporter->fetchFile($url))];
            }
            return parent::stageFiles($page, $data, ['source' => $filePath]);
        } catch (\Omeka\File\Exception\RuntimeException $e) {
            // The staging failure's own message names a path on the server.
            throw new ValidationException('Could not read vocabulary file.', 0, $e); // @translate
        }
    }

    protected function getPageUrl($token, $action, array $state)
    {
        return $this->router->assemble(
            ['controller' => 'vocabulary', 'id' => $state['vocabulary_id'], 'action' => $action],
            ['name' => 'admin/id', 'query' => ['token' => $token]]
        );
    }

    /**
     * Accept a review's changes, with any new namespace URI and the import
     * options, in one transaction. When they're refused, nothing changes.
     *
     * @throws PermissionDeniedException When the user may not change the
     *   vocabulary
     */
    protected function apply(array $state, array $data)
    {
        // The importer writes to the vocabulary directly, without the API's
        // permission checks, so check them here, as start() did.
        $this->getVocabularyToReview($state['vocabulary_id'], []);
        // The review page's choices, else those worked out when the file page
        // was saved. A prefill isn't read here: it filled in the page's form,
        // whose submit carries it.
        $importOptions = $data + $this->getPageEntries($state, 'file')['import_options'];
        $diff = $this->getDiff($state, $importOptions);
        $update = ['o:import_options' => array_intersect_key($importOptions, array_flip(Vocabulary::IMPORT_OPTIONS))];
        if (null !== $state['new_namespace_uri']) {
            $update['o:namespace_uri'] = $state['new_namespace_uri'];
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->apiManager->update('vocabularies', $state['vocabulary_id'], $update, [], ['isPartial' => true]);
            $this->rdfImporter->update($state['vocabulary_id'], $diff);
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            throw $e;
        }
    }
}
