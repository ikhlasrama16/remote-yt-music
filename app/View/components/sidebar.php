<?php

declare(strict_types=1);

require_once __DIR__ . '/icons.php';

if (!function_exists('ui_render_sidebar')) {
    /**
     * Renders the reusable floating AppSidebar (.ui-sidebar).
     *
     * @param array{
     *   id?: string,
     *   brandTitle?: string,
     *   brandHref?: string,
     *   navLabel?: string,
     *   navItems?: array<int, array<string, mixed>>,
     *   group?: array<string, mixed>|null,
     *   footerItems?: array<int, array<string, mixed>>
     * } $props
     */
    function ui_render_sidebar(array $props): void
    {
        $sidebarId = (string) ($props['id'] ?? 'appSidebar');
        $brandTitle = (string) ($props['brandTitle'] ?? 'Remote YT Music');
        $brandHref = (string) ($props['brandHref'] ?? 'index.php');
        $navLabel = (string) ($props['navLabel'] ?? 'Navigasi Utama');
        $navItems = $props['navItems'] ?? [];
        $group = $props['group'] ?? null;
        $footerItems = $props['footerItems'] ?? [];
        ?>
        <aside id="<?= ui_e($sidebarId) ?>" class="ui-shell-sidebar" data-open="false" aria-label="<?= ui_e($navLabel) ?>">
            <nav class="ui-sidebar">
                <div class="ui-sidebar-header">
                    <a href="<?= ui_e($brandHref) ?>" class="ui-brand">
                        <span class="ui-brand-mark"><?= ui_icon('brand') ?></span>
                        <span><?= ui_e($brandTitle) ?></span>
                    </a>
                    <button type="button" class="ui-icon-btn ui-icon-btn--ghost ui-sidebar-close ui-interactive" data-drawer-close aria-label="Tutup menu navigasi">
                        <?= ui_icon('close') ?>
                    </button>
                </div>

                <?php if ($navItems !== []): ?>
                <ul class="ui-nav-list" role="list">
                    <?php foreach ($navItems as $item):
                        $isActive = !empty($item['active']);
                        $href = isset($item['href']) ? (string) $item['href'] : '';
                        $idAttr = !empty($item['id']) ? ' id="' . ui_e((string) $item['id']) . '"' : '';
                        $tabAttr = !empty($item['dataTab']) ? ' data-tab="' . ui_e((string) $item['dataTab']) . '"' : '';
                        $iconName = (string) ($item['icon'] ?? 'home');
                        $label = (string) ($item['label'] ?? '');
                        $countId = !empty($item['countId']) ? (string) $item['countId'] : '';
                        $countVal = isset($item['count']) ? (string) $item['count'] : '';
                        $activeCls = $isActive ? ' active' : '';
                    ?>
                    <li>
                        <?php if ($href !== ''): ?>
                        <a href="<?= ui_e($href) ?>"<?= $idAttr ?> class="ui-nav-item ui-interactive<?= $activeCls ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
                            <?= ui_icon($iconName, 'ui-nav-icon') ?>
                            <span class="ui-nav-label"><?= ui_e($label) ?></span>
                            <?php if ($countId !== '' || $countVal !== ''): ?>
                            <span<?= $countId !== '' ? ' id="' . ui_e($countId) . '"' : '' ?> class="ui-nav-count"><?= ui_e($countVal) ?></span>
                            <?php endif; ?>
                        </a>
                        <?php else: ?>
                        <button type="button"<?= $idAttr . $tabAttr ?> class="ui-nav-item ui-interactive<?= $activeCls ?>" aria-pressed="<?= $isActive ? 'true' : 'false' ?>">
                            <?= ui_icon($iconName, 'ui-nav-icon') ?>
                            <span class="ui-nav-label"><?= ui_e($label) ?></span>
                            <?php if ($countId !== '' || $countVal !== ''): ?>
                            <span<?= $countId !== '' ? ' id="' . ui_e($countId) . '"' : '' ?> class="ui-nav-count"><?= ui_e($countVal) ?></span>
                            <?php endif; ?>
                        </button>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>

                <?php if (is_array($group) && !empty($group['title'])):
                    $groupId = (string) ($group['listId'] ?? 'sidebarGroupList');
                    $groupItems = $group['items'] ?? [];
                ?>
                <div class="ui-sidebar-group">
                    <button type="button" class="ui-sidebar-group-toggle ui-interactive" aria-expanded="true" aria-controls="<?= ui_e($groupId) ?>" data-collapse-target="<?= ui_e($groupId) ?>">
                        <?= ui_icon((string) ($group['icon'] ?? 'playlist'), 'ui-nav-icon') ?>
                        <span class="ui-nav-label"><?= ui_e((string) $group['title']) ?></span>
                        <?= ui_icon('chevron-up', 'ui-sidebar-chevron') ?>
                    </button>
                    <ul id="<?= ui_e($groupId) ?>" class="ui-sidebar-sublist" role="list">
                        <?php foreach ($groupItems as $sub):
                            $subLabel = (string) ($sub['label'] ?? '');
                            $subQuery = (string) ($sub['query'] ?? '');
                            $subThumb = (string) ($sub['thumb'] ?? '');
                        ?>
                        <li>
                            <button type="button" class="ui-sidebar-subitem ui-interactive"<?= $subQuery !== '' ? ' data-quick-query="' . ui_e($subQuery) . '"' : '' ?>>
                                <?php if ($subThumb !== ''): ?>
                                <img src="<?= ui_e($subThumb) ?>" alt="" width="30" height="30" class="ui-sidebar-thumb" loading="lazy">
                                <?php endif; ?>
                                <span class="ui-nav-label"><?= ui_e($subLabel) ?></span>
                            </button>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($footerItems !== []): ?>
                <div class="ui-sidebar-footer">
                    <?php foreach ($footerItems as $fItem):
                        $fHref = (string) ($fItem['href'] ?? '');
                        $fId = !empty($fItem['id']) ? ' id="' . ui_e((string) $fItem['id']) . '"' : '';
                        $fIcon = (string) ($fItem['icon'] ?? 'switch');
                        $fLabel = (string) ($fItem['label'] ?? '');
                    ?>
                    <?php if ($fHref !== ''): ?>
                    <a href="<?= ui_e($fHref) ?>"<?= $fId ?> class="ui-nav-item ui-interactive">
                        <?= ui_icon($fIcon, 'ui-nav-icon') ?>
                        <span class="ui-nav-label"><?= ui_e($fLabel) ?></span>
                    </a>
                    <?php else: ?>
                    <button type="button"<?= $fId ?> class="ui-nav-item ui-interactive">
                        <?= ui_icon($fIcon, 'ui-nav-icon') ?>
                        <span class="ui-nav-label"><?= ui_e($fLabel) ?></span>
                    </button>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </nav>
        </aside>
        <div id="<?= ui_e($sidebarId) ?>Backdrop" class="ui-drawer-backdrop" data-open="false" aria-hidden="true"></div>
        <?php
    }
}
