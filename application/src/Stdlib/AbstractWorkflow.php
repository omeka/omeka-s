<?php
namespace Omeka\Stdlib;

use Omeka\Api\Exception\ValidationException;
use Omeka\File\Stager;

/**
 * The base of a multi-page workflow's service, holding what every workflow
 * shares. A subclass gives its pages (PAGES), each page's rules
 * (validatePage()), each page's URL (getPageUrl()), and what finishing does
 * (apply()); and, when the workflow starts with something, what it keeps of
 * it (getStartingState()).
 */
abstract class AbstractWorkflow
{
    /**
     * The workflow's pages, in order: page name => the controller action that
     * draws it, such as ['file' => 'import', 'details' => 'import-details'].
     * A page's entries are kept by its name. The last page isn't saved: its
     * button finishes the workflow.
     */
    const PAGES = [];

    /**
     * The message refusing a workflow that has ended.
     */
    const ENDED_MESSAGE = 'This workflow has ended.'; // @translate

    /**
     * @var WorkflowStates
     */
    protected $states;

    /**
     * @var Stager
     */
    protected $stager;

    public function __construct(WorkflowStates $states, Stager $stager)
    {
        $this->states = $states;
        $this->stager = $stager;
    }

    /**
     * Start a workflow.
     *
     * @param array $data What the workflow starts with, such as the id of the
     *   record it's about, as getStartingState() takes it
     * @return string The workflow's token
     */
    public function start(array $data = [])
    {
        $state = $this->getStartingState($data);
        // What each page saved, and what each page was filled in with.
        $state['pages'] = [];
        $state['prefill'] = [];
        return $this->states->create($state);
    }

    /**
     * Get a workflow's state.
     *
     * @param string $token
     * @return array|null Null once it has ended
     */
    public function getState($token)
    {
        return $this->states->get($token);
    }

    /**
     * Save a page, as its Next button does, or a module completing it:
     * validate its entries and files, keep them, and reopen the pages after
     * it.
     *
     * @param string $token
     * @param string $page
     * @param array $data The page's entries
     * @param array $files The page's files, as paths by field name; copies
     *   are staged
     * @throws ValidationException When the workflow has ended, or the page is
     *   refused; nothing is kept
     * @throws \InvalidArgumentException For a page the workflow doesn't have,
     *   or its last page
     * @throws \LogicException While a page before this one isn't saved
     */
    public function savePage($token, $page, array $data, array $files = [])
    {
        $state = $this->getState($token);
        if (!$state) {
            throw new ValidationException(static::ENDED_MESSAGE);
        }
        if (array_key_last(static::PAGES) === $page) {
            throw new \InvalidArgumentException(sprintf('The last page, "%s", isn\'t saved: its button finishes.', $page));
        }
        if (!$this->canShowPage($state, $page)) {
            throw new \LogicException(sprintf('Page "%s" can\'t be saved before the pages ahead of it.', $page));
        }
        $stagedFiles = $this->stageFiles($page, $data, $files);
        try {
            $validEntries = $this->validatePage($page, $data, $stagedFiles, $state);
        } catch (\Exception $e) {
            $this->deleteStagedFiles($stagedFiles);
            throw $e;
        }
        $changes = $this->reopenPagesAfter($state, $page);
        $changes['pages'][$page] = $validEntries;
        foreach ($stagedFiles as $name => $file) {
            $this->states->setFile($token, $name, $file);
        }
        $this->states->update($token, $changes);
    }

    /**
     * Fill in a page the user will still see. Each value replaces any filled
     * in before. Values aren't validated or filtered here: what reads them
     * picks out the page's own fields, and the page's submit validates them.
     * finish() doesn't read them: the page's form starts from them, and its
     * submit carries them.
     *
     * @param string $token
     * @param string $page
     * @param array $data Values for the page's fields
     * @throws ValidationException When the workflow has ended
     * @throws \InvalidArgumentException For a page the workflow doesn't have
     */
    public function prefillPage($token, $page, array $data)
    {
        if (!isset(static::PAGES[$page])) {
            throw new \InvalidArgumentException(sprintf('No page named "%s".', $page));
        }
        $state = $this->getState($token);
        if (!$state) {
            throw new ValidationException(static::ENDED_MESSAGE);
        }
        $prefill = $state['prefill'];
        $prefill[$page] = array_replace($prefill[$page] ?? [], $data);
        $this->states->update($token, ['prefill' => $prefill]);
    }

    /**
     * Get the URL of the workflow's current page: the first page not yet
     * saved. The last page is never saved, so it's where the user lands once
     * the others are.
     *
     * @param string $token
     * @return string
     * @throws ValidationException When the workflow has ended
     */
    public function getCurrentPageUrl($token)
    {
        $state = $this->getState($token);
        if (!$state) {
            throw new ValidationException(static::ENDED_MESSAGE);
        }
        $page = array_key_last(static::PAGES);
        foreach (array_keys(static::PAGES) as $name) {
            if (!isset($state['pages'][$name])) {
                $page = $name;
                break;
            }
        }
        return $this->getPageUrl($token, static::PAGES[$page], $state);
    }

    /**
     * Finish a workflow: validate the last page's entries, as savePage() does
     * every other page's, then apply the workflow and end it. A refused finish
     * leaves the workflow open.
     *
     * @param string $token
     * @param array $data The last page's entries
     * @return mixed What apply() returns
     * @throws ValidationException When the workflow has ended, or the last
     *   page's entries or apply() refuse it
     * @throws \LogicException When a page before the last isn't saved
     */
    public function finish($token, array $data = [])
    {
        $state = $this->getState($token);
        if (!$state) {
            throw new ValidationException(static::ENDED_MESSAGE);
        }
        $lastPage = array_key_last(static::PAGES);
        if (!$this->canShowPage($state, $lastPage)) {
            throw new \LogicException('The workflow can\'t finish before its pages are saved.');
        }
        $validEntries = $this->validatePage($lastPage, $data, [], $state);
        $result = $this->apply($state, $validEntries);
        $this->states->delete($token);
        return $result;
    }

    /**
     * End a workflow without applying it, deleting its files. Safe to call
     * once it has ended.
     *
     * @param string $token
     */
    public function cancel($token)
    {
        $this->states->delete($token);
    }

    /**
     * Whether a page may be shown or saved, which it may once every page
     * before it is saved.
     *
     * @param array $state
     * @param string $page
     * @return bool
     * @throws \InvalidArgumentException For a page the workflow doesn't have
     */
    public function canShowPage(array $state, $page)
    {
        if (!isset(static::PAGES[$page])) {
            throw new \InvalidArgumentException(sprintf('No page named "%s".', $page));
        }
        foreach (array_keys(static::PAGES) as $name) {
            if ($name === $page) {
                return true;
            }
            if (!isset($state['pages'][$name])) {
                return false;
            }
        }
    }

    /**
     * Get what a page saved.
     *
     * @param array $state
     * @param string $page
     * @return array|null Null while the page isn't saved
     * @throws \InvalidArgumentException For a page the workflow doesn't have
     */
    public function getPageEntries(array $state, $page)
    {
        if (!isset(static::PAGES[$page])) {
            throw new \InvalidArgumentException(sprintf('No page named "%s".', $page));
        }
        return $state['pages'][$page] ?? null;
    }

    /**
     * Get what a page was filled in with.
     *
     * @param array $state
     * @param string $page
     * @return array Empty when it wasn't filled in
     * @throws \InvalidArgumentException For a page the workflow doesn't have
     */
    public function getPrefill(array $state, $page)
    {
        if (!isset(static::PAGES[$page])) {
            throw new \InvalidArgumentException(sprintf('No page named "%s".', $page));
        }
        return $state['prefill'][$page] ?? [];
    }

    /**
     * Get the path of a file the workflow keeps.
     *
     * @param array $state
     * @param string $name The name it's kept under, as stageFiles() gives it
     * @return string|null Null when there's none
     */
    public function getFile(array $state, $name)
    {
        return $state['files'][$name] ?? null;
    }

    /**
     * Reopen the pages after a page, since their answers may rest on it. The
     * user passes through them again, their answers filled in to confirm.
     *
     * @param array $state
     * @param string $page
     * @return array The state's pages and prefill, changed
     */
    protected function reopenPagesAfter(array $state, $page)
    {
        $pages = $state['pages'];
        $prefill = $state['prefill'];
        $names = array_keys(static::PAGES);
        $after = array_slice($names, array_search($page, $names) + 1);
        foreach ($after as $name) {
            if (isset($pages[$name])) {
                $prefill[$name] = $pages[$name];
                unset($pages[$name]);
            }
        }
        return ['pages' => $pages, 'prefill' => $prefill];
    }

    /**
     * Stage a copy of each file savePage() was given, under its field's name.
     * A workflow that names its files otherwise, or also takes a file by URL,
     * overrides this.
     *
     * @param string $page
     * @param array $data
     * @param array $files Paths, by field name
     * @return array The staged copies' paths, by the names they're kept under
     */
    protected function stageFiles($page, array $data, array $files)
    {
        $stagedFiles = [];
        try {
            foreach ($files as $name => $path) {
                $stagedFiles[$name] = $this->stager->stage($path);
            }
        } catch (\Exception $e) {
            $this->deleteStagedFiles($stagedFiles);
            throw $e;
        }
        return $stagedFiles;
    }

    /**
     * Delete the staged copies of a save that failed.
     *
     * @param array $files Paths
     */
    protected function deleteStagedFiles(array $files)
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Get what a workflow keeps of what it starts with: by default, nothing.
     * A workflow about a record overrides this to check the record and keep
     * its id.
     *
     * @param array $data As start() is given it
     * @return array The workflow's starting state
     * @throws ValidationException When what it starts with is refused
     * @throws \InvalidArgumentException When something it needs is missing
     */
    protected function getStartingState(array $data)
    {
        return [];
    }

    /**
     * Validate a page's entries and files. savePage() calls this for every
     * page but the last, and finish() for the last, with no files.
     *
     * @param string $page
     * @param array $data The page's entries
     * @param array $files The staged copies of the page's files, as
     *   stageFiles() names them
     * @param array $state The workflow's state, for a page whose rules rest
     *   on earlier pages' entries
     * @return array The page's entries to keep
     * @throws ValidationException When the page is refused, keyed by field
     */
    abstract protected function validatePage($page, array $data, array $files, array $state);

    /**
     * Get the URL of a page, carrying the workflow's token.
     *
     * @param string $token
     * @param string $action The page's controller action
     * @param array $state The workflow's state, for a URL that names what
     *   the workflow is about
     * @return string
     */
    abstract protected function getPageUrl($token, $action, array $state);

    /**
     * Apply a workflow: create or change what it's for, from what its pages
     * kept and the last page's entries. finish() then ends it.
     *
     * @param array $state The workflow's state, with every page before the
     *   last saved
     * @param array $data The last page's entries, as validatePage() returns
     *   them
     * @return mixed What finish() returns, such as what was created
     * @throws ValidationException When the workflow is refused, leaving it
     *   open
     */
    abstract protected function apply(array $state, array $data);
}
