<?php

declare(strict_types=1);

/**
 * What goes wrong while replacing and rolling back, and that each case ends in a state the user can act on
 * (applied and undoable, or untouched), never "queued" forever: wrong input, a job that breaks off, a user who is gone
 * by the time the job runs, a source that fails validation, an element deleted before the rollback.
 */

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Http\Controllers\ReplaceController;
use Internetztube\ElementRelations\Jobs\ReplaceElementJob;
use Internetztube\ElementRelations\Jobs\RollbackJob;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\ReplaceService;
use Internetztube\ElementRelations\Support\ActingUser;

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
    foreach (Entry::find()->title('Failing *')->status(null)->all() as $old) {
        Elements::deleteElement($old, true);
    }
    $from = $make('Failing from');
    $to = $make('Failing to');
    $source = $make('Failing source', ['relatedEntries' => [$from->id]]);
    flushQueue();
    $ids = fn(Entry $e): array => array_map('intval', Entry::find()->id($e->id)->status(null)->one()?->getFieldValue('relatedEntries')->ids() ?? []);
    $record = fn(int $id): ?Replacement => Replacement::query()->find($id);
    /** A throwaway admin, the acting user of a replacement whose job runs later. */
    $tempAdmin = function (): User {
        $user = new User(['username' => 'failing-' . uniqid(), 'email' => uniqid('failing-') . '@example.test', 'admin' => true]);
        Elements::saveElement($user, false) or fail($user);
        return $user;
    };
    // listeners cannot be taken off one by one: each is armed for the saves it is meant for
    $armed = null;
    Event::listen(function (ElementSaving $event) use (&$armed, $source): void {
        if ((int)$event->element->id !== (int)$source->id) {
            return;
        }
        if ($armed === 'boom') {
            throw new RuntimeException('disk full');
        }
        if ($armed === 'invalid') {
            $event->element->errors()->add('title', 'Title is taken.');
            $event->isValid = false;
        }
    });
    $during = function (string $what, callable $fn) use (&$armed): mixed {
        $armed = $what;
        try {
            return $fn();
        } finally {
            $armed = null;
        }
    };

    // --- wrong input
    $threw = function (callable $fn): bool {
        try {
            $fn();
            return false;
        } catch (InvalidArgumentException) {
            return true;
        }
    };
    check($threw(fn() => ReplaceService::replace($from, $from)), 'replacing an element by itself is refused');
    check($threw(fn() => ReplaceService::replace($from, $ctx['asset'])), 'replacing an entry by an asset is refused');
    check(ReplaceService::replace($from, $to, [])['replaced'] === 0 && $ids($source) === [$from->id], '"none selected" replaces nothing, never everywhere');
    $ghost = new Replacement(['fromId' => $from->id, 'toId' => $to->id, 'siteId' => $from->siteId, 'userId' => 999999, 'status' => Replacement::STATUS_QUEUED]);
    check(ReplaceService::replace($from, $to, null, $ghost)['denied'] === true && $ids($source) === [$from->id], 'an operation of a user who no longer exists is denied, nothing changes');

    // --- progress, as the CLI and migrations report it
    $steps = [];
    $done = ReplaceService::replace($from, $to, [$source->id], progress: function (float $p) use (&$steps): void {
        $steps[] = $p;
    });
    check($done['replaced'] === 1 && $steps && $steps[0] === 0.0 && end($steps) === 1.0, 'replace reports its progress from 0 to 1 (' . implode(', ', $steps) . ')');
    $applied = $record((int)$done['operationId']) ?? throw new RuntimeException('no operation');
    $failed = new Replacement();
    $failed->status = Replacement::STATUS_FAILED;
    check($threw(fn() => ReplaceService::queueRollback($failed)), 'a failed operation cannot be queued for rollback');
    ReplaceService::rollback($applied);
    flushQueue();
    check($threw(fn() => ReplaceService::rollback($record((int)$applied->id))), 'an operation rolled back cannot be rolled back again');

    // --- the acting user is gone when the rollback runs
    $admin = $tempAdmin();
    $done = ActingUser::run($admin, fn(): array => ReplaceService::replace($from, $to, [$source->id]));
    flushQueue();
    Elements::deleteElement($admin, true);
    check(ActingUser::run($admin, fn(): bool => $threw(fn() => ReplaceService::rollback($record((int)$done['operationId'])))) && $ids($source) === [$to->id], 'a rollback by a user who is gone is refused, the replacement stays');
    ReplaceService::rollback($record((int)$done['operationId']));
    flushQueue();

    // --- a job that breaks off: what it did stays, the operation is applied and undoable, the error is reported
    $queued = ReplaceService::replace($from, $to, [$source->id], queue: true);
    $during('boom', flushQueue(...));
    $stopped = $record((int)$queued['operationId']);
    $message = implode(' ', $stopped?->getResult()['skipped'] ?? []);
    check($stopped?->status === Replacement::STATUS_APPLIED && str_contains($message, 'disk full'), 'a job that breaks off ends applied, with the error in its result: ' . $message);

    // --- a source that fails validation: skipped with Craft's message, the rest goes on
    $result = $during('invalid', fn(): array => ReplaceService::replace($from, $to, [$source->id]));
    check($result['replaced'] === 0 && str_contains(implode(' ', $result['skipped']), 'Title is taken.') && $ids($source) === [$from->id], 'a source that fails validation is skipped with its message (' . implode(' ', $result['skipped']) . ')');

    // --- the job runs after the replacement was deleted: it is marked as such, nothing changes
    $queued = ReplaceService::replace($from, $to, [$source->id], queue: true);
    Elements::deleteElement($to, true);
    flushQueue();
    $invalidRun = $record((int)$queued['operationId']);
    check($invalidRun?->status === Replacement::STATUS_APPLIED && str_contains(implode(' ', $invalidRun->getResult()['skipped'] ?? []), t('replace-invalid', category: 'element-relations')) && $ids($source) === [$from->id], 'a queued replacement whose replacement was deleted ends without changing anything');
    $to = $make('Failing to');
    (new ReplaceElementJob((int)$queued['operationId']))->handle(); // not queued anymore: nothing
    (new ReplaceElementJob(999999))->handle();
    check($ids($source) === [$from->id], 'a job for an operation that is done or gone does nothing');

    // --- a replace job whose user is gone: failed with the reason, nothing changes
    $admin = $tempAdmin();
    $queued = ActingUser::run($admin, fn(): array => ReplaceService::replace($from, $to, [$source->id], queue: true));
    Elements::deleteElement($admin, true);
    flushQueue();
    $orphan = $record((int)$queued['operationId']);
    check($orphan?->status === Replacement::STATUS_FAILED && str_contains(implode(' ', $orphan->getResult()['skipped'] ?? []), t('replace-job-user-gone', category: 'element-relations')) && $ids($source) === [$from->id], 'a replace job whose user is gone fails with the reason, nothing changes');

    // --- a rollback job whose user is gone: the operation goes back to applied, nothing is rolled back
    $done = ReplaceService::replace($from, $to, [$source->id]);
    flushQueue();
    $admin = $tempAdmin();
    ActingUser::run($admin, fn() => ReplaceService::queueRollback($record((int)$done['operationId'])));
    Elements::deleteElement($admin, true);
    flushQueue();
    check($record((int)$done['operationId'])?->status === Replacement::STATUS_APPLIED && $ids($source) === [$to->id], 'a rollback job whose user is gone leaves the replacement applied, to be rolled back again');

    // --- a rollback job that breaks off: applied again, can be rolled back later
    ReplaceService::queueRollback($record((int)$done['operationId']));
    $during('boom', flushQueue(...));
    check($record((int)$done['operationId'])?->status === Replacement::STATUS_APPLIED, 'a rollback job that breaks off ends applied again');
    $pending = $done; // still applied: the source points at $to
    (new RollbackJob(999999))->handle();

    // --- a changed element deleted before the rollback: reported, the rest is rolled back
    $second = $make('Failing second source', ['relatedEntries' => [$from->id]]);
    flushQueue();
    $done = ReplaceService::replace($from, $to, [$second->id]);
    flushQueue();
    Elements::deleteElement($second, true);
    $back = ReplaceService::rollback($record((int)$done['operationId']));
    check(str_contains(implode(' ', $back['skipped']), t('rollback-gone', ['id' => $second->id], 'element-relations')), 'a changed element deleted since is reported by the rollback (' . implode(' ', $back['skipped']) . ')');

    // --- a rollback whose source fails validation: reported with the message
    $back = $during('invalid', fn(): array => ReplaceService::rollback($record((int)$pending['operationId']) ?? throw new RuntimeException('no operation')));
    check(str_contains(implode(' ', $back['skipped']), 'Title is taken.') && $ids($source) === [$to->id], 'a rollback that fails validation reports it and leaves the element as it is');

    // --- the plan is fixed when it is queued: a source deleted before the job runs is passed over, one changed since
    // (it no longer uses the element) is reported as not replaced
    $gone = $make('Failing gone source', ['relatedEntries' => [$from->id]]);
    $changedSince = $make('Failing changed source', ['relatedEntries' => [$from->id]]);
    flushQueue();
    $queued = ReplaceService::replace($from, $to, [$gone->id, $changedSince->id], queue: true);
    Elements::deleteElement($gone, true);
    $changedSince->setFieldValue('relatedEntries', []);
    Elements::saveElement($changedSince) or fail($changedSince);
    flushQueue();
    $ran = $record((int)$queued['operationId']);
    $skipped = implode(' ', $ran?->getResult()['skipped'] ?? []);
    check($ran?->status === Replacement::STATUS_APPLIED && ($ran->getResult()['replaced'] ?? null) === 0 && str_contains($skipped, 'Failing changed source') && !str_contains($skipped, 'Failing gone source'), "a queued plan: a source deleted since is passed over, one changed since is reported ($skipped)");
    Elements::deleteElement($changedSince, true);

    // --- a user who may not save the element: the rollback leaves it as it is and says why, in either mode
    $reset = Entry::find()->id($source->id)->status(null)->one() ?? throw new RuntimeException('source');
    $reset->setFieldValue('relatedEntries', [$from->id]);
    Elements::saveElement($reset) or fail($reset);
    flushQueue();
    $editor = User::find()->username('jonas')->one() ?? throw new RuntimeException('Run the demo seed first (user jonas)');
    $byEditor = function (string $mode) use ($from, $to, $source, $editor, $record): array {
        $done = ReplaceService::replace($from, $to, [$source->id]);
        flushQueue();
        $back = ActingUser::run($editor, fn(): array => ReplaceService::rollback($record((int)$done['operationId']), $mode));
        flushQueue();
        return [$done, $back];
    };
    $noPermission = t('replace-no-permission', category: 'element-relations');
    foreach ([ReplaceService::ROLLBACK_SWAP, ReplaceService::ROLLBACK_REVISIONS] as $mode) {
        [$done, $back] = $byEditor($mode);
        check(str_contains(implode(' ', $back['skipped']), $noPermission) && $back['restored'] === 0 && $ids($source) === [$to->id], "rollback ($mode) by a user who may not save the element: skipped with the reason, nothing changes (" . implode(' ', $back['skipped']) . ')');
        check($record((int)$done['operationId'])?->status === Replacement::STATUS_APPLIED && str_starts_with(ReplaceController::rollbackMessage(0, 0, $back['skipped']), t('rollback-nothing', category: 'element-relations')), "rollback ($mode) that could do nothing: the replacement stays applied, so someone who may can roll it back");
        ReplaceService::rollback($record((int)$done['operationId']));
        flushQueue();
    }

    // --- "revert to revisions" when the revision from before is gone: swapped back instead
    $done = ReplaceService::replace($from, $to, [$source->id]);
    flushQueue();
    $revisionIds = array_values(array_filter(array_column($record((int)$done['operationId'])?->getRevisions() ?? [], 'revisionBeforeId')));
    check($revisionIds !== [], 'the replacement noted the revision from before');
    foreach (Entry::find()->revisions()->id($revisionIds)->status(null)->all() as $revision) {
        Elements::deleteElement($revision, true);
    }
    // and from the console, without a user: the revisions are made in the name of the oldest admin
    $back = ActingUser::run(null, fn(): array => ReplaceService::rollback($record((int)$done['operationId']), ReplaceService::ROLLBACK_REVISIONS));
    flushQueue();
    check($back['restored'] === 1 && $ids($source) === [$from->id], 'revert to revisions without the revision from before swaps back instead (' . json_encode($back) . ')');
    $done = ReplaceService::replace($from, $to, [$source->id]);
    flushQueue();
    $back = ActingUser::run(null, fn(): array => ReplaceService::rollback($record((int)$done['operationId']), ReplaceService::ROLLBACK_REVISIONS));
    flushQueue();
    $creators = array_map(intval(...), DB::table(Table::REVISIONS)->where('canonicalId', $source->id)->orderByDesc('num')->limit(2)->pluck('creatorId')->all());
    check($ids($source) === [$from->id] && in_array(ReplaceService::anyAdminId(), $creators, true), 'revert to revisions from the console: done in the name of the oldest admin (' . json_encode([$back, $creators, ReplaceService::anyAdminId()]) . ')');

    // resuming an operation that is not running queues nothing
    $queuedBefore = DB::table('jobs')->count();
    ReplaceService::resume($record((int)$done['operationId']));
    check(DB::table('jobs')->count() === $queuedBefore, 'resuming an operation that is not running queues nothing');

    // --- "everywhere", queued as the control panel does: the job finishes without a list of sources
    $everywhere = ReplaceService::replace($from, $to, null, queue: true);
    flushQueue();
    $result = $record((int)$everywhere['operationId'])?->getResult() ?? [];
    check(($result['replaced'] ?? null) === 1 && $ids($source) === [$to->id], 'a queued replacement everywhere replaces in every source (' . json_encode($result) . ')');
    ReplaceService::rollback($record((int)$everywhere['operationId']));
    flushQueue();

    // --- a field of the plan deleted before the job runs: the usage is reported as not replaced, nothing changes
    $queued = ReplaceService::replace($from, $to, [$source->id], queue: true);
    $operation = $record((int)$queued['operationId']) ?? throw new RuntimeException('no operation');
    $operation->plan = json_encode(array_map(fn(array $group): array => ['rows' => array_map(fn(array $row): array => ['fieldId' => 999999] + $row, $group['rows'])] + $group, $operation->getPlan())) ?: null;
    $operation->save();
    flushQueue();
    $result = $record((int)$queued['operationId'])?->getResult() ?? [];
    check(($result['replaced'] ?? null) === 0 && str_contains(implode(' ', $result['skipped'] ?? []), 'Failing source') && $ids($source) === [$from->id], 'a field deleted after the replacement was queued: the usage is reported as not replaced (' . implode(' ', $result['skipped'] ?? []) . ')');

    // --- the helpers' edge cases
    check(ReplaceService::guaranteeRevision(['support' => ReplaceService::REVISIONS_YES, 'ownerId' => 999999999, 'siteId' => (int)$from->siteId], null, '', null) === null, 'no revision for an owner that is gone');
    $relatedField = Fields::getFieldByHandle('relatedEntries') ?? throw new RuntimeException('field relatedEntries');
    check(!ReplaceService::canEditField(new Entry(), $relatedField, $editor), 'an element without a field layout: a non-admin may edit none of its fields');
    ReplaceService::refreshEverySite([999999999], []);
    check(true, 'refreshing an element of an unknown type does nothing');
    $collections = gc_status()['runs'];
    (new ReflectionMethod(ReplaceService::class, 'keepMemoryFlat'))->invoke(null, 99);
    check(gc_status()['runs'] > $collections, 'a long run in one process collects garbage every 100 owners');

    // cleanup
    Replacement::query()->whereIn('fromId', [$from->id, $to->id])->get()->each->delete();
    DB::table('failed_jobs')->where('exception', 'like', '%disk full%')->delete(); // the two jobs that broke off
    foreach (Entry::find()->title('Failing *')->status(null)->all() as $entry) {
        Elements::deleteElement($entry, true);
    }
    Plugins::switchEdition('element-relations', $editionBefore);
    flushQueue();
};
