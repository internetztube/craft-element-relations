<?php

declare(strict_types=1);

/**
 * Rows nothing can read (their element, owner or target gone, the owner a revision) are removed: by garbage
 * collection (queued) and by `element-relations:prune`; large tables are rebuilt.
 */

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\GarbageCollection\GarbageCollection;
use CraftCms\Cms\Support\Facades\Revisions;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Services\ExtractorService;
use Internetztube\ElementRelations\Services\PruneService;

return function (array $ctx): void {
    $cache = CacheRecord::TABLE;
    $b = Entry::find()->title('Page B')->one() ?? throw new RuntimeException('Page B');
    $live = (array)(DB::table($cache)->where('targetElementId', $b->id)->whereNotNull('sourceElementId')->first() ?? throw new RuntimeException('no live row'));
    $revision = Entry::find()->revisions(true)->status(null)->one()
        ?? Entry::find()->id(Revisions::createRevision($b, force: true))->revisions(true)->status(null)->one()
        ?? throw new RuntimeException('no revision');
    $count = fn(): int => (new RelationsModel((int)$b->id, (int)$b->siteId))->getCountFast([]);
    $usagesBefore = $count();
    $rowsOfB = fn(): int => DB::table($cache)->where('targetElementId', $b->id)->count();
    $liveRowsOfB = $rowsOfB();
    $total = fn(): int => DB::table($cache)->count();

    // junk as the garbage collection and revisions left it: owner gone, target gone, owner a revision
    $insertJunk = function () use ($cache, $live, $revision, $b): array {
        $base = array_intersect_key($live, array_flip(['sourceSiteId', 'targetSiteId', 'fieldId', 'customFieldUid', 'type'])) + ['dateCreated' => now(), 'dateUpdated' => now()];
        $rows = [
            ['sourceElementId' => 999999901, 'sourcePrimaryOwnerId' => 999999901, 'targetElementId' => $b->id],
            ['sourceElementId' => $live['sourceElementId'], 'sourcePrimaryOwnerId' => $live['sourcePrimaryOwnerId'], 'targetElementId' => 999999902],
            ['sourceElementId' => $revision->id, 'sourcePrimaryOwnerId' => $revision->id, 'targetElementId' => $b->id],
        ];
        $uids = [];
        foreach ($rows as $row) {
            $uids[] = $uid = (string)Str::uuid();
            DB::table($cache)->insert($row + $base + ['uid' => $uid]);
        }
        return $uids;
    };
    $junkLeft = fn(array $uids): int => DB::table($cache)->whereIn('uid', $uids)->count();

    $uids = $insertJunk();
    check($junkLeft($uids) === 3 && $count() === $usagesBefore, 'junk rows (owner gone, target gone, owner a revision) are not counted as usages');
    PruneService::prune(rebuild: false);
    check($junkLeft($uids) === 0, 'prune (batched deletes) removes rows whose owner or target is gone, or whose owner is a revision');
    check($rowsOfB() === $liveRowsOfB && $count() === $usagesBefore, 'prune keeps every live row');

    // garbage collection queues the prune
    $uids = $insertJunk();
    event(new RunningGarbageCollection(app(GarbageCollection::class)));
    flushQueue();
    check($junkLeft($uids) === 0 && $rowsOfB() === $liveRowsOfB, 'garbage collection removes the rows of the elements it deleted (via a queue job)');

    // large tables: the rows to keep copied out, the table emptied, the rows copied back
    $indexes = function () use ($cache): array {
        $out = [];
        foreach (Schema::getIndexes($cache) as $index) {
            $out[(string)$index['name']] = [$index['columns'], (bool)$index['unique'], (bool)$index['primary']];
        }
        ksort($out);
        return $out;
    };
    $uids = $insertJunk();
    $indexesBefore = $indexes();
    $before = $total();
    $lines = [];
    $removed = PruneService::prune(function (string $line) use (&$lines): void {
        $lines[] = $line;
    }, rebuild: true);
    check($junkLeft($uids) === 0 && $removed === 3 && $total() === $before - 3 && str_contains(implode(' ', $lines), 'keeping ' . ($before - 3)), 'the rebuild keeps exactly the live rows and says so (' . implode(' | ', $lines) . ')');
    check($indexes() === $indexesBefore, 'the rebuilt table keeps its indexes, their names and the primary key');
    $maxId = (int)DB::table($cache)->max('id');
    $record = new CacheRecord(array_intersect_key($live, array_flip(['sourceElementId', 'sourceSiteId', 'sourcePrimaryOwnerId', 'targetElementId', 'targetSiteId', 'fieldId', 'customFieldUid', 'type'])));
    check($record->save() && $record->id > $maxId, 'new rows still get new ids after the rebuild');
    $record->delete();
    check($rowsOfB() === $liveRowsOfB && $count() === $usagesBefore, 'usages are unchanged after the rebuild');

    // a rebuild that fails (here: after the rows to keep are copied out) leaves the table as it was
    $uids = $insertJunk();
    $before = $total();
    $failed = null;
    try {
        PruneService::prune(function (string $line): void {
            throw new RuntimeException("stop at: $line");
        }, rebuild: true);
    } catch (RuntimeException $e) {
        $failed = $e->getMessage();
    }
    check(str_starts_with((string)$failed, 'stop at: keeping') && $total() === $before && $junkLeft($uids) === 3, "a failed rebuild leaves the table as it was ($failed)");
    PruneService::prune(rebuild: true); // and the next one works (the temporary table from the failed one is replaced)
    check($junkLeft($uids) === 0 && $rowsOfB() === $liveRowsOfB, 'a rebuild after a failed one works');

    // revisions (and the nested elements Craft keeps for them) get no rows
    ExtractorService::refreshRelationsForElement($revision);
    check(!DB::table($cache)->where('sourceElementId', $revision->id)->exists(), 'refreshing a revision writes no rows');
    $ofRevisions = DB::table("$cache as c")->join(Table::ELEMENTS . ' as o', 'o.id', '=', 'c.sourcePrimaryOwnerId')->whereNotNull('o.revisionId')->count();
    check($ofRevisions === 0, 'no cache row belongs to a revision (nested elements of revisions included)');
};
