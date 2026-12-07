<?php

declare(strict_types=1);

namespace Internetztube\ElementRelations\Elements;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Expressions\FixedOrderExpression;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Actions\ClientAction;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\EmbeddedElementIndex;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Elements\Conditions\UsageCondition;
use Internetztube\ElementRelations\Elements\Queries\UsageQuery;
use Internetztube\ElementRelations\Models\RelationsModel;
use Internetztube\ElementRelations\Services\ExtractorService;
use Override;

use function CraftCms\Cms\t;

/**
 * Virtual element type for "everything that uses element X", regardless of element type.
 *
 * It is abstract on purpose: Craft only restricts a query to `elements.type = <class>` for concrete element classes
 * (see ElementQuery::elementQueryBeforeQuery()), so a UsageQuery spans every element type, and UsageQuery::hydrate()
 * returns each row as its real class (Entry, Asset, Product, ...). Craft's element index therefore works unchanged on
 * top of it: search, sorting, status/drafts menu, pagination, table and card views, chips with edit links.
 *
 * Never instantiated and not registered as an element type (so Craft's search index rebuild, GC etc. ignore it).
 */
abstract class Usage extends Element
{
    /** Table attributes rendered by the plugin via ElementAttributeHtmlResolving (see ElementRelations::boot()) */
    public const ATTR_TYPE = 'elementRelationsType';
    public const ATTR_WHERE = 'elementRelationsWhere';
    public const ATTR_SITE = 'elementRelationsSite';
    public const ATTR_FIELD = 'elementRelationsField';

    /**
     * Filled by UsageQuery::hydrate() for every element it loads: element id => list of
     * ['fieldId' => int|null, 'type' => string, 'disabledIn' => int|null] describing through which field (or feature)
     * that element uses the queried target (empty without a `usesElement` param); `disabledIn` is the disabled nested
     * element (e.g. a Matrix block) the relation is in. Also tells the attribute HTML hook which elements are
     * being rendered in a Usage index. One row per element, the fields of every site it uses the target in.
     * @var array<int, list<array{fieldId: int|null, type: string, disabledIn: int|null}>>
     */
    public static array $via = [];

    /**
     * Filled with $via: the sites each loaded element uses the queried target in, `<elementId>` => `<siteId>` => true.
     * A list spanning every site shows an element once; the Site column names these.
     * @var array<int, array<int, true>>
     */
    public static array $sites = [];

    #[Override]
    public static function displayName(): string
    {
        return t('Element');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('element');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Elements');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('elements');
    }

    #[Override]
    public static function find(): UsageQuery
    {
        return new UsageQuery();
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return true;
    }

    /** Enables the "Drafts" option in the index's status menu. */
    #[Override]
    public static function hasDrafts(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    /**
     * Entry statuses for the index's status menu; UsageQuery applies them to every element type.
     * @return array<string, mixed>
     */
    #[Override]
    public static function statuses(): array
    {
        return Entry::statuses();
    }

    /**
     * Exporting a mixed-type list makes no sense; this hides the index's Export button.
     * @return array{}
     */
    #[Override]
    public static function exporters(string $source): array
    {
        return [];
    }

    /**
     * "Replace…" for the ticked usages, performed in the browser (the wizard, resources/js/cp.js); with an action,
     * Craft's index shows its checkboxes and action bar. Nothing else: Craft's defaults (Edit, Duplicate, Delete) would
     * act on the relating elements themselves.
     * @return list<ClientAction>
     */
    #[Override]
    public static function actions(string $source): array
    {
        return ElementRelations::canReplace() ? [new ClientAction(
            key: ElementRelations::EVENT_REPLACE_USAGES,
            label: t('replace-button', category: 'element-relations'),
            event: ElementRelations::EVENT_REPLACE_USAGES,
        )] : [];
    }

    /** @return list<array{key: string, label: string}> */
    #[Override]
    protected static function defineSources(string $context): array
    {
        return [['key' => '*', 'label' => t('All elements')]];
    }

    /**
     * The plugin's columns, then every column of the element types the list contains (Section and Entry Type when
     * entries use the element, Filename and File Size for assets, Email, …), like Craft's own indexes offer them. A row
     * whose type lacks a column (Section on a product) renders an empty cell, see ElementRelations::boot().
     * @return array<string, array{label: string, icon?: string}>
     */
    #[Override]
    protected static function defineTableAttributes(): array
    {
        $attributes = [
            self::ATTR_TYPE => ['label' => t('field-column-type', category: 'element-relations')],
            self::ATTR_WHERE => ['label' => t('field-column-where', category: 'element-relations')],
            self::ATTR_FIELD => ['label' => t('field-column-field', category: 'element-relations')],
            self::ATTR_SITE => ['label' => t('Site')],
            'status' => ['label' => t('Status')],
            'dateUpdated' => ['label' => t('Date Updated')],
        ];
        foreach (self::listedTypes() as $type) {
            foreach ($type::tableAttributes() as $key => $attribute) {
                // the first type's label wins (Entry Type, then Product Type both as `type`): each row renders its own
                $label = $attribute['label'] ?? null;
                $icon = $attribute['icon'] ?? null;
                if (is_string($label) && !isset($attributes[$key])) {
                    $attributes[$key] = ['label' => $label] + (is_string($icon) ? ['icon' => $icon] : []);
                }
            }
        }
        if (!Edition::isAtLeast(Edition::Team)) { // like Entry: no authors in Solo
            unset($attributes['authors'], $attributes['revisionCreator']);
        }
        return $attributes;
    }

    /**
     * Element types of the list, set by whoever needs them outside a request of the list itself (the wizard, the
     * delete dialog); null = work them out from the request (see listedTypes()).
     * @var list<class-string<ElementInterface>>|null
     */
    public static ?array $listedTypes = null;

    /**
     * Element types of the list: as set in $listedTypes, else those using the element(s) of the request's embedded index (every request of the
     * field's list and of its filters carries the index's token), else every type a list can contain.
     * @return list<class-string<ElementInterface>>
     */
    public static function listedTypes(): array
    {
        if (self::$listedTypes !== null) {
            // registered types only: STOCK_TYPES names the Yii2 adapter's, which may be missing
            return array_values(array_intersect(self::$listedTypes, ElementRelations::elementTypes()));
        }
        $token = request()->input('embeddedIndexToken');
        $targets = is_string($token) ? (array)(EmbeddedElementIndex::fromToken($token)?->getCriteria()['usesElement'] ?? []) : [];
        $ids = array_values(array_filter(array_map(fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $targets)));
        if ($ids) {
            return self::typesUsing($ids);
        }
        $types = [Entry::class, Asset::class, User::class, ...self::ADAPTER_TYPES, 'craft\\commerce\\elements\\Product'];
        foreach (ExtractorService::elementExtractors() as $extractor) {
            array_push($types, ...$extractor::elementTypes());
        }
        return array_values(array_filter(array_unique($types), fn(string $type): bool => in_array($type, ElementRelations::elementTypes(), true)));
    }

    /**
     * The element types using any of these elements (one grouped count query each, all sites).
     * @param list<int> $ids
     * @return list<class-string<ElementInterface>>
     */
    public static function typesUsing(array $ids): array
    {
        $siteId = (int)Sites::getPrimarySite()->id;
        $types = [];
        foreach ($ids as $id) {
            array_push($types, ...(new RelationsModel($id, $siteId))->getElementTypes());
        }
        return array_values(array_unique($types));
    }

    /** @return list<string> */
    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        // no Site column by default: the field lists the element's usages in its own site, which the relating
        // elements are in too, unless a relation crosses sites (the View menu offers the column)
        return [self::ATTR_TYPE, self::ATTR_WHERE, self::ATTR_FIELD, 'dateUpdated'];
    }

    /** Columns of the joined tables a stock sort option may name unqualified (unambiguous across them). */
    private const SORTABLE_COLUMNS = ['title', 'slug', 'uri', 'filename', 'size', 'kind', 'dateModified', 'width', 'height', 'username', 'fullName', 'firstName', 'lastName', 'email', 'lastLoginDate'];

    /** Categories, tags and global sets: Craft 6 has them only through its Yii2 adapter (registered while it is installed). */
    public const ADAPTER_TYPES = ['craft\\elements\\Category', 'craft\\elements\\Tag', 'craft\\elements\\GlobalSet'];

    /** Element types whose stock sort options and filter rules the list takes over (their tables are joined, see UsageQuery). */
    public const STOCK_TYPES = [Entry::class, Asset::class, 'craft\\elements\\Category', 'craft\\elements\\Tag', User::class];

    /**
     * The plugin's sort options, then Craft's own of the element types in the list (Section, Entry Type, Post Date,
     * Filename, File Size, Email, …), as they are: UsageQuery joins their tables, so their expressions resolve.
     * @return list<array<string, mixed>>
     */
    #[Override]
    protected static function defineSortOptions(): array
    {
        $options = [
            ['label' => t('Title'), 'orderBy' => 'title', 'attribute' => 'title'],
            ['label' => t('field-column-type', category: 'element-relations'), 'orderBy' => 'elements.type', 'attribute' => self::ATTR_TYPE],
            ['label' => t('Site'), 'orderBy' => 'elements_sites.siteId', 'attribute' => self::ATTR_SITE],
            ['label' => t('Date Updated'), 'orderBy' => 'elements.dateUpdated', 'attribute' => 'dateUpdated', 'defaultDir' => 'desc'],
            ['label' => t('Date Created'), 'orderBy' => 'elements.dateCreated', 'attribute' => 'dateCreated', 'defaultDir' => 'desc'],
            ['label' => t('ID'), 'orderBy' => 'elements.id', 'attribute' => 'id'],
            ['label' => t('UID'), 'orderBy' => 'elements.uid', 'attribute' => 'uid'],
            // qualified: Commerce products have these columns too
            ['label' => t('Post Date'), 'orderBy' => 'entries.postDate', 'attribute' => 'postDate', 'defaultDir' => 'desc'],
            ['label' => t('Expiry Date'), 'orderBy' => 'entries.expiryDate', 'attribute' => 'expiryDate', 'defaultDir' => 'desc'],
        ];
        $seen = array_fill_keys(array_column($options, 'attribute'), true);
        foreach (array_intersect(self::listedTypes(), self::STOCK_TYPES) as $type) {
            foreach ($type::sortOptions() as $key => $option) {
                // Craft's shorthand: 'slug' => 'Slug'
                $option = is_string($option) ? ['label' => $option, 'orderBy' => $key, 'attribute' => $key] : (array)$option;
                if ($type === 'craft\\elements\\Category' && ($option['attribute'] ?? null) === 'group') {
                    // the Yii2 adapter's Group option wants a Yii connection; the same order, as Craft 6 sorts sections
                    $option['orderBy'] = fn(int $dir): FixedOrderExpression => new FixedOrderExpression('categories.groupId',
                        array_values(DB::table('categorygroups')->orderBy('name', $dir === SORT_DESC ? 'desc' : 'asc')->pluck('id')->all()));
                }
                // a closure (Section, Entry Type: Craft's fixed-order expressions on the joined tables) or a column that
                // resolves on them; `is_callable` would take 'link' for PHP's link()
                $orderBy = $option['orderBy'] ?? null;
                if (!is_string($option['label'] ?? null) || !($orderBy instanceof \Closure || (is_string($orderBy) && in_array($orderBy, self::SORTABLE_COLUMNS, true)))) {
                    continue;
                }
                $attribute = $option['attribute'] ?? (is_string($orderBy) ? $orderBy : null);
                if (!is_string($attribute) || isset($seen[$attribute])) {
                    continue;
                }
                $seen[$attribute] = true;
                // Craft calls a callable `orderBy`, and the column `uri` is also Laravel's uri(): a closure for the column
                if (is_string($orderBy) && is_callable($orderBy)) {
                    $option['orderBy'] = fn(): string => $orderBy;
                }
                $options[] = $option + ['attribute' => $attribute];
            }
        }
        return $options;
    }

    /** The stock filter rules of the element types in the list, on top of Craft's generic ones. */
    #[Override]
    public static function createCondition(): ElementConditionInterface
    {
        return new UsageCondition(static::class);
    }
}
