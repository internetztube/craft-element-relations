<?php

declare(strict_types=1);

namespace Internetztube\ElementRelations\Elements\DeletionBlockers;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\DeletionBlockers\BaseDeletionBlocker;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\EmbeddedElementIndex;
use CraftCms\Cms\Support\Html;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Elements\Queries\UsageQuery;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Services\InUseGuard;

use function CraftCms\Cms\t;

/**
 * Craft's "Before deleting …, please address the following issue" dialog lists the live usages of the elements being
 * deleted (what visitors see), with "Replace…" (the replace wizard, for one element) and, for users who may delete
 * elements in use, "Delete anyway". Without that permission the dialog can't be passed; Services\InUseGuard refuses
 * the delete on the server too, whichever way it is requested.
 */
class InUseDeletionBlocker extends BaseDeletionBlocker
{
    private int $count = 0;

    /** @var list<string> */
    private array $titles = [];

    /** @var list<ElementInterface> the elements being deleted that are in use */
    private array $inUse = [];

    /** @param array<string, mixed> $config */
    public function __construct(ElementCollection $elements, bool $hardDelete, array $config = [])
    {
        parent::__construct($elements, $hardDelete, $config);
        // the setting off (or Lite): never in the way
        if (!ElementRelations::protectsInUse()) {
            return;
        }
        foreach ($elements as $element) {
            if (!InUseGuard::counts($element)) {
                continue;
            }
            $usages = InUseGuard::liveUsages($element);
            if ($usages['count'] === 0) {
                continue;
            }
            $this->inUse[] = $element;
            $this->count += $usages['count'];
            $this->titles = array_slice(array_values(array_unique([...$this->titles, ...$usages['titles']])), 0, InUseGuard::NAMED);
        }
    }

    public function isActive(): bool
    {
        return $this->inUse !== [];
    }

    public function getSummary(): string
    {
        $summary = t('in-use-blocker-summary', [
            'numTargets' => count($this->inUse),
            'type' => $this->inUse[0]::lowerDisplayName(),
            'types' => $this->inUse[0]::pluralLowerDisplayName(),
            'count' => $this->count,
            'names' => InUseGuard::names($this->titles, $this->count),
        ], 'element-relations');
        if (!ElementRelations::mayDeleteInUse()) {
            $summary .= ' ' . t('in-use-blocker-not-allowed', category: 'element-relations');
        }
        return $summary;
    }

    /** The live usages, as the field lists them (Craft's embedded index, read-only; resources/js/cp.js draws it). */
    public function getDetails(): ?string
    {
        $ids = array_map(fn(ElementInterface $element): int => (int)$element->id, $this->inUse);
        $index = EmbeddedElementIndex::make(Usage::class)
            // one `siteId` only so the index shows no site menu: `allSites` lists the usages of every site
            ->criteria(['usesElement' => $ids, 'allSites' => true, 'status' => 'live', 'siteId' => (int)$this->inUse[0]->siteId])
            ->storageKey('elementRelationsInUse')
            ->readOnly();
        $html = Html::tag('element-relations-usages', '', ['token' => $index->token(), 'element-type' => Usage::class, 'storage-key' => 'elementRelationsInUse']);
        // whose list this is: the plugin's icon and name above it
        $source = Html::tag('p', Html::encode(t('in-use-blocker-details', category: 'element-relations')), ['style' => 'margin: 0 0 8px;']);
        // what the list leaves out for this user, so its rows and the count above add up
        $viewer = ElementRelations::restrictedViewer();
        $hidden = $viewer ? UsageQuery::hiddenCount($ids, $viewer, 'live') : 0;
        if ($hidden) {
            $html .= Html::tag('p', Html::encode(t('restricted-count-input', ['count' => $hidden], 'element-relations')), ['class' => 'light', 'style' => 'margin-top: 8px;', 'data-element-relations-hidden' => $hidden]);
        }
        return $source . $html;
    }

    /** @return list<array<string, mixed>> */
    public function getActions(): array
    {
        $actions = [];
        $first = $this->inUse[0];
        if (count($this->inUse) === 1 && ElementRelations::canReplace() && in_array($first::class, ElementRelations::PRO_ELEMENT_TYPES, true)) {
            $actions[] = [
                'icon' => 'arrows-rotate',
                'label' => t('replace-button', category: 'element-relations'),
                // the wizard for all its usages; resolved once the queued replacement is done
                'callback' => Html::jsWithVars(fn(int $fromId, int $siteId) => <<<JS
window.ElementRelations.replace({ fromId: $fromId, siteId: $siteId, scope: 'everywhere' })
    .then((status) => status ? resolve(status.message) : reject(), () => reject());
JS, [(int)$first->id, (int)$first->siteId]),
            ];
        }
        if (ElementRelations::mayDeleteInUse()) {
            $actions[] = [
                'icon' => 'xmark',
                'label' => t('in-use-blocker-ignore', category: 'element-relations'),
                'callback' => 'resolve();',
            ];
        }
        return $actions;
    }
}
