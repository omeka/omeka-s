<?php
namespace Omeka\Stdlib;

use Laminas\Http\Client as LaminasClient;
use Laminas\Http\Request as LaminasRequest;
use Laminas\Http\Response as LaminasResponse;
use Omeka\Api\Exception\ValidationException;
use Omeka\Test\DbTestCase;

class RdfImporterTest extends DbTestCase
{
    /**
     * @var RdfImporter
     */
    protected $rdfImporter;

    public function setUp(): void
    {
        parent::setUp();

        $services = self::getApplication()->getServiceManager();
        $apiManager = $services->get('Omeka\ApiManager');
        $entityManager = $services->get('Omeka\EntityManager');
        $this->rdfImporter = new RdfImporter($apiManager, $entityManager);
    }

    public function testGetMembers()
    {
        $strategy = 'file';
        $namespaceUri = 'http://localhost.test';
        $options = [
            'format' => 'jsonld',
            'file' => __DIR__ . '/_files/test.json',
        ];
        // Issue in library ml/jsonld for php 7.2
        // @see https://github.com/lanthaler/JsonLD/pull/92
        $members = $this->rdfImporter->getMembers($strategy, $namespaceUri, $options);
        $this->assertNotNull($members);
    }

    /**
     * The terms of one of the tests' files.
     *
     * @param string $file A file in _files
     * @param string $namespaceUri
     * @param array $options The import options
     * @return array
     */
    protected function members($file, $namespaceUri, array $options = [])
    {
        return $this->rdfImporter->getMembers('file', $namespaceUri, ['file' => __DIR__ . '/_files/' . $file] + $options);
    }

    /**
     * Import padded-local-names.rdf, its local names trimmed by the API.
     *
     * @param array $importOptions
     * @return \Omeka\Api\Representation\VocabularyRepresentation
     */
    protected function importPaddedLocalNames(array $importOptions = [])
    {
        return $this->rdfImporter->import('file', [
            'o:namespace_uri' => 'http://example.org/names#',
            'o:prefix' => 'names',
            'o:label' => 'Names',
        ], [
            'file' => __DIR__ . '/_files/padded-local-names.rdf',
            'format' => 'rdfxml',
        ] + $importOptions)->getContent();
    }

    public function testLocalNamesAreTrimmedAsTheApiTrimsThem()
    {
        $members = $this->members('padded-local-names.rdf', 'http://example.org/names#', ['format' => 'rdfxml']);
        // Whatever the white space around them: a space after, a space
        // before, or a tab after.
        $this->assertSame(['Work'], array_keys($members['classes']));
        $this->assertSame(['timeOfPublication', 'publisher', 'edition', 'isbn', 'pages'], array_keys($members['properties']));
        // A term with no label has its local name for one, trimmed too.
        $this->assertSame(['label' => 'pages', 'comment' => null], $members['properties']['pages']);
    }

    public function testComparingAFileWithWhiteSpaceAroundItsLocalNames()
    {
        // Compared with the vocabulary imported from it, it has no changes:
        // no term is new.
        $this->importPaddedLocalNames();
        $this->assertSame([
            'classes' => ['new' => [], 'label' => [], 'comment' => []],
            'properties' => ['new' => [], 'label' => [], 'comment' => []],
        ], $this->rdfImporter->getDiff('file', 'http://example.org/names#', [
            'file' => __DIR__ . '/_files/padded-local-names.rdf',
            'format' => 'rdfxml',
        ]));
    }

    public function testUpdatingFromAFileWithWhiteSpaceAroundItsLocalNames()
    {
        // Imported in French, then updated in English.
        $vocabularyId = $this->importPaddedLocalNames(['lang' => 'fr'])->id();
        $diff = $this->rdfImporter->getDiff('file', 'http://example.org/names#', [
            'file' => __DIR__ . '/_files/padded-local-names.rdf',
            'format' => 'rdfxml',
            'lang' => 'en',
        ]);
        $this->rdfImporter->update($vocabularyId, $diff);
        $api = self::getApplication()->getServiceManager()->get('Omeka\ApiManager');
        $labels = [];
        foreach (['resource_classes', 'properties'] as $resource) {
            foreach ($api->search($resource, ['vocabulary_id' => $vocabularyId])->getContent() as $term) {
                $labels[$term->localName()] = $term->label();
            }
        }
        ksort($labels);
        // Each term's label changed in place, and no term was added beside
        // it. Without the trim, the database refuses a second term whose name
        // differs by a space after, but takes one that differs by a space
        // before or a tab.
        $this->assertSame([
            'Work' => 'Creative work',
            'edition' => 'Edition',
            'isbn' => 'isbn',
            'pages' => 'pages',
            'publisher' => 'Publisher',
            'timeOfPublication' => 'Time of publication',
        ], $labels);
    }

    public function testLabelsAreTrimmedAsTheApiTrimsThem()
    {
        $members = $this->members('padded-labels.ttl', 'http://example.org/padded#', ['format' => 'turtle']);
        $this->assertSame('Padded', $members['classes']['Thing']['label']);
        $this->assertSame(str_repeat('x', 255), $members['properties']['full']['label']);
        // At the limit once trimmed, so imported rather than refused.
        $vocabulary = $this->rdfImporter->import('file', [
            'o:namespace_uri' => 'http://example.org/padded#',
            'o:prefix' => 'padded',
            'o:label' => 'Padded',
        ], [
            'file' => __DIR__ . '/_files/padded-labels.ttl',
            'format' => 'turtle',
        ])->getContent();
        $this->assertSame(1, $vocabulary->propertyCount());
    }

    public function testComparingAFileWithPaddedLabels()
    {
        // Compared with the vocabulary imported from it, no label has
        // changed.
        $options = ['file' => __DIR__ . '/_files/padded-labels.ttl', 'format' => 'turtle'];
        $this->rdfImporter->import('file', [
            'o:namespace_uri' => 'http://example.org/padded#',
            'o:prefix' => 'padded',
            'o:label' => 'Padded',
        ], $options);
        $diff = $this->rdfImporter->getDiff('file', 'http://example.org/padded#', $options);
        $this->assertSame([], $diff['classes']['label']);
        $this->assertSame([], $diff['properties']['label']);
    }

    /**
     * A client answering the importer's requests in turn, keeping each one's
     * Accept header. Like Laminas' client told to follow no redirects, it
     * moves to a redirect's location without following it.
     *
     * @param LaminasResponse[] $responses
     * @return LaminasClient
     */
    protected function answerFetches(array $responses)
    {
        $client = new class extends LaminasClient {
            public $responses = [];
            public $accepts = [];

            public function send(?LaminasRequest $request = null)
            {
                $accept = $this->getRequest()->getHeaders()->get('Accept');
                $this->accepts[] = $accept ? $accept->getFieldValue() : null;
                $response = array_shift($this->responses);
                if ($response->isRedirect()) {
                    $this->resetParameters(false, false);
                    $this->setUri($response->getHeaders()->get('Location')->getFieldValue());
                }
                return $response;
            }
        };
        $client->responses = $responses;
        return $client;
    }

    protected function redirectTo($location)
    {
        $response = (new LaminasResponse)->setStatusCode(302);
        $response->getHeaders()->addHeaderLine('Location', $location);
        return $response;
    }

    /**
     * A file a server sends, with the media type it gives, if any.
     *
     * @param string $body
     * @param string|null $contentType
     * @return LaminasResponse
     */
    protected function fileResponse($body, $contentType = null)
    {
        $response = (new LaminasResponse)->setStatusCode(200)->setContent($body);
        if (null !== $contentType) {
            $response->getHeaders()->addHeaderLine('Content-Type', $contentType);
        }
        return $response;
    }

    protected function fetchingImporter(LaminasClient $client)
    {
        $services = self::getApplication()->getServiceManager();
        return new RdfImporter($services->get('Omeka\ApiManager'), $services->get('Omeka\EntityManager'), $client);
    }

    /**
     * The classes the importer reads from http://example.org/vocabulary,
     * which the client answers in place of a server.
     *
     * @param LaminasClient $client
     * @param array $options The import options
     * @return array
     */
    protected function classesAtUrl(LaminasClient $client, array $options = [])
    {
        return $this->fetchingImporter($client)->getMembers('url', 'http://example.org/fetched#', $options + [
            'url' => 'http://example.org/vocabulary',
        ])['classes'];
    }

    public function testReadingAUrlAsksForRdfAtEachRedirect()
    {
        // As purl.org's addresses redirect, where a server that answers by
        // format would send its web page to a request without the header.
        $client = $this->answerFetches([
            $this->redirectTo('https://example.org/vocabulary'),
            $this->redirectTo('https://example.org/vocabulary.ttl'),
            $this->fileResponse('<http://example.org/fetched#Thing> a <http://www.w3.org/2000/01/rdf-schema#Class> .', 'text/turtle'),
        ]);
        $this->assertSame(['Thing'], array_keys($this->classesAtUrl($client)));
        $this->assertCount(3, $client->accepts);
        foreach ($client->accepts as $accept) {
            $this->assertStringContainsString('text/turtle', (string) $accept);
        }
        $this->assertSame('https://example.org/vocabulary.ttl', $client->getUri()->toString());
    }

    public function testReadingAUrlStopsAfterTooManyRedirects()
    {
        $responses = [];
        for ($i = 0; $i <= RdfImporter::MAX_REDIRECTS + 1; $i++) {
            $responses[] = $this->redirectTo('https://example.org/' . $i);
        }
        $client = $this->answerFetches($responses);
        try {
            $this->classesAtUrl($client);
            $this->fail('The redirects were followed without end');
        } catch (ValidationException $e) {
            $this->assertSame('Could not load vocabulary from URL.', $e->getMessage());
        }
        // The first request and one for each redirect followed.
        $this->assertCount(RdfImporter::MAX_REDIRECTS + 1, $client->accepts);
    }

    public function testReadingAPrivateAddressIsRefused()
    {
        // Through the url case, which importing and updating from a URL use.
        $rdfImporter = self::getApplication()->getServiceManager()->get('Omeka\RdfImporter');
        try {
            $rdfImporter->getMembers('url', 'http://127.0.0.1/vocabulary#', ['url' => 'http://127.0.0.1/vocabulary.ttl']);
            $this->fail('A private address was read');
        } catch (ValidationException $e) {
            $this->assertSame('Could not load vocabulary from URL.', $e->getMessage());
            // Refused by core's client before any request, as URL media are.
            $this->assertSame('Cannot make request to a private host', $e->getPrevious()->getMessage());
        }
    }

    public function testReadingAUrlInTheFormatTheServerGives()
    {
        // JSON-LD, which the request asks for first, and which guessing from
        // the content would read as RDF/JSON.
        $client = $this->answerFetches([
            $this->fileResponse(
                '{"@context": {"rdfs": "http://www.w3.org/2000/01/rdf-schema#"}, "@id": "http://example.org/fetched#Thing", "@type": "rdfs:Class", "rdfs:label": "Thing"}',
                'application/ld+json; charset=utf-8'
            ),
        ]);
        $this->assertSame(['Thing' => ['label' => 'Thing', 'comment' => null]], $this->classesAtUrl($client));
    }

    public function testReadingAUrlAsksForTheFormatChosen()
    {
        // So a server that answers by format sends that one.
        $client = $this->answerFetches([
            $this->fileResponse('<?xml version="1.0"?>
<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:rdfs="http://www.w3.org/2000/01/rdf-schema#">
  <rdfs:Class rdf:about="http://example.org/fetched#Thing"/>
</rdf:RDF>'),
        ]);
        $this->assertSame(['Thing'], array_keys($this->classesAtUrl($client, ['format' => 'rdfxml'])));
        $this->assertSame(['application/rdf+xml'], $client->accepts);
    }

    public function testReadingAUrlResolvesItsRelativeUrisAgainstIt()
    {
        // With no media type given, the format is guessed from the content.
        $client = $this->answerFetches([
            $this->fileResponse(
                "@prefix rdfs: <http://www.w3.org/2000/01/rdf-schema#> .\n"
                . "<#Thing> a rdfs:Class ; rdfs:label \"Thing\" .\n"
            ),
        ]);
        $members = $this->fetchingImporter($client)->getMembers('url', 'http://example.org/fetched#', [
            'url' => 'http://example.org/fetched',
        ]);
        $this->assertSame(['Thing' => ['label' => 'Thing', 'comment' => null]], $members['classes']);
    }

    public function testReadingAnEmptyUrl()
    {
        // As a URL that can't be loaded, not EasyRdf's own message.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Could not load vocabulary from URL.');
        $this->rdfImporter->getMembers('url', 'http://example.org/multi#', ['url' => '']);
    }
}
