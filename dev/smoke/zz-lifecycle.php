<?php

declare(strict_types=1);

/**
 * The plugin's own life cycle, last (it drops and rebuilds the plugin's tables): settings validation, uninstall and
 * install, the install migration down and up again, and the full cache rebuild from the command line, which must give
 * back exactly the rows the cache had. (5.0 has the one install migration: an update needs 4.0.2.1 first, whose
 * schema it is, so there is no upgrade path of its own to run here.)
 */

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Facades\Plugins;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Settings;

return function (array $ctx): void {
    $tables = [CacheRecord::TABLE, Replacement::TABLE, Replacement::CHANGES_TABLE];

    // --- settings
    check(!(new Settings(['bulkRefreshBatchSize' => 0]))->validate() && (new Settings(['bulkRefreshBatchSize' => 2000]))->validate(), 'settings: the batch size must be a positive integer');

    /** The plugin's tables as columns (type, null) and indexes (column lists), comparable across installs. */
    $schema = function () use ($tables): array {
        $out = [];
        foreach ($tables as $table) {
            if (!Schema::hasTable($table)) {
                $out[$table] = null;
                continue;
            }
            $columns = [];
            foreach (Schema::getColumns($table) as $column) {
                $columns[$column['name']] = $column['type'] . '/' . ($column['nullable'] ? 'null' : 'not null');
            }
            ksort($columns);
            $indexes = array_values(array_unique(array_map(fn(array $index): string => implode(',', $index['columns']), Schema::getIndexes($table))));
            sort($indexes);
            $out[$table] = ['columns' => $columns, 'indexes' => $indexes];
        }
        return $out;
    };
    /** What the cache holds, independent of row ids and dates: one string per row, sorted. */
    $cacheRows = function (): array {
        $rows = DB::table(CacheRecord::TABLE)->get(['sourceElementId', 'sourceSiteId', 'sourcePrimaryOwnerId', 'targetElementId', 'targetSiteId', 'fieldId', 'type', 'globalKey'])
            ->map(fn(object $row): string => implode('|', array_map(strval(...), (array)$row)))->all();
        sort($rows);
        return $rows;
    };
    /** What is missing or extra, by owner and site: type, draft, trashed, title, so a failure says which elements. */
    $diff = function (array $a, array $b): string {
        $describe = function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                [, $site, $owner] = explode('|', $row);
                if (isset($out["$owner:$site"]) || count($out) >= 8) {
                    continue;
                }
                $element = DB::table(Table::ELEMENTS)->where('id', (int)$owner)->first();
                $draft = $element?->draftId ? DB::table(Table::DRAFTS)->where('id', $element->draftId)->first() : null;
                $title = DB::table(Table::ELEMENTS_SITES)->where('elementId', (int)$owner)->where('siteId', (int)$site)->value('title');
                $out["$owner:$site"] = $element ? sprintf('%s “%s” %s%s', $element->type, $title, $draft ? ($draft->provisional ? 'provisional draft ' : 'draft ') : '', $element->dateDeleted ? 'trashed' : '') : 'gone';
            }
            return $out;
        };
        return json_encode(['missing' => $describe(array_diff($a, $b)), 'extra' => $describe(array_diff($b, $a))], JSON_UNESCAPED_UNICODE) ?: '';
    };

    $before = $cacheRows();
    check(count($before) > 100, 'the cache is filled before (' . count($before) . ' rows)');
    $edition = ElementRelations::instance()?->edition ?? throw new RuntimeException('plugin');

    // --- uninstall and install, like a user does
    check(Plugins::uninstallPlugin('element-relations'), 'uninstall succeeds');
    check(array_filter($schema()) === [], 'uninstall drops every table of the plugin');
    check(Plugins::installPlugin('element-relations', $edition), 'install succeeds');
    $fresh = $schema();
    check(!in_array(null, $fresh, true), 'install creates every table');
    flushQueue(); // the install queues the full rebuild
    $rebuilt = $cacheRows();
    check($rebuilt === $before, 'after reinstalling, the queued rebuild gives back exactly the rows the cache had (' . count($rebuilt) . ' of ' . count($before) . ') ' . $diff($before, $rebuilt));

    // --- disabled and enabled again: nothing tracked the saves in between, so the next boot rebuilds the cache
    $jobs = fn(): int => queuedJobs(\Internetztube\ElementRelations\Jobs\GenerateResaveAllElementRelationsJobsJob::class);
    $jobsBefore = $jobs();
    check(Plugins::disablePlugin('element-relations') && Plugins::enablePlugin('element-relations'), 'the plugin can be disabled and enabled');
    \CraftCms\Cms\Support\Facades\ProjectConfig::saveModifiedConfigData(); // the subprocess reads the saved project config
    exec(implode(' ', array_map('escapeshellarg', [...phpCommand(), base_path('artisan'), 'element-relations:replace:history', '--no-ansi'])) . ' 2>&1', $lines, $code);
    check($code === 0 && $jobs() === $jobsBefore + 1, 'the first boot after enabling queues the full rebuild (exit ' . $code . ', ' . ($jobs() - $jobsBefore) . ' queued)');
    exec(implode(' ', array_map('escapeshellarg', [...phpCommand(), base_path('artisan'), 'element-relations:replace:history', '--no-ansi'])) . ' 2>&1', $lines, $code);
    check($jobs() === $jobsBefore + 1, 'and only the first one');
    flushQueue();
    check($cacheRows() === $before, 'that rebuild gives back the same rows');

    // --- the install migration, down and up
    $install = fn(): object => ElementRelations::instance()?->createInstallMigration() ?? throw new RuntimeException('install migration');
    $install()->down();
    check(array_filter($schema()) === [], 'the install migration drops what it created');
    check(\Internetztube\ElementRelations\Services\PruneService::prune() === 0, 'pruning without the plugin’s tables (a garbage collection while it is being removed) does nothing');
    $install()->up();
    $again = $schema();
    check($again === $fresh, 'the install migration run again gives the schema of a fresh install ' . ($again === $fresh ? '' : json_encode(['fresh' => $fresh, 'again' => $again])));

    // --- the full rebuild from the command line
    $command = [...phpCommand(), base_path('artisan'), 'element-relations:resave-relations', '--no-ansi'];
    exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $lines, $code);
    check($code === 0, 'resave-relations queues the full rebuild (' . trim(implode(' ', $lines)) . ')');
    flushQueue();
    $rebuilt = $cacheRows();
    check($rebuilt === $before, 'after the tables were made anew, the full rebuild gives back exactly the rows the cache had (' . count($rebuilt) . ' of ' . count($before) . ') ' . $diff($before, $rebuilt));
};
