<?php
namespace OmekaTest\Form\Element;

use Laminas\Form\Element\Select;
use Laminas\Form\Element\Text;
use Laminas\Form\Element\Url;
use Laminas\Form\Form;
use Omeka\Form\Element\Asset;
use Omeka\Form\Element\ColorPicker;
use Omeka\Form\Element\Repeatable;
use Omeka\Test\TestCase;

class RepeatableTest extends TestCase
{
    public function testRowElementsAreRealElementsWithRowNames()
    {
        $element = $this->getElement();
        $elements = $element->getRowElements(0, ['url' => 'https://example.com']);

        $this->assertSame(['url', 'platform', 'image', 'accent', 'note'], array_keys($elements));
        $this->assertInstanceOf(Url::class, $elements['url']);
        $this->assertInstanceOf(Select::class, $elements['platform']);
        $this->assertInstanceOf(Asset::class, $elements['image']);
        $this->assertInstanceOf(ColorPicker::class, $elements['accent']);
        $this->assertSame(Text::class, get_class($elements['note']));

        $this->assertSame('social_links[0][url]', $elements['url']->getName());
        $this->assertSame('https://example.com', $elements['url']->getValue());
        $this->assertSame('', $elements['platform']->getValue());
        $this->assertSame(['twitter' => 'Twitter'], $elements['platform']->getValueOptions());
        $this->assertSame('Choose a platform', $elements['platform']->getEmptyOption());

        $templateElements = $element->getRowElements('__rowIndex__');
        $this->assertSame('social_links[__rowIndex__][url]', $templateElements['url']->getName());
    }

    public function testFilterRowsKeepsConfiguredFieldsInPostedOrder()
    {
        $element = $this->getElement();
        $rows = $element->filterRows([
            3 => ['url' => ' https://example.com/b ', 'platform' => 'twitter', 'extra' => 'dropped'],
            7 => ['url' => '', 'platform' => '', 'image' => '  ', 'accent' => '', 'note' => ''],
            1 => ['url' => ['not', 'a', 'string'], 'note' => 'kept'],
            8 => 'not a row',
        ]);
        $this->assertSame([
            ['url' => 'https://example.com/b', 'platform' => 'twitter', 'image' => '', 'accent' => '', 'note' => ''],
            ['url' => '', 'platform' => '', 'image' => '', 'accent' => '', 'note' => 'kept'],
        ], $rows);

        // With every row removed, only the element's empty hidden input is posted.
        $this->assertSame([], $element->filterRows(''));
    }

    public function testSetValueIgnoresJson()
    {
        $element = $this->getElement();
        $element->setValue('[{"url":"https://example.com"}]');
        $this->assertSame([], $element->getValue());
    }

    public function testValidRowsPass()
    {
        $form = $this->getForm();
        $form->setData(['social_links' => [
            ['url' => 'https://example.com', 'platform' => 'twitter', 'image' => '12', 'accent' => '#fff'],
        ]]);
        $this->assertTrue($form->isValid());
        $this->assertSame([
            ['url' => 'https://example.com', 'platform' => 'twitter', 'image' => '12', 'accent' => '#fff', 'note' => ''],
        ], $form->getData()['social_links']);
    }

    public function testFieldsAreValidatedAsTheirOwnElements()
    {
        $form = $this->getForm();
        $form->setData(['social_links' => [
            ['url' => 'https://example.com'],
            ['url' => 'not a url', 'platform' => 'myspace', 'image' => 'abc', 'accent' => 'red'],
        ]]);
        $this->assertFalse($form->isValid());
        $this->assertSame([
            'Row 2, URL: The input does not appear to be a valid Uri',
            'Row 2, Platform: The input was not found in the haystack',
            "Row 2, Image: The input does not match against pattern '/^[0-9]+$/'",
            'Row 2, Accent: Invalid color format',
        ], array_values($form->getMessages()['social_links']));
    }

    public function testMaxRows()
    {
        $form = $this->getForm(['max_rows' => 2]);
        $form->setData(['social_links' => [
            ['note' => 'one'],
            ['note' => 'two'],
            ['note' => 'three'],
        ]]);
        $this->assertFalse($form->isValid());
        $this->assertSame(
            ['The maximum number of rows is 2'],
            array_values($form->getMessages()['social_links'])
        );
    }

    public function testMinRows()
    {
        $form = $this->getForm(['min_rows' => 2]);
        $form->setData(['social_links' => [
            ['note' => 'one'],
        ]]);
        $this->assertFalse($form->isValid());
        $this->assertSame(
            ['The minimum number of rows is 2'],
            array_values($form->getMessages()['social_links'])
        );
    }

    public function testMinRowsMakesNoRowsRequired()
    {
        $element = $this->getElement(['min_rows' => 1]);
        $this->assertTrue($element->getAttribute('required'));

        $form = new Form;
        $form->add($element);
        $form->setData(['social_links' => '']);
        $this->assertFalse($form->isValid());
        $this->assertSame(['isEmpty'], array_keys($form->getMessages()['social_links']));
    }

    public function testRequiredAttributeMeansOneRow()
    {
        $element = $this->getElement();
        $element->setAttribute('required', true);
        $this->assertSame(1, $element->getMinRows());
    }

    public function testMaxRowsOfZeroMeansNoMaximum()
    {
        $this->assertNull($this->getElement()->getMaxRows());
        $this->assertNull($this->getElement(['max_rows' => 0])->getMaxRows());

        $form = $this->getForm(['max_rows' => 0]);
        $form->setData(['social_links' => [
            ['note' => 'one'],
            ['note' => 'two'],
        ]]);
        $this->assertTrue($form->isValid());
    }

    public function testNoRowsPassWithoutMinimum()
    {
        $form = $this->getForm();
        $form->setData(['social_links' => '']);
        $this->assertTrue($form->isValid());
        $this->assertSame([], $form->getData()['social_links']);
    }

    protected function getElement(array $options = [])
    {
        $options = array_merge([
            'fields' => [
                'url' => ['type' => 'url', 'label' => 'URL'],
                'platform' => [
                    'type' => 'select',
                    'label' => 'Platform',
                    'empty_option' => 'Choose a platform',
                    'value_options' => ['twitter' => 'Twitter'],
                ],
                'image' => ['type' => 'asset', 'label' => 'Image'],
                'accent' => ['type' => 'color_picker', 'label' => 'Accent'],
                'note' => ['type' => 'unknown', 'label' => 'Note'],
            ],
        ], $options);
        return new Repeatable('social_links', $options);
    }

    protected function getForm(array $options = [])
    {
        $form = new Form;
        $form->add($this->getElement($options));
        return $form;
    }
}
