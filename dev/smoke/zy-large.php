<?php

declare(strict_types=1);

/**
 * A large site: one entry used by 70,000 entries, on 12 sites. Every path that takes the usages as a list runs once:
 * PostgreSQL binds at most 65,535 parameters per query, so a list bound one id per parameter breaks here and nowhere
 * in the small fixtures. The 10 extra sites and the 70,000 entries are written straight into the database (Craft's own
 * API would propagate every asset and category into each new site and take minutes) and removed at the end.
 */

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\Elements\Queries\UsageQuery;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Fields\ElementRelationsField;
use Internetztube\ElementRelations\Http\Controllers\ReplaceController;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\InUseGuard;
use Internetztube\ElementRelations\Services\ReplaceService;

return function (array $ctx): void {
    $owners = 70000; // above PostgreSQL's 65,535 parameters
    $perExtraSite = 1000; // the first owners also use it in each of the other 11 sites
    $uidPrefix = 'e1a7e000-0000-4000-8000-'; // marks the rows this file writes, for the cleanup
    $uid = fn(int $i): string => $uidPrefix . str_pad(dechex($i), 12, '0', STR_PAD_LEFT);
    $now = now();
    $pages = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('section pages');
    $pageType = $pages->getEntryTypes()[0];
    $fieldId = (int)(Fields::getFieldByHandle('relatedEntries') ?? throw new RuntimeException('field relatedEntries'))->id;
    $primary = Sites::getPrimarySite();
    /** Rows straight into a table, a few thousand per statement (MySQL takes at most 65,535 placeholders too). */
    $insert = function (string $table, array $rows): void {
        foreach (array_chunk($rows, 5000) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    };
    $ownUids = fn(string $table) => DB::table($table)->where('uid', 'like', $uidPrefix . '%');

    $cleanup = function () use ($ownUids): void {
        $ids = array_map(intval(...), $ownUids(Table::ELEMENTS)->pluck('id')->all());
        foreach (array_chunk($ids, 10000) as $chunk) {
            DB::table(CacheRecord::TABLE)->whereIntegerInRaw('sourcePrimaryOwnerId', $chunk)->orWhereIntegerInRaw('targetElementId', $chunk)->delete();
            DB::table(Table::ELEMENTS)->whereIntegerInRaw('id', $chunk)->delete(); // entries and elements_sites go with them
        }
        $ownUids(Table::SITES)->delete();
        Sites::refreshSites();
        foreach (User::find()->username('er-large-viewer')->status(null)->all() as $user) {
            Elements::deleteElement($user, true);
        }
        foreach (Entry::find()->title(['ER Large target', 'ER Large replacement'])->status(null)->all() as $entry) {
            Replacement::query()->where('fromId', $entry->id)->orWhere('toId', $entry->id)->get()->each->delete();
            Elements::deleteElement($entry, true);
        }
    };
    $cleanup(); // leftovers of an aborted run
    // and on every way out: a failed check() exits, which skips `finally`, and 70,000 leftover entries would break
    // the next run's earlier checks
    register_shutdown_function($cleanup);

    // --- the sites: the two of the fixtures and 10 more (in the primary site's group, no URLs)
    $extraSites = [];
    for ($i = 1; $i <= 10; $i++) {
        $extraSites[] = ['groupId' => $primary->groupId, 'primary' => false, 'enabled' => true, 'name' => "Large $i", 'handle' => "erLarge$i", 'language' => 'en-US', 'hasUrls' => false, 'sortOrder' => 100 + $i, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => $uid(900000 + $i)];
    }
    $insert(Table::SITES, $extraSites);
    Sites::refreshSites();
    $allSites = Sites::getAllSites(true);
    $allSiteIds = $allSites->map(fn($site): int => (int)$site->id)->values()->all();
    $otherSiteIds = array_values(array_diff($allSiteIds, [(int)$primary->id]));
    check(count($allSiteIds) >= 12, 'large site: ' . count($allSiteIds) . ' sites');

    $editionBefore = Context::getHidden(Edition::class);
    try {
        // --- the target and a replacement (through Craft), present in every site
        $make = function (string $title) use ($pages, $pageType, $otherSiteIds, $insert, $now): Entry {
            $entry = new Entry(['sectionId' => $pages->id, 'typeId' => $pageType->id, 'title' => $title]);
            Elements::saveElement($entry) or fail($entry);
            $present = array_map(intval(...), DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->pluck('siteId')->all());
            $insert(Table::ELEMENTS_SITES, array_map(
                fn(int $siteId): array => ['elementId' => $entry->id, 'siteId' => $siteId, 'title' => $title, 'enabled' => true, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => Str::uuid()->toString()],
                array_values(array_diff($otherSiteIds, $present)),
            ));
            return $entry;
        };
        $target = $make('ER Large target');
        $replacement = $make('ER Large replacement');

        // --- 70,000 entries using it (pages, live), each in the primary site, the first 1,000 in every other site too
        $started = $fileStarted = microtime(true);
        $insert(Table::ELEMENTS, array_map(fn(int $i): array => ['type' => Entry::class, 'enabled' => true, 'archived' => false, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => $uid($i)], range(1, $owners)));
        $ownerIds = array_map(intval(...), $ownUids(Table::ELEMENTS)->orderBy('id')->pluck('id')->all());
        check(count($ownerIds) === $owners, 'large site: 70,000 entries written');
        $placedRow = fn(int $id, int $siteId): array => ['elementId' => $id, 'siteId' => $siteId, 'title' => "Large usage $id", 'enabled' => true, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => Str::uuid()->toString()];
        $cacheRow = fn(int $id, int $siteId): array => ['sourceElementId' => $id, 'sourceSiteId' => $siteId, 'sourcePrimaryOwnerId' => $id, 'targetElementId' => $target->id, 'targetSiteId' => $siteId, 'fieldId' => $fieldId, 'type' => 'field', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => Str::uuid()->toString()];
        $insert(Table::ENTRIES, array_map(fn(int $id): array => ['id' => $id, 'sectionId' => $pages->id, 'typeId' => $pageType->id, 'postDate' => $now, 'dateCreated' => $now, 'dateUpdated' => $now], $ownerIds));
        $placements = array_map(fn(int $id): array => [$id, (int)$primary->id], $ownerIds);
        foreach ($otherSiteIds as $siteId) {
            foreach (array_slice($ownerIds, 0, $perExtraSite) as $id) {
                $placements[] = [$id, $siteId];
            }
        }
        $insert(Table::ELEMENTS_SITES, array_map(fn(array $p): array => $placedRow(...$p), $placements));
        $insert(CacheRecord::TABLE, array_map(fn(array $p): array => $cacheRow(...$p), $placements));
        // written in bulk a moment ago: the planner's statistics (refreshed in the background, late on a slow
        // machine) would still describe the small tables, and a plan made for those can take the better part of an hour
        foreach ([Table::ELEMENTS, Table::ELEMENTS_SITES, Table::ENTRIES, CacheRecord::TABLE] as $bulkTable) {
            DB::statement((DB::isPgsql() ? 'ANALYZE ' : 'ANALYZE TABLE ') . DB::connection()->getQueryGrammar()->wrapTable($bulkTable));
        }
        echo sprintf("  (fixtures written in %.1f s)\n", microtime(true) - $started);

        /** Runs one path; its error (not a crash of the whole file) is what the check reports. */
        $try = function (callable $fn): array {
            try {
                return [$fn(), null];
            } catch (Throwable $e) {
                return [null, get_class($e) . ': ' . substr($e->getMessage(), 0, 160)];
            }
        };
        $expectOthers = count($otherSiteIds);

        // --- counts and lists (RelationsModel: Twig, the field, the index column)
        $model = new RelationsModel((int)$target->id, (int)$primary->id);
        [$value, $error] = $try(fn() => [$model->getCountFast([]), $model->getCount([]), array_sum($model->getCountsByType()), count($model->getElements([], 5))]);
        check($value === [$owners, $owners, $owners, 5], 'large site: counts and the first elements (' . json_encode($value) . ') ' . $error);
        [$value, $error] = $try(fn() => count($model->getSites()));
        check($value === count($allSiteIds), "large site: the sites it is used in ($value) $error");
        $here = $model->forTargetSite();
        [$value, $error] = $try(fn() => [$here->getCountFast([]), count($here->getOtherSiteCounts())]);
        check($value === [$owners, $expectOthers], 'large site: the field in the primary site: 70,000 here, the other ' . $expectOthers . ' sites below (' . json_encode($value) . ') ' . $error);
        [$value, $error] = $try(function () use ($target, $primary) {
            RelationsModel::prefetch([(int)$target->id], 5, (int)$primary->id);
            return true;
        });
        check($value === true, "large site: the index column's prefetch $error");

        // --- the field's list (Usage) and Craft's own queries
        [$value, $error] = $try(function () use ($target, $otherSiteIds) {
            $some = Usage::find()->usesElement($target)->allSites()->status(null)->inSites(array_slice($otherSiteIds, 0, 3));
            $some->preferredSiteId = $otherSiteIds[1];
            return [
                (int)Usage::find()->usesElement($target)->allSites()->status(null)->count(),
                count(Usage::find()->usesElement($target)->allSites()->status(null)->limit(20)->all()),
                (int)Usage::find()->usesElement($target)->usesElementSite($otherSiteIds[0])->allSites()->status(null)->count(),
                count($some->limit(20)->all()),
            ];
        });
        check($value === [$owners, 20, $perExtraSite, 20], 'large site: the field\'s list: count, first page, one site, some sites (' . json_encode($value) . ') ' . $error);
        [$value, $error] = $try(fn() => [(int)Entry::find()->usesElement($target)->status(null)->count(), (int)Entry::find()->section('pages')->unused(false)->id([$target->id, $ownerIds[0]])->status(null)->count()]);
        check($value === [$owners, 1], 'large site: usesElement, and unused(false) on entries: the target is used, a usage itself is not (' . json_encode($value) . ') ' . $error);
        $field = Fields::getFieldByHandle('relations');
        assert($field instanceof ElementRelationsField);
        [$value, $error] = $try(fn() => count(Entry::find()->section('pages')->status(null)->orderByRaw($field->getSortOption()['orderBy'] . ' desc')->limit(3)->ids()));
        check($value === 3, "large site: sorting entries by the field $error");

        // --- an editor with limited permissions (the view check takes every usage)
        Context::addHidden(Edition::class, Edition::Pro); // Solo has one user
        $viewer = new User(['username' => 'er-large-viewer', 'email' => 'er-large-viewer@example.com']);
        Elements::saveElement($viewer) or fail($viewer);
        UserPermissions::saveUserPermissions((int)$viewer->id, ['accessCp', "viewEntries:$pages->uid", "viewPeerEntries:$pages->uid", ...$allSites->map(fn($site): string => "editSite:$site->uid")->all()]);
        $viewer = User::find()->id($viewer->id)->status(null)->one() ?? throw new RuntimeException('viewer');
        [$value, $error] = $try(fn() => [(int)Usage::find()->usesElement($target)->allSites()->status(null)->viewableBy($viewer)->count(), UsageQuery::hiddenCount([(int)$target->id], $viewer)]);
        check(is_array($value) && $value[0] > 0 && $value[0] + $value[1] === $owners, 'large site: what an editor may view, and what not (' . json_encode($value) . ') ' . $error);

        // --- the field (its list as Craft resolves it), its index column and the export, as an admin and as the editor
        $shown = function (?User $user) use ($field, $target, $primary): array {
            $value = fn(): RelationsModel => new RelationsModel((int)$target->id, (int)$primary->id);
            $list = listOf(usagesOf($field, $value(), $target, $user), $user);
            return [
                count($list['data'] ?? []) > 0,
                withWebRequest(fn(): bool => strlen($field->getPreviewHtml($value(), $target)) > 0, $user),
                withWebRequest(fn(): mixed => $field->serializeValue($value(), $target)['count'] ?? null, $user),
            ];
        };
        [$value, $error] = $try(fn() => $shown(null));
        check($value === [true, true, $owners], 'large site: the field\'s list, the index column and the export (' . json_encode($value) . ') ' . $error);
        [$value, $error] = $try(fn() => $shown($viewer));
        check(is_array($value) && $value[0] && $value[1] && $value[2] > 0, 'large site: the field\'s list, the index column and the export for the editor (' . json_encode($value) . ') ' . $error);

        // --- the delete protection
        [$value, $error] = $try(fn() => InUseGuard::liveUsages($target)['count']);
        check($value === $owners, "large site: the delete protection counts every live usage ($value) $error");

        // --- GraphQL: Craft's own queries take usesElement with this many usages too (the ids go into the SQL as text)
        $schema = new GqlSchema(['uid' => Str::uuid()->toString(), 'name' => 'Large', 'scope' => ["sections.$pages->uid:read", "entrytypes.$pageType->uid:read", ...$allSites->map(fn($site): string => "sites.$site->uid:read")->all()]]);
        $result = app(Gql::class)->executeQuery($schema, '{ entries(usesElement: ' . $target->id . ', limit: 1) { id } }');
        check(empty($result['errors']) && count($result['data']['entries'] ?? []) === 1, 'large site: GraphQL entries(usesElement:) answers: ' . substr((string)json_encode($result), 0, 200));

        // --- replacing: the wizard for all in the list, then queuing it for the list and everywhere
        [$value, $error] = $try(function () use ($field, $target, $primary, $ownerIds): array {
            $token = usagesOf($field, new RelationsModel((int)$target->id, (int)$primary->id), $target)['index']['token'] ?? null;
            // the wizard's request, as the list's "Replace…" action posts it with one usage ticked
            return withWebRequest(function () use ($token, $ownerIds): array {
                $request = Request::create(rtrim((string)config('app.url'), '/') . '/admin/actions/element-relations/replace/wizard', 'POST', ['elementType' => Usage::class, 'embeddedIndexToken' => $token, 'sourceIds' => [$ownerIds[0]]]);
                app()->instance('request', $request);
                $data = (new ReplaceController($request))->wizard()->getData(true);
                return [$data['listTotal'] ?? null, substr_count((string)($data['texts']['sites'] ?? ''), ',') + 1, is_string($data['texts']['revisionHint'] ?? null)];
            });
        });
        check($value === [$owners, count($allSiteIds), true], 'large site: the wizard for all 70,000 in the list: rows, sites, revision hint (' . json_encode($value) . ') ' . $error);
        $lastJob = (int)DB::table('jobs')->max('id');
        [$value, $error] = $try(fn() => [ReplaceService::replace($target, $replacement, $ownerIds, queue: true)['operationId'] !== null, ReplaceService::replace($target, $replacement, null, queue: true)['operationId'] !== null]);
        check($value === [true, true], 'large site: replacing in all 70,000 and everywhere is planned and queued (' . json_encode($value) . ') ' . $error);
        DB::table('jobs')->where('id', '>', $lastJob)->delete(); // planned only: running 70,000 saves is not the point here
        [$value, $error] = $try(fn() => [ReplaceService::elementCount((int)$target->id, $ownerIds), count(ReplaceService::types($ownerIds))]);
        check($value === [$owners, $owners], 'large site: counting what a replacement changed, and the types of 70,000 elements (' . json_encode($value) . ') ' . $error);
        echo sprintf("  (every path ran in %.1f s)\n", microtime(true) - $fileStarted);
    } finally {
        $editionBefore === null ? Context::forgetHidden(Edition::class) : Context::addHidden(Edition::class, $editionBefore);
        $cleanup();
    }
    check(!$ownUids(Table::ELEMENTS)->exists() && Sites::getAllSites(true)->count() === count($allSiteIds) - 10, 'large site: everything it wrote is gone again');
};
