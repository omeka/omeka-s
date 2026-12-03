<?php
namespace OmekaTest\Stdlib;

use Omeka\Api\Exception\ValidationException;
use Omeka\Stdlib\AbstractWorkflow;
use Omeka\Stdlib\WorkflowStates;
use Omeka\Test\DbTestCase;

/**
 * What every workflow on AbstractWorkflow shares, through a workflow about a
 * record, with three pages: a first page with a required title and an optional
 * file, a second with notes, and a last page whose button finishes once its
 * box is checked.
 */
class AbstractWorkflowTest extends DbTestCase
{
    const SESSION_NAME = 'OmekaTestAbstractWorkflow';

    /**
     * @var AbstractWorkflow
     */
    protected $workflow;

    /**
     * The tokens of the workflows a test starts, ended after it, so their
     * files don't stay.
     *
     * @var string[]
     */
    protected $tokens = [];

    public function setUp(): void
    {
        parent::setUp();
        $stager = self::getApplication()->getServiceManager()->get('Omeka\File\Stager');
        $this->workflow = new class(new WorkflowStates(self::SESSION_NAME), $stager) extends AbstractWorkflow {
            const PAGES = ['first' => 'first-page', 'second' => 'second-page', 'last' => 'last-page'];

            const ENDED_MESSAGE = 'This test workflow has ended.';

            /**
             * The staged copies of the last save's files, kept or not.
             *
             * @var array
             */
            public $stagedFiles = [];

            protected function getStartingState(array $data)
            {
                return ['about' => $data['about'] ?? null];
            }

            protected function validatePage($page, array $data, array $files, array $state)
            {
                if ('first' === $page) {
                    $title = trim((string) ($data['title'] ?? ''));
                    if ('' === $title) {
                        $exception = new ValidationException;
                        $exception->getErrorStore()->addError('title', 'A title is required.');
                        throw $exception;
                    }
                    return ['title' => $title];
                }
                if ('second' === $page) {
                    return ['notes' => (string) ($data['notes'] ?? '')];
                }
                // The last page, whose box must be checked.
                if (empty($data['confirm'])) {
                    $exception = new ValidationException;
                    $exception->getErrorStore()->addError('confirm', 'Check the box to apply.');
                    throw $exception;
                }
                return ['confirm' => true];
            }

            protected function stageFiles($page, array $data, array $files)
            {
                $this->stagedFiles = parent::stageFiles($page, $data, $files);
                return $this->stagedFiles;
            }

            protected function getPageUrl($token, $action, array $state)
            {
                return "/$action?token=$token";
            }

            protected function apply(array $state, array $data)
            {
                return [
                    'about' => $state['about'],
                    'title' => $this->getPageEntries($state, 'first')['title'],
                    'notes' => $this->getPageEntries($state, 'second')['notes'],
                    'last' => $data,
                ];
            }
        };
    }

    public function tearDown(): void
    {
        foreach ($this->tokens as $token) {
            $this->workflow->cancel($token);
        }
        parent::tearDown();
    }

    protected function start()
    {
        return $this->tokens[] = $this->workflow->start(['about' => 7]);
    }

    public function testStartKeepsWhatTheWorkflowStartsWith()
    {
        $token = $this->start();
        $state = $this->workflow->getState($token);
        $this->assertSame(7, $state['about']);
        $this->assertSame([], $state['pages']);
        $this->assertSame([], $state['prefill']);
    }

    public function testSavePageKeepsAPagesValidEntriesAndTheCurrentPageMovesOn()
    {
        $token = $this->start();
        $this->assertSame("/first-page?token=$token", $this->workflow->getCurrentPageUrl($token));
        $this->workflow->savePage($token, 'first', ['title' => '  Sunset  ']);
        $this->assertSame(['title' => 'Sunset'], $this->workflow->getState($token)['pages']['first']);
        $this->assertSame("/second-page?token=$token", $this->workflow->getCurrentPageUrl($token));
        $this->workflow->savePage($token, 'second', ['notes' => 'At dusk.']);
        // The last page is never saved, so it's where the user lands.
        $this->assertSame("/last-page?token=$token", $this->workflow->getCurrentPageUrl($token));
    }

    public function testSavePageKeepsACopyOfAPagesFiles()
    {
        $token = $this->start();
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset'], ['attachment' => __DIR__ . '/_files/compare.ttl']);
        $file = $this->workflow->getState($token)['files']['attachment'];
        $this->assertNotSame(__DIR__ . '/_files/compare.ttl', $file);
        $this->assertFileEquals(__DIR__ . '/_files/compare.ttl', $file);
    }

    public function testARefusedSaveKeepsNothingAndDeletesTheStagedCopies()
    {
        $token = $this->start();
        try {
            $this->workflow->savePage($token, 'first', ['title' => ' '], ['attachment' => __DIR__ . '/_files/compare.ttl']);
            $this->fail('An empty title was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['title' => ['A title is required.']], $e->getErrorStore()->getErrors());
        }
        $state = $this->workflow->getState($token);
        $this->assertArrayNotHasKey('first', $state['pages']);
        $this->assertSame([], $state['files']);
        $this->assertFileDoesNotExist($this->workflow->stagedFiles['attachment']);
    }

    public function testSavePageRefusesAPageBeforeThePagesAheadOfItAreSaved()
    {
        $token = $this->start();
        $this->expectException(\LogicException::class);
        $this->workflow->savePage($token, 'second', ['notes' => 'Too early.']);
    }

    public function testSavePageRefusesTheLastPage()
    {
        $token = $this->start();
        $this->expectException(\InvalidArgumentException::class);
        $this->workflow->savePage($token, 'last', []);
    }

    public function testSavePageRefusesAPageTheWorkflowDoesNotHave()
    {
        $token = $this->start();
        $this->expectException(\InvalidArgumentException::class);
        $this->workflow->savePage($token, 'fourth', []);
    }

    public function testSavingAnEarlierPageAgainMarksTheLaterPagesNotSaved()
    {
        $token = $this->start();
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset']);
        $this->workflow->savePage($token, 'second', ['notes' => 'At dusk.']);
        // The user goes back to the first page and changes it.
        $this->workflow->savePage($token, 'first', ['title' => 'Sunrise']);
        $state = $this->workflow->getState($token);
        $this->assertSame(['title' => 'Sunrise'], $state['pages']['first']);
        $this->assertArrayNotHasKey('second', $state['pages']);
        // The second page's answers fill in its form, so the user passes
        // through it again only to confirm them.
        $this->assertSame(['notes' => 'At dusk.'], $state['prefill']['second']);
        $this->assertSame("/second-page?token=$token", $this->workflow->getCurrentPageUrl($token));
    }

    public function testPrefillPageReplacesWhatWasFilledInBeforeWithoutSaving()
    {
        $token = $this->start();
        $this->workflow->prefillPage($token, 'first', ['title' => 'Handed', 'other' => 'x']);
        $this->workflow->prefillPage($token, 'first', ['title' => 'Handed again']);
        $this->assertSame(['title' => 'Handed again', 'other' => 'x'], $this->workflow->getState($token)['prefill']['first']);
        $this->assertSame("/first-page?token=$token", $this->workflow->getCurrentPageUrl($token));
    }

    public function testPrefillPageRefusesAPageTheWorkflowDoesNotHave()
    {
        $token = $this->start();
        $this->expectException(\InvalidArgumentException::class);
        $this->workflow->prefillPage($token, 'fourth', []);
    }

    public function testArePagesBeforeSaved()
    {
        $token = $this->start();
        $this->assertTrue($this->workflow->canShowPage($this->workflow->getState($token), 'first'));
        $this->assertFalse($this->workflow->canShowPage($this->workflow->getState($token), 'second'));
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset']);
        $this->assertTrue($this->workflow->canShowPage($this->workflow->getState($token), 'second'));
        $this->assertFalse($this->workflow->canShowPage($this->workflow->getState($token), 'last'));
    }

    public function testTheReadersGiveWhatAPageSavedOrWasFilledInWithAndTheFilesKept()
    {
        $token = $this->start();
        $this->workflow->prefillPage($token, 'second', ['notes' => 'Handed']);
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset'], ['attachment' => __DIR__ . '/_files/compare.ttl']);
        $state = $this->workflow->getState($token);
        $this->assertSame(['title' => 'Sunset'], $this->workflow->getPageEntries($state, 'first'));
        $this->assertNull($this->workflow->getPageEntries($state, 'second'));
        $this->assertSame(['notes' => 'Handed'], $this->workflow->getPrefill($state, 'second'));
        $this->assertSame([], $this->workflow->getPrefill($state, 'first'));
        $this->assertSame($state['files']['attachment'], $this->workflow->getFile($state, 'attachment'));
        $this->assertNull($this->workflow->getFile($state, 'other'));
    }

    public function testTheReadersRefuseAPageTheWorkflowDoesNotHave()
    {
        $state = $this->workflow->getState($this->start());
        $calls = [
            'getPageEntries' => fn () => $this->workflow->getPageEntries($state, 'fourth'),
            'getPrefill' => fn () => $this->workflow->getPrefill($state, 'fourth'),
        ];
        foreach ($calls as $method => $call) {
            try {
                $call();
                $this->fail("$method() took a page the workflow doesn't have.");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('No page named "fourth".', $e->getMessage());
            }
        }
    }

    public function testFinishAppliesTheWorkflowAndEndsIt()
    {
        $token = $this->start();
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset']);
        try {
            $this->workflow->finish($token, ['confirm' => '1']);
            $this->fail('The workflow finished before its second page was saved.');
        } catch (\LogicException $e) {
        }
        $this->workflow->savePage($token, 'second', ['notes' => 'At dusk.']);
        // apply() is given the last page's entries as validatePage() returns
        // them.
        $this->assertSame(
            ['about' => 7, 'title' => 'Sunset', 'notes' => 'At dusk.', 'last' => ['confirm' => true]],
            $this->workflow->finish($token, ['confirm' => '1', 'other' => 'x'])
        );
        $this->assertNull($this->workflow->getState($token));
    }

    public function testARefusedFinishLeavesTheWorkflowOpen()
    {
        $token = $this->start();
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset']);
        $this->workflow->savePage($token, 'second', ['notes' => 'At dusk.']);
        try {
            $this->workflow->finish($token, []);
            $this->fail('The workflow finished without its box checked.');
        } catch (ValidationException $e) {
            $this->assertSame(['confirm' => ['Check the box to apply.']], $e->getErrorStore()->getErrors());
        }
        $this->assertSame(['title' => 'Sunset'], $this->workflow->getState($token)['pages']['first']);
    }

    public function testCancelEndsTheWorkflowAndDeletesItsFiles()
    {
        $token = $this->start();
        $this->workflow->savePage($token, 'first', ['title' => 'Sunset'], ['attachment' => __DIR__ . '/_files/compare.ttl']);
        $file = $this->workflow->getState($token)['files']['attachment'];
        $this->workflow->cancel($token);
        $this->assertNull($this->workflow->getState($token));
        $this->assertFileDoesNotExist($file);
        // Safe to call once it has ended.
        $this->workflow->cancel($token);
    }

    public function testAnEndedWorkflowIsRefused()
    {
        $calls = [
            'savePage' => fn () => $this->workflow->savePage('unknown', 'first', ['title' => 'Sunset']),
            'prefillPage' => fn () => $this->workflow->prefillPage('unknown', 'first', []),
            'getCurrentPageUrl' => fn () => $this->workflow->getCurrentPageUrl('unknown'),
            'finish' => fn () => $this->workflow->finish('unknown'),
        ];
        foreach ($calls as $method => $call) {
            try {
                $call();
                $this->fail("$method() went on after the workflow ended.");
            } catch (ValidationException $e) {
                $this->assertSame('This test workflow has ended.', $e->getMessage());
            }
        }
    }
}
