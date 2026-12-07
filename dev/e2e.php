<?php

declare(strict_types=1);

/**
 * GUI-level test of the control panel paths, against a running dev server (dev/dev.sh serve, dev/dev.sh e2e):
 * logs in over HTTP, reads the edit page (an Inertia page: its props carry the field's control with the index token),
 * asks Craft's element index endpoint for the usages exactly like the field's list does, posts ticked ids to the
 * replace endpoints like the wizard and verifies the result through Craft.
 * Catches what the console smoke cannot: permissions, request validation, what the index really sends (owner ids).
 *
 *   php dev/e2e.php <projectDir> [baseUrl]   (default http://localhost:8090, admin / password)
 */

require __DIR__ . '/craft.php';
require __DIR__ . '/lib.php';
// a run that failed (exit) while switching the plugin edition left Craft's project config lock behind
Illuminate\Support\Facades\Cache::lock(CraftCms\Cms\ProjectConfig\ProjectConfig::MUTEX_NAME)->forceRelease();

use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\SetStatus;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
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
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Elements\Conditions\UsageCondition;
use Internetztube\ElementRelations\Elements\Conditions\UsedConditionRule;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Jobs\GenerateResaveAllElementRelationsJobsJob;
use Internetztube\ElementRelations\Jobs\ReplaceElementJob;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\QueueElementsForRefreshService;

use function CraftCms\Cms\t;

$base = rtrim($argv[2] ?? 'http://localhost:8090', '/');

function check(bool $ok, string $what): void
{
    echo($ok ? "  ok   " : "  FAIL ") . $what . "\n";
    if (!$ok) {
        exit(1);
    }
}

/** Every string in a decoded JSON value, joined: the HTML and labels a page's props carry, wherever they sit. */
function strings(mixed $value): string
{
    return is_array($value) ? implode("\n", array_map(strings(...), $value)) : (is_string($value) ? $value : '');
}

/**
 * The first UI node of a component in a page's props (the field's control is `element-relations:usages`).
 * @return array<string, mixed>|null its props
 */
function component(mixed $node, string $name): ?array
{
    if (!is_array($node)) {
        return null;
    }
    if (($node['component'] ?? null) === $name && is_array($node['props'] ?? null)) {
        return $node['props'];
    }
    foreach ($node as $child) {
        if ($found = component($child, $name)) {
            return $found;
        }
    }
    return null;
}

/** Minimal HTTP client with a cookie jar and Craft's CSRF token, like the control panel's JavaScript. */
final class Http
{
    public string $jar;
    public ?string $csrf = null;

    public function __construct(private readonly string $base)
    {
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'e2e-cookies');
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array{0: int, 1: string, 2: array<array-key, mixed>} status, body, decoded JSON (or [])
     */
    public function request(string $method, string $path, array $data = [], bool $json = true): array
    {
        $ch = curl_init($this->base . $path);
        // an action request of the control panel's script, or what a browser sends for a page or a form
        $headers = $json ? ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'] : ['Accept: text/html'];
        if ($this->csrf) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        if ($method === 'POST') {
            // a JSON body, like the control panel's requests (keeps true/false/null as such); a form post otherwise
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json ? json_encode($data) : http_build_query($data));
            if ($json) {
                $headers[] = 'Content-Type: application/json';
            }
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'element-relations-e2e',
        ]);
        $body = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = $json ? json_decode($body, true) : null;
        return [$status, $body, is_array($decoded) ? $decoded : []];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array{0: int, 1: string, 2: array<array-key, mixed>}
     */
    public function action(string $route, array $data = [], string $method = 'POST'): array
    {
        return $this->request($method, '/admin/actions/' . $route, $data);
    }

    /** @return array{0: int, 1: string, 2: array<array-key, mixed>} status, HTML, the Inertia page's props */
    public function page(string $path): array
    {
        [$status, $html] = $this->request('GET', $path, [], false);
        $page = preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $html, $m) ? json_decode($m[1], true) : null;
        return [$status, $html, is_array($page) && is_array($page['props'] ?? null) ? $page['props'] : []];
    }

    /** Logs in like the login page does. */
    public function login(string $username, string $password): void
    {
        [$status, , $info] = $this->action('users/session-info', [], 'GET'); // a POST without a token is rejected
        check($status === 200 && !empty($info['csrfTokenValue']), "session-info gives a CSRF token (HTTP $status)");
        $this->csrf = (string)$info['csrfTokenValue'];
        [$status, $body, $login] = $this->action('users/login', ['loginName' => $username, 'password' => $password]);
        check($status === 200 && !empty($login['returnUrl']), "login as $username succeeds (HTTP $status: " . substr($body, 0, 120) . ')');
        [, , $info] = $this->action('users/session-info', [], 'GET');
        check(($info['isGuest'] ?? true) === false && ($info['username'] ?? '') === $username, "the session belongs to $username");
        $this->csrf = (string)($info['csrfTokenValue'] ?? $this->csrf);
    }
}

/** Runs the queue without this process's own deferred refreshes: the jobs the web requests pushed. */
$work = fn() => app(Kernel::class)->call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--quiet' => true, '--memory' => 4096]);
/** Pushes the deferred refreshes of this process's saves (a script never terminates the app) and runs the queue. */
$flush = function () use ($work): void {
    QueueElementsForRefreshService::destruct();
    $work();
};
/** @return list<string> */
$relating = function (ElementInterface $element): array {
    return array_map(fn(ElementInterface $e): string => (string)$e, (new RelationsModel((int)$element->id, (int)$element->siteId))->getElements([]));
};
// the web process reads the edition from project config, which a console process writes only at the end of its run
$switchEdition = function (string $edition): void {
    Plugins::switchEdition('element-relations', $edition);
    app(ProjectConfig::class)->saveModifiedConfigData();
};
$editionBefore = ElementRelations::instance()?->edition ?? throw new RuntimeException('plugin');
$startedAt = now()->subSecond();
$switchEdition('pro');

// --- fixtures (through Craft, as the console smoke does)
echo "Fixtures\n";
$section = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('Run the seed first');
$typeId = $section->getEntryTypes()[0]->id;
foreach ([...Entry::find()->title('E2E *')->status(null)->drafts(null)->provisionalDrafts(null)->all(), ...Asset::find()->title('E2E *')->status(null)->all()] as $old) {
    Elements::deleteElement($old, true); // leftovers of an aborted run
}
/** @param array<string, mixed> $fields */
$make = function (string $title, array $fields = []) use ($section, $typeId): Entry {
    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $typeId, 'title' => $title]);
    $entry->setFieldValues($fields);
    Elements::saveElement($entry) or fail($entry);
    return $entry;
};
$makeAsset = function (string $title): Asset {
    $any = Asset::find()->volume('test')->orderBy('elements.id')->one() ?? throw new RuntimeException('Run the seed first');
    $file = tempnam(sys_get_temp_dir(), 'er') . '.png';
    file_put_contents($file, base64_decode(PNG_1X1));
    $asset = Elements::createElement(['type' => Asset::class, 'volumeId' => $any->volumeId, 'newFolderId' => app(Folders::class)->getRootFolderByVolumeId((int)$any->volumeId)->id, 'tempFilePath' => $file, 'newFilename' => 'rt.png', 'title' => $title, 'avoidFilenameConflicts' => true]);
    $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);
    Elements::saveElement($asset) or fail($asset);
    return $asset;
};
$from = $make('E2E from');
$target = $make('E2E target');
$sources = [
    'field' => $make('E2E source (field)', ['relatedEntries' => [$from->id]]),
];
if (Fields::getFieldByHandle('teasers')) {
    $sources['nested'] = $make('E2E source (nested)', ['teasers' => ['new1' => ['type' => 'teaser', 'enabled' => true, 'fields' => ['relatedEntries' => [$from->id]]]]]);
}
if (Fields::getFieldByHandle('ckeditor')) {
    $sources['ckeditor'] = $make('E2E source (ckeditor)', ['ckeditor' => '<p><a href="{entry:' . $from->id . ':url||' . $from->getUrl() . '}">x</a></p>']);
}
$flush();
check(count(array_intersect(array_map('strval', $sources), $relating($from))) === count($sources), count($sources) . ' sources relate to "E2E from"');

// --- login like the control panel does
echo "Login\n";
$http = new Http($base);
$http->login('admin', 'password');

// --- the edit page carries the field's control: Craft's embedded index over the Usage type, its criteria in a token
echo "Edit page\n";
/** The path of an element's edit page. */
$editPath = function (ElementInterface $element): string {
    $url = (string)$element->getCpEditUrl();
    return parse_url($url, PHP_URL_PATH) . '?' . (parse_url($url, PHP_URL_QUERY) ?? '');
};
/**
 * The field's control on an element's edit page, as that user gets it (its index token is the user's).
 * @return array<string, mixed>|null
 */
$control = function (ElementInterface $of, ?Http $as = null) use ($http, $editPath): ?array {
    [$status, , $props] = ($as ?? $http)->page($editPath($of));
    if ($status !== 200) {
        check(false, "the edit page of “{$of}” renders (HTTP $status)");
    }
    return component($props, 'element-relations:usages');
};
$fromControl = $control($from) ?? [];
$fromToken = (string)($fromControl['index']['token'] ?? '');
check($fromToken !== '' && ($fromControl['index']['elementType'] ?? '') === Usage::class, 'the field embeds the Usage index, its criteria in a token');
check(($fromControl['fromId'] ?? 0) === $from->id && ($fromControl['siteId'] ?? 0) === $from->siteId, 'the field tells its script which element "Replace…" replaces');

// (the demo front end of 4.x, dev/templates, is not linked into the Craft 6 dev project: its pages are not checked here)

// --- what the field's list shows: Craft's element index endpoint, the list's token and its own params
echo "Usage index endpoint (the field's list)\n";
/**
 * The usage list's response for a token: rows (`data`), `pagination`, the element actions (`actions`), `source`.
 * @param array<string, mixed> $params search, status, sort, condition (the filters), page, … as the list posts them
 * @return array<array-key, mixed>
 */
$indexOf = function (string $token, array $params = [], ?Http $as = null) use ($http): array {
    [$status, $body, $json] = ($as ?? $http)->action('element-indexes/get-elements', ['elementType' => Usage::class, 'context' => 'embeddedIndex', 'embeddedIndexToken' => $token] + $params);
    if ($status !== 200 || !isset($json['data'])) {
        check(false, "get-elements answers (HTTP $status: " . substr($body, 0, 300) . ')');
    }
    return $json;
};
/**
 * The usages an element's edit page lists: element id (what the wizard posts) => title.
 * @return array<int, string>
 */
$listUsages = function (ElementInterface $of) use ($control, $indexOf): array {
    $token = $control($of)['index']['token'] ?? null; // no list: nothing uses it
    $rows = [];
    for ($page = 1, $last = is_string($token) ? 1 : 0; $page <= $last; $page++) { // every page of the list
        $json = $indexOf((string)$token, ['page' => $page]);
        $last = (int)$json['pagination']['last_page'];
        foreach ($json['data'] as $row) {
            $rows[(int)$row['id']] = (string)$row['label'];
        }
    }
    return $rows;
};
$index = $indexOf($fromToken);
$rows = $listUsages($from);
check(count($rows) === count($sources), 'index lists exactly the ' . count($sources) . ' sources (' . implode(', ', $rows) . ')');
foreach ($sources as $kind => $source) {
    check(isset($rows[$source->id]), "$kind source is listed under its own (owner) id");
}
$criteria = $index['source']['criteria'] ?? [];
check(($criteria['usesElement'] ?? 0) === $from->id && ($criteria['usesElementSite'] ?? 0) === $from->siteId && ($criteria['allSites'] ?? false) === true, 'the list is filtered by this element in its site, its relating elements from every site');

// --- Craft's own filter rules and sort options of the types in the list, through the index endpoint
/** @return array<string, mixed> a filter of the list: entries of these sections */
$sectionFilter = fn(Section $of): array => ['class' => UsageCondition::class, 'elementType' => Usage::class, 'conditionRules' => [
    ['class' => SectionConditionRule::class, 'operator' => 'in', 'values' => [$of->uid]],
]];
$journal = Sections::getSectionByHandle('journal') ?? throw new RuntimeException('Run the seed first');
$filtered = $indexOf($fromToken, ['condition' => $sectionFilter($section), 'sort' => [['field' => 'postDate', 'direction' => 'desc']]]);
check(count($filtered['data']) === count($rows) && ($filtered['sort'][0]['field'] ?? '') === 'postDate', "index: Craft's Section rule and sorting by Post Date work on the list");
check($indexOf($fromToken, ['condition' => $sectionFilter($journal)])['data'] === [], 'index: a Section rule for another section matches nothing');

// --- the index must never serve stale results: these lists change when *other* elements are saved
echo "Index freshness\n";
$renamed = $sources['field'];
$renamed->title = 'E2E source (field, renamed)';
Elements::saveElement($renamed) or fail($renamed);
check(($listUsages($from)[$renamed->id] ?? null) === 'E2E source (field, renamed)', 'renaming a source shows up in the list immediately');
$renamed->enabled = false;
Elements::saveElement($renamed) or fail($renamed);
check(array_column($indexOf($fromToken, ['status' => 'disabled'])['data'], 'id') === [$renamed->id], 'disabling a source shows up under the Disabled status immediately');
$renamed->enabled = true;
$renamed->title = 'E2E source (field)';
Elements::saveElement($renamed) or fail($renamed);
$flush();

// "Used anywhere" filter on the asset index: an asset becomes unused when another element drops it.
// The filter goes along with Craft's index request as a condition config, on top of the volume's own source.
echo "“Used anywhere” filter (asset index)\n";
$testAsset = Asset::find()->volume('test')->orderBy('elements.id')->one() ?? throw new RuntimeException('Run the seed first');
$unusedFilter = ['class' => AssetCondition::class, 'elementType' => Asset::class, 'fieldContext' => 'global', 'conditionRules' => [['class' => UsedConditionRule::class, 'value' => false]]];
/**
 * @param array<string, mixed>|null $filter
 * @return list<int>
 */
$assetIndexIds = function (?array $filter) use ($http, $testAsset): array {
    [$status, $body, $json] = $http->action('element-indexes/get-elements', [
        'context' => 'index', 'elementType' => Asset::class, 'source' => 'volume:' . $testAsset->getVolume()->uid,
        'criteria' => ['siteId' => $testAsset->siteId, 'status' => null], 'filterConfig' => $filter, 'viewState' => ['mode' => 'table'],
    ]);
    check($status === 200 && isset($json['html']), 'the asset index answers' . ($filter ? ' with the “Used anywhere” filter' : '') . " (HTTP $status: " . substr($body, 0, 300) . ')');
    preg_match_all('/data-id="(\d+)"/', (string)$json['html'], $m);
    return array_values(array_unique(array_map(intval(...), $m[1])));
};
[$status, , $assetsProps] = $http->page('/admin/assets/test');
check($status === 200 && !str_contains((string)json_encode($assetsProps), 'elementRelations:unused'), 'no extra “Unused” source in the asset sidebar');
check(in_array($testAsset->id, $assetIndexIds(null), true), 'the volume lists the test asset');
check(!in_array($testAsset->id, $assetIndexIds($unusedFilter), true), 'the “Used anywhere: off” filter leaves it out (it is used)');
$probeAsset = $makeAsset('E2E unused probe');
$unusedIds = $assetIndexIds($unusedFilter);
check(in_array($probeAsset->id, $unusedIds, true), "a new asset passes the “Used anywhere: off” filter (#{$probeAsset->id}; listed: " . implode(',', $unusedIds) . ')');
$user = $make('E2E source (asset user)');
check(Fields::getFieldByHandle('relatedAssets') !== null, 'the seed added the Related Assets field');
$user->setFieldValue('relatedAssets', [$probeAsset->id]);
Elements::saveElement($user) or fail($user);
$flush();
check(!in_array($probeAsset->id, $assetIndexIds($unusedFilter), true), 'once an entry uses it, the filter drops it immediately');
$user->setFieldValue('relatedAssets', []);
Elements::saveElement($user) or fail($user);
$flush();
check(in_array($probeAsset->id, $assetIndexIds($unusedFilter), true), 'when the entry drops it, the filter lists it again immediately');
Elements::deleteElement($user, true);
Elements::deleteElement($probeAsset, true);

// --- replacements and rollbacks run as queue jobs: post like the browser, run the queue (this process's own
// save-event refreshes stay deferred for the checks below) and ask for the status like the field's script does
/** @return array{int, string, array<array-key, mixed>} HTTP status, body, the status merged with the stored result */
$finished = function (int $operationId) use ($http): array {
    [$status, $body, $json] = $http->action('element-relations/replace/status', ['operationId' => $operationId]);
    $record = Replacement::find($operationId);
    $result = $record?->getResult() ?? [];
    $merged = $json + $result + ['restored' => 0];
    $merged['skipped'] = $record?->status === Replacement::STATUS_ROLLED_BACK ? ($result['rollbackSkipped'] ?? []) : ($result['skipped'] ?? []);
    return [$status, $body, $merged];
};
/**
 * @param array<string, mixed> $params
 * @return array{int, string, array<array-key, mixed>}
 */
$replaceAndRun = function (array $params) use ($http, $work, $finished): array {
    [$status, $body, $json] = $http->action('element-relations/replace/replace', $params);
    if ($status !== 200 || empty($json['operationId'])) {
        return [$status, $body, $json];
    }
    check(($json['queued'] ?? false) === true, 'the replacement is queued (operation #' . $json['operationId'] . ')');
    $work(); // a batched job: each run does one batch and queues the next
    return $finished((int)$json['operationId']);
};
/** @return array{int, string, array<array-key, mixed>} */
$rollbackAndRun = function (int $operationId, string $mode = 'swap') use ($http, $work, $finished): array {
    [$status, $body, $json] = $http->action('element-relations/replace/rollback', ['operationId' => $operationId] + ($mode === 'swap' ? [] : ['mode' => $mode]));
    if ($status !== 200) {
        return [$status, $body, $json];
    }
    $work();
    return $finished($operationId);
};

// --- "Replace…" in the usage list: an element action, so Craft shows checkboxes and its Actions menu
echo "Replace… action\n";
/** @param array<array-key, mixed> $index */
$offersReplace = fn(array $index): bool => in_array(ElementRelations::EVENT_REPLACE_USAGES, array_column(array_column($index['actions'] ?? [], 'action'), 'name'), true);
check($offersReplace($index), 'the usage list offers "Replace…", a browser event the field\'s script listens to (' . json_encode($index['actions']) . ')');
[$status, $script] = $http->request('GET', '/admin/actions/element-relations/script', [], false);
check($status === 200 && str_contains($script, 'element-relations/replace/'), "the script that opens the wizard is served to the control panel (HTTP $status)");

// --- the wizard it opens: the ticked usages, the scopes, the texts of a review
echo "Wizard\n";
$tickedIds = array_values(array_unique(array_map(fn(Entry $e): int => (int)$e->id, $sources)));
$listParams = ['elementType' => Usage::class, 'context' => 'embeddedIndex', 'embeddedIndexToken' => $fromToken];
[$status, $body, $wizard] = $http->action('element-relations/replace/wizard', $listParams + ['sourceIds' => $tickedIds]);
check($status === 200 && ($wizard['fromId'] ?? 0) === $from->id && ($wizard['elementType'] ?? '') === Entry::class, "the wizard answers for the list's element, with the type its picker offers (HTTP $status: " . substr($body, 0, 200) . ')');
check(count($wizard['usages'] ?? []) === count($rows) && !array_diff(array_keys($rows), array_column($wizard['usages'] ?? [], 'id')) &&($wizard['total'] ?? 0) === count($tickedIds), 'it lists the ticked usages (' . count($wizard['usages'] ?? []) . ')');
check(str_contains((string)($wizard['texts']['summaryMany'] ?? ''), 'E2E from') && ($wizard['texts']['step3'] ?? '') !== '', 'with a review');
[, , $wizard] = $http->action('element-relations/replace/wizard', $listParams + ['sourceIds' => [$tickedIds[0]]]);
check(($wizard['listTotal'] ?? 0) === (count($tickedIds) > 1 ? count($tickedIds) : 0), 'one ticked of several: it offers all usages in the list (other pages)');
[$status, , $wizard] = $http->action('element-relations/replace/wizard', ['fromId' => $from->id, 'siteId' => $from->siteId, 'scope' => 'everywhere']);
check($status === 200 && ($wizard['everywhere'] ?? false) === true && ($wizard['usages'] ?? null) === [] && ($wizard['total'] ?? 0) === count($tickedIds), '"Replace everywhere…" opens it for all usages, without a list');

// --- the wizard posts the ticked ids to the replace endpoint
echo "Replace endpoint\n";
$ticked = [$sources['field']->id];
if (isset($sources['nested'])) {
    $ticked[] = $sources['nested']->id;
}
[$status, $body, $json] = $replaceAndRun($listParams + ['toId' => $target->id, 'sourceIds' => $ticked]);
check($status === 200 && ($json['done'] ?? false) && !empty($json['message']) && ($json['canUndo'] ?? false), "replace succeeds for the ticked usages; the status says done and offers Undo (HTTP $status: " . substr($body, 0, 200) . ')');
check(($json['replaced'] ?? 0) === count($ticked) && empty($json['skipped']), 'exactly the ticked elements were rewritten, nothing skipped (' . substr($body, 0, 200) . ')');
$flush();
check(!in_array('E2E source (field)', $relating($from), true) && in_array('E2E source (field)', $relating($target), true), 'the entries-field source now relates to the target');
if (isset($sources['nested'])) {
    check(in_array('E2E source (nested)', $relating($target), true), 'the nested (Matrix) source now relates to the target');
}
if (isset($sources['ckeditor'])) {
    check(in_array('E2E source (ckeditor)', $relating($from), true), 'the unticked CKEditor source still relates to "E2E from"');
}
$rowsAfter = $listUsages($target);
check(count($rowsAfter) === count($ticked), 'the index of the target now lists the replaced sources (' . implode(', ', $rowsAfter) . ')');

[$status, , $json] = $http->action('element-relations/replace/replace', $listParams + ['toId' => $target->id, 'sourceIds' => $ticked]);
check($status === 400 && str_contains((string)($json['message'] ?? ''), 'anymore'), "replacing the same usages again fails with a clear message (HTTP $status)");
[$status] = $http->action('element-relations/replace/replace', $listParams + ['toId' => $from->id, 'sourceIds' => $ticked]);
check($status === 400, 'replacing an element by itself is rejected');

// --- "Replace everywhere…" on the entry index: it posts no ids and no list, just the element and the scope
echo "Replace everywhere…\n";
[$status, $body, $json] = $replaceAndRun(['fromId' => $target->id, 'toId' => $from->id, 'siteId' => $from->siteId, 'scope' => 'everywhere']);
check($status === 200 && ($json['done'] ?? false) && ($json['replaced'] ?? 0) === count($ticked), "replace everywhere is queued and rewrites every usage (HTTP $status: " . substr($body, 0, 200) . ')');
$flush();

// --- "All … in the list": the list's token and filters decide, resolved on the server
echo "All in the list\n";
[$status, , $json] = $http->action('element-relations/replace/replace', $listParams + ['toId' => $target->id, 'scope' => 'list', 'condition' => $sectionFilter($journal)]);
check($status === 400 && ($json['message'] ?? '') === t('replace-nothing-selected', category: 'element-relations') && count($listUsages($from)) === count($tickedIds), "a list filtered to another section has none of these usages: “" . ($json['message'] ?? '') . "”, nothing changes (HTTP $status)");
// a posted element id never overrides the token's
[$status, $body, $json] = $replaceAndRun($listParams + ['fromId' => 999999, 'toId' => $target->id, 'scope' => 'list', 'condition' => $sectionFilter($section)]);
check($status === 200 && ($json['done'] ?? false) && ($json['replaced'] ?? 0) === count($tickedIds), "all in the list filtered to its section: every usage; a smuggled fromId is ignored (HTTP $status: " . substr($body, 0, 200) . ')');
[$status] = $rollbackAndRun((int)($json['operationId'] ?? 0));
$flush();
check($status === 200 && count($listUsages($from)) === count($tickedIds), 'rolled back: everything is listed under "E2E from" again');
check(count(array_intersect(array_map('strval', $sources), $relating($from))) === count($sources), 'everything points back to "E2E from" after replacing everywhere');

// --- across pages: the demo's station notes image has 90 usages (pages of 20 in the field's list)
echo "Across pages (demo: station notes)\n";
$notes = Asset::find()->filename('station-notes.jpg')->one();
$notesTo = Asset::find()->filename('waiting-on-the-platform.jpg')->one();
check($notes !== null && $notesTo !== null, 'the demo has the station notes image (run the seed)');
/** @var Asset $notes */
/** @var Asset $notesTo */
$notesParams = ['embeddedIndexToken' => (string)($control($notes)['index']['token'] ?? '')] + $listParams;
$notesPage = $indexOf($notesParams['embeddedIndexToken']);
$firstPage = array_column($notesPage['data'], 'id');
$usedBy = fn(): int => count((new RelationsModel((int)$notes->id, (int)$notes->siteId))->getSourceElementIds());
$all = $usedBy();
check(count($firstPage) === 20 && ($notesPage['pagination']['total'] ?? 0) === $all, "the list's first page has 20 of the $all");
[$status, , $wizard] = $http->action('element-relations/replace/wizard', $notesParams + ['sourceIds' => $firstPage]);
check($status === 200 && ($wizard['listTotal'] ?? 0) === $all && ($wizard['texts']['scopeList'] ?? '') === "All $all elements in the list, ticked or not", "a ticked page of 20: the wizard offers all $all elements in the list");
check(($wizard['allTicked'] ?? true) === false && ($wizard['texts']['scopeTicked'] ?? '') === 'The 20 elements you ticked', 'the ticked ones are preselected; both options count elements exactly');
[, , $wizard] = $http->action('element-relations/replace/wizard', $notesParams + ['sourceIds' => $firstPage, 'allTicked' => true]);
check(($wizard['allTicked'] ?? false) === true, 'the whole page ticked: "all in the list" is preselected');
if (Sites::isMultiSite()) {
    check(str_contains((string)($wizard['texts']['sites'] ?? ''), 'In every site they use it'), 'the review says the replacement covers every site the elements use it in');
}
[$status, $body, $json] = $replaceAndRun($notesParams + ['toId' => $notesTo->id, 'scope' => 'list']);
check($status === 200 && ($json['replaced'] ?? 0) === $all && $all > 20, "all in the list: $all replaced, not just the ticked page (" . substr($body, 0, 160) . ')');
[$status] = $rollbackAndRun((int)($json['operationId'] ?? 0));
$flush();
check($status === 200 && $usedBy() === $all, "rolled back: the $all use the station notes image again");

// --- every seeded usage through the wizard's path, one row at a time
echo "Every usage through Replace… (Page C and the test asset)\n";
// sorted in PHP: rows that tie on some columns (e.g. global usages per site) come back in any order on PostgreSQL
$cacheFingerprint = function (): string {
    $rows = DB::table(CacheRecord::TABLE)->get(['sourceElementId', 'sourceSiteId', 'sourcePrimaryOwnerId', 'targetElementId', 'targetSiteId', 'fieldId', 'type', 'globalKey'])
        ->map(fn(object $row): string => (string)json_encode(array_map(fn(mixed $v): ?string => $v === null ? null : (string)$v, (array)$row)))->all();
    sort($rows);
    return md5(implode("\n", $rows));
};
$flush();
$fingerprintAtStart = $cacheFingerprint();
$pageC = Entry::find()->title('Page C')->one() ?? throw new RuntimeException('Run the seed first');
$checked = 0;
foreach ([[$pageC, $make('E2E entry target')], [$testAsset, $makeAsset('E2E asset target')]] as [$origin, $replacement]) {
    $originParams = ['embeddedIndexToken' => (string)($control($origin)['index']['token'] ?? '')] + $listParams;
    $originalRows = $listUsages($origin);
    check(count($originalRows) >= 3, "$origin: the index lists its usages (" . count($originalRows) . ')');
    foreach ($originalRows as $ownerId => $title) {
        if (($only = getenv('E2E_ONLY')) && !str_contains($title, $only)) { // debugging: E2E_ONLY="Admin wishlist"
            continue;
        }
        $what = "$origin in “{$title}”";
        // forward, exactly as the wizard posts it
        [$status, $body, $json] = $replaceAndRun($originParams + ['toId' => $replacement->id, 'sourceIds' => [$ownerId]]);
        check($status === 200 && ($json['replaced'] ?? 0) >= 1 && empty($json['skipped']), "$what: replaced, nothing skipped (HTTP $status: " . substr($body, 0, 220) . ')');
        $fromRows = $listUsages($origin);
        $toRows = $listUsages($replacement);
        check(!isset($fromRows[$ownerId]), "$what: gone from the list right after the job (without the save-event refreshes)");
        check(isset($toRows[$ownerId]), "$what: listed under the replacement right after the job");
        check(array_diff_key($originalRows, [$ownerId => 1]) == $fromRows, "$what: every other usage is untouched");
        $before = $cacheFingerprint();
        $flush();
        check($cacheFingerprint() === $before, "$what: the queued refresh changes nothing (cache was already correct)");
        $owner = Elements::getElementById($ownerId, null, $origin->siteId);
        if ($owner && $owner->getCpEditUrl()) {
            [$status] = $http->page($editPath($owner));
            check($status === 200, "$what: the source's edit page still renders (HTTP $status)");
        }
        // and undo, exactly as the notice's Undo button does it
        check(!empty($json['operationId']), "$what: the status carries the operation id for Undo");
        $operationId = (int)$json['operationId'];
        [$status, $body, $json] = $rollbackAndRun($operationId);
        check($status === 200 && ($json['status'] ?? '') === 'rolledBack' && ($json['restored'] ?? 0) >= 1 && empty($json['skipped']), "$what: Undo rolls it back (HTTP $status: " . substr($body, 0, 220) . ')');
        check($listUsages($origin) == $originalRows && !$listUsages($replacement), "$what: back to the original list");
        $before = $cacheFingerprint();
        $flush();
        check($cacheFingerprint() === $before, "$what: the queued refresh after the rollback changes nothing");
        [$status] = $http->action('element-relations/replace/rollback', ['operationId' => $operationId]);
        check($status === 400, "$what: a second Undo is refused");
        $checked++;
    }
    Elements::deleteElement($replacement, true);
}
$flush();
check($cacheFingerprint() === $fingerprintAtStart || getenv('E2E_ONLY'), "the relations cache is byte-identical to the start after $checked round trips");
check(DB::table('failed_jobs')->where('failed_at', '>=', $startedAt)->count() === 0, 'no failed queue jobs');

// --- the history in Utilities: lists operations, rolls back through a plain form post
echo "Replacement history (Utilities)\n";
$historyFrom = $make('E2E history from');
$historyTo = $make('E2E history to');
$historySource = $make('E2E history source', ['relatedEntries' => [$historyFrom->id]]);
$flush();
$historyParams = ['fromId' => $historyFrom->id, 'toId' => $historyTo->id, 'siteId' => $historyFrom->siteId, 'sourceIds' => [$historySource->id]];
[$status, , $json] = $replaceAndRun($historyParams);
check($status === 200 && !empty($json['operationId']), 'a replacement for the history');
$operationId = (int)$json['operationId'];
/** @return array{int, string} HTTP status and the utility's HTML (the page's props carry it) */
$utility = function () use ($http): array {
    [$status, , $props] = $http->page('/admin/utilities/element-relations');
    return [$status, strings($props)];
};
/** The cells of an operation's row in the history. */
$historyRow = fn(string $html, int $id): string => preg_match('#<tr data-operation-id="' . $id . '">(.*?)</tr>#s', $html, $row) === 1 ? $row[1] : '';
[$status, $html] = $utility();
check($status === 200 && str_contains($html, 'id="element-relations-history"'), "the utility renders the history table (HTTP $status)");
$jobsBefore = DB::table('jobs')->count();
[$status, , $json] = $http->action('element-relations/rebuild');
check($status === 200 && DB::table('jobs')->count() === $jobsBefore + 1 && ($json['message'] ?? '') === t('utility-form-rebuild-cache-success-notice', category: 'element-relations'), "the utility's button queues the full rebuild and says so (HTTP $status)");
check(str_contains($html, 'value="element-relations/rebuild"'), 'its form posts to that action');
$flush();
[$status, , $settingsProps] = $http->page('/admin/settings/plugins/element-relations');
$settingsJson = (string)json_encode($settingsProps);
check($status === 200 && str_contains($settingsJson, '"path":["settings","bulkRefreshBatchSize"]'), "the plugin's settings page shows its settings (HTTP $status)");
check(str_contains($settingsJson, '"path":["settings","protectInUse"]'), 'the settings page (its fields are settings[…]) has the “Protect elements in use” switch');
$row = $historyRow($html, $operationId);
check($row !== '', 'the operation is listed');
check(str_contains($row, 'E2E history from') && str_contains($row, 'E2E history to') && str_contains($row, 'admin'), 'its row shows what was replaced with what, and by whom');
check(str_contains($row, 'element-relations/replace/rollback') && str_contains($row, 'name="operationId" value="' . $operationId . '"'), 'its row has a Roll back form');
// submit it like the browser would: a form post with the CSRF token and the redirect
preg_match('/name="redirect" value="([^"]+)"/', $row, $redirect);
[$formStatus] = $http->request('POST', '/admin/actions/element-relations/replace/rollback', ['_token' => $http->csrf, 'redirect' => html_entity_decode($redirect[1] ?? ''), 'operationId' => $operationId], false);
check($formStatus === 302, "the Roll back form redirects back to the utility (HTTP $formStatus)");
check(Replacement::find($operationId)?->status === Replacement::STATUS_ROLLBACK_QUEUED, 'the form queued the rollback');
$work();
$flush();
check(in_array('E2E history source', $relating($historyFrom), true) && !in_array('E2E history source', $relating($historyTo), true), 'the form rolled the replacement back');
$row = $historyRow($utility()[1], $operationId);
check(!str_contains($row, 'element-relations/replace/rollback') && str_contains($row, 'Rolled back'), 'afterwards the row says Rolled back and offers no button');
// revert to revisions through the endpoint (the history's second button posts mode=revisions after a confirm);
// no pauses on purpose: everything may happen within one second, revisions must still be right
[$status, , $json] = $replaceAndRun($historyParams);
check($status === 200 && !empty($json['operationId']), 'a second replacement for the revert');
$revertId = (int)$json['operationId'];
$row = $historyRow($utility()[1], $revertId);
check(str_contains($row, 'name="mode" value="revisions"') && str_contains($row, 'confirm('), 'the history offers "Revert to revisions" (with a confirmation) for a versioned entry');
$later = Entry::find()->id($historySource->id)->one() ?? throw new RuntimeException('history source');
$later->title = 'E2E history source (edited later)';
Elements::saveElement($later) or fail($later);
$flush();
[$status, $body, $json] = $rollbackAndRun($revertId, 'revisions');
check($status === 200 && ($json['reverted'] ?? 0) === 1, "revert to revisions reverts one entry (HTTP $status: " . substr($body, 0, 200) . ')');
$flush();
$back = Entry::find()->id($historySource->id)->one();
check((string)$back === 'E2E history source' && in_array('E2E history source', $relating($historyFrom), true), 'the entry is back at its revision: original relation, later title edit discarded');
foreach ([$historySource, $historyTo, $historyFrom] as $entry) {
    Elements::deleteElement($entry, true);
}

// --- a stuck replacement (its queue job is gone) is resumed by the field's status polling
echo "Stuck replacement\n";
$replaceJobs = fn() => DB::table('jobs')->where('payload', 'like', '%' . class_basename(ReplaceElementJob::class) . '%');
$stuckFrom = $make('E2E stuck from');
$stuckTo = $make('E2E stuck to');
$stuckSource = $make('E2E stuck source', ['relatedEntries' => [$stuckFrom->id]]);
$flush();
[$status, , $json] = $http->action('element-relations/replace/replace', ['fromId' => $stuckFrom->id, 'toId' => $stuckTo->id, 'siteId' => $stuckFrom->siteId, 'sourceIds' => [$stuckSource->id]]);
$stuckId = (int)($json['operationId'] ?? 0);
check($status === 200 && $stuckId > 0 && $replaceJobs()->count() === 1, 'a queued replacement');
$replaceJobs()->delete();
Replacement::query()->whereKey($stuckId)->update(['dateUpdated' => now()->subMinutes(20)]);
[$status, , $json] = $http->action('element-relations/replace/status', ['operationId' => $stuckId]);
check($status === 200 && ($json['done'] ?? true) === false && $replaceJobs()->count() === 1, 'its job is gone and 20 minutes passed: the status says still running, and queues it again');
$work();
check(($finished($stuckId)[2]['status'] ?? '') === 'applied' && in_array('E2E stuck source', $relating($stuckTo), true), 'the status request resumed it, and it finished');
foreach ([$stuckSource, $stuckTo, $stuckFrom] as $entry) {
    Elements::deleteElement($entry, true);
}

// --- elements in use can't be deleted or taken offline in the control panel without the permission
echo "In use: delete and disable guard\n";
$articleType = EntryTypes::getEntryTypeByHandle('article') ?? throw new RuntimeException('Run the seed first');
/** @param array<string, mixed> $fields */
$article = function (string $title, array $fields = [], bool $enabled = true) use ($journal, $articleType): Entry {
    $entry = new Entry(['sectionId' => $journal->id, 'typeId' => $articleType->id, 'title' => $title, 'enabled' => $enabled]);
    $entry->setFieldValues($fields);
    Elements::saveElement($entry) or fail($entry);
    return $entry;
};
$inUse = $article('E2E in use');
$article('E2E in use source', ['relatedArticles' => [$inUse->id]]);
// a second usage, in a section the editor may not view: counted, never named, the dialog's list says it left one out
$hiddenSource = $make('E2E hidden source', ['relatedEntries' => [$inUse->id]]);
$notUsed = $article('E2E not in use');
$byDisabledOnly = $article('E2E used by a disabled entry only');
$article('E2E disabled source', ['relatedArticles' => [$byDisabledOnly->id]], false);
$flush();
// a section whose entries choose their sites, for “Delete for site” (before the first permission save: Craft knows
// the permissions of the sections that existed then)
$allSites = array_values([...Sites::getAllSites()]);
$perSiteSection = Sections::getSectionByHandle('e2ePerSite');
if (!$perSiteSection) {
    $siteSettings = [];
    foreach ($allSites as $site) {
        $siteSettings[(int)$site->id] = new SectionSiteSettings(['siteId' => $site->id, 'hasUrls' => false]);
    }
    $perSiteSection = new Section(['name' => 'E2E per site', 'handle' => 'e2ePerSite', 'type' => SectionType::Channel, 'propagationMethod' => PropagationMethod::Custom, 'entryTypes' => [$articleType], 'siteSettings' => $siteSettings]);
    Sections::saveSection($perSiteSection) or fail($perSiteSection);
    app(ProjectConfig::class)->saveModifiedConfigData(); // for the web process
    $perSiteSection = Sections::getSectionByHandle('e2ePerSite') ?? throw new RuntimeException('e2ePerSite');
}
// an editor who may edit and delete these entries, but not elements in use
foreach (User::find()->username('e2e-editor')->status(null)->all() as $old) {
    Elements::deleteElement($old, true);
}
$editorPassword = bin2hex(random_bytes(8)); // a throwaway test login for this run
$editor = new User(['username' => 'e2e-editor', 'email' => 'e2e-editor@example.test', 'newPassword' => $editorPassword]);
Elements::saveElement($editor) or fail($editor);
Users::activateUser($editor);
$editorPermissions = [
    'accessCp',
    ...array_map(fn($site): string => "editSite:$site->uid", $allSites),
    ...array_map(fn(string $p): string => "$p:$journal->uid", ['viewEntries', 'createEntries', 'saveEntries', 'deleteEntries', 'viewPeerEntries', 'savePeerEntries', 'deletePeerEntries']),
    ...array_map(fn(string $p): string => "$p:$perSiteSection->uid", ['viewEntries', 'saveEntries', 'deleteEntries', 'viewPeerEntries', 'savePeerEntries', 'deletePeerEntries', 'deleteEntriesForSite', 'deletePeerEntriesForSite']),
];
/** @param list<string> $extra */
$permit = fn(array $extra = []) => UserPermissions::saveUserPermissions((int)$editor->id, [...$editorPermissions, ...$extra]);
$permit();
$editorHttp = new Http($base);
$editorHttp->login('e2e-editor', $editorPassword);
$stillThere = fn(Entry $entry): bool => Entry::find()->id($entry->id)->status(null)->exists();
$isLive = fn(Entry $entry): bool => Entry::find()->id($entry->id)->status(null)->one()?->getStatus() === Entry::STATUS_LIVE;
$encode = fn(mixed $value): string => (string)json_encode($value, JSON_UNESCAPED_UNICODE);

[$status, , $json] = $editorHttp->action('elements/delete', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId]);
$errors = $encode($json['errors'] ?? []);
check($status === 400 && str_contains($errors, 'can’t be deleted') && str_contains($errors, 'E2E in use source') && $stillThere($inUse), "edit page: deleting an element in use is refused, naming the usage (HTTP $status: " . substr($encode($json), 0, 300) . ')');
check(str_contains($errors, '2 live elements use it') && str_contains($errors, 'and one more') && !str_contains($errors, 'E2E hidden source'), "edit page: a usage the editor may not view is counted, not named ($errors)");
[$status, , $json] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'enabled' => false]);
check($status === 400 && str_contains($encode($json['errors']['enabled'] ?? []), 'can’t be disabled') && $isLive($inUse), "edit page: disabling it is refused on the Enabled field (HTTP $status: " . substr($encode($json['errors'] ?? $json), 0, 300) . ')');
[$status, , $json] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'expiryDate' => ['date' => '2001-01-01', 'time' => '10:00 AM', 'timezone' => 'UTC']]);
check($status === 400 && str_contains($encode($json['errors']['expiryDate'] ?? []), 'can’t expire') && $isLive($inUse), "edit page: an expiry date in the past is refused (HTTP $status: " . substr($encode($json['errors'] ?? $json), 0, 300) . ')');
[$status, , $json] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'postDate' => ['date' => '2099-01-01', 'time' => '10:00 AM', 'timezone' => 'UTC']]);
check($status === 400 && str_contains($encode($json['errors']['postDate'] ?? []), 'can’t be scheduled') && $isLive($inUse), "edit page: scheduling it for later is refused (HTTP $status: " . substr($encode($json['errors'] ?? $json), 0, 300) . ')');
[$status, , $json] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'enabledForSite' => false]);
check($status === 400 && str_contains($encode($json['errors']['enabled'] ?? []), 'can’t be disabled for') && $isLive($inUse), "edit page: disabling it for this site is refused, naming the site (HTTP $status: " . substr($encode($json['errors'] ?? $json), 0, 300) . ')');
[$status, , $json] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'title' => (string)$inUse->title]);
check($status === 200 && $isLive($inUse), "edit page: a save that takes nothing offline goes through (HTTP $status: " . substr($encode($json['errors'] ?? []), 0, 200) . ')');
/**
 * @param array<string, mixed> $params
 * @return array{0: int, 1: string, 2: array<array-key, mixed>}
 */
$indexAction = fn(string $action, array $params, Entry $entry): array => $editorHttp->action('element-indexes/perform-action', [
    'elementType' => Entry::class, 'context' => 'index', 'source' => "section:$journal->uid", 'elementAction' => $action,
    'elementIds' => [$entry->id], 'criteria' => ['siteId' => $entry->siteId, 'status' => null],
    'viewState' => ['mode' => 'table', 'static' => false],
] + $params);
[$status, $body, $json] = $indexAction(Delete::class, [], $inUse);
check($status === 400 && str_contains((string)($json['message'] ?? ''), 'can’t be deleted') && $stillThere($inUse), "index: the Delete action is refused with the reason (HTTP $status: " . substr($body, 0, 300) . ')');
[$status, $body, $json] = $indexAction(SetStatus::class, ['status' => 'disabled'], $inUse);
check($status === 400 && str_contains((string)($json['message'] ?? ''), 'can’t be disabled') && $isLive($inUse), "index: Set status → Disabled is refused (HTTP $status: " . substr($body, 0, 300) . ')');
// Craft's delete dialog: the usages as a blocker, no way past it without the permission; its delete is refused
$dialog = fn(string $route): array => $editorHttp->action("delete-elements/$route", ['elementType' => Entry::class, 'elementIds' => [$inUse->id], 'siteId' => $inUse->siteId]);
/**
 * @param array<array-key, mixed> $json
 * @return array<string, mixed> the plugin's blocker in the dialog's answer
 */
$ourBlocker = fn(array $json): array => array_values(array_filter($json['blockers'] ?? [], fn(array $b): bool => str_starts_with((string)($b['summary'] ?? ''), 'Element Relations found')))[0] ?? [];
$offersAnyway = fn(array $blocker): bool => str_contains($encode($blocker['actions'] ?? []), 'Delete anyway');
[$status, $body, $json] = $dialog('deletion-blockers');
$ours = $ourBlocker($json);
check($status === 200 && str_contains((string)($ours['summary'] ?? ''), 'E2E in use source') && !$offersAnyway($ours), "delete dialog: the usages are a blocker, without “Delete anyway” for the editor (HTTP $status: " . substr($encode($ours ?: $json), 0, 600) . ')');
check(str_contains((string)($ours['details'] ?? ''), '<element-relations-usages'), 'delete dialog: it lists the usages');
check(!str_contains((string)$ours['summary'], 'E2E hidden source') && str_contains((string)($ours['details'] ?? ''), 'data-element-relations-hidden="1"'), "delete dialog: the usage the editor may not view is not named, and the list says it leaves one out ({$ours['summary']})");
[$status, , $json] = $dialog('delete');
check(($json['showAsFailure'] ?? false) === true && $stillThere($inUse), "delete dialog: deleting anyway is refused (HTTP $status: " . ($json['message'] ?? '') . ')');
[$status] = $indexAction(SetStatus::class, ['status' => 'enabled'], $inUse);
check($status === 200 && $isLive($inUse), "index: an action that takes nothing offline (Set status → Enabled) is not in the way (HTTP $status)");
[$status] = $indexAction(SetStatus::class, ['status' => 'disabled'], $byDisabledOnly);
check($status === 200 && !$isLive($byDisabledOnly), "only live usages count: one used by a disabled entry can be disabled (HTTP $status)");
[$status] = $editorHttp->action('elements/delete', ['elementId' => $notUsed->id, 'siteId' => $notUsed->siteId]);
check($status === 200 && !$stillThere($notUsed), "an element nobody uses can be deleted (HTTP $status)");
$alsoNotUsed = $article('E2E not in use either');
[$status] = $indexAction(Delete::class, [], $alsoNotUsed);
check($status === 200 && !$stillThere($alsoNotUsed), "index: the Delete action on elements nobody uses is not in the way (HTTP $status)");
// saves that keep it live, or bring it back, are never in the way
[$status] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'title' => 'E2E in use']);
check($status === 200 && $isLive($inUse), "edit page: saving an element in use that stays live is not in the way (HTTP $status)");
$inUse->enabled = false;
Elements::saveElement($inUse); // the console is never guarded
[$status] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $inUse->siteId, 'enabled' => true]);
check($status === 200 && $isLive($inUse), "edit page: enabling it again is not in the way (HTTP $status)");
// the edit page's sidebar switches off another site than the one being edited: that site is named
[$firstSite, $lastSite] = [$allSites[0], $allSites[count($allSites) - 1]];
[$status, , $json] = $editorHttp->action('elements/save', ['elementId' => $inUse->id, 'siteId' => $lastSite->id, 'enabledForSite' => [$firstSite->id => false, $lastSite->id => true]]);
$errors = $encode($json['errors']['enabled'] ?? []);
check($status === 400 && str_contains($errors, 'can’t be disabled for ' . $firstSite->getName()) && $isLive($inUse), "edit page in {$lastSite->getName()}: switching off {$firstSite->getName()} is refused, naming that site (HTTP $status: " . substr($encode($json['errors'] ?? $json), 0, 300) . ')');
// "Delete for site": a section whose entries choose their sites
$perSite = new Entry(['sectionId' => $perSiteSection->id, 'typeId' => $articleType->id, 'title' => 'E2E per site', 'siteId' => $firstSite->id]);
$perSite->setEnabledForSite(array_fill_keys(array_map(fn($site): int => (int)$site->id, $allSites), true));
Elements::saveElement($perSite) or fail($perSite);
$perSiteSource = $make('E2E per site source', ['relatedEntries' => [$perSite->id]]);
$flush();
[$status, $body, $json] = $editorHttp->action('elements/delete-for-site', ['elementId' => $perSite->id, 'siteId' => $firstSite->id]);
$inSite = fn(): bool => Entry::find()->id($perSite->id)->siteId($firstSite->id)->status(null)->exists();
check($status === 400 && str_contains($body . $encode($json), 'can’t be deleted for') && $inSite(), "edit page: “Delete for site” is refused while that site uses it (HTTP $status: " . substr($encode($json) ?: $body, 0, 300) . ')');
Elements::deleteElement($perSiteSource, true);
$flush();
[$status] = $editorHttp->action('elements/delete-for-site', ['elementId' => $perSite->id, 'siteId' => $firstSite->id]);
check($status === 200 && !$inSite(), "and allowed once nothing uses it there (HTTP $status)");
Elements::deleteElement($perSite, true);
Sections::deleteSection($perSiteSection);
app(ProjectConfig::class)->saveModifiedConfigData();
// with the permission
$permit([ElementRelations::PERMISSION_IN_USE]);
[$status] = $indexAction(SetStatus::class, ['status' => 'disabled'], $inUse);
check($status === 200 && !$isLive($inUse), "with “Delete or disable elements that are in use” the editor may (HTTP $status)");
$inUse->enabled = true;
Elements::saveElement($inUse);
check($offersAnyway($ourBlocker($dialog('deletion-blockers')[2])), 'with the permission the dialog offers “Delete anyway”');

// --- the replace endpoints refuse what a user may not do, and what makes no sense
echo "Replace endpoints: refusals\n";
$permit();
$refuseFrom = $article('E2E refuse from');
$refuseTo = $article('E2E refuse to');
$refuseSource = $article('E2E refuse source', ['relatedArticles' => [$refuseFrom->id]]);
$flush();
$replaceParams = ['fromId' => $refuseFrom->id, 'toId' => $refuseTo->id, 'siteId' => $refuseFrom->siteId, 'sourceIds' => [$refuseSource->id]];
[$status] = $editorHttp->action('element-relations/replace/replace', $replaceParams);
check($status === 403, "without the replace permission: the replace endpoint is forbidden (HTTP $status)");
[$status, $body] = $editorHttp->action('element-relations/replace/wizard', $replaceParams);
check($status === 403 && str_contains($body, 'not permitted to replace'), "…and so is the wizard (HTTP $status)");
[$status] = $editorHttp->action('element-relations/replace/rollback', ['operationId' => 1]);
check($status === 403, "without the rollback permission: the rollback endpoint is forbidden (HTTP $status)");
[$status, , $json] = $http->action('element-relations/replace/replace', ['toId' => []] + $replaceParams);
check($status === 400 && ($json['message'] ?? '') === t('replace-choose-replacement', category: 'element-relations'), "without a replacement: “" . ($json['message'] ?? '') . '”');
[$status, $body] = $http->action('element-relations/replace/wizard', ['fromId' => 999999999] + $replaceParams);
check($status === 403 && str_contains($body, 'Unknown element'), "the wizard for an unknown element is forbidden (HTTP $status)");
// a list's token is its user's: someone else's does not say which element to replace
$permit([ElementRelations::PERMISSION_REPLACE, ElementRelations::PERMISSION_ROLLBACK]);
[$status, $body] = $editorHttp->action('element-relations/replace/wizard', $listParams + ['sourceIds' => $tickedIds]);
check($status === 403, "the wizard does not take the token of another user's list (HTTP $status: " . substr($body, 0, 120) . ')');
// an admin's replacement: the editor may neither follow it nor roll it back, even with both permissions
[, , $json] = $http->action('element-relations/replace/replace', $replaceParams);
$adminsId = (int)($json['operationId'] ?? 0);
$work();
[$status] = $editorHttp->action('element-relations/replace/status', ['operationId' => $adminsId]);
check($adminsId > 0 && $status === 403, "someone else's replacement: its status is not shown to an editor (HTTP $status)");
[$status, $body] = $editorHttp->action('element-relations/replace/replace', ['toId' => [$pageC->id]] + $replaceParams);
check($status === 403 && str_contains($body, 'not permitted to view one of the elements'), "a replacement the editor may not view is forbidden (HTTP $status: " . substr($body, 0, 160) . ')');
[$status] = $editorHttp->action('element-relations/replace/rollback', ['operationId' => $adminsId]);
check($status === 403, "…nor can the editor roll it back (HTTP $status)");
[$status, , $json] = $http->action('element-relations/replace/resume', ['operationId' => $adminsId]);
check($status === 400 && ($json['message'] ?? '') === t('resume-not-needed', category: 'element-relations'), 'resuming one that is done: “' . ($json['message'] ?? '') . '”');
// what the status says about elements that were skipped, for a replacement and its rollback
$withSkipped = Replacement::find($adminsId) ?? throw new RuntimeException('operation');
/** @param array<string, mixed> $result */
$store = function (string $status, array $result) use ($withSkipped): void {
    $withSkipped->status = $status;
    $withSkipped->result = (string)json_encode($result);
    $withSkipped->save();
};
$statusOf = fn(): array => $http->action('element-relations/replace/status', ['operationId' => $adminsId])[2];
$store(Replacement::STATUS_APPLIED, ['replaced' => 1, 'skipped' => ['E2E locked entry (no permission)']] + $withSkipped->getResult());
$json = $statusOf();
check(str_contains((string)($json['message'] ?? ''), 'E2E locked entry (no permission)'), 'the status names what was skipped: ' . ($json['message'] ?? ''));
$store(Replacement::STATUS_ROLLED_BACK, ['restored' => 1, 'rollbackSkipped' => ['E2E changed entry (changed since)']] + $withSkipped->getResult());
$json = $statusOf();
check(str_contains((string)($json['message'] ?? ''), 'E2E changed entry (changed since)'), 'and for a rollback: ' . ($json['message'] ?? ''));
// a rollback that could do nothing leaves the replacement applied, and says so
$store(Replacement::STATUS_APPLIED, $withSkipped->getResult());
$json = $statusOf();
check(str_starts_with((string)($json['message'] ?? ''), t('rollback-nothing', category: 'element-relations')) && str_contains((string)$json['message'], 'E2E changed entry (changed since)') && ($json['canUndo'] ?? false) === true, 'a rollback that did nothing: says so, Undo stays: ' . ($json['message'] ?? ''));
// a replacement that found nothing to change
$store(Replacement::STATUS_APPLIED, ['replaced' => 0, 'skipped' => []]);
$json = $statusOf();
check(($json['message'] ?? '') === t('replace-nothing-done', ['from' => (string)$refuseFrom], 'element-relations') && ($json['canUndo'] ?? true) === false, 'a replacement that changed nothing says so, without Undo: ' . ($json['message'] ?? ''));
// the history's Resume button on a stuck one
$store(Replacement::STATUS_QUEUED, $withSkipped->getResult());
Replacement::query()->whereKey($adminsId)->update(['dateUpdated' => now()->subMinutes(20)]);
[$status, , $json] = $http->action('element-relations/replace/resume', ['operationId' => $adminsId]);
check($status === 200 && ($json['message'] ?? '') === t('resume-done', category: 'element-relations'), 'resume on a stuck one queues it again: “' . ($json['message'] ?? '') . '”');
$replaceJobs()->delete();
foreach ([$refuseSource, $refuseTo, $refuseFrom] as $entry) {
    Elements::deleteElement($entry, true);
}

// --- behind the `features.editions` flag, the other edition: nothing is guarded, no action, the endpoints refuse
echo "Lite\n";
$permit();
$switchEdition('lite');
[$status] = $indexAction(SetStatus::class, ['status' => 'disabled'], $inUse);
check($status === 200 && !$isLive($inUse), "Lite: no guard (HTTP $status)");
foreach ([...Entry::find()->section('journal')->title('E2E *')->status(null)->all(), $hiddenSource, $editor] as $element) {
    Elements::deleteElement($element, true);
}
check(!$offersReplace($indexOf((string)($control($from)['index']['token'] ?? ''))), 'Lite: the usage list offers no "Replace…"');
[$status] = $http->action('element-relations/replace/replace', ['fromId' => $from->id, 'toId' => $target->id, 'siteId' => $from->siteId, 'sourceIds' => $ticked]);
check($status === 403, "Lite: replace endpoint is forbidden (HTTP $status)");
[$status] = $http->action('element-relations/replace/rollback', ['operationId' => 1]);
check($status === 403, "Lite: rollback endpoint is forbidden (HTTP $status)");
check(!str_contains($utility()[1], 'element-relations-history'), 'Lite: no history in the utility');

// --- cleanup
$switchEdition($editionBefore);
Replacement::query()->where('dateCreated', '>', $startedAt)->get()->each->delete(); // the operations this run created
foreach ([...array_values($sources), $target, $from] as $entry) {
    Elements::deleteElement($entry, true);
}
$flush();
// the protection switch, off and on again through the settings form like an admin would; last, because the web
// request changes project config, which this process then holds an out-of-date copy of
$protect = fn(): mixed => json_decode((string)DB::table('projectconfig')->where('path', 'plugins.element-relations.settings.protectInUse')->value('value'));
$saveProtect = fn(string $value): int => $http->request('POST', '/admin/settings/plugins/element-relations', ['settings' => ['bulkRefreshBatchSize' => 2000, 'protectInUse' => $value]])[0];
$offStatus = $saveProtect('');
$off = $protect();
$onStatus = $saveProtect('1');
check(in_array($offStatus, [200, 302], true) && $off === false && in_array($onStatus, [200, 302], true) && $protect() === true, "the switch saves off and on (HTTP $offStatus, $onStatus; off: " . json_encode($off) . ', on: ' . json_encode($protect()) . ')');
echo "All good.\n";
