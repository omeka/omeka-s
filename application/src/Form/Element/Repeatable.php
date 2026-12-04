<?php
namespace Omeka\Form\Element;

use Laminas\Form\Element;
use Laminas\Form\ElementInterface;
use Laminas\InputFilter\Factory as InputFactory;
use Laminas\InputFilter\Input;
use Laminas\InputFilter\InputProviderInterface;
use Omeka\Validator\RepeatableRows;

class Repeatable extends Element implements InputProviderInterface
{
    const FIELD_TYPES = [
        'text' => Element\Text::class,
        'textarea' => Element\Textarea::class,
        'url' => Element\Url::class,
        'email' => Element\Email::class,
        'number' => Element\Number::class,
        'tel' => Element\Tel::class,
        'select' => Element\Select::class,
        'asset' => Asset::class,
        'color_picker' => ColorPicker::class,
    ];

    protected $value = [];

    public function setOptions(iterable $options)
    {
        parent::setOptions($options);
        // The theme settings page takes "required" from this attribute,
        // overriding the input specification.
        if ($this->getMinRows() > 0) {
            $this->setAttribute('required', true);
        }
        return $this;
    }

    /**
     * Each field is keyed by field name and accepts:
     *   type         string  text|url|email|number|tel|textarea|select|asset|color_picker (default: text)
     *   label        string  Field label (defaults to field name)
     *   empty_option string  Blank option label for select fields (default: Select…)
     *   value_options array  Options for select fields, keyed by value
     */
    public function getFields(): array
    {
        return $this->options['fields'] ?? [];
    }

    public function isSortable(): bool
    {
        return (bool) ($this->options['sortable'] ?? false);
    }

    public function getMinRows(): int
    {
        $minRows = (int) ($this->options['min_rows'] ?? 0);
        if ($minRows === 0 && $this->getAttribute('required')) {
            return 1;
        }
        return $minRows;
    }

    public function getMaxRows(): ?int
    {
        $maxRows = (int) ($this->options['max_rows'] ?? 0);
        if ($maxRows < 1) {
            return null;
        }
        return $maxRows;
    }

    public function setValue($value)
    {
        // Normalized here too, so after a failed save the rows shown match the
        // row numbers in the error messages.
        $this->value = $this->normalizeRows($value);
        return $this;
    }

    /**
     * Get one row's field elements, named like social_links[0][url]. The row
     * template uses "__rowIndex__", which the JS replaces when a row is added.
     */
    public function getRowElements($rowKey, array $row = []): array
    {
        $elements = [];
        foreach ($this->getFields() as $fieldName => $field) {
            $element = $this->createFieldElement($fieldName, $field);
            $element->setName(sprintf('%s[%s][%s]', $this->getName(), $rowKey, $fieldName));
            $element->setValue($row[$fieldName] ?? '');
            $elements[$fieldName] = $element;
        }
        return $elements;
    }

    /**
     * Get one input per field, built from the input specification of the
     * element that renders it, so a value is checked as it would be on its
     * own. No field is required on its own.
     */
    public function getFieldInputs(): array
    {
        $factory = new InputFactory;
        $inputs = [];
        foreach ($this->getFields() as $fieldName => $field) {
            $element = $this->createFieldElement($fieldName, $field);
            if ($element instanceof InputProviderInterface) {
                $input = $factory->createInput($element->getInputSpecification());
            } else {
                $input = new Input($fieldName);
            }
            $input->setRequired(false);
            $inputs[$fieldName] = $input;
        }
        return $inputs;
    }

    public function getInputSpecification()
    {
        return [
            'name' => $this->getName(),
            'required' => $this->getMinRows() > 0,
            'filters' => [
                [
                    'name' => \Laminas\Filter\Callback::class,
                    'options' => [
                        'callback' => [$this, 'filterRows'],
                    ],
                ],
            ],
            'validators' => [
                new RepeatableRows($this),
            ],
        ];
    }

    public function filterRows($value): array
    {
        $fieldInputs = $this->getFieldInputs();
        $rows = [];
        foreach ($this->normalizeRows($value) as $row) {
            foreach ($fieldInputs as $fieldName => $input) {
                $input->setValue($row[$fieldName]);
                $row[$fieldName] = $input->getValue();
            }
            $rows[] = $row;
        }
        return $rows;
    }

    protected function createFieldElement(string $fieldName, array $field): ElementInterface
    {
        $type = $field['type'] ?? 'text';
        $class = self::FIELD_TYPES[$type] ?? self::FIELD_TYPES['text'];
        $element = new $class($fieldName);
        $element->setLabel($field['label'] ?? $fieldName);
        if ($element instanceof Element\Select) {
            $element->setEmptyOption($field['empty_option'] ?? 'Select…'); // @translate
            $element->setValueOptions($field['value_options'] ?? []);
        }
        return $element;
    }

    /**
     * Keep only array rows and configured fields, as strings, and drop rows
     * that are all blank.
     */
    protected function normalizeRows($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized = [];
            $hasValue = false;
            foreach (array_keys($this->getFields()) as $fieldName) {
                $fieldValue = $row[$fieldName] ?? '';
                if (!is_scalar($fieldValue)) {
                    $fieldValue = '';
                }
                $fieldValue = (string) $fieldValue;
                if (trim($fieldValue) !== '') {
                    $hasValue = true;
                }
                $normalized[$fieldName] = $fieldValue;
            }
            if ($hasValue) {
                $rows[] = $normalized;
            }
        }
        return $rows;
    }
}
