<?php

declare(strict_types=1);

require_once __DIR__ . '/icons.php';

if (!function_exists('ui_render_player_dock')) {
    /**
     * Renders the reusable fixed BottomPlayerBar (.ui-player-dock).
     * Accepts explicit element IDs so guest.js and host.js retain full DOM bindings.
     *
     * @param array{
     *   dockId?: string,
     *   thumbId?: string,
     *   titleId?: string,
     *   artistId?: string,
     *   defaultTitle?: string,
     *   defaultArtist?: string,
     *   prevId?: string|null,
     *   playId?: string|null,
     *   nextId?: string|null,
     *   scrubberId?: string|null,
     *   elapsedId?: string|null,
     *   durationId?: string|null,
     *   utils?: array<int, array<string, mixed>>
     * } $props
     */
    function ui_render_player_dock(array $props): void
    {
        $dockId = (string) ($props['dockId'] ?? 'playerDock');
        $thumbId = (string) ($props['thumbId'] ?? 'dockThumb');
        $titleId = (string) ($props['titleId'] ?? 'dockTitle');
        $artistId = (string) ($props['artistId'] ?? 'dockArtist');
        $defaultTitle = (string) ($props['defaultTitle'] ?? 'Belum ada lagu diputar');
        $defaultArtist = (string) ($props['defaultArtist'] ?? 'Tambahkan lagu ke antrean untuk memulai');
        $prevId = $props['prevId'] ?? null;
        $playId = $props['playId'] ?? null;
        $nextId = $props['nextId'] ?? null;
        $scrubberId = $props['scrubberId'] ?? null;
        $elapsedId = $props['elapsedId'] ?? null;
        $durationId = $props['durationId'] ?? null;
        $utils = $props['utils'] ?? [];
        $placeholderSvg = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='48' height='48'%3E%3Crect width='48' height='48' fill='%2323252E'/%3E%3Ctext x='50%25' y='56%25' text-anchor='middle' fill='%239A9EA8' font-size='20'%3E%E2%99%AA%3C/text%3E%3C/svg%3E";
        ?>
        <footer id="<?= ui_e($dockId) ?>" class="ui-player-dock" aria-label="Pemutar Musik">
            <div class="ui-player-dock-inner">
                <div class="ui-player-track">
                    <img
                        id="<?= ui_e($thumbId) ?>"
                        class="ui-player-thumb"
                        src="<?= $placeholderSvg ?>"
                        width="48"
                        height="48"
                        referrerpolicy="no-referrer"
                        alt="Cover lagu sedang diputar"
                    >
                    <div class="ui-player-meta">
                        <div id="<?= ui_e($titleId) ?>" class="ui-player-title"><?= ui_e($defaultTitle) ?></div>
                        <div id="<?= ui_e($artistId) ?>" class="ui-player-artist"><?= ui_e($defaultArtist) ?></div>
                    </div>
                </div>

                <div class="ui-player-center">
                    <div class="ui-player-transport">
                        <?php if ($prevId !== null): ?>
                        <button type="button" id="<?= ui_e((string) $prevId) ?>" class="ui-transport-btn ui-interactive" aria-label="Lagu sebelumnya">
                            <?= ui_icon('prev') ?>
                        </button>
                        <?php endif; ?>

                        <?php if ($playId !== null): ?>
                        <button type="button" id="<?= ui_e((string) $playId) ?>" class="ui-play-primary ui-interactive" aria-label="Putar atau jeda">
                            <?= ui_icon('play') ?>
                        </button>
                        <?php endif; ?>

                        <?php if ($nextId !== null): ?>
                        <button type="button" id="<?= ui_e((string) $nextId) ?>" class="ui-transport-btn ui-interactive" aria-label="Lagu berikutnya">
                            <?= ui_icon('next') ?>
                        </button>
                        <?php endif; ?>
                    </div>

                    <?php if ($scrubberId !== null): ?>
                    <div class="ui-scrubber-wrap">
                        <label for="<?= ui_e((string) $scrubberId) ?>" class="ui-sr-only">Posisi pemutaran lagu</label>
                        <input
                            id="<?= ui_e((string) $scrubberId) ?>"
                            class="ui-scrubber"
                            type="range"
                            min="0"
                            max="100"
                            value="0"
                            step="1"
                        >
                        <div class="ui-scrubber-times">
                            <span<?= $elapsedId !== null ? ' id="' . ui_e((string) $elapsedId) . '"' : '' ?>>0:00</span>
                            <span<?= $durationId !== null ? ' id="' . ui_e((string) $durationId) . '"' : '' ?>>0:00</span>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="ui-player-utils">
                    <?php foreach ($utils as $util):
                        $uId = !empty($util['id']) ? ' id="' . ui_e((string) $util['id']) . '"' : '';
                        $uLabel = (string) ($util['label'] ?? '');
                        $uIcon = (string) ($util['icon'] ?? 'volume');
                        $uDisabled = !empty($util['disabled']) ? ' disabled' : '';
                    ?>
                    <button type="button"<?= $uId . $uDisabled ?> class="ui-util-btn ui-interactive" aria-label="<?= ui_e($uLabel) ?>" title="<?= ui_e($uLabel) ?>">
                        <?= ui_icon($uIcon) ?>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </footer>
        <?php
    }
}
