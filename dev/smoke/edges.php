<?php

declare(strict_types=1);

/**
 * Paths the other suites do not reach: a replacement and a rollback that need several batches, operations written by
 * 4.x, a setting overridden by the config file, values an extractor cannot read, element types that are gone.
 */

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Extractors\FieldExtractorBaseRelationService;
use Internetztube\ElementRelations\Extractors\FieldExtractorRichTextService;
use Internetztube\ElementRelations\Fields\ElementRelationsField;
use Internetztube\ElementRelations\Jobs\ReplaceElementJob;
use Internetztube\ElementRelations\Jobs\RollbackJob;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\ReplaceService;
use Internetztube\ElementRelations\Settings;
use Internetztube\ElementRelations\SettingsForm;

use function CraftCms\Cms\t;

return function (array $ctx): void {
    $editionBefore = ElementRelations::instance()?->edition ?? throw new RuntimeException('plugin');
    Plugins::switchEdition('element-relations', 'pro');
    $section = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('section pages');
    $make = function (string $title, array $fields = []) use ($section): Entry {
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => $title]);
        $entry->setFieldValues($fields);
        Elements::saveElement($entry) or fail($entry);
        return $entry;
    };
    foreach (Entry::find()->title('Edge *')->status(null)->all() as $old) {
        Elements::deleteElement($old, true);
    }
    $from = $make('Edge from');
    $to = $make('Edge to');
    $sources = [$make('Edge source 1', ['relatedEntries' => [$from->id]]), $make('Edge source 2', ['relatedEntries' => [$from->id]]), $make('Edge source 3', ['relatedEntries' => [$from->id]])];
    flushQueue();
    $pointAt = fn(Entry $target): int => count(array_filter($sources, fn(Entry $s): bool => array_map('intval', Entry::find()->id($s->id)->status(null)->one()?->getFieldValue('relatedEntries')->ids() ?? []) === [(int)$target->id]));
    $record = fn(int $id): ?Replacement => Replacement::query()->find($id);

    // --- a job out of time after each element: it goes on in a next batch (here on the sync queue, so right away)
    $queued = ReplaceService::replace($from, $to, null, queue: true);
    DB::table('jobs')->delete(); // the job the service queued: this test runs it itself
    $job = new ReplaceElementJob((int)$queued['operationId']);
    $job->timeout = 0;
    dispatch($job)->onConnection('sync');
    $done = $record((int)$queued['operationId']);
    check($pointAt($to) === 3 && $done?->status === Replacement::STATUS_APPLIED && ($done->getResult()['replaced'] ?? 0) === 3 && queuedJobs(ReplaceElementJob::class) === 0, 'a replacement out of time after each element goes on batch by batch: 3 elements replaced, the operation applied');
    ReplaceService::queueRollback($done ?? throw new RuntimeException('operation'));
    DB::table('jobs')->delete();
    $job = new RollbackJob((int)$done->id);
    $job->timeout = 0;
    dispatch($job)->onConnection('sync');
    flushQueue();
    check($pointAt($from) === 3 && $record((int)$done->id)?->status === Replacement::STATUS_ROLLED_BACK, 'a rollback in batches restores all 3');

    // --- an operation 4.x wrote: its changes as JSON in the record
    $legacy = new Replacement();
    $legacy->setAttribute('changes', json_encode([['ownerId' => 11, 'elementId' => 12], ['elementId' => 11], ['elementId' => 13]]));
    check(count($legacy->changeList()) === 3 && $legacy->getChangedElementCount() === 2, 'an operation from 4.x (changes as JSON): 3 changes in 2 elements');

    // --- a setting the config file sets: shown, locked, and said so
    $configBefore = config('craft.element-relations');
    config(['craft.element-relations' => ['protectInUse' => false]]);
    $form = formText(SettingsForm::make(new Settings()));
    config(['craft.element-relations' => $configBefore]);
    check(str_contains($form, strtok(t('settings-overridden', ['name' => 'protectInUse'], 'element-relations'), '`')) && !str_contains(formText(SettingsForm::make(new Settings())), 'config/craft/element-relations.php.'), 'a setting overridden in the config file says so on the settings page');

    // --- values an extractor cannot read
    $relatedEntries = Fields::getFieldByHandle('relatedEntries') ?? throw new RuntimeException('relatedEntries');
    $eager = Entry::find()->id($sources[0]->id)->with(['relatedEntries'])->one() ?? throw new RuntimeException('eager');
    $eagerResult = FieldExtractorBaseRelationService::getRelations($relatedEntries, $eager, new CacheRecord());
    check($eagerResult === false || count($eagerResult) === 1, 'a relation field with eager-loaded elements: read, or left to the next extractor (' . json_encode($eagerResult !== false) . ')');
    $fallbackUrl = new ReflectionMethod(FieldExtractorRichTextService::class, 'fallbackUrl');
    check($fallbackUrl->invoke(null, $ctx['asset'], 'transform:noSuchTransform', null) === null, 'a reference tag with an unknown transform keeps its fallback');

    // --- queries
    $siteId = (int)$from->siteId;
    check(Entry::find()->usesElement($from->id)->usesElementSite($siteId)->status(null)->count() === 3, 'usesElementSite() on a stock query: the 3 entries that use it in that site');
    $model = new RelationsModel((int)$from->id, $siteId);
    check(count($model->getElementQueries(types: [Asset::class])) === 0 && count($model->getElementQueries(types: [Entry::class])) === 1, 'getElementQueries(types:) leaves the other types out');
    check($model->getIsUsedInSeomaticGlobalSettings() === false, 'isUsedInSeomaticGlobalSettings is false without SEOmatic');
    $field = Fields::getFieldByHandle('relations');
    assert($field instanceof ElementRelationsField);
    $indexQuery = Entry::find()->id($from->id)->status(null);
    $field->modifyElementIndexQuery($indexQuery);
    check($indexQuery->count() === 1 && $indexQuery->ids() === [(int)$from->id] && count($indexQuery->all()) === 1, 'an index query with the column counts and lists as before (the column prefetches only for elements)');
    check($field->previewPlaceholderHtml(null, $from) === '', 'the column has no placeholder of its own');

    // --- the in-use guard is for Craft's element actions only
    check(withWebRequest(fn(): bool => ElementRelations::guardsInUse()) === false, 'a control panel request that is no element action is not guarded');

    // --- without the edition's features there are no permissions to give
    Plugins::switchEdition('element-relations', 'lite');
    $permissions = new ReflectionMethod(ElementRelations::class, 'getPermissions');
    $lite = $permissions->invoke(ElementRelations::instance());
    Plugins::switchEdition('element-relations', 'pro');
    check($lite === [] && $permissions->invoke(ElementRelations::instance()) !== [], 'the permissions exist only with the features they are for');

    // --- a user who may view users sees the users among the usages; one who may not, only themselves
    $photo = $ctx['asset'];
    $pagesUid = $section->uid;
    $volumeUid = $photo->getVolume()->uid;
    foreach (User::find()->username('edge-*')->status(null)->all() as $old) {
        Elements::deleteElement($old, true);
    }
    $makeUser = function (string $username, array $permissions): User {
        $user = new User(['username' => $username, 'email' => "$username@example.com"]);
        Elements::saveElement($user) or fail($user);
        UserPermissions::saveUserPermissions((int)$user->id, $permissions);
        return User::find()->id($user->id)->status(null)->one() ?? throw new RuntimeException($username);
    };
    $base = ['accessCp', "viewEntries:$pagesUid", "viewAssets:$volumeUid", "viewPeerAssets:$volumeUid", ...array_map(fn($site): string => "editSite:$site->uid", [...Sites::getAllSites()])];
    $viewer = $makeUser('edge-viewer', [...$base, 'viewUsers']);
    $blind = $makeUser('edge-blind', $base);
    $portrayed = $makeUser('edge-portrayed', []);
    $portrayed->photoId = (int)$photo->id;
    Elements::saveElement($portrayed, false) or fail($portrayed);
    flushQueue();
    $seesPortrayed = fn(User $user): bool => in_array((int)$portrayed->id, array_map(fn($usage): int => (int)$usage->id, Usage::find()->usesElement($photo->id)->status(null)->viewableBy($user)->all()), true);
    check($seesPortrayed($viewer) && !$seesPortrayed($blind), 'a user whose photo it is: listed for a user who may view users, not for one who may not');
    foreach ([$viewer, $blind, $portrayed] as $user) {
        Elements::deleteElement($user, true);
    }

    // --- an element of a plugin that is gone (its class does not exist) is left out of the list, without an error
    $ghostId = (int)DB::table(Table::ELEMENTS)->insertGetId(['type' => 'Gone\\Plugin\\Element', 'enabled' => true, 'archived' => false, 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => Str::uuid()->toString()]);
    DB::table(Table::ELEMENTS_SITES)->insert(['elementId' => $ghostId, 'siteId' => $siteId, 'enabled' => true, 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => Str::uuid()->toString()]);
    DB::table(CacheRecord::TABLE)->insert(['sourceElementId' => $ghostId, 'sourceSiteId' => $siteId, 'sourcePrimaryOwnerId' => $ghostId, 'targetElementId' => $from->id, 'targetSiteId' => $siteId, 'type' => 'field', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => Str::uuid()->toString()]);
    RelationsModel::forgetPrefetched();
    try {
        $listed = Usage::find()->usesElement($from->id)->status(null)->all();
        check(count($listed) === 3, 'a usage by an element whose plugin is gone is left out of the list (' . count($listed) . ' listed)');
    } finally {
        DB::table(CacheRecord::TABLE)->where('sourceElementId', $ghostId)->delete();
        DB::table(Table::ELEMENTS)->where('id', $ghostId)->delete();
    }

    foreach ([...$sources, $from, $to] as $entry) {
        Elements::deleteElement($entry, true);
    }
    flushQueue();
    Plugins::switchEdition('element-relations', $editionBefore);
};
