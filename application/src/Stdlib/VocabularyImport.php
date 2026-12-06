<?php
namespace Omeka\Stdlib;

use Laminas\Router\RouteStackInterface;
use Omeka\Api\Adapter\VocabularyAdapter;
use Omeka\Api\Exception\ValidationException;
use Omeka\File\Stager;

/**
 * Imports of vocabulary files, in two pages: the file, then the vocabulary's
 * details. start() takes no data, and either page may be filled in with
 * prefillPage().
 *
 * The file page is saved with savePage($token, 'file', $data, $files):
 * - $data['format']: one of RdfImporter::FORMATS, else it's guessed
 * - $data['url']: the URL of the file, or
 * - $files['file']: the path of the file
 * A copy is staged, so the caller may delete its own. A file that can't be
 * read, or has no classes or properties, is refused.
 *
 * The details page's Import calls finish($token, $data) with the vocabulary's
 * fields (FIELDS) and the choices made (CHOICES), ignoring other keys.
 * finish() returns the new vocabulary.
 *
 * An import, as getState() gives it:
 * - token
 * - files: source, the staged file's path
 * - pages: file, the file page's format and url, once it's saved
 * - prefill: what each page was filled in with, by page
 */
class VocabularyImport extends AbstractWorkflow
{
    const PAGES = ['file' => 'import', 'details' => 'import-details'];

    const ENDED_MESSAGE = 'This import has ended.'; // @translate

    /**
     * The vocabulary's fields, on the details page.
     */
    const FIELDS = ['o:label', 'o:comment', 'o:namespace_uri', 'o:prefix'];

    /**
     * The import options chosen on the details page.
     */
    const CHOICES = ['lang', 'label_property', 'comment_property'];

    /**
     * @var RdfImporter
     */
    protected $rdfImporter;

    /**
     * @var RouteStackInterface
     */
    protected $router;

    /**
     * @var VocabularyAdapter
     */
    protected $vocabularyAdapter;

    public function __construct(RdfImporter $rdfImporter, Stager $stager, RouteStackInterface $router,
        VocabularyAdapter $vocabularyAdapter, WorkflowStates $workflowStates
    ) {
        parent::__construct($workflowStates, $stager);
        $this->rdfImporter = $rdfImporter;
        $this->router = $router;
        $this->vocabularyAdapter = $vocabularyAdapter;
    }

    /**
     * Get what an import's file says of its vocabulary.
     *
     * @see RdfImporter::getVocabularyDetails()
     * @param array $import As getState() gives it, its file page saved
     * @param string|null $lang The language to prefer, such as the
     *   installation's locale
     * @return array
     */
    public function getFileDetails(array $import, $lang = null)
    {
        return $this->rdfImporter->getVocabularyDetails('file', [
            'file' => $this->getFile($import, 'source'),
            'format' => $this->getPageEntries($import, 'file')['format'],
            'lang' => $lang,
        ]);
    }

    /**
     * Get the vocabulary Omeka has under any form of a namespace URI.
     *
     * @param string $namespaceUri
     * @return \Omeka\Api\Representation\VocabularyRepresentation|null
     */
    public function findVocabulary($namespaceUri)
    {
        if ('' === (string) $namespaceUri) {
            return null;
        }
        $vocabulary = $this->vocabularyAdapter->findByNamespaceUri($namespaceUri);
        if (!$vocabulary) {
            return null;
        }
        return $this->vocabularyAdapter->getRepresentation($vocabulary);
    }

    /**
     * Get the fields the details page starts with: what the file says of its
     * vocabulary, with any the page was filled in with in their place.
     *
     * @param array $import As getState() gives it
     * @param array $fileDetails As getFileDetails() gives them
     * @return array o:label, o:comment, o:namespace_uri, and o:prefix
     */
    public function getStartingFields(array $import, array $fileDetails)
    {
        return array_replace([
            'o:label' => $fileDetails['label'],
            'o:comment' => $fileDetails['comment'],
            'o:namespace_uri' => $fileDetails['namespace_uri'],
            'o:prefix' => $fileDetails['prefix'],
        ], array_intersect_key($this->getPrefill($import, 'details'), array_flip(self::FIELDS)));
    }

    /**
     * Get the choices the details page starts with: the file's language
     * nearest the installation's, or how an updatable vocabulary's file was
     * last read, so Review changes reads it the same way; any the page was
     * filled in with take their place.
     *
     * @param array $import As getState() gives it
     * @param array $fileDetails As getFileDetails() gives them
     * @param \Omeka\Api\Representation\VocabularyRepresentation|null $updatable
     * @return array
     */
    public function getStartingChoices(array $import, array $fileDetails, $updatable)
    {
        // Null is First available.
        $startingChoices = ['lang' => $fileDetails['lang'] ?? null];
        $stored = $updatable ? $updatable->importOptions() : null;
        if (null !== $stored) {
            // Null for a choice not stored, which starts its field on the
            // default.
            foreach (self::CHOICES as $choice) {
                $startingChoices[$choice] = $stored[$choice] ?? null;
            }
        }
        return array_replace($startingChoices, array_intersect_key($this->getPrefill($import, 'details'), array_flip(self::CHOICES)));
    }

    /**
     * Get an import's import options: its format, and each choice, null where
     * none was made.
     *
     * @param array $import As getState() gives it, its file page saved
     * @param array $chosen The import options chosen on the page, each left
     *   out where none was made
     * @return array format, lang, label_property, comment_property
     */
    public function getImportOptions(array $import, array $chosen)
    {
        $importOptions = ['format' => $this->getPageEntries($import, 'file')['format']];
        foreach (self::CHOICES as $choice) {
            $importOptions[$choice] = $chosen[$choice] ?? null;
        }
        return $importOptions;
    }

    /**
     * Get the classes and properties importing would add, refusing a file
     * with none in the namespace.
     *
     * @param array $import As getState() gives it, its file page saved
     * @param string $namespaceUri
     * @param array $importOptions format, lang, label_property, comment_property
     * @return array Labels and comments by local name, by kind
     * @throws ValidationException When the file has no classes or properties
     *   in the namespace
     */
    public function getMembers(array $import, $namespaceUri, array $importOptions)
    {
        $options = ['file' => $this->getFile($import, 'source')] + $importOptions;
        $this->rdfImporter->checkHasMembers('file', $namespaceUri, $options);
        return $this->rdfImporter->getMembers('file', $namespaceUri, $options);
    }

    /**
     * The file page keeps its format, else a guess, and its URL, if any; its
     * staged file is refused if it can't be read or has no classes or
     * properties. The details page keeps only its fields and choices; the API
     * checks the fields' values when apply() imports the vocabulary.
     */
    protected function validatePage($page, array $data, array $files, array $state)
    {
        if ('details' === $page) {
            return array_intersect_key($data, array_flip(array_merge(self::FIELDS, self::CHOICES)));
        }
        $format = $data['format'] ?? 'guess';
        if (!in_array($format, RdfImporter::FORMATS, true)) {
            $format = 'guess';
        }
        $this->rdfImporter->getVocabularyDetails('file', ['file' => $files['source'], 'format' => $format]);
        $url = trim((string) ($data['url'] ?? ''));
        return [
            'format' => $format,
            'url' => '' === $url ? null : $url,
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
        return $this->router->assemble(['controller' => 'vocabulary', 'action' => $action], [
            'name' => 'admin/default',
            'query' => ['token' => $token],
        ]);
    }

    /**
     * Import the vocabulary, with the details page's fields, read with the
     * file page's format and the details page's choices.
     *
     * @return \Omeka\Api\Representation\VocabularyRepresentation
     */
    protected function apply(array $state, array $data)
    {
        // Only the vocabulary's own fields, since the importer hands the API
        // all it's given.
        $vocabulary = array_intersect_key($data, array_flip(self::FIELDS));
        $importOptions = $this->getImportOptions($state, $data);
        $response = $this->rdfImporter->import('file', $vocabulary, ['file' => $this->getFile($state, 'source')] + $importOptions);
        return $response->getContent();
    }
}
