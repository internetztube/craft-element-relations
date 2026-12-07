<?php

declare(strict_types=1);

/**
 * Load test for elements with thousands of usages: one entry ("Stress target") used by N entries, then timings of every
 * path that touches all usages. Meant for a separate project (seed + N entries make every other test slow):
 *
 *     PROJECT_DIR=$PWD/../craft-element-relations-stress PORT=8083 dev/dev.sh up
 *     php dev/stress.php ../craft-element-relations-stress create 10000
 *     php dev/stress.php ../craft-element-relations-stress measure [replace]
 */

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\EmbeddedElementIndex;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\ViewModels\EmbeddedIndexViewModel;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\Elements\Queries\UsageQuery;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Fields\ElementRelationsField;
use Internetztube\ElementRelations\Jobs\GenerateResaveAllElementRelationsJobsJob;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\ReplaceService;
use Internetztube\ElementRelations\Support\ActingUser;

require __DIR__ . '/craft.php';
require __DIR__ . '/lib.php';

Context::addHidden(Edition::class, Edition::Pro); // the restricted user: Solo has one user
$admin = User::find()->username('admin')->one() ?? throw new RuntimeException('admin');

/** Runs $fn as a control panel request of $user (like dev/smoke.php's helper of the same name). */
function withWebRequest(callable $fn, User $user): mixed
{
    $before = app('request');
    $request = Request::create(rtrim((string)config('app.url'), '/') . '/admin', 'GET');
    $request->attributes->set('isCpRequest', true);
    app()->instance('request', $request);
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $console->setValue(app(), false);
    try {
        return ActingUser::run($user, $fn);
    } finally {
        $console->setValue(app(), true);
        app()->instance('request', $before);
    }
}

function runQueue(): void
{
    app(Kernel::class)->call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--quiet' => true, '--memory' => 4096]);
}

function stressEntry(string $title, array $fields = []): Entry
{
    $existing = Entry::find()->section('pages')->title($title)->status(null)->one();
    if ($existing) {
        return $existing;
    }
    $section = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('Run the seed first (section pages)');
    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => $title]);
    $entry->setFieldValues($fields);
    Elements::saveElement($entry) or fail($entry);
    return $entry;
}

function timed(string $label, callable $fn): mixed
{
    gc_collect_cycles();
    memory_reset_peak_usage();
    $start = microtime(true);
    $result = $fn();
    printf("  %-62s %7.2f s  %5d MB peak\n", $label, microtime(true) - $start, memory_get_peak_usage() / 1048576);
    return $result;
}

$phase = $argv[2] ?? 'measure';
$target = stressEntry('Stress target');
$replacement = stressEntry('Stress replacement');

if ($phase === 'create') {
    $count = (int)($argv[3] ?? 10000);
    $existing = (int)Entry::find()->section('pages')->title('Stress 0*')->status(null)->count();
    echo 'Creating ' . max(0, $count - $existing) . " entries that use “{$target->title}” (#$target->id)…\n";
    // the first one through Craft; the rest are its rows copied (Craft saves about one entry per second here, which
    // is a day for 100,000): elements, elements_sites, entries, entries_authors, relations; no search index
    $template = stressEntry('Stress 00001', ['relatedEntries' => [$target->id]]);
    $rows = fn(string $table, string $column): array => DB::table($table)->where($column, $template->id)->get()->map(fn(object $row): array => (array)$row)->all();
    $element = $rows(Table::ELEMENTS, 'id')[0];
    $sites = $rows(Table::ELEMENTS_SITES, 'elementId');
    $entryRow = $rows(Table::ENTRIES, 'id')[0];
    $authors = $rows(Table::ENTRIES_AUTHORS, 'entryId');
    $relations = $rows(Table::RELATIONS, 'sourceId');
    unset($element['id'], $element['uid'], $entryRow['id']);
    $now = now();
    $batch = [Table::ELEMENTS_SITES => [], Table::ENTRIES => [], Table::ENTRIES_AUTHORS => [], Table::RELATIONS => []];
    $flush = function () use (&$batch): void {
        foreach ($batch as $table => $tableRows) {
            foreach (array_chunk($tableRows, 500) as $chunk) {
                DB::table($table)->insert($chunk);
            }
            $batch[$table] = [];
        }
    };
    DB::transaction(function () use ($existing, $count, $element, $sites, $entryRow, $authors, $relations, $template, $now, &$batch, $flush): void {
        for ($i = max(2, $existing + 1); $i <= $count; $i++) {
            $title = sprintf('Stress %05d', $i);
            $slug = sprintf('stress-%05d', $i);
            $id = (int)DB::table(Table::ELEMENTS)->insertGetId([...$element, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => Str::uuid()->toString()]);
            foreach ($sites as $site) {
                $batch[Table::ELEMENTS_SITES][] = [...array_diff_key($site, ['id' => 1]), 'elementId' => $id, 'title' => $title, 'slug' => $slug, 'uri' => $site['uri'] === null ? null : str_replace((string)$template->slug, $slug, (string)$site['uri']), 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => Str::uuid()->toString()];
            }
            $batch[Table::ENTRIES][] = ['id' => $id, ...$entryRow, 'dateCreated' => $now, 'dateUpdated' => $now];
            foreach ($authors as $author) {
                $batch[Table::ENTRIES_AUTHORS][] = [...$author, 'entryId' => $id];
            }
            foreach ($relations as $relation) {
                $batch[Table::RELATIONS][] = [...array_diff_key($relation, ['id' => 1]), 'sourceId' => $id, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => Str::uuid()->toString()];
            }
            if ($i % 1000 === 0) {
                $flush();
                echo "  $i\n";
            }
        }
        $flush();
    });
    // one batched rebuild instead of a refresh job per entry
    DB::table('jobs')->delete();
    dispatch(new GenerateResaveAllElementRelationsJobsJob());
    runQueue();
    echo 'Done: ' . (new RelationsModel((int)$target->id, (int)$target->siteId))->getCountFast([]) . " usages.\n";
    exit(0);
}

// --- measure
$model = new RelationsModel((int)$target->id, (int)$target->siteId);
$total = $model->getCountFast([]);
echo "“{$target->title}” has $total usages.\n";
$field = Fields::getFieldByHandle('relations');
assert($field instanceof ElementRelationsField);
$viewer = User::find()->username('stress-viewer')->status(null)->one();
if (!$viewer) {
    $viewer = new User(['username' => 'stress-viewer', 'email' => 'stress-viewer@example.com']);
    Elements::saveElement($viewer) or fail($viewer);
    $pages = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('section pages');
    UserPermissions::saveUserPermissions((int)$viewer->id, ['accessCp', "viewEntries:$pages->uid", "viewPeerEntries:$pages->uid", ...Sites::getAllSites(true)->map(fn($site): string => "editSite:$site->uid")->all()]);
    $viewer = User::find()->id($viewer->id)->status(null)->one() ?? throw new RuntimeException('viewer');
}
/** The field for $user: its HTML and the first page of its list, as Craft resolves the list's token. */
$fieldFor = fn(User $user): int => withWebRequest(function () use ($field, $model, $target): int {
    $usages = $field->usages($model, $target);
    $index = EmbeddedElementIndex::fromToken($usages['index']['token'] ?? '');
    return strlen($usages['html']) + count($index ? EmbeddedIndexViewModel::forDefinition($index)->payload(false)['data'] ?? [] : []);
}, $user);
$previewFor = fn(User $user): int => strlen(withWebRequest(fn(): string => $field->getPreviewHtml($model, $target), $user));

timed('count (fast, SQL)', fn() => $model->getCountFast([]));
timed('counts per type (SQL)', fn() => $model->getCountsByType());
timed('usage list, first page of 50 (admin)', fn() => count(Usage::find()->usesElement($target->id)->allSites()->status(null)->drafts(null)->limit(50)->all()));
timed('usage list, total for pagination (admin)', fn() => Usage::find()->usesElement($target->id)->allSites()->status(null)->drafts(null)->count());
timed('field with its list (admin)', fn() => $fieldFor($admin));
timed('index column preview (admin)', fn() => $previewFor($admin));
UsageQuery::resetPermissionCache();
timed('field with its list (restricted user, cold)', fn() => $fieldFor($viewer));
timed('index column preview (restricted user, warm)', fn() => $previewFor($viewer));
UsageQuery::resetPermissionCache();
timed('index column preview (restricted user, cold)', fn() => $previewFor($viewer));
timed('revision hint (wizard)', fn() => ElementRelationsField::revisionHintFor($target));
$unrelated = Entry::find()->section('pages')->title('Page B')->one();
$usage = Entry::find()->section('pages')->title('Stress 00001')->one();
if ($unrelated && $usage) {
    $previewFor($viewer); // warm
    Elements::saveElement($unrelated);
    timed('preview (restricted) after saving an unrelated entry (stays warm)', fn() => $previewFor($viewer));
    Elements::saveElement($usage);
    timed('preview (restricted) after saving one of its usages (cold again)', fn() => $previewFor($viewer));
}

if (in_array('replace', $argv, true)) {
    $operation = fn(int $id): Replacement => Replacement::query()->find($id) ?? throw new RuntimeException("operation #$id");
    $result = timed("replace everywhere, queued job ($total usages)", function () use ($target, $replacement, $admin): array {
        $result = ActingUser::run($admin, fn(): array => ReplaceService::replace($target, $replacement, queue: true));
        runQueue();
        return $result;
    });
    $done = $operation((int)$result['operationId']);
    printf("  -> %s, %d replaced, %d change rows\n", $done->status, $done->getResult()['replaced'] ?? 0, $done->getChangedElementCount());
    timed('roll back, queued job', function () use ($done, $admin): void {
        ActingUser::run($admin, fn() => ReplaceService::queueRollback($done));
        runQueue();
    });
    $done = $operation((int)$done->id);
    printf("  -> %s, %d restored; “%s” has %d usages again\n", $done->status, $done->getResult()['restored'] ?? 0, $target->title, (new RelationsModel((int)$target->id, (int)$target->siteId))->getCountFast([]));
}
