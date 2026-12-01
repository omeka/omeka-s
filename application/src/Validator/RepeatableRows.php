<?php
namespace Omeka\Validator;

use Laminas\Validator\AbstractValidator;
use Laminas\Validator\ValidatorInterface;
use Omeka\Form\Element\Repeatable;

/**
 * Validate a Repeatable element's row count and each row's values. A Callback
 * validator can't name the row and field in its message.
 */
class RepeatableRows implements ValidatorInterface
{
    protected $element;

    protected $messages = [];

    public function __construct(Repeatable $element)
    {
        $this->element = $element;
    }

    public function isValid($rows)
    {
        $this->messages = [];

        $minRows = $this->element->getMinRows();
        $maxRows = $this->element->getMaxRows();
        // Zero rows never get here when there's a minimum; the input is required then.
        if (count($rows) < $minRows) {
            $this->messages[] = sprintf($this->translate('The minimum number of rows is %s'), $minRows); // @translate
        }
        if ($maxRows !== null && count($rows) > $maxRows) {
            $this->messages[] = sprintf($this->translate('The maximum number of rows is %s'), $maxRows); // @translate
        }

        $fields = $this->element->getFields();
        $fieldInputs = $this->element->getFieldInputs();
        foreach ($rows as $position => $row) {
            foreach ($fieldInputs as $fieldName => $input) {
                $input->setValue($row[$fieldName]);
                if ($input->isValid()) {
                    continue;
                }
                foreach ($input->getMessages() as $message) {
                    $this->messages[] = sprintf(
                        $this->translate('Row %1$s, %2$s: %3$s'), // @translate
                        $position + 1,
                        $this->translate($fields[$fieldName]['label'] ?? $fieldName),
                        $message
                    );
                }
            }
        }

        return !$this->messages;
    }

    public function getMessages()
    {
        return $this->messages;
    }

    protected function translate(string $message): string
    {
        $translator = AbstractValidator::getDefaultTranslator();
        if ($translator) {
            return $translator->translate($message);
        }
        return $message;
    }
}
