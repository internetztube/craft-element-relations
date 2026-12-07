<?php

declare(strict_types=1);

/** The `elementTypes` and `inSites` params of the Usage query, and the field's type dropdown (it has no site dropdown). */

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\User\Elements\User;
use Internetztube\ElementRelations\Elements\Usage;
use Internetztube\ElementRelations\Fields\ElementRelationsField;
use Internetztube\ElementRelations\Models\RelationsModel;

return function (array $ctx): void {
    $field = Fields::getFieldByHandle('relations');
    assert($field instanceof ElementRelationsField);
    // Page C (the 4.x content had categories, tags and global sets using it, which Craft 6 has no more) and the asset
    // (used by the admin's photo, and by an entry for this test): the dropdown appears where more than one type lists
    $pages = Sections::getSectionByHandle('pages') ?? throw new RuntimeException('pages');
    foreach (Entry::find()->title('FM via asset')->status(null)->all() as $old) { // from an aborted run
        Elements::deleteElement($old, true);
    }
    $viaAsset = new Entry(['sectionId' => $pages->id, 'typeId' => $pages->getEntryTypes()[0]->id, 'title' => 'FM via asset']);
    $viaAsset->setFieldValue('relatedAssets', [$ctx['asset']->id]);
    Elements::saveElement($viaAsset) or fail($viaAsset);
    flushQueue();
    $multiType = 0;
    foreach ([$ctx['target'], $ctx['asset']] as $target) {
        assert($target instanceof ElementInterface);
        $model = new RelationsModel((int)$target->id, (int)$target->siteId);
        $counts = $model->getCountsByType();
        check(array_sum($counts) === $model->getCountFast([]), "$target: getCountsByType() sums up to countFast (" . json_encode($counts) . ')');
        foreach ($counts as $type => $count) {
            $unified = Usage::find()->usesElement($target)->elementTypes($type)->status(null)->drafts(null)->site('*')->count();
            $own = $type::find()->usesElement($target)->status(null)->drafts(null)->site('*')->count();
            check($unified === $own, "elementTypes($type) → $unified (own query: $own)");
        }
        $viaCriteria = Typecast::configure(Usage::find(), ['usesElement' => $target->id, 'elementTypes' => Entry::class, 'status' => null, 'drafts' => null, 'site' => '*']); // the counts include saved drafts
        check($viaCriteria->count() === ($counts[Entry::class] ?? 0), 'elementTypes works as index criteria');

        // sites: what the site dropdown sets on the index criteria (with allSites, which the field's index always has)
        $siteCounts = $model->getCountsBySite();
        check(array_sum($counts) === $model->getCountFast([]) && max($siteCounts) <= $model->getCountFast([]) && array_sum($siteCounts) >= $model->getCountFast([]), 'the type counts sum up to countFast([]), elements; a site count is at most that (an element in two sites counts in both) (' . json_encode($siteCounts) . ')');
        foreach ($siteCounts as $siteId => $count) {
            $listed = Usage::find()->allSites()->inSites((string)$siteId)->status(null)->drafts(null)->usesElement($target->id)->all();
            check(count($listed) === $count && !array_filter($listed, fn(ElementInterface $element): bool => (int)$element->siteId !== $siteId), "inSites($siteId) lists only that site's $count usages");
        }
        $all = Typecast::configure(Usage::find(), ['usesElement' => $target->id, 'allSites' => true, 'inSites' => null, 'status' => null, 'drafts' => null])->count();
        check($all === $model->getCountFast([]), 'inSites null ("All sites") lists every element once');

        $usages = usagesOf($field, $model, $target);
        $types = $usages['menus'][0] ?? null; // the only dropdown there is: no site dropdown, the field lists the element in the site it is edited in
        $inSite = $model->forTargetSite()->getCountsByType(); // what the field lists: the target in its own site
        if (count($inSite) > 1) {
            $multiType++;
            $options = array_column($types['options'] ?? [], null, 'value');
            check(($types['param'] ?? null) === 'elementTypes' && array_keys($options) === ['', ...array_keys($inSite)], "$target: type dropdown lists the element types that use it (" . implode(', ', array_keys($inSite)) . ')');
            check(array_map(fn(array $option): int => $option['count'], array_slice($options, 1)) === $inSite && $options['']['count'] === count(listOf($usages)['data'] ?? []), "$target: type dropdown shows the count of each type, and of all");
            $narrowed = listOf($usages, token: $options[Entry::class]['token'])['data'] ?? [];
            check(count($narrowed) === $inSite[Entry::class] && count($narrowed) < $options['']['count'], "$target: choosing a type narrows the list to it");
        } else {
            check($types === null, "$target: no type dropdown with a single element type");
        }
        check(count($usages['menus']) <= 1, "$target: no site dropdown: the field lists the element in the site it is edited in");
    }
    check($multiType > 0, 'the asset is used by more than one element type (entries and the admin), so its list has the type dropdown');
    $b = Entry::find()->title('Page B')->one() ?? throw new RuntimeException('B');
    check(usagesOf($field, $b->getFieldValue('relations'), $b)['menus'] === [], 'Page B (entries only): no type dropdown');
    Elements::deleteElement($viaAsset, true);
    flushQueue();
};
