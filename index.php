<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Bootstrap.php';
require_once __DIR__ . '/app/View/components/head-assets.php';
require_once __DIR__ . '/app/View/components/sidebar.php';
require_once __DIR__ . '/app/View/components/topbar.php';
require_once __DIR__ . '/app/View/components/forms.php';
require_once __DIR__ . '/app/View/components/icons.php';

use App\Bootstrap;
use App\Database;

$db = new Database(Bootstrap::baseDir());
$isHost = Bootstrap::isHostAuthorized($db);

$coverPlaceholder = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='360' height='360'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0%25' stop-color='%23232635'/%3E%3Cstop offset='100%25' stop-color='%2312151f'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect width='360' height='360' fill='url(%23g)'/%3E%3Ctext x='50%25' y='54%25' text-anchor='middle' fill='%236c6e78' font-size='84'%3E%E2%99%AA%3C/text%3E%3C/svg%3E";
$dockPlaceholder = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='48' height='48'%3E%3Crect width='48' height='48' fill='%2323252E'/%3E%3Ctext x='50%25' y='56%25' text-anchor='middle' fill='%239A9EA8' font-size='20'%3E%E2%99%AA%3C/text%3E%3C/svg%3E";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Remote YT Music - LAN Party Queue</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/app.css') ?>">
<?php ui_render_design_system_assets(__DIR__); ?>
    <link rel="stylesheet" href="assets/css/pages/guest-theme.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/pages/guest-theme.css') ?>">
</head>
<body class="ui-app">
    <div class="ui-shell">
        <?php ui_render_sidebar([
            'id' => 'guestSidebar',
            'brandTitle' => 'Remote YT Music',
            'brandHref' => 'index.php',
            'navLabel' => 'Navigasi Tamu',
            'navItems' => [
                ['id' => 'tabSearchBtn', 'label' => 'Cari & Link', 'icon' => 'home', 'dataTab' => 'search', 'active' => true],
                ['id' => 'tabExploreBtn', 'label' => 'Explore YT Music', 'icon' => 'grid', 'dataTab' => 'explore'],
                ['id' => 'tabQueueBtn', 'label' => 'Antrean', 'icon' => 'queue', 'dataTab' => 'queue', 'countId' => 'queueCountBadge', 'count' => '0'],
                ['id' => 'tabActivityBtn', 'label' => 'Aktivitas', 'icon' => 'radio', 'dataTab' => 'activity'],
                ['id' => 'tabRecapBtn', 'label' => 'Recap Sesi', 'icon' => 'chart', 'dataTab' => 'recap'],
            ],
            'group' => [
                'title' => 'Mood Ruangan',
                'icon' => 'playlist',
                'listId' => 'guestMoodShortcuts',
                'items' => [
                    ['label' => 'Untuk Ruangan', 'query' => 'for_you'],
                    ['label' => 'Charts Indonesia', 'query' => 'charts'],
                    ['label' => 'Santai & Chill', 'query' => 'santai'],
                    ['label' => 'Pop Indonesia', 'query' => 'indonesian_pop'],
                ],
            ],
            'footerItems' => [
                [
                    'href' => 'host.php',
                    'icon' => 'switch',
                    'label' => $isHost ? 'Host Player & Panel' : 'Panel Host',
                ],
            ],
        ]); ?>

        <main class="ui-shell-main">
            <!-- TOP ACTION BAR -->
            <header class="ui-topbar">
                <div class="ui-topbar-left">
                    <button
                        type="button"
                        id="openGuestSidebarBtn"
                        class="ui-icon-btn ui-menu-btn ui-interactive"
                        aria-label="Buka menu navigasi"
                        aria-expanded="false"
                        aria-controls="guestSidebar"
                    >
                        <?= ui_icon('menu') ?>
                    </button>

                    <form id="searchForm" class="ui-search" role="search">
                        <label for="searchInput" class="ui-sr-only">Cari lagu, artis, lirik, atau tempel URL YouTube</label>
                        <input
                            id="searchInput"
                            class="ui-search-input"
                            type="search"
                            placeholder="Cari lagu, artis, atau link YouTube..."
                            autocomplete="off"
                        >
                        <button id="searchSubmitBtn" type="submit" class="ui-search-submit ui-interactive" aria-label="Cari lagu">
                            <?= ui_icon('search') ?>
                        </button>
                    </form>
                </div>

                <div class="ui-topbar-actions">
                    <div class="ui-identity">
                        <span class="ui-avatar" aria-hidden="true">YT</span>
                        <div class="ui-identity-meta">
                            <label for="nicknameInput" class="ui-sr-only">Nama kamu</label>
                            <input
                                id="nicknameInput"
                                class="ui-nickname-input"
                                type="text"
                                maxlength="24"
                                placeholder="Nama kamu..."
                                title="Kosongkan untuk memakai nama device otomatis, atau ketik nama kamu"
                            >
                            <div class="ui-status-row">
                                <span id="speakerStatusPill" class="pill online">
                                    <span class="pill-dot"></span>
                                    <span id="speakerStatusText">Menghubungkan...</span>
                                </span>
                                <span id="autoRadioPill" class="pill radio-pill" style="display:none;">Auto-Radio</span>
                            </div>
                        </div>
                    </div>

                    <button type="button" id="topRecapBtn" class="ui-icon-btn ui-interactive" aria-label="Lihat Recap Sesi" title="Recap Sesi">
                        <?= ui_icon('chart') ?>
                    </button>
                    <a href="host.php" class="ui-icon-btn ui-interactive" aria-label="Buka Panel Host" title="<?= $isHost ? 'Host Player & Panel' : 'Panel Host' ?>">
                        <?= ui_icon('settings') ?>
                    </a>
                </div>
            </header>

            <div id="hostOfflineBanner" class="cooldown-banner" style="display:none;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                <span>
                    <strong>Speaker Host belum aktif.</strong> Buka <code>host.php</code> di PC Host agar suara keluar.
                </span>
                <?php ui_render_button([
                    'label' => 'Buka Host Player',
                    'href' => 'host.php',
                    'variant' => 'primary',
                    'size' => 'sm',
                    'style' => 'flex-shrink:0;',
                    'attrs' => ['target' => '_blank'],
                ]); ?>
            </div>

            <div id="cooldownBanner" class="cooldown-banner">
                Tunggu <strong id="cooldownTimer">0.0</strong> detik sebelum tambah lagu lagi.
            </div>

            <!-- HERO COVERFLOW NOW PLAYING -->
            <section class="ui-coverflow" aria-label="Lagu yang sedang diputar">
                <div class="ui-coverflow-track">
                    <div class="ui-coverflow-slide" data-slot="-2" aria-hidden="true">
                        <img id="coverSlotM2" class="ui-coverflow-img" src="<?= $coverPlaceholder ?>" width="360" height="360" referrerpolicy="no-referrer" alt="">
                    </div>
                    <div class="ui-coverflow-slide" data-slot="-1" aria-hidden="true">
                        <img id="coverSlotM1" class="ui-coverflow-img" src="<?= $coverPlaceholder ?>" width="360" height="360" referrerpolicy="no-referrer" alt="">
                    </div>
                    <div class="ui-coverflow-slide" data-slot="0">
                        <img
                            id="nowThumb"
                            class="ui-coverflow-img"
                            src="<?= $coverPlaceholder ?>"
                            width="376"
                            height="390"
                            fetchpriority="high"
                            referrerpolicy="no-referrer"
                            alt="Cover lagu sedang diputar"
                        >
                        <div class="ui-coverflow-overlay">
                            <div class="ui-coverflow-meta">
                                <div class="ui-coverflow-badges">
                                    <span id="nowSourceBadge" class="badge">Standby</span>
                                    <span id="nowStateBadge" class="badge">Siap</span>
                                </div>
                                <h1 id="nowTitle" class="ui-coverflow-title">Belum ada lagu diputar</h1>
                                <p id="nowArtist" class="ui-coverflow-artist">Cari lagu atau tempel link di atas</p>
                            </div>
                            <button
                                id="guestToggleBtn"
                                type="button"
                                class="ui-coverflow-play ui-interactive"
                                style="display:none;"
                                aria-label="Putar atau jeda di Speaker Host"
                                title="Play / Pause"
                            >
                                <span class="ui-icon-play"><?= ui_icon('play') ?></span>
                                <span class="ui-icon-pause"><?= ui_icon('pause') ?></span>
                            </button>
                        </div>
                    </div>
                    <div class="ui-coverflow-slide" data-slot="1" aria-hidden="true">
                        <img id="coverSlotP1" class="ui-coverflow-img" src="<?= $coverPlaceholder ?>" width="360" height="360" referrerpolicy="no-referrer" alt="">
                    </div>
                    <div class="ui-coverflow-slide" data-slot="2" aria-hidden="true">
                        <img id="coverSlotP2" class="ui-coverflow-img" src="<?= $coverPlaceholder ?>" width="360" height="360" referrerpolicy="no-referrer" alt="">
                    </div>
                </div>
            </section>

            <!-- DYNAMIC VIEW STAGE -->
            <div id="guestViewStage" class="ui-view-stage">
                <!-- TAB 1: SEARCH & URL PASTE -->
                <section id="searchSection" class="ui-section">
                    <div class="ui-section-head">
                        <h2 class="ui-section-title">Filter Pencarian</h2>
                        <div class="ui-section-controls">
                            <button type="button" class="ui-pager-btn ui-interactive" data-scroll-target="#searchTypeChips" data-scroll-dir="prev" aria-label="Geser filter ke kiri">
                                <?= ui_icon('chevron-left') ?>
                            </button>
                            <button type="button" class="ui-pager-btn ui-interactive" data-scroll-target="#searchTypeChips" data-scroll-dir="next" aria-label="Geser filter ke kanan">
                                <?= ui_icon('chevron-right') ?>
                            </button>
                        </div>
                    </div>

                    <div id="searchTypeChips" class="chips">
                        <button class="chip active" type="button" data-type="song">Lagu</button>
                        <button class="chip" type="button" data-type="lyrics">Lirik</button>
                        <button class="chip" type="button" data-type="ai">AI DJ</button>
                        <button class="chip" type="button" data-type="video">Video</button>
                        <button class="chip" type="button" data-type="playlist">Playlist</button>
                        <button class="chip" type="button" data-type="all">Semua</button>
                    </div>

                    <div id="searchResults" class="track-list">
                        <div class="empty-box">
                            Ketik judul lagu, artis, atau tempel link YouTube di atas.
                        </div>
                    </div>
                </section>

                <!-- TAB 2: EXPLORE YT MUSIC -->
                <section id="exploreSection" class="ui-section" style="display:none;">
                    <div class="ui-section-head">
                        <h2 class="ui-section-title">Kategori &amp; Mood</h2>
                        <div class="ui-section-controls">
                            <?php ui_render_button([
                                'id' => 'refreshExploreBtn',
                                'label' => 'Muat Ulang',
                                'size' => 'sm',
                            ]); ?>
                            <button type="button" class="ui-pager-btn ui-interactive" data-scroll-target="#exploreMoodChips" data-scroll-dir="prev" aria-label="Geser kategori ke kiri">
                                <?= ui_icon('chevron-left') ?>
                            </button>
                            <button type="button" class="ui-pager-btn ui-interactive" data-scroll-target="#exploreMoodChips" data-scroll-dir="next" aria-label="Geser kategori ke kanan">
                                <?= ui_icon('chevron-right') ?>
                            </button>
                        </div>
                    </div>

                    <div id="exploreMoodChips" class="chips">
                        <button class="chip active" type="button" data-mood="for_you">Untuk Ruangan</button>
                        <button class="chip" type="button" data-mood="charts">Charts ID</button>
                        <button class="chip" type="button" data-mood="indonesian_pop">Pop Indo</button>
                        <button class="chip" type="button" data-mood="indie">Indie</button>
                        <button class="chip" type="button" data-mood="santai">Santai</button>
                        <button class="chip" type="button" data-mood="sedih">Galau</button>
                        <button class="chip" type="button" data-mood="rock_id">Rock Indo</button>
                        <button class="chip" type="button" data-mood="pop">Pop</button>
                        <button class="chip" type="button" data-mood="jpop">J-Pop</button>
                        <button class="chip" type="button" data-mood="kpop">K-Pop</button>
                        <button class="chip" type="button" data-mood="rnb">R&amp;B</button>
                        <button class="chip" type="button" data-mood="pesta">Pesta</button>
                        <button class="chip" type="button" data-mood="dangdut">Dangdut</button>
                    </div>

                    <div id="exploreContainer">
                        <div class="empty-box">Memuat katalog...</div>
                    </div>
                </section>

                <!-- TAB 3: QUEUE -->
                <section id="queueSection" class="ui-section" style="display:none;">
                    <div class="card">
                        <div class="card-title">
                            <span>Request Teman</span>
                            <span id="requestCountText" style="font-size:0.78rem;color:var(--text-muted);">0 lagu</span>
                        </div>
                        <div id="requestList" class="track-list"></div>
                    </div>

                    <div class="card">
                        <div class="card-title">
                            <span>Auto-Radio Berikutnya</span>
                            <span id="autoradioStatusLabel" class="badge badge-radio">Aktif</span>
                        </div>
                        <p style="margin:0 0 12px;font-size:0.84rem;color:var(--text-secondary);">
                            Diputar otomatis saat request teman kosong.
                        </p>
                        <div id="autoradioList" class="track-list"></div>
                    </div>

                    <div class="card">
                        <div class="card-title">
                            <span>Riwayat Putar</span>
                        </div>
                        <div id="historyList" class="track-list"></div>
                    </div>
                </section>

                <!-- TAB 4: ACTIVITY -->
                <section id="activitySection" class="ui-section" style="display:none;">
                    <div class="card">
                        <div class="card-title">
                            <span>Aktivitas Sesi LAN</span>
                            <span style="font-size:0.78rem;color:var(--text-muted);">Live update</span>
                        </div>
                        <div id="activityFeed" class="feed-list"></div>
                    </div>
                </section>

                <!-- TAB 5: RECAP -->
                <section id="recapSection" class="ui-section" style="display:none;">
                    <div id="guestRecapContainer"></div>
                </section>
            </div>
        </main>
    </div>

    <!-- DOCKED BOTTOM PLAYER BAR -->
    <footer id="guestPlayerDock" class="ui-player-dock ui-guest-dock" data-playing="false" aria-label="Status Pemutar Musik">
        <div class="ui-dock-ambient-bar" aria-hidden="true"></div>
        <div class="ui-player-dock-inner">
            <div class="ui-player-track">
                <button type="button" id="dockFocusHeroBtn" class="ui-dock-art-wrap ui-interactive" aria-label="Lihat lagu yang sedang diputar" title="Fokus ke Coverflow">
                    <span class="ui-dock-art-ring" aria-hidden="true"></span>
                    <img
                        id="dockThumb"
                        class="ui-player-thumb"
                        src="<?= $dockPlaceholder ?>"
                        width="48"
                        height="48"
                        referrerpolicy="no-referrer"
                        alt="Cover lagu sedang diputar"
                    >
                </button>
                <div class="ui-player-meta">
                    <div class="ui-dock-title-row">
                        <div id="dockTitle" class="ui-player-title">Belum ada lagu diputar</div>
                        <span class="ui-eq-bars" aria-hidden="true">
                            <i></i><i></i><i></i><i></i><i></i>
                        </span>
                    </div>
                    <div class="ui-dock-sub-row">
                        <span id="dockStatePill" class="ui-dock-state-tag">Standby</span>
                        <span id="dockArtist" class="ui-player-artist">Pilih lagu untuk mulai</span>
                    </div>
                </div>
            </div>

            <div class="ui-player-center">
                <div class="ui-player-transport">
                    <button
                        type="button"
                        id="dockPlayPauseBtn"
                        class="ui-play-primary ui-dock-play-btn ui-interactive"
                        aria-label="Putar atau jeda lagu"
                        title="Play / Pause (Spasi)"
                    >
                        <span class="ui-dock-play-ring" aria-hidden="true"></span>
                        <span class="ui-icon-play"><?= ui_icon('play') ?></span>
                        <span class="ui-icon-pause"><?= ui_icon('pause') ?></span>
                    </button>
                    <button
                        type="button"
                        id="dockNextBtn"
                        class="ui-transport-btn ui-interactive"
                        aria-label="Skip ke lagu berikutnya"
                        title="Skip Lagu"
                        disabled
                    >
                        <?= ui_icon('next') ?>
                    </button>
                </div>

                <div class="ui-scrubber-wrap">
                    <div class="ui-dock-progress" aria-hidden="true">
                        <div id="nowProgressFill" class="ui-dock-progress-fill"></div>
                    </div>
                    <div class="ui-scrubber-times">
                        <span id="nowElapsed">0:00</span>
                        <span id="nowDuration">0:00</span>
                    </div>
                </div>
            </div>

            <div class="ui-player-utils">
                <button id="guestLyricsBtn" class="ui-dock-action-btn ui-interactive" type="button" disabled>
                    <?= ui_icon('lyrics') ?>
                    <span>Lirik</span>
                </button>
                <button id="voteSkipBtn" class="ui-dock-action-btn ui-dock-action-btn--danger ui-interactive" type="button" disabled>
                    Vote Skip (0/2)
                </button>
            </div>
        </div>
    </footer>

    <!-- PLAYLIST PREVIEW MODAL -->
    <div id="playlistModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="plModalTitle">
        <div class="modal-card">
            <div class="card-title">
                <span id="plModalTitle">Preview Playlist</span>
                <?php ui_render_button([
                    'id' => 'closePlModalBtn',
                    'label' => 'Tutup',
                    'size' => 'sm',
                ]); ?>
            </div>
            <div id="plModalMeta" style="font-size:0.82rem;color:var(--text-secondary);margin-bottom:12px;"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
                <?php ui_render_button([
                    'id' => 'plSelectAllBtn',
                    'label' => 'Pilih Semua',
                    'size' => 'sm',
                ]); ?>
                <?php ui_render_button([
                    'id' => 'plEnqueueSelectedBtn',
                    'label' => 'Tambah ke Antrean',
                    'variant' => 'primary',
                    'size' => 'sm',
                ]); ?>
            </div>
            <div id="plModalList" class="track-list"></div>
        </div>
    </div>

    <div id="toast" class="toast"></div>
    <script src="assets/js/queue-dnd.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/queue-dnd.js') ?>"></script>
    <script src="assets/js/lyrics.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/lyrics.js') ?>"></script>
    <script src="assets/js/recap-story-export.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/recap-story-export.js') ?>"></script>
    <script src="assets/js/recap.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/recap.js') ?>"></script>
    <script src="assets/js/guest.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/guest.js') ?>"></script>
    <script src="assets/js/guest-shell.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/guest-shell.js') ?>"></script>
</body>
</html>
