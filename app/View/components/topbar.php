<?php

declare(strict_types=1);

require_once __DIR__ . '/icons.php';

if (!function_exists('ui_render_topbar')) {
    /**
     * Renders the reusable TopActionBar (.ui-topbar).
     *
     * @param array{
     *   menuBtnId?: string,
     *   sidebarId?: string,
     *   search?: array<string, string>|null,
     *   identity?: array<string, string>|null,
     *   actions?: array<int, array<string, string>>
     * } $props
     */
    function ui_render_topbar(array $props): void
    {
        $menuBtnId = (string) ($props['menuBtnId'] ?? 'openSidebarBtn');
        $sidebarId = (string) ($props['sidebarId'] ?? 'appSidebar');
        $search = $props['search'] ?? null;
        $identity = $props['identity'] ?? null;
        $actions = $props['actions'] ?? [];
        ?>
        <header class="ui-topbar">
            <div class="ui-topbar-left">
                <button
                    type="button"
                    id="<?= ui_e($menuBtnId) ?>"
                    class="ui-icon-btn ui-menu-btn ui-interactive"
                    aria-label="Buka menu navigasi"
                    aria-expanded="false"
                    aria-controls="<?= ui_e($sidebarId) ?>"
                >
                    <?= ui_icon('menu') ?>
                </button>

                <?php if (is_array($search)):
                    $formId = (string) ($search['formId'] ?? 'searchForm');
                    $inputId = (string) ($search['inputId'] ?? 'searchInput');
                    $btnId = (string) ($search['buttonId'] ?? 'searchSubmitBtn');
                    $placeholder = (string) ($search['placeholder'] ?? 'Cari lagu, artis, lirik, atau tempel URL YouTube...');
                ?>
                <form id="<?= ui_e($formId) ?>" class="ui-search" role="search">
                    <label for="<?= ui_e($inputId) ?>" class="ui-sr-only">Cari lagu</label>
                    <input
                        id="<?= ui_e($inputId) ?>"
                        class="ui-search-input"
                        type="search"
                        placeholder="<?= ui_e($placeholder) ?>"
                        autocomplete="off"
                    >
                    <button id="<?= ui_e($btnId) ?>" type="submit" class="ui-search-submit ui-interactive" aria-label="Cari">
                        <?= ui_icon('search') ?>
                    </button>
                </form>
                <?php endif; ?>
            </div>

            <div class="ui-topbar-actions">
                <?php if (is_array($identity)):
                    $avatarText = (string) ($identity['avatarText'] ?? 'YT');
                    $name = (string) ($identity['name'] ?? '');
                    $nameId = (string) ($identity['nameId'] ?? '');
                    $statusId = (string) ($identity['statusId'] ?? '');
                    $statusTextId = (string) ($identity['statusTextId'] ?? '');
                    $statusText = (string) ($identity['statusText'] ?? '');
                    $statusVariant = (string) ($identity['statusVariant'] ?? 'teal');
                ?>
                <div class="ui-identity">
                    <span class="ui-avatar" aria-hidden="true"><?= ui_e($avatarText) ?></span>
                    <div class="ui-identity-meta">
                        <span<?= $nameId !== '' ? ' id="' . ui_e($nameId) . '"' : '' ?> class="ui-identity-name"><?= ui_e($name) ?></span>
                        <?php if ($statusText !== '' || $statusId !== ''): ?>
                        <span<?= $statusId !== '' ? ' id="' . ui_e($statusId) . '"' : '' ?> class="ui-badge ui-badge--<?= ui_e($statusVariant) ?>">
                            <span class="ui-badge-dot" aria-hidden="true"></span>
                            <span<?= $statusTextId !== '' ? ' id="' . ui_e($statusTextId) . '"' : '' ?>><?= ui_e($statusText) ?></span>
                        </span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php foreach ($actions as $act):
                    $aHref = (string) ($act['href'] ?? '');
                    $aId = !empty($act['id']) ? ' id="' . ui_e((string) $act['id']) . '"' : '';
                    $aLabel = (string) ($act['label'] ?? '');
                    $aIcon = (string) ($act['icon'] ?? 'settings');
                ?>
                <?php if ($aHref !== ''): ?>
                <a href="<?= ui_e($aHref) ?>"<?= $aId ?> class="ui-icon-btn ui-interactive" aria-label="<?= ui_e($aLabel) ?>" title="<?= ui_e($aLabel) ?>">
                    <?= ui_icon($aIcon) ?>
                </a>
                <?php else: ?>
                <button type="button"<?= $aId ?> class="ui-icon-btn ui-interactive" aria-label="<?= ui_e($aLabel) ?>" title="<?= ui_e($aLabel) ?>">
                    <?= ui_icon($aIcon) ?>
                </button>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </header>
        <?php
    }
}
