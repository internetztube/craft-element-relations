<?php

declare(strict_types=1);

/**
 * The replace commands (Console/Commands): dry run, replace, a CSV mapping, history, rollback.
 * Creates "CLI …" entries and deletes them again.
 */

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\ReplaceService;

use function CraftCms\Cms\t;

return function (array $ctx): void {
    $editionBefore = ElementRelations::instance()?->edition ?? throw new RuntimeException('plugin');
    /** Runs `php artisan <command> <args>` in a subprocess, like a deploy script, and returns [exit code, output]. */
    $run = function (string $name, array $args = []): array {
        $command = [...phpCommand(), base_path('artisan'), $name, '--no-ansi'];
        foreach ($args as $key => $value) {
            $command[] = is_int($key) ? (string)$value : ($value === true ? "--$key" : "--$key=$value");
        }
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $lines, $code);
        return [$code, implode("\n", $lines)];
    };
    $make = fn(string $title, array $fields = []): Entry => ensureEntry($title, $fields);
    foreach (Entry::find()->title('CLI *')->status(null)->all() as $old) {
        Elements::deleteElement($old, true);
    }
    $old1 = $make('CLI old 1');
    $old2 = $make('CLI old 2');
    $new1 = $make('CLI new 1');
    $new2 = $make('CLI new 2');
    $source = $make('CLI source', ['relatedEntries' => [$old1->id, $old2->id]]);
    $other = $make('CLI other source', ['relatedEntries' => [$old1->id]]);
    flushQueue();
    $ids = fn(Entry $e): array => array_map(intval(...), Entry::find()->id($e->id)->status(null)->one()?->getFieldValue('relatedEntries')->ids() ?? []);

    // (the project config is saved when the app terminates; a script never does, and the subprocess reads it)
    Plugins::switchEdition('element-relations', 'lite');
    ProjectConfig::saveModifiedConfigData();
    [$code, $out] = $run('element-relations:replace', [$old1->id, $new1->id]);
    check($code !== Command::SUCCESS && str_contains($out, 'Pro edition') && $ids($source) === [$old1->id, $old2->id], "Lite: the command fails (exit code $code) and changes nothing");
    Plugins::switchEdition('element-relations', 'pro');
    ProjectConfig::saveModifiedConfigData();
    flushQueue();

    [$code, $out] = $run('element-relations:replace', [$old1->id, $new1->id, 'dry-run' => true]);
    check($code === Command::SUCCESS && str_contains($out, 'would change 2 elements') && str_contains($out, 'CLI source') && str_contains($out, 'CLI other source'), 'dry run lists both usages (' . trim(strtok($out, "\n")) . ')');
    check($ids($source) === [$old1->id, $old2->id], 'dry run changes nothing');

    [$code, $out] = $run('element-relations:replace', [$old1->id, $new1->id, 'usages' => (string)$source->id]);
    flushQueue();
    check($code === Command::SUCCESS && $ids($source) === [$new1->id, $old2->id] && $ids($other) === [$old1->id], '--usages limits it to the given element (' . trim($out) . ')');
    preg_match('/rollback (\d+)/', $out, $m);
    $operation = Replacement::find((int)($m[1] ?? 0));
    check($operation && $operation->status === 'applied' && $operation->userId === null, 'it is logged in the history, without a user, with the rollback command printed');

    [$code, $out] = $run('element-relations:replace:history', ['limit' => 5]);
    check($code === Command::SUCCESS && str_contains($out, 'CLI old 1') && str_contains($out, (string)$operation?->id), 'history lists it');

    [$code, $out] = $run('element-relations:replace:rollback', [(int)$operation?->id]);
    flushQueue();
    check($code === Command::SUCCESS && $ids($source) === [$old1->id, $old2->id] && str_contains($out, 'Rolled back'), 'rollback restores it (' . trim($out) . ')');

    [$code, $out] = $run('element-relations:prune');
    check($code === Command::SUCCESS && str_contains($out, 'removed'), 'element-relations:prune removes the rows nothing can read and says how many (' . trim($out) . ')');

    // a CSV mapping, as after merging duplicates: header, comment, two pairs
    $csv = tempnam(sys_get_temp_dir(), 'er') . '.csv';
    file_put_contents($csv, "from,to\n# merged duplicates\n{$old1->id},{$new1->id}\n{$old2->id},{$new2->id}\n");
    [$code, $out] = $run('element-relations:replace:map', [$csv, 'dry-run' => true]);
    check($code === Command::SUCCESS && str_contains($out, '2 of 2 pairs checked') && $ids($source) === [$old1->id, $old2->id], 'map --dry-run checks both pairs, changes nothing');
    [$code, $out] = $run('element-relations:replace:map', [$csv]);
    flushQueue();
    check($code === Command::SUCCESS && str_contains($out, '2 of 2 pairs replaced') && $ids($source) === [$new1->id, $new2->id] && $ids($other) === [$new1->id], 'map replaces every pair everywhere');
    unlink($csv);
    [$code] = $run('element-relations:replace', [$old1->id, $old1->id]);
    check($code !== Command::SUCCESS, 'replacing an element by itself fails');

    // what a script gets wrong: each answers with its own exit code and a message, and changes nothing
    $before = [$ids($source), $ids($other)];
    [$code, $out] = $run('element-relations:replace', [$new1->id, $old1->id, 'usages' => ',']);
    check($code === Command::INVALID && str_contains($out, '--usages lists no ids'), "--usages without ids: exit code $code");
    [$code, $out] = $run('element-relations:replace:map', ['/nonexistent/pairs.csv']);
    check($code === Command::FAILURE && str_contains($out, 'Cannot read'), "map of a missing file: exit code $code");
    $empty = tempnam(sys_get_temp_dir(), 'er') . '.csv';
    file_put_contents($empty, "from,to
# nothing yet
");
    [$code, $out] = $run('element-relations:replace:map', [$empty]);
    unlink($empty);
    check($code === Command::FAILURE && str_contains($out, 'no "from,to" pairs'), "map of a file without pairs: exit code $code");
    [$code, $out] = $run('element-relations:replace', [$new1->id, $old1->id, 'site' => 'nosuchsite']);
    check($code !== Command::SUCCESS && str_contains($out, 'Unknown site'), "an unknown site handle: exit code $code");
    [$code, $out] = $run('element-relations:replace', [$new1->id, $old1->id, 'site' => (string)Sites::getPrimarySite()->id, 'usages' => (string)$source->id, 'dry-run' => true]);
    check($code === Command::SUCCESS && str_contains($out, 'would change 1 element') && str_contains($out, 'CLI source') && !str_contains($out, 'CLI other source'), 'a site by id and --usages in a dry run: only that element is listed');
    [$code, $out] = $run('element-relations:replace:rollback', [999999]);
    check($code !== Command::SUCCESS && str_contains($out, t('rollback-not-possible', category: 'element-relations')), "rolling back an unknown replacement: exit code $code");
    [$code, $out] = $run('element-relations:replace:rollback', [(int)$operation?->id]);
    check($code !== Command::SUCCESS && str_contains($out, t('rollback-not-possible', category: 'element-relations')), "rolling back one already rolled back: exit code $code");
    [$code, $out] = $run('element-relations:replace:resume', [(int)$operation?->id]);
    check($code !== Command::SUCCESS && str_contains($out, t('resume-not-needed', category: 'element-relations')), "resuming one that is not running: exit code $code");
    check([$ids($source), $ids($other)] === $before, 'none of them changed anything');

    // resume: a queued replacement whose job is gone continues from the command line
    $queued = ReplaceService::replace($new1, $old1, [$other->id], queue: true);
    DB::table('jobs')->delete(); // the job disappears
    [$code, $out] = $run('element-relations:replace:resume', [(int)$queued['operationId']]);
    flushQueue();
    check($code === Command::SUCCESS && str_contains($out, t('resume-done', category: 'element-relations')) && $ids($other) === [$old1->id] && Replacement::find((int)$queued['operationId'])?->status === 'applied', 'resume queues the job again and it finishes (' . trim($out) . ')');

    // the options are per command; history before any replacement says there is none (in a transaction rolled back)
    $has = fn(string $command, string $option): bool => Artisan::all()[$command]->getDefinition()->hasOption($option);
    check($has('element-relations:replace', 'usages') && !$has('element-relations:replace:history', 'usages') && $has('element-relations:replace:history', 'limit'), 'each command takes its own options only');
    check(Artisan::call('craft:element-relations/replace/history', ['--limit' => 1]) === Command::SUCCESS && str_contains(Artisan::output(), 'CLI '), 'the Craft 5 command names still work as craft: aliases');
    DB::beginTransaction();
    Replacement::query()->delete();
    $code = Artisan::call('element-relations:replace:history');
    $out = Artisan::output();
    DB::rollBack();
    check($code === Command::SUCCESS && str_contains($out, 'No replacements yet') && Replacement::query()->exists(), 'history without any replacement says so and succeeds');

    // cleanup
    Replacement::query()->whereIn('fromId', [$old1->id, $old2->id, $new1->id])->delete();
    foreach ([$source, $other, $old1, $old2, $new1, $new2] as $entry) {
        Elements::deleteElement($entry, true);
    }
    Plugins::switchEdition('element-relations', $editionBefore);
    ProjectConfig::saveModifiedConfigData();
    flushQueue();
};
