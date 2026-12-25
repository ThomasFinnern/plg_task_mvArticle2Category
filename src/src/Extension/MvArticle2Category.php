<?php

/**
 * @package        mvarticle2category
 * @subpackage     mvarticle2category.plugin
 * @author         Thomas Finnern <InsideTheMachine.de>
 * @copyright  (c) 2026-2026 Thomas Finnern
 * @license        GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Finnern\Plugin\Task\MvArticle2Category\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Event\Finder\AfterSaveEvent;
use Joomla\CMS\Event\Finder\BeforeSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;

/**
 * Scheduler task: moves articles older than N days from one category to another.
 */
final class MvArticle2Category extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;
    use DatabaseAwareTrait;

    /**
     * Routines offered by this plugin.
     * 'form' refers to forms/<form>.xml, 'method' to the handler below.
     */
    protected const TASKS_MAP = [
        'mvarticle2category.byage' => [
            'langConstPrefix' => 'PLG_TASK_MVARTICLE2CATEGORY_BYAGE',
            'form'            => 'byage',
            'method'          => 'moveByAge',
        ],
    ];

    /** Allowed columns for the age comparison. */
    private const DATE_FIELDS = ['publish_up', 'created', 'modified'];

    /** @var bool */
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    /**
     * Moves old articles from the source to the target category.
     */
    private function moveByAge(ExecuteTaskEvent $event): int
    {
        $params = $event->getArgument('params');

        $sourceCatId = (int) ($params->source_catid ?? 0);
        $targetCatId = (int) ($params->target_catid ?? 0);
        $days        = max(1, (int) ($params->days ?? 365));
        $limit       = max(0, (int) ($params->limit ?? 100));
        $maxSkipped  = max(0, (int) ($params->max_skipped ?? 10));
        $dateField   = \in_array($params->datefield ?? '', self::DATE_FIELDS, true)
            ? $params->datefield
            : 'publish_up';
        $stateMode   = (string) ($params->states ?? 'not_trashed');

        if ($sourceCatId <= 0 || $targetCatId <= 0) {
            $this->logTask(Text::_('PLG_TASK_MVARTICLE2CATEGORY_LOG_CATEGORY_NOT_SET'), 'error');

            return Status::KNOCKOUT;
        }

        if ($sourceCatId === $targetCatId) {
            $this->logTask(Text::_('PLG_TASK_MVARTICLE2CATEGORY_LOG_CATEGORY_IDENTICAL'), 'warning');

            return Status::OK;
        }

        // Dates are stored in UTC in the database.
        $threshold = Factory::getDate('-' . $days . ' days')->toSql();

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('catid') . ' = :catid')
            ->where($db->quoteName($dateField) . ' IS NOT NULL')
            ->where($db->quoteName($dateField) . ' < :threshold')
            ->bind(':catid', $sourceCatId, ParameterType::INTEGER)
            ->bind(':threshold', $threshold)
            ->order($db->quoteName($dateField) . ' ASC');

        switch ($stateMode) {
            case 'published':
                $query->where($db->quoteName('state') . ' = 1');
                break;

            case 'all':
                break;

            case 'not_trashed':
            default:
                $query->where($db->quoteName('state') . ' <> -2');
                break;
        }

        // Without the limit: skipped articles must not use it up, see the loop below.
        $ids = $db->setQuery($query)->loadColumn();

        if (!$ids) {
            $this->logTask(Text::sprintf(
                'PLG_TASK_MVARTICLE2CATEGORY_LOG_NO_ARTICLES',
                $sourceCatId,
                $dateField,
                $threshold
            ));

            return Status::OK;
        }

        // Not loaded on the command line, needed for readable error messages of the article table.
        $this->getApplication()->getLanguage()->load('com_content', JPATH_ADMINISTRATOR);

        /** @var \Joomla\CMS\Table\Content $table */
        $table = $this->getApplication()
            ->bootComponent('com_content')
            ->getMVCFactory()
            ->createTable('Article', 'Administrator');

        $moved  = 0;
        $failed = 0;

        foreach ($ids as $id) {
            // Only moved articles count for the limit.
            if ($limit > 0 && $moved >= $limit) {
                break;
            }

            $table->reset();
            $table->id = null;

            if (!$table->load((int) $id)) {
                $failed++;
                $this->logTask(Text::sprintf('PLG_TASK_MVARTICLE2CATEGORY_LOG_NOT_LOADED', $id), 'warning');
                continue;
            }

            $modified   = (string) $table->modified;
            $modifiedBy = (int) $table->modified_by;

            $table->catid = $targetCatId;

            // Table::store() also re-parents the asset (ACL) to the new category.
            // It fails e.g. if the target category already has an article with the same alias.
            if (!$table->store()) {
                $failed++;
                $this->logTask(Text::sprintf('PLG_TASK_MVARTICLE2CATEGORY_LOG_NOT_MOVED', $id, $table->getError()), 'warning');
                continue;
            }

            $this->restoreModified((int) $id, $modified, $modifiedBy);
            $this->updateSearchIndex($table);

            $moved++;
        }

        $this->cleanContentCache();

        $this->logTask(Text::sprintf(
            'PLG_TASK_MVARTICLE2CATEGORY_LOG_SUMMARY',
            $moved,
            $sourceCatId,
            $targetCatId,
            $failed
        ));

        return $this->checkSkipped($moved, $failed, $maxSkipped);
    }

    /**
     * Reports an error if all or too many of the selected articles were skipped.
     *
     * @param   int  $maxSkipped  Report an error from this number of skipped articles, 0 = only if all were skipped
     *
     * @return  int  Exit status of the task
     */
    private function checkSkipped(int $moved, int $skipped, int $maxSkipped): int
    {
        if ($skipped > 0 && $moved === 0) {
            $this->logTask(Text::sprintf('PLG_TASK_MVARTICLE2CATEGORY_LOG_ALL_SKIPPED', $skipped), 'error');

            return Status::KNOCKOUT;
        }

        if ($maxSkipped > 0 && $skipped >= $maxSkipped) {
            $this->logTask(
                Text::sprintf('PLG_TASK_MVARTICLE2CATEGORY_LOG_TOO_MANY_SKIPPED', $skipped, $maxSkipped),
                'error'
            );

            return Status::KNOCKOUT;
        }

        return Status::OK;
    }

    /**
     * Writes back the original modification date and editor of a moved article.
     *
     * Direct update on purpose: Table::store() always sets both fields to the time and user of
     * the task run (user 0 on the command line), although the content itself is unchanged.
     */
    private function restoreModified(int $id, string $modified, int $modifiedBy): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__content'))
            ->set($db->quoteName('modified') . ' = :modified')
            ->set($db->quoteName('modified_by') . ' = :modifiedby')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':modified', $modified)
            ->bind(':modifiedby', $modifiedBy, ParameterType::INTEGER)
            ->bind(':id', $id, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    /**
     * Updates the Smart Search index entry of a moved article (category, link, visibility).
     *
     * Only the finder events are triggered, not onContentAfterSave: other plugins listen to that one too.
     */
    private function updateSearchIndex(Table $article): void
    {
        if (!PluginHelper::isEnabled('content', 'finder')) {
            return;
        }

        $arguments = ['context' => 'com_content.article', 'subject' => $article, 'isNew' => false];

        try {
            $dispatcher = $this->getDispatcher();
            PluginHelper::importPlugin('finder', null, true, $dispatcher);

            $dispatcher->dispatch('onFinderBeforeSave', new BeforeSaveEvent('onFinderBeforeSave', $arguments));
            $dispatcher->dispatch('onFinderAfterSave', new AfterSaveEvent('onFinderAfterSave', $arguments));
        } catch (\Throwable $e) {
            $this->logTask(
                Text::sprintf('PLG_TASK_MVARTICLE2CATEGORY_LOG_INDEX_NOT_UPDATED', $article->id, $e->getMessage()),
                'warning'
            );
        }
    }

    /**
     * Clears the com_content cache so the frontend shows the new categories.
     */
    private function cleanContentCache(): void
    {
        try {
            Factory::getContainer()
                ->get(CacheControllerFactoryInterface::class)
                ->createCacheController('callback', ['defaultgroup' => 'com_content'])
                ->clean();
        } catch (\Throwable $e) {
            $this->logTask(Text::sprintf('PLG_TASK_MVARTICLE2CATEGORY_LOG_CACHE_NOT_CLEANED', $e->getMessage()), 'warning');
        }
    }
}
