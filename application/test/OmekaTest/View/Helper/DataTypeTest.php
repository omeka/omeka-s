<?php
namespace OmekaTest\View\Helper;

use Omeka\Test\TestCase;
use Omeka\View\Helper\DataType;

class DataTypeTest extends TestCase
{
    public function testMergeOptgroupsAppendsOptionsOfSameGroup()
    {
        $helper = (new \ReflectionClass(DataType::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(DataType::class, 'mergeOptgroups');
        $method->setAccessible(true);

        $resourceKey = md5('Resource');
        $options = [
            'literal' => 'Text',
            $resourceKey => [
                'label' => 'Resource',
                'options' => ['resource:item' => 'Item', 'resource:media' => 'Media'],
            ],
        ];
        $optgroupOptions = [
            $resourceKey => [
                'label' => 'Resource',
                'options' => ['resource:module' => 'Module resource'],
            ],
            md5('Module') => [
                'label' => 'Module',
                'options' => ['module:term' => 'Term'],
            ],
        ];

        $result = $method->invoke($helper, $options, $optgroupOptions);

        $this->assertSame(['literal', $resourceKey, md5('Module')], array_keys($result));
        $this->assertSame(
            ['resource:item' => 'Item', 'resource:media' => 'Media', 'resource:module' => 'Module resource'],
            $result[$resourceKey]['options']
        );
    }
}
