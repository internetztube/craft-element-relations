<?php

declare(strict_types=1);

namespace Internetztube\ElementRelations\Ui;

use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use Override;

/**
 * The field's input: where the element is used. In the control panel it is drawn by the plugin's Vue component
 * `element-relations:usages` (resources/js/cp.js): Craft's own embedded element index over the usages, the type
 * dropdown above it, and the HTML around it (plugin settings that use the element, other sites, hints). Where a
 * screen is not drawn with Vue, the same without the list: its place says how many elements use it.
 * The field stores nothing, so the control never emits a value.
 *
 * @phpstan-type Menu array{param: string, label: string, options: list<array{value: string, label: string, count: int, token: string}>}
 * @phpstan-type Props array{html: string, fallbackHtml: string, index: array{token: string, elementType: string, storageKey: string}|null, menus: list<Menu>, fromId: int|null, siteId: int|null}
 */
class UsagesControl extends Control
{
    /** @var Props */
    private array $props = ['html' => '', 'fallbackHtml' => '', 'index' => null, 'menus' => [], 'fromId' => null, 'siteId' => null];

    /**
     * What ElementRelationsField::usages() worked out for the element.
     * @param Props $props
     */
    public function usages(array $props): static
    {
        $this->props = $props;
        return $this;
    }

    /** @param array<string, mixed> $attributes */
    #[Override]
    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        $fallback = $control->props['fallbackHtml'] ?? '';
        $html = $control->props['html'] ?? '';
        return (is_string($fallback) ? $fallback : '') . (is_string($html) ? $html : '');
    }

    #[Override]
    public function component(): string
    {
        return 'element-relations:usages';
    }

    /** @return Props */
    #[Override]
    public function props(mixed $value = null): array
    {
        return $this->props;
    }
}
