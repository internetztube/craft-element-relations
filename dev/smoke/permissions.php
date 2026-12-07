<?php

declare(strict_types=1);

/**
 * Permissions: what non-admin control panel users see in the usage list and what they may replace and roll back.
 * Craft Solo has a single user and no permissions, so Craft's edition is lifted in memory for this file.
 * Creates a section "ER Secret" with one entry using Page C, and two users; everything is deleted again.
 */

use CraftCms\Cms\Auth\Events\ElementAuthorizing;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Elements\Queries\UsageQuery;
use Internetztube\ElementRelations\Elements\RestrictedUsage;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Fields\ElementRelationsField;
use Internetztube\ElementRelations\Jobs\ReplaceElementJob;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\ReplaceService;
use Internetztube\ElementRelations\Support\ActingUser;
use Internetztube\ElementRelations\Utilities\ElementRelationsUtility;

use function CraftCms\Cms\currentUserElement;

return function (array $ctx): void {
    $editionBefore = ElementRelations::instance()?->edition ?? throw new RuntimeException('plugin');
    $craftEditionBefore = Context::getHidden(Edition::class);
    Context::addHidden(Edition::class, Edition::Pro);
    Plugins::switchEdition('element-relations', 'pro');
    $as = fn(?User $user, callable $fn): mixed => ActingUser::run($user, $fn);
    $operation = fn(mixed $id): Replacement => Replacement::find($id) ?? throw new RuntimeException("operation $id");

    // --- fixtures
    foreach (User::find()->username(['er-viewer-a', 'er-viewer-b', 'er-viewer-ghost'])->status(null)->all() as $old) {
        Elements::deleteElement($old, true);
    }
    foreach (Entry::find()->title('ER *')->status(null)->all() as $old) {
        Elements::deleteElement($old, true);
    }
    if ($old = Sections::getSectionByHandle('erSecret')) {
        Sections::deleteSection($old);
    }
    $pages = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('pages');
    $pageType = $pages->getEntryTypes()[0];
    $siteSettings = [];
    foreach (Sites::getAllSites() as $site) {
        $siteSettings[$site->id] = new SectionSiteSettings(['siteId' => $site->id, 'hasUrls' => false]);
    }
    // 'enableVersioning' off: also the "versioning off" case for revisions
    $secret = new Section(['name' => 'ER Secret', 'handle' => 'erSecret', 'type' => SectionType::Channel, 'enableVersioning' => false, 'entryTypes' => [$pageType], 'siteSettings' => $siteSettings]);
    Sections::saveSection($secret) or fail($secret);
    $secret = Sections::getSectionByHandle('erSecret') ?? throw new RuntimeException('erSecret');
    /** @var Entry $c */
    $c = $ctx['target'];
    $secretEntry = ensureEntry('ER Secret source', ['relatedEntries' => [$c->id]], sectionHandle: 'erSecret');
    flushQueue();
    check(in_array('ER Secret source', relatingTitles($c), true), 'fixture: the secret entry relates to Page C');

    $siteScopes = array_values(array_map(fn($site): string => "editSite:$site->uid", [...Sites::getAllSites()]));
    $makeUser = function (string $username, array $permissions): User {
        $user = new User(['username' => $username, 'email' => "$username@example.com"]);
        Elements::saveElement($user) or fail($user);
        UserPermissions::saveUserPermissions((int)$user->id, $permissions);
        return User::find()->id($user->id)->status(null)->one() ?? throw new RuntimeException($username);
    };
    $permissionsA = ['accessCp', "viewEntries:$pages->uid", "viewPeerEntries:$pages->uid", ...$siteScopes, ElementRelations::PERMISSION_REPLACE, ElementRelations::PERMISSION_ROLLBACK, "saveEntries:$pages->uid", "savePeerEntries:$pages->uid"];
    $viewerA = $makeUser('er-viewer-a', $permissionsA);
    $viewerB = $makeUser('er-viewer-b', ['accessCp', "viewEntries:$pages->uid", ...$siteScopes]);
    check($viewerA->can("viewEntries:$pages->uid") && !$viewerA->can("viewEntries:$secret->uid") && !$viewerA->can('viewUsers'), 'fixture: viewer A may view pages (incl. peers), not the secret section, not users');

    $list = fn(ElementInterface $of, ?User $viewer): UsageQuery => Usage::find()->allSites()->status(null)->drafts(null)->viewableBy($viewer ?? false)->usesElement($of->id);
    $usages = function (ElementInterface $of, ?User $viewer, ?string $search = null) use ($list): array {
        $query = $list($of, $viewer);
        if ($search) {
            $query->search($search);
        }
        return ['count' => (int)$query->count(), 'elements' => $query->all()];
    };
    $titles = fn(array $elements): array => array_map(fn($e): string => $e instanceof RestrictedUsage ? 'RESTRICTED:' . $e->realType : (string)$e, $elements);

    // --- the usage list
    $admin = $usages($c, null);
    $a = $usages($c, $viewerA);
    check(in_array('ER Secret source', $titles($admin['elements']), true), 'without restriction the secret entry is listed');
    check(!in_array('ER Secret source', $titles($a['elements']), true) && !array_filter($a['elements'], fn($e): bool => $e->id === $secretEntry->id), 'viewer A: the entry from the section they cannot view is not listed at all');
    check($a['count'] === count($a['elements']), "viewer A: count matches the listed rows ({$a['count']})");
    check(in_array('Page via Matrix', $titles($a['elements']), true), 'viewer A: entries from pages are listed with their titles');
    check($usages($c, $viewerA, 'Secret')['count'] === 0, 'viewer A: searching for the secret title finds nothing');
    check(!array_filter($a['elements'], fn($e): bool => $e instanceof RestrictedUsage), 'viewer A: nothing they may not view is listed, not even as a placeholder');
    check(!array_filter($a['elements'], fn($e): bool => !$e->canView($viewerA)), 'viewer A: every listed element passes Craft\'s canView()');
    $boundParams = fn(?User $viewer): int => count($list($c, $viewer)->toBase()->getBindings());
    check($boundParams($viewerA) - $boundParams(null) <= count(Sites::getAllSiteIds()), 'viewer A: the elements they may view are written into the SQL, not bound one parameter each (PostgreSQL takes at most 65,535)');
    // usesElement with 70,000 usages (elements that do not exist): their ids go into the SQL, the query runs
    $manyOwnersTarget = PHP_INT_MAX >> 33;
    foreach (array_chunk(range(1, 70000), 5000) as $chunk) {
        DB::table(CacheRecord::TABLE)->insert(array_map(fn(int $i): array => ['sourceElementId' => 100000000 + $i, 'sourceSiteId' => $c->siteId, 'sourcePrimaryOwnerId' => 100000000 + $i, 'targetElementId' => $manyOwnersTarget, 'targetSiteId' => $c->siteId, 'type' => 'field', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string)Str::uuid()], $chunk));
    }
    try {
        $manyCount = (int)Entry::find()->usesElement($manyOwnersTarget)->status(null)->count();
        $manyError = null;
    } catch (Throwable $e) {
        $manyCount = -1;
        $manyError = $e->getMessage();
    } finally {
        DB::table(CacheRecord::TABLE)->where('targetElementId', $manyOwnersTarget)->delete();
    }
    check($manyCount === 0, 'usesElement with 70,000 using elements runs as one query (ids in the SQL, not 70,000 parameters): ' . substr((string)$manyError, 0, 120));
    check(UsageQuery::hiddenCount([(int)$c->id], $viewerA) === $admin['count'] - $a['count'], 'hiddenCount() is exactly what is left out (' . ($admin['count'] - $a['count']) . ')');

    // what a user may view is cached; it follows every change
    // permissions saved for a user (Craft's permissions screen saves no element): "other authors' entries" is decided per
    // element, so it is cached; a target viewer A may still view (the secret entry, with its section's permissions)
    $peerSource = ensureEntry('ER Peer source', ['relatedEntries' => [$secretEntry->id]]);
    flushQueue();
    $withSecret = [...$permissionsA, "viewEntries:$secret->uid", "viewPeerEntries:$secret->uid"];
    UserPermissions::saveUserPermissions((int)$viewerA->id, $withSecret);
    $granted = $usages($secretEntry, $viewerA);
    UserPermissions::saveUserPermissions((int)$viewerA->id, array_values(array_diff($withSecret, ["viewPeerEntries:$pages->uid"])));
    $revoked = $usages($secretEntry, $viewerA);
    UserPermissions::saveUserPermissions((int)$viewerA->id, $permissionsA);
    Elements::deleteElement($peerSource, true);
    flushQueue();
    check($titles($granted['elements']) === ['ER Peer source'] && $revoked['count'] === 0 && $revoked['elements'] === [], 'viewer A: permissions saved for the user apply to the list right away (another author\'s entry is left out once they may no longer view those: ' . json_encode([$titles($granted['elements']), $titles($revoked['elements'])]) . ')');
    $matrixPage = Entry::find()->title('Page via Matrix')->one() ?? throw new RuntimeException('Page via Matrix');
    $denying = false;
    Event::listen(function (ElementAuthorizing $event) use ($matrixPage, $viewerA, &$denying): void {
        if ($denying && $event->ability === 'view' && (int)$event->element->id === (int)$matrixPage->id && (int)$event->user->id === (int)$viewerA->id) {
            $event->deny();
        }
    });
    $usages($c, $viewerA); // what viewer A may view, cached
    $denying = true;
    $stale = $usages($c, $viewerA); // a plugin's view rule that changed without any event
    UsageQuery::resetPermissionCache();
    $fresh = $usages($c, $viewerA);
    $denying = false;
    UsageQuery::resetPermissionCache();
    check(!in_array('Page via Matrix', $titles($stale['elements']), true) && in_array('RESTRICTED:' . Entry::class, $titles($stale['elements']), true), 'viewer A: a view rule that changed without an event: until the cache is reset the list shows a placeholder in its place, never the element');
    check($fresh['count'] === $a['count'] - 1 && !in_array('Page via Matrix', $titles($fresh['elements']), true) && !array_filter($fresh['elements'], fn($e): bool => $e instanceof RestrictedUsage), "viewer A: …once the cache is reset, it is left out ({$fresh['count']} of {$a['count']})");
    $storeBefore = config('cache.default');
    config(['cache.default' => 'null']); // Laravel's store that keeps nothing
    UsageQuery::resetPermissionCache();
    $noCache = $usages($c, $viewerA);
    config(['cache.default' => $storeBefore]);
    check($titles($noCache['elements']) === $titles($a['elements']) && $noCache['count'] === $a['count'], "viewer A: without a data cache configured, the same list ({$noCache['count']})");

    // a restricted user cannot switch the restriction off or list arbitrary elements
    $viaCriteria = Typecast::configure($list($c, $viewerA), ['viewableBy' => false]); // what an index request's criteria would do
    check((int)$viaCriteria->count() === $a['count'], 'request criteria cannot switch the permission filter off (viewableBy is not configurable)');
    check((int)Usage::find()->allSites()->status(null)->drafts(null)->viewableBy($viewerA)->count() === 0, 'viewer A: without usesElement the list is empty (no listing of everything)');
    check($usages($secretEntry, $viewerA)['count'] === 0, 'viewer A: no usages of an element they may not view');

    $b = $usages($c, $viewerB);
    check(!array_filter($b['elements'], fn($e): bool => $e->id === $matrixPage->id), 'viewer B (no peer entries): other authors\' entries in pages are left out');
    check(!in_array('ER Secret source', $titles($b['elements']), true), 'viewer B: the secret entry is not listed');

    $assetUsages = $usages($ctx['asset'], $viewerA);
    check(!array_filter($assetUsages['elements'], fn($e): bool => $e instanceof User), 'viewer A (no "view users"): the admin whose photo is the asset is not listed');

    // --- the field (index column preview, list, type dropdown) as viewer A in a CP request
    $field = Fields::getFieldByHandle('relations');
    assert($field instanceof ElementRelationsField);
    $asViewer = fn(callable $fn): mixed => withWebRequest($fn, $viewerA);
    $preview = $asViewer(fn(): string => $field->getPreviewHtml($c->getFieldValue('relations'), $c));
    check(!str_contains($preview, 'ER Secret source'), 'viewer A: the index column preview does not show the secret entry');
    $input = $asViewer(fn(): string => $field->inputHtmlFor($c->getFieldValue('relations'), $c));
    check(str_contains($input, 'data-element-relations-hidden="' . ($admin['count'] - $a['count']) . '"') && !str_contains($input, 'ER Secret source'), 'viewer A: the field says how many usages they may not see (so nobody takes the element for unused)');
    $listed = $asViewer(fn(): array => listOf($field->usages($c->getFieldValue('relations'), $c), $viewerA) ?? []);
    check(!str_contains((string)json_encode($listed), 'ER Secret source') && listOf(withWebRequest(fn(): array => $field->usages($c->getFieldValue('relations'), $c), $viewerA), $viewerB) === null, 'viewer A: the list Craft loads for the field leaves the secret entry out, and its token is theirs alone');
    check(str_contains($preview, 'more you cannot view'), 'viewer A: the index column preview mentions the hidden usages too');
    $hint = fn(?array $ids): string => ElementRelationsField::revisionHintFor($c, $ids);
    check($asViewer(fn(): string => $hint(null)) === $hint(array_values(array_map(fn($e): int => (int)$e->id, $a['elements']))), "viewer A: the wizard's revision hint for all usages counts only the ones they may replace in");
    $export = $asViewer(fn(): mixed => $field->serializeValue($c->getFieldValue('relations'), $c));
    check(!in_array($secretEntry->id, $export['elementIds'], true) && $export['count'] === count($export['elementIds']), 'viewer A: exports leave out what they may not view');
    // the type dropdown counts are computed per type with the same restriction
    $restrictedCount = (int)$list($c, $viewerA)->elementTypes(Entry::class)->count();
    $plainCount = (int)$list($c, null)->elementTypes(Entry::class)->count();
    $expected = count(array_filter($list($c, null)->elementTypes(Entry::class)->all(), fn($e): bool => $e->canView($viewerA))); // every row, judged by Craft
    check($restrictedCount === $expected && $restrictedCount < $plainCount, "viewer A: the Entries count in the type dropdown is exactly the rows Craft lets them view ($restrictedCount of $plainCount)");

    // --- replace as viewer A
    $target = ensureEntry('ER Perm target');
    $denied = $as($viewerA, fn(): array => ReplaceService::replace($c, $secretEntry, [(int)$secretEntry->id])); // `to` they may not view
    check($denied['denied'] === true && $denied['operationId'] === null, 'viewer A cannot use an element they may not view as the replacement');
    $r = $as($viewerA, fn(): array => ReplaceService::replace($c, $target, [(int)$secretEntry->id]));
    check($r['replaced'] === 0 && !$r['operationId'] && $r['skipped'] && !str_contains(implode(' ', $r['skipped']), 'Secret'), 'viewer A cannot change the secret entry, and the message does not name it (' . implode(' | ', $r['skipped']) . ')');
    flushQueue();
    check(in_array('ER Secret source', relatingTitles($c), true), '…the secret entry still uses Page C');

    check($as($viewerA, fn(): array => ReplaceService::replace($c, $target, []))['replaced'] === 0 && in_array('ER Secret source', relatingTitles($c), true), 'an empty selection replaces nothing (never "everywhere")');

    // a field that only admins may edit (field layout edit condition) is not touched for viewer A
    if ($old = EntryTypes::getEntryTypeByHandle('erLocked')) {
        EntryTypes::deleteEntryType($old);
    }
    $lockedField = CustomField::make(Fields::getFieldByHandle('relatedEntries') ?? throw new RuntimeException('relatedEntries'));
    $lockedField->setEditCondition(['class' => UserCondition::class, 'conditionRules' => [['class' => AdminConditionRule::class, 'value' => true]]]);
    $lockedType = new EntryType(['name' => 'ER Locked', 'handle' => 'erLocked']);
    $lockedType->setFieldLayout(FieldLayout::make(Entry::class)->tab('Content', function (FieldLayoutTab $tab) use ($lockedField): void {
        $tab->add(new EntryTitleField(['required' => true]));
        $tab->add($lockedField);
    }));
    EntryTypes::saveEntryType($lockedType) or fail($lockedType);
    $lockedType = EntryTypes::getEntryTypeByHandle('erLocked') ?? throw new RuntimeException('erLocked');
    $typesBefore = $pages->getEntryTypes();
    $pages->setEntryTypes([...$typesBefore, $lockedType]);
    Sections::saveSection($pages) or fail($pages);
    $locked = new Entry(['sectionId' => $pages->id, 'typeId' => $lockedType->id, 'title' => 'ER Locked source']);
    $locked->setFieldValue('relatedEntries', [$c->id]);
    Elements::saveElement($locked) or fail($locked);
    flushQueue();
    $lockedResult = $as($viewerA, fn(): array => ReplaceService::replace($c, $target, [(int)$locked->id]));
    flushQueue();
    check($lockedResult['replaced'] === 0 && in_array('ER Locked source', relatingTitles($c), true) && str_contains(implode(' ', $lockedResult['skipped']), 'no permission'), 'viewer A cannot change a field that only admins may edit (' . implode(' | ', $lockedResult['skipped']) . ')');
    $adminLocked = $as(admin(), fn(): array => ReplaceService::replace($c, $target, [(int)$locked->id]));
    flushQueue();
    check($adminLocked['replaced'] === 1, 'an admin can');
    $lockedBack = $as($viewerA, fn(): array => ReplaceService::rollback($operation($adminLocked['operationId'])));
    flushQueue();
    check($lockedBack['restored'] === 0 && str_contains(implode(' ', $lockedBack['skipped']), 'no permission') && !in_array('ER Locked source', relatingTitles($c), true), 'viewer A cannot roll it back either: the field is left as it is (' . implode(' | ', $lockedBack['skipped']) . ')');
    $operation($adminLocked['operationId'])->delete();
    Elements::deleteElement($locked, true);
    $pages->setEntryTypes($typesBefore);
    Sections::saveSection($pages) or fail($pages);
    EntryTypes::deleteEntryType($lockedType);

    $own = ensureEntry('ER Perm source', ['relatedEntries' => [$c->id]]);
    flushQueue();
    $mine = $as($viewerA, fn(): array => ReplaceService::replace($c, $target, [(int)$own->id]));
    flushQueue();
    check($mine['replaced'] === 1 && $mine['operationId'], 'viewer A can replace in an entry they may save');
    $mineOp = $operation($mine['operationId']);
    check((int)$mineOp->userId === (int)$viewerA->id, 'the operation records viewer A as its user');

    // --- rollback ownership
    $adminOp = $as(admin(), fn(): array => ReplaceService::replace($target, $c, [(int)$own->id])); // the admin swaps it back with a new operation
    flushQueue();
    $adminOpRecord = $operation($adminOp['operationId']);
    check(!ElementRelations::canRollBackOperation($adminOpRecord, $viewerA), 'viewer A cannot roll back the admin\'s replacement');
    check(ElementRelations::canRollBackOperation($mineOp, $viewerA), 'viewer A can roll back their own replacement');
    check(ElementRelations::canRollBackOperation($mineOp, admin()), 'admins can roll back any replacement');
    check(!ElementRelations::canRollBackOperation($mineOp, $viewerB), 'a user without the rollback permission cannot');
    check(!ElementRelations::canReplace($viewerB), 'a user without the replace permission cannot replace');

    // --- queued replacements fail closed when their user is gone or may no longer replace
    $ghost = $makeUser('er-viewer-ghost', ['accessCp', ...$siteScopes, ElementRelations::PERMISSION_REPLACE]);
    $userBefore = currentUserElement()?->id;
    foreach ([[$viewerB->id, 'a user without the replace permission'], [$ghost->id, 'a deleted user']] as [$userId, $who]) {
        $queuedOp = new Replacement(['fromId' => $c->id, 'toId' => $target->id, 'siteId' => $c->siteId, 'userId' => $userId, 'status' => Replacement::STATUS_QUEUED]);
        $queuedOp->save();
        if ($userId === $ghost->id) {
            Elements::deleteElement($ghost, true);
        }
        (new ReplaceElementJob((int)$queuedOp->id))->handle();
        $queuedOp = $operation($queuedOp->id);
        check($queuedOp->status === Replacement::STATUS_FAILED && in_array('ER Secret source', relatingTitles($c), true) && in_array('Page via Matrix', relatingTitles($c), true), "a queued replacement of $who is not run (marked failed, nothing changed)");
        check(currentUserElement()?->id === $userBefore, '…and the job leaves the current user as it found it');
        $queuedOp->delete();
    }

    // --- the history in Utilities as viewer A: elements they may not view are not shown
    $hiddenOp = new Replacement(['fromId' => $secretEntry->id, 'toId' => $c->id, 'siteId' => $c->siteId, 'userId' => $viewerB->id, 'status' => Replacement::STATUS_APPLIED]);
    $hiddenOp->save();
    $history = $asViewer(fn(): string => ElementRelationsUtility::contentHtml());
    check(!str_contains($history, 'data-operation-id="' . $hiddenOp->id . '"') && !str_contains($history, 'ER Secret source'), 'history: viewer A does not see other users\' replacements');
    check(!str_contains($history, 'data-operation-id="' . $adminOpRecord->id . '"'), 'history: not even the admin\'s');
    $ownSecretOp = new Replacement(['fromId' => $secretEntry->id, 'toId' => $c->id, 'siteId' => $c->siteId, 'userId' => $viewerA->id, 'status' => Replacement::STATUS_ROLLED_BACK]);
    $ownSecretOp->save();
    $history = $asViewer(fn(): string => ElementRelationsUtility::contentHtml());
    preg_match('#<tr data-operation-id="' . $ownSecretOp->id . '">(.*?)</tr>#s', $history, $row);
    check($row && !str_contains($row[1], 'ER Secret source') && str_contains($row[1], 'No access'), 'history: an element viewer A may not view (in their own entry) is shown as "No access"');
    $ownSecretOp->delete();
    preg_match('#<tr data-operation-id="' . $mineOp->id . '">(.*?)</tr>#s', $history, $row);
    check($row && str_contains($row[1], 'element-relations/replace/rollback'), 'history: Roll back button on viewer A\'s own replacement');

    // --- front-end templates: only what visitors may see unless asked for
    $pageB = Entry::find()->title('Page B')->one() ?? throw new RuntimeException('Page B');
    $siteRequest = function (callable $fn): mixed {
        $before = app('request');
        app()->instance('request', Request::create(rtrim((string)config('app.url'), '/') . '/', 'GET'));
        $console = new ReflectionProperty(app(), 'isRunningInConsole');
        $wasConsole = $console->getValue(app());
        $console->setValue(app(), false);
        try {
            return $fn();
        } finally {
            $console->setValue(app(), $wasConsole);
            app()->instance('request', $before);
        }
    };
    $model = new RelationsModel((int)$pageB->id, (int)$pageB->siteId);
    $cpCount = $model->getCount([]);
    [$siteCount, $siteTitles] = $siteRequest(fn(): array => [$model->getCount([]), array_map(strval(...), $model->getElements([]))]);
    check($siteCount === $cpCount - 1 && !in_array('Page A12', $siteTitles, true), "front end: the disabled Page A12 is not counted or listed by default ($siteCount vs $cpCount in the control panel)");

    // --- cleanup
    foreach ([$hiddenOp, $adminOpRecord, $mineOp] as $record) {
        $record->delete();
    }
    foreach ([$own, $target, $secretEntry, $viewerA, $viewerB] as $element) {
        Elements::deleteElement($element, true);
    }
    Sections::deleteSection($secret);
    $craftEditionBefore === null ? Context::forgetHidden(Edition::class) : Context::addHidden(Edition::class, $craftEditionBefore);
    Plugins::switchEdition('element-relations', $editionBefore);
    flushQueue();
};
