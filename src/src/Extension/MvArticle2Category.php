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
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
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
        $dateField   = \in_array($params->datefield ?? '', self::DATE_FIELDS, true)
            ? $params->datefield
            : 'publish_up';
        $stateMode   = (string) ($params->states ?? 'not_trashed');

        if ($sourceCatId <= 0 || $targetCatId <= 0) {
            $this->logTask('Source or target category is not set.', 'error');

            return Status::KNOCKOUT;
        }

        if ($sourceCatId === $targetCatId) {
            $this->logTask('Source and target category are identical, nothing to do.', 'warning');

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

        $ids = $db->setQuery($query, 0, $limit)->loadColumn();

        if (!$ids) {
            $this->logTask(sprintf(
                'No articles in category %d with %s older than %s (UTC).',
                $sourceCatId,
                $dateField,
                $threshold
            ));

            return Status::OK;
        }

        /** @var \Joomla\CMS\Table\Content $table */
        $table = $this->getApplication()
            ->bootComponent('com_content')
            ->getMVCFactory()
            ->createTable('Article', 'Administrator');

        $moved  = 0;
        $failed = 0;

        foreach ($ids as $id) {
            $table->reset();
            $table->id = null;

            if (!$table->load((int) $id)) {
                $failed++;
                $this->logTask(sprintf('Article %d could not be loaded.', $id), 'warning');
                continue;
            }

            $table->catid = $targetCatId;

            // Table::store() also re-parents the asset (ACL) to the new category.
            // It fails e.g. if the target category already has an article with the same alias.
            if (!$table->store()) {
                $failed++;
                $this->logTask(sprintf('Article %d not moved: %s', $id, $table->getError()), 'warning');
                continue;
            }

            $moved++;
        }

        $this->cleanContentCache();

        $this->logTask(sprintf(
            'Moved %d article(s) from category %d to %d (%d failed).',
            $moved,
            $sourceCatId,
            $targetCatId,
            $failed
        ));

        return $failed > 0 && $moved === 0 ? Status::KNOCKOUT : Status::OK;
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
            $this->logTask('Cache could not be cleaned: ' . $e->getMessage(), 'warning');
        }
    }
}
