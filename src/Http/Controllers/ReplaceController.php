<?php

declare(strict_types=1);

namespace Internetztube\ElementRelations\Http\Controllers;

use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\EmbeddedElementIndex;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\EmbeddedIndexViewModel;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Fields\ElementRelationsField;
use Internetztube\ElementRelations\Jobs\GenerateResaveAllElementRelationsJobsJob;
use Internetztube\ElementRelations\Models\CacheRecord;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Models\Replacement;
use Internetztube\ElementRelations\Services\ReplaceService;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * The replace wizard's data (the modal the replace actions open, resources/js/cp.js), the replace and
 * rollback endpoints, and the status their notice polls while the queue job runs. Replacements and rollbacks always
 * run in the queue. Control panel only (routes/actions.php also answers on the site's action path).
 */
class ReplaceController
{
    use RespondsWithFlash;

    public function __construct(private readonly Request $request)
    {
        abort_unless($request->isCpRequest(), 404);
        abort_unless(ElementRelations::isPro(), 403, 'Pro edition required.');
    }

    public function replace(): Response
    {
        abort_unless(ElementRelations::canReplace(), 403, 'User is not permitted to replace element references.');
        [$from, $siteId] = $this->target();
        $toId = $this->ids($this->request->input('toId'))[0] ?? 0;
        if (!$toId) {
            return $this->asFailure(t('replace-choose-replacement', category: 'element-relations'));
        }
        $to = $from ? Elements::getElementById($toId, $from::class, $siteId) : null;
        $sourceIds = $this->ids($this->request->input('sourceIds', []));
        if (!$from || !$to || $to->id === $from->id) {
            return $this->asFailure(t('replace-invalid', category: 'element-relations'));
        }
        // "Replace everywhere…" sends no ids; "Replace…" in the field the ticked usages, or all in its (filtered) list
        $scope = $this->request->input('scope');
        $everywhere = $scope === 'everywhere';
        if ($scope === 'list') {
            $sourceIds = array_values(array_unique($this->listRows()));
        }
        if (!$everywhere && !$sourceIds) {
            return $this->asFailure(t('replace-nothing-selected', category: 'element-relations'));
        }

        $result = ReplaceService::replace($from, $to, $everywhere ? null : $sourceIds, queue: true);
        abort_if($result['denied'], 403, 'User is not permitted to view one of the elements.');
        if (!$result['queued']) {
            return $this->asFailure(t('replace-nothing-done', ['from' => (string)$from], 'element-relations'));
        }
        // no message: the action shows its own "running" notice and follows the job (status())
        return $this->asSuccess(null, $result);
    }

    /** Continues a stuck replacement or rollback (the history's Resume button). */
    public function resume(): Response
    {
        $operation = $this->ownOperation();
        if (!ReplaceService::isStuck($operation)) {
            return $this->asFailure(t('resume-not-needed', category: 'element-relations'));
        }
        ReplaceService::resume($operation);
        return $this->asSuccess(t('resume-done', category: 'element-relations'));
    }

    /**
     * Where a queued replacement or rollback stands; the replace actions' notice polls this until `done`. A stuck one
     * (its job is gone) is resumed on the way.
     */
    public function status(): JsonResponse
    {
        $operation = $this->ownOperation();
        if (ReplaceService::isStuck($operation)) {
            ReplaceService::resume($operation);
        }
        $result = $operation->getResult();
        $from = Elements::getElementById($operation->fromId, null, $operation->siteId);
        $to = $from ? Elements::getElementById($operation->toId, $from::class, $operation->siteId) : null;
        $message = match ($operation->status) {
            // a rollback that could do nothing leaves the replacement applied; its reasons are the answer to "Undo"
            Replacement::STATUS_APPLIED => isset($result['rollbackSkipped'])
                ? self::rollbackMessage(0, 0, $result['rollbackSkipped'])
                : (($result['replaced'] ?? 0) === 0 && empty($result['skipped'])
                    ? t('replace-nothing-done', ['from' => (string)$from], 'element-relations')
                    : self::resultMessage(['replaced' => (int)($result['replaced'] ?? 0), 'skipped' => $result['skipped'] ?? [], 'withoutRevision' => (int)($result['withoutRevision'] ?? 0)], (string)$from, (string)$to)),
            Replacement::STATUS_ROLLED_BACK => self::rollbackMessage((int)($result['restored'] ?? 0), (int)($result['reverted'] ?? 0), $result['rollbackSkipped'] ?? []),
            Replacement::STATUS_FAILED => implode(' ', $result['skipped'] ?? []),
            default => null,
        };
        return new JsonResponse([
            'operationId' => (int)$operation->id,
            'status' => $operation->status,
            'done' => in_array($operation->status, [Replacement::STATUS_APPLIED, Replacement::STATUS_ROLLED_BACK, Replacement::STATUS_FAILED], true),
            'message' => $message,
            'canUndo' => $operation->status === Replacement::STATUS_APPLIED && ($result['replaced'] ?? 0) > 0 && ElementRelations::canRollBackOperation($operation),
            'progress' => self::progress($operation),
        ]);
    }

    /** 0..1 while a batched run is underway (owner groups done of all), null before its first batch and when done. */
    private static function progress(Replacement $operation): ?float
    {
        $state = $operation->getState();
        $total = is_numeric($state['total'] ?? null) ? (int)$state['total'] : 0;
        $processed = is_numeric($state['processed'] ?? null) ? (int)$state['processed'] : 0;
        return $total > 0 ? min(1, $processed / $total) : null;
    }

    /**
     * What the wizard (resources/js/cp.js, a modal) shows: pick the replacement, check the usages (the ones ticked in
     * the field's list, all in that list with its filters, or everywhere), review, replace in the background. Craft's
     * index selects within one page; "all in the list" covers the rest. Every text comes translated, the counts in
     * them filled in here (the browser has no plural rules); `{to}` and `{count}` of the review are filled in there.
     */
    public function wizard(): JsonResponse
    {
        abort_unless(ElementRelations::canReplace(), 403, 'User is not permitted to replace element references.');
        [$from, $siteId] = $this->target();
        $user = currentUserElement();
        abort_if(!$from || !$user || !$from->canView($user), 403, 'Unknown element.');
        /** @var ElementInterface $from */
        $everywhere = $this->request->input('scope') === 'everywhere';
        $sourceIds = $everywhere ? null : $this->ids($this->request->input('sourceIds', []));
        $listRows = $sourceIds ? $this->listRows() : [];
        $listIds = array_values(array_unique($listRows));
        $usages = $sourceIds ? $this->wizardUsages($from, $sourceIds) : [];
        // more in the list than ticked (other pages): offer all of them
        $listTotal = count($listIds) > count($usages) ? count($listIds) : 0;
        $total = $everywhere ? (new RelationsModel((int)$from->id, (int)$from->siteId))->getSourceOwnerCount() : count($usages);
        // every site the elements use it in is replaced (a page in English and German, both); for the whole list, the
        // list's elements
        $sites = $this->wizardSites($from, $listTotal ? $listIds : $sourceIds);
        $chips = app(ElementHtml::class);
        $text = fn(string $key, array $params = []): string => t($key, $params, 'element-relations');
        $title = (string)$from;
        return new JsonResponse([
            'fromId' => (int)$from->id,
            'siteId' => $siteId,
            'elementType' => $from::class,
            'fromHtml' => $chips->elementChipHtml($from, ['hyperlink' => false, 'autoReload' => false]),
            'fromTitle' => $title,
            'everywhere' => $everywhere,
            'total' => $total,
            'usages' => array_map(fn(array $usage): array => [
                'id' => $usage['id'],
                'html' => $chips->elementChipHtml($usage['element'], ['hyperlink' => false, 'showStatus' => true, 'autoReload' => false]),
                'meta' => implode(' · ', array_filter([$usage['where'], $usage['field'], implode(', ', $usage['sites'])])),
            ], $usages),
            'listTotal' => $listTotal,
            // the whole page ticked: "all in the list" preselected, the way "select all" is meant
            'allTicked' => $this->request->boolean('allTicked'),
            'texts' => [
                'title' => $text('wizard-title', ['element' => $title]),
                'step1' => $text('wizard-step1'),
                'step1Hint' => $text('wizard-step1-hint', ['from' => $title, 'type' => $from::lowerDisplayName()]),
                'choose' => $text('wizard-choose'),
                'step2' => $text('wizard-step2'),
                'everywhere' => $text('wizard-everywhere', ['count' => $total]),
                'scopeTicked' => $text('wizard-scope-ticked', ['count' => count($usages)]),
                'scopeList' => $text('wizard-scope-list', ['count' => $listTotal]),
                'step2Hint' => $text('wizard-step2-hint', ['from' => $title]),
                'all' => $text('wizard-all', ['count' => count($usages)]),
                'step3' => $text('wizard-step3'),
                'notChosen' => $text('wizard-review-not-chosen'),
                'sites' => count($sites) > 1 ? $text('wizard-every-site', ['sites' => implode(', ', $sites)]) : '',
                'revisionHint' => ElementRelationsField::revisionHintFor($from, $listTotal ? $listIds : $sourceIds),
                'background' => $text('wizard-background'),
                'summaryOne' => $text('wizard-summary-one', ['from' => $title, 'to' => '{to}']),
                'summaryMany' => $text('wizard-summary-many', ['from' => $title, 'to' => '{to}', 'count' => '{count}']),
                'summaryIncomplete' => $text('wizard-summary-incomplete'),
                'submit' => $text('wizard-submit'),
                'submitOne' => $text('wizard-submit-one'),
                'submitMany' => $text('wizard-submit-many', ['count' => '{count}']),
            ],
        ]);
    }

    public function rollback(): Response
    {
        abort_unless(ElementRelations::canRollBack(), 403, 'User is not permitted to roll back replacements.');
        $operation = Replacement::find($this->request->integer('operationId'));
        if (!$operation instanceof Replacement || $operation->status !== Replacement::STATUS_APPLIED) {
            return $this->asFailure(t('rollback-not-possible', category: 'element-relations'));
        }
        abort_unless(ElementRelations::canRollBackOperation($operation), 403, 'Only admins can roll back replacements of other users.');
        $mode = $this->request->input('mode') === ReplaceService::ROLLBACK_REVISIONS ? ReplaceService::ROLLBACK_REVISIONS : ReplaceService::ROLLBACK_SWAP;
        ReplaceService::queueRollback($operation, $mode);
        // the notice follows the job itself (no message); the history's forms get a flash message
        $message = $this->request->expectsJson() ? null : t('rollback-queued', category: 'element-relations');
        return $this->asSuccess($message, ['operationId' => (int)$operation->id, 'queued' => true]);
    }

    /** Utilities → Element Relations: rebuild the whole relations cache in the queue. */
    public function rebuild(): Response
    {
        abort_unless(currentUserElement()?->can('utility:element-relations') === true, 403);
        dispatch(new GenerateResaveAllElementRelationsJobsJob());
        return $this->asSuccess(t('utility-form-rebuild-cache-success-notice', category: 'element-relations'));
    }

    /** @param list<string> $skipped */
    public static function rollbackMessage(int $restored, int $reverted, array $skipped): string
    {
        $message = match (true) {
            $reverted > 0 => t('rollback-reverted', ['count' => $restored, 'reverted' => $reverted], 'element-relations'),
            $restored === 0 && $skipped !== [] => t('rollback-nothing', category: 'element-relations'),
            default => t('rollback-done', ['count' => $restored], 'element-relations'),
        };
        if ($skipped) {
            $message .= ' ' . t('replace-skipped', ['count' => count($skipped), 'list' => implode(', ', $skipped)], 'element-relations');
        }
        return $message;
    }

    /** @param array{replaced: int, skipped: list<string>, withoutRevision?: int} $result */
    public static function resultMessage(array $result, string $from, string $to): string
    {
        $message = t('replace-done', ['count' => $result['replaced'], 'from' => $from, 'to' => $to], 'element-relations');
        if (!empty($result['withoutRevision'])) {
            $message .= ' ' . t('replace-without-revision', ['count' => $result['withoutRevision']], 'element-relations');
        }
        if ($result['skipped']) {
            $message .= ' ' . t('replace-skipped', ['count' => count($result['skipped']), 'list' => implode(', ', $result['skipped'])], 'element-relations');
        }
        return $message;
    }

    /**
     * The ticked usages, one per relating element (its sites listed together), as the user may see them (UsageQuery
     * restricts control panel requests).
     * @param list<int> $ids
     * @return list<array{id: int, element: ElementInterface, where: string, field: string, sites: list<string>}>
     */
    private function wizardUsages(ElementInterface $from, array $ids): array
    {
        $query = Usage::find()->allSites()->status(null)->drafts(null)->usesElement($from->id)->orderByDesc('elements.dateUpdated');
        $query->getQuery()->whereIntegerInRaw('elements.id', $ids); // as text: PostgreSQL binds at most 65,535 parameters
        $rows = [];
        /** @var list<ElementInterface> $elements elements, never arrays: the query is not asArray() */
        $elements = $query->all();
        foreach ($elements as $element) { // one per element; its Site column names every site it uses $from in
            $rows[] = [
                'id' => (int)$element->id,
                'element' => $element,
                'where' => strip_tags((string)$element->getAttributeHtml(Usage::ATTR_WHERE)),
                'field' => strip_tags((string)$element->getAttributeHtml(Usage::ATTR_FIELD)),
                'sites' => Sites::isMultiSite() ? explode(', ', html_entity_decode(strip_tags((string)$element->getAttributeHtml(Usage::ATTR_SITE)))) : [],
            ];
        }
        return $rows;
    }

    /**
     * Names of the sites the usages are in (the ticked ones, or all); the wizard shows them from two on.
     * @param list<int>|null $sourceIds
     * @return list<string>
     */
    private function wizardSites(ElementInterface $from, ?array $sourceIds): array
    {
        $siteIds = DB::table(CacheRecord::TABLE)
            ->distinct()
            ->where('targetElementId', $from->id)
            ->whereNotNull('sourceElementId')
            ->when($sourceIds !== null, fn($query) => $query->whereIntegerInRaw('sourcePrimaryOwnerId', (array)$sourceIds)) // as text: at most 65,535 parameters
            ->pluck('sourceSiteId')
            ->all();
        return array_values(array_filter(array_map(
            fn(mixed $id): ?string => is_numeric($id) ? Sites::getSiteById((int)$id, true)?->getName() : null,
            $siteIds,
        )));
    }

    /**
     * The rows of the field's list as the request describes it (the index's own params: its token, search, status and
     * filters), as the user may see them: one per relating element and site, so an id repeats for each of its sites.
     * Craft builds the query, the way it does for the list's pages and its actions.
     * @return list<int>
     */
    private function listRows(): array
    {
        return array_values(array_map(intval(...), EmbeddedIndexViewModel::actionQuery(app(ElementIndexRequest::class))->ids()));
    }

    /**
     * The element to replace and its site: the element of the field's list the request comes from (its index token),
     * or the posted `fromId` in the posted site.
     * @return array{ElementInterface|null, int}
     */
    private function target(): array
    {
        $token = $this->request->input('embeddedIndexToken');
        $criteria = is_string($token) ? EmbeddedElementIndex::fromToken($token)?->getCriteria() : null;
        $fromId = $criteria['usesElement'] ?? $this->request->input('fromId');
        $siteId = $criteria['usesElementSite'] ?? $this->request->input('siteId');
        $siteId = is_numeric($siteId) ? (int)$siteId : (int)Sites::getPrimarySite()->id;
        return [is_numeric($fromId) ? Elements::getElementById((int)$fromId, null, $siteId) : null, $siteId];
    }

    /** @return list<int> the positive ids of a request value (a list, or one id) */
    private function ids(mixed $value): array
    {
        return array_values(array_filter(array_map(fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, (array)$value)));
    }

    /** The operation of the posted id, if the current user started it (admins: any); 403 otherwise. */
    private function ownOperation(): Replacement
    {
        $operation = Replacement::find($this->request->integer('operationId'));
        $user = currentUserElement();
        abort_if(!$operation instanceof Replacement || !$user || (!$user->admin && (int)$operation->userId !== (int)$user->id), 403, 'Unknown replacement.');
        /** @var Replacement $operation */
        return $operation;
    }
}
