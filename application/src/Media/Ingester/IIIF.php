<?php
namespace Omeka\Media\Ingester;

use Omeka\Api\Request;
use Omeka\Entity\Media;
use Omeka\File\Downloader;
use Omeka\Stdlib\ErrorStore;
use Laminas\Form\Element\Url as UrlElement;
use Laminas\Http\Client as HttpClient;
use Laminas\Uri\Http as HttpUri;
use Laminas\View\Renderer\PhpRenderer;

class IIIF implements IngesterInterface
{
    /**
     * @var HttpClient
     */
    protected $httpClient;

    /**
     * @var Downloader
     */
    protected $downloader;

    /**
     * @var int
     */
    protected $maxConstraint;

    public function __construct(HttpClient $httpClient, Downloader $downloader, int $maxConstraint)
    {
        $this->httpClient = $httpClient;
        $this->downloader = $downloader;
        $this->maxConstraint = $maxConstraint;
    }

    public function getLabel()
    {
        return 'IIIF image'; // @translate
    }

    public function getRenderer()
    {
        return 'iiif';
    }

    public function ingest(Media $media, Request $request, ErrorStore $errorStore)
    {
        $data = $request->getContent();
        if (!isset($data['o:source'])) {
            $errorStore->addError('o:source', 'No IIIF image URL specified');
            return;
        }
        $source = $data['o:source'];
        //Make a request and handle any errors that might occur.
        $uri = new HttpUri($source);
        if (!($uri->isValid() && $uri->isAbsolute())) {
            $errorStore->addError('o:source', "Invalid URL specified");
            return false;
        }
        $client = $this->httpClient;
        $client->reset();
        $client->setUri($uri);
        $response = $client->send();
        if (!$response->isOk()) {
            $errorStore->addError('o:source', sprintf(
                "Error reading %s: %s (%s)",
                $this->getLabel(),
                $response->getReasonPhrase(),
                $response->getStatusCode()
            ));
            return false;
        }
        $IIIFData = json_decode($response->getBody(), true);
        if (!$IIIFData) {
            $errorStore->addError('o:source', 'Error decoding IIIF JSON');
            return;
        }
        //Check if valid IIIF data
        if ($this->validate($IIIFData)) {
            $media->setData($IIIFData);
        } else {
            $errorStore->addError('o:source', 'URL does not link to IIIF JSON');
            return;
        }

        // Check API version and generate a thumbnail
        if (isset($IIIFData['@context']) && $IIIFData['@context'] == 'http://iiif.io/api/image/3/context.json') {
            // Version 3.0.
            $id = $IIIFData['id'];
            $defaultSize = 'max';
            $quality = 'default';
        } elseif (isset($IIIFData['@context']) && $IIIFData['@context'] == 'http://iiif.io/api/image/2/context.json') {
            // Version 2.0.
            $id = $IIIFData['@id'];
            $defaultSize = 'full'; // 'full' was removed as a size param in v3 in favour of 'max'
            $quality = 'default';
        } else {
            // Earlier versions
            $id = $IIIFData['@id'] ?? null;
            $defaultSize = 'full';
            $quality = 'native'; // 'native' quality was replaced by 'default' in v2
        }
        // Prefer a pre-computed size over full resolution to minimise the download.
        $size = $this->selectSize($IIIFData['sizes'] ?? []) ?? $defaultSize;
        $URLString = sprintf('/full/%s/0/%s.jpg', $size, $quality);
        if ($id) {
            $tempFile = $this->downloader->download($id . $URLString);
            if ($tempFile) {
                $tempFile->mediaIngestFile($media, $request, $errorStore, false);
            }
        }
    }

    protected function selectSize(array $sizes): ?string
    {
        $best = array_reduce($sizes, function ($best, $candidate) {
            if (!isset($candidate['width'], $candidate['height'])) {
                return $best;
            }
            // Both dimensions must meet the constraint to ensure the image is large
            // enough to produce the required thumbnail regardless of aspect ratio.
            if (($candidate['width'] < $this->maxConstraint) || ($candidate['height'] < $this->maxConstraint)) {
                return $best;
            }
            // Prefer the smallest sufficient size to minimize the download.
            if ($best === null || ($candidate['width'] * $candidate['height']) < ($best['width'] * $best['height'])) {
                return $candidate;
            }
            return $best;
        });
        return $best ? sprintf('%s,%s', $best['width'], $best['height']) : null;
    }

    public function form(PhpRenderer $view, array $options = [])
    {
        $urlInput = new UrlElement('o:media[__index__][o:source]');
        $urlInput->setOptions([
            'label' => 'IIIF image URL', // @translate
            'info' => 'Enter the URL to a IIIF image information file (ending with /info.json).', // @translate
        ]);
        $urlInput->setAttributes([
            'required' => true,
        ]);
        return $view->formRow($urlInput);
    }

    //This check comes from Open Seadragon's own validation check
    public function validate($IIIFData)
    {
        // Version 2.0+.
        $protocol = $IIIFData['protocol'] ?? null;
        if ($protocol === 'http://iiif.io/api/image') {
            return true;
        }

        // Version 1.1
        $context = $IIIFData['@context'] ?? null;
        if (
            $context === 'http://library.stanford.edu/iiif/image-api/1.1/context.json'
            || $context === 'http://iiif.io/api/image/1/context.json'
        ) {
            return true;
        }

        // Version 1.0
        $profile = $IIIFData['profile'] ?? null;
        if (str_starts_with($profile, 'http://library.stanford.edu/iiif/image-api/compliance.html')) {
            return true;
        }
        if (!empty($IIIFData['identifier']) && !empty($IIIFData['width']) && !empty($IIIFData['height'])) {
            return true;
        }

        return false;
    }
}
