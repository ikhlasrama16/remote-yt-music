<?php

declare(strict_types=1);

require_once __DIR__ . '/icons.php';

if (!function_exists('ui_attrs')) {
    /**
     * Serializes an associative array of HTML attributes safely.
     *
     * @param array<string, mixed> $attrs
     */
    function ui_attrs(array $attrs): string
    {
        $out = [];
        foreach ($attrs as $key => $val) {
            if ($val === null || $val === false) {
                continue;
            }
            if ($val === true) {
                $out[] = ui_e((string) $key);
                continue;
            }
            $out[] = ui_e((string) $key) . '="' . ui_e((string) $val) . '"';
        }
        return $out === [] ? '' : ' ' . implode(' ', $out);
    }
}

if (!function_exists('ui_render_input')) {
    /**
     * Renders a global form input field (.ui-field + .ui-input).
     *
     * @param array{
     *   id: string,
     *   label: string,
     *   type?: string,
     *   value?: string|int,
     *   placeholder?: string,
     *   hint?: string,
     *   srOnlyLabel?: bool,
     *   required?: bool,
     *   readonly?: bool,
     *   disabled?: bool,
     *   min?: int|string,
     *   max?: int|string,
     *   maxlength?: int|string,
     *   autocomplete?: string,
     *   class?: string,
     *   wrapperClass?: string,
     *   wrapperStyle?: string,
     *   inputStyle?: string,
     *   attrs?: array<string, mixed>
     * } $props
     */
    function ui_render_input(array $props): void
    {
        $id = (string) $props['id'];
        $label = (string) $props['label'];
        $type = (string) ($props['type'] ?? 'text');
        $srOnlyLabel = !empty($props['srOnlyLabel']);
        $hint = (string) ($props['hint'] ?? '');
        $wrapperCls = trim('ui-field ' . (string) ($props['wrapperClass'] ?? ''));
        $wrapperStyle = (string) ($props['wrapperStyle'] ?? '');
        $inputCls = trim('ui-input ' . (string) ($props['class'] ?? ''));

        $inputAttrs = array_merge([
            'id' => $id,
            'class' => $inputCls,
            'type' => $type,
            'value' => isset($props['value']) ? (string) $props['value'] : null,
            'placeholder' => $props['placeholder'] ?? null,
            'required' => !empty($props['required']),
            'readonly' => !empty($props['readonly']),
            'disabled' => !empty($props['disabled']),
            'min' => $props['min'] ?? null,
            'max' => $props['max'] ?? null,
            'maxlength' => $props['maxlength'] ?? null,
            'autocomplete' => $props['autocomplete'] ?? null,
            'style' => $props['inputStyle'] ?? null,
        ], $props['attrs'] ?? []);
        ?>
        <div class="<?= ui_e($wrapperCls) ?>"<?= $wrapperStyle !== '' ? ' style="' . ui_e($wrapperStyle) . '"' : '' ?>>
            <?php if ($srOnlyLabel): ?>
                <label for="<?= ui_e($id) ?>" class="ui-sr-only"><?= ui_e($label) ?></label>
            <?php else: ?>
                <label for="<?= ui_e($id) ?>" class="ui-field-label">
                    <span><?= ui_e($label) ?></span>
                    <?php if ($hint !== ''): ?>
                        <span class="ui-field-hint"><?= ui_e($hint) ?></span>
                    <?php endif; ?>
                </label>
            <?php endif; ?>
            <input<?= ui_attrs($inputAttrs) ?>>
        </div>
        <?php
    }
}

if (!function_exists('ui_render_select')) {
    /**
     * Renders a global select field (.ui-field + .ui-select-wrap + .ui-select).
     *
     * @param array{
     *   id: string,
     *   label: string,
     *   options: array<int, array{value: string, label: string, selected?: bool, id?: string, style?: string, data?: array<string, string>}>,
     *   hint?: string,
     *   srOnlyLabel?: bool,
     *   disabled?: bool,
     *   class?: string,
     *   wrapperClass?: string,
     *   attrs?: array<string, mixed>
     * } $props
     */
    function ui_render_select(array $props): void
    {
        $id = (string) $props['id'];
        $label = (string) $props['label'];
        $options = $props['options'] ?? [];
        $hint = (string) ($props['hint'] ?? '');
        $srOnlyLabel = !empty($props['srOnlyLabel']);
        $wrapperCls = trim('ui-field ' . (string) ($props['wrapperClass'] ?? ''));
        $selectCls = trim('ui-select ' . (string) ($props['class'] ?? ''));

        $selectAttrs = array_merge([
            'id' => $id,
            'class' => $selectCls,
            'disabled' => !empty($props['disabled']),
        ], $props['attrs'] ?? []);
        ?>
        <div class="<?= ui_e($wrapperCls) ?>">
            <?php if ($srOnlyLabel): ?>
                <label for="<?= ui_e($id) ?>" class="ui-sr-only"><?= ui_e($label) ?></label>
            <?php else: ?>
                <label for="<?= ui_e($id) ?>" class="ui-field-label">
                    <span><?= ui_e($label) ?></span>
                    <?php if ($hint !== ''): ?>
                        <span class="ui-field-hint"><?= ui_e($hint) ?></span>
                    <?php endif; ?>
                </label>
            <?php endif; ?>
            <div class="ui-select-wrap">
                <select<?= ui_attrs($selectAttrs) ?>>
                    <?php foreach ($options as $opt):
                        $optAttrs = [
                            'value' => (string) ($opt['value'] ?? ''),
                            'id' => $opt['id'] ?? null,
                            'style' => $opt['style'] ?? null,
                            'selected' => !empty($opt['selected']),
                        ];
                        if (!empty($opt['data']) && is_array($opt['data'])) {
                            foreach ($opt['data'] as $dKey => $dVal) {
                                $optAttrs['data-' . $dKey] = (string) $dVal;
                            }
                        }
                    ?>
                        <option<?= ui_attrs($optAttrs) ?>><?= ui_e((string) ($opt['label'] ?? '')) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= ui_icon('chevron-up', 'ui-select-chevron') ?>
            </div>
        </div>
        <?php
    }
}

if (!function_exists('ui_render_range')) {
    /**
     * Renders a global range slider field (.ui-field + .ui-range).
     *
     * @param array{
     *   id: string,
     *   label: string,
     *   valueId?: string,
     *   valueText?: string,
     *   min?: int|string,
     *   max?: int|string,
     *   step?: int|string,
     *   value?: int|string,
     *   class?: string,
     *   wrapperClass?: string
     * } $props
     */
    function ui_render_range(array $props): void
    {
        $id = (string) $props['id'];
        $label = (string) $props['label'];
        $valueId = (string) ($props['valueId'] ?? '');
        $valueText = (string) ($props['valueText'] ?? '');
        $wrapperCls = trim('ui-field ' . (string) ($props['wrapperClass'] ?? ''));
        $rangeCls = trim('ui-range ' . (string) ($props['class'] ?? ''));

        $rangeAttrs = [
            'id' => $id,
            'class' => $rangeCls,
            'type' => 'range',
            'min' => (string) ($props['min'] ?? 0),
            'max' => (string) ($props['max'] ?? 100),
            'step' => isset($props['step']) ? (string) $props['step'] : null,
            'value' => (string) ($props['value'] ?? 0),
        ];
        ?>
        <div class="<?= ui_e($wrapperCls) ?>">
            <label for="<?= ui_e($id) ?>" class="ui-field-label">
                <span><?= ui_e($label) ?></span>
                <?php if ($valueId !== '' || $valueText !== ''): ?>
                    <span<?= $valueId !== '' ? ' id="' . ui_e($valueId) . '"' : '' ?> class="ui-field-value"><?= ui_e($valueText) ?></span>
                <?php endif; ?>
            </label>
            <input<?= ui_attrs($rangeAttrs) ?>>
        </div>
        <?php
    }
}

if (!function_exists('ui_render_checkbox')) {
    /**
     * Renders a global checkbox control (.ui-checkbox).
     *
     * @param array{
     *   id: string,
     *   label: string,
     *   checked?: bool,
     *   disabled?: bool,
     *   class?: string
     * } $props
     */
    function ui_render_checkbox(array $props): void
    {
        $id = (string) $props['id'];
        $label = (string) $props['label'];
        $labelCls = trim('ui-checkbox ' . (string) ($props['class'] ?? ''));
        $inputAttrs = [
            'id' => $id,
            'type' => 'checkbox',
            'checked' => !empty($props['checked']),
            'disabled' => !empty($props['disabled']),
        ];
        ?>
        <label for="<?= ui_e($id) ?>" class="<?= ui_e($labelCls) ?>">
            <input<?= ui_attrs($inputAttrs) ?>>
            <span><?= ui_e($label) ?></span>
        </label>
        <?php
    }
}

if (!function_exists('ui_render_button')) {
    /**
     * Renders a global button or link button (.ui-btn).
     *
     * @param array{
     *   label: string,
     *   id?: string,
     *   href?: string,
     *   type?: string,
     *   variant?: string,
     *   size?: string,
     *   icon?: string,
     *   disabled?: bool,
     *   title?: string,
     *   class?: string,
     *   style?: string,
     *   attrs?: array<string, mixed>
     * } $props
     */
    function ui_render_button(array $props): void
    {
        $label = (string) $props['label'];
        $href = (string) ($props['href'] ?? '');
        $variant = (string) ($props['variant'] ?? 'secondary');
        $size = (string) ($props['size'] ?? 'md');
        $icon = (string) ($props['icon'] ?? '');

        $classes = ['ui-btn', 'ui-interactive'];
        if ($variant !== '' && $variant !== 'secondary') {
            $classes[] = 'ui-btn--' . $variant;
        }
        if ($size === 'sm') {
            $classes[] = 'ui-btn--sm';
        }
        if (!empty($props['class'])) {
            $classes[] = (string) $props['class'];
        }

        $commonAttrs = array_merge([
            'id' => $props['id'] ?? null,
            'class' => implode(' ', $classes),
            'title' => $props['title'] ?? null,
            'style' => $props['style'] ?? null,
        ], $props['attrs'] ?? []);

        if ($href !== '') {
            $commonAttrs['href'] = $href;
            ?>
            <a<?= ui_attrs($commonAttrs) ?>>
                <?php if ($icon !== ''): ?><?= ui_icon($icon) ?><?php endif; ?>
                <span><?= ui_e($label) ?></span>
            </a>
            <?php
            return;
        }

        $commonAttrs['type'] = (string) ($props['type'] ?? 'button');
        $commonAttrs['disabled'] = !empty($props['disabled']);
        ?>
        <button<?= ui_attrs($commonAttrs) ?>>
            <?php if ($icon !== ''): ?><?= ui_icon($icon) ?><?php endif; ?>
            <span><?= ui_e($label) ?></span>
        </button>
        <?php
    }
}
