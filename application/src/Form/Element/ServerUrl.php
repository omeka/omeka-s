<?php
namespace Omeka\Form\Element;

use Laminas\Form\Element\Url;

class ServerUrl extends Url
{
    public function getInputSpecification(): array
    {
        $spec = parent::getInputSpecification();
        $spec['required'] = false;
        $spec['filters'][] = [
            'name' => 'callback',
            'options' => [
                'callback' => function ($serverUrl) {
                    $parts = parse_url($serverUrl);
                    if (!isset($parts['scheme'], $parts['host'])) {
                        return '';
                    }
                    $url = "{$parts['scheme']}://{$parts['host']}";
                    if (isset($parts['port'])) {
                        $url .= ":{$parts['port']}";
                    }
                    return $url;
                },
            ],
        ];
        return $spec;
    }
}
