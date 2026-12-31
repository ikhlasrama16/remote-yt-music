<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Bootstrap.php';
require_once __DIR__ . '/app/View/components/head-assets.php';
require_once __DIR__ . '/app/View/components/sidebar.php';
require_once __DIR__ . '/app/View/components/forms.php';
require_once __DIR__ . '/app/View/components/icons.php';

use App\Bootstrap;
use App\Database;
use App\NetworkHelper;

$db = new Database(Bootstrap::baseDir());
$isAuthorized = Bootstrap::isHostAuthorized($db);
$hasHostPin = $db->getRawSetting('host_pin_hash', '') !== '';
$hostSettings = $db->getSettings();
$lanUrls = NetworkHelper::getLanUrls('/remote-yt-music/', (string)($hostSettings['mdns_hostname'] ?? NetworkHelper::DEFAULT_HOSTNAME));
$dockPlaceholder = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='48' height='48'%3E%3Crect width='48' height='48' fill='%2323252E'/%3E%3Ctext x='50%25' y='56%25' text-anchor='middle' fill='%239A9EA8' font-size='20'%3E%E2%99%AA%3C/text%3E%3C/svg%3E";

$lanSelectOptions = [];
foreach ($lanUrls as $item) {
    $kind = (string) ($item['kind'] ?? 'ip');
    $labelText = $kind === 'mdns'
        ? ($item['adapter'] . ' - ' . $item['ip'])
        : ($item['adapter'] . ' - ' . $item['ip'] . (!empty($item['virtual']) ? ' (Virtual)' : ''));
    $lanSelectOptions[] = [
        'value' => (string) $item['url'],
        'label' => $labelText,
        'data' => ['kind' => $kind],
    ];
}
if ($lanSelectOptions === []) {
    $lanSelectOptions[] = [
        'value' => 'http://localhost:8080/index.php',
        'label' => 'http://localhost:8080/index.php',
    ];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Host Speaker &amp; Panel - Remote YT Music</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/app.css') ?>">
<?php ui_render_design_system_assets(__DIR__); ?>
    <link rel="stylesheet" href="assets/css/pages/host-theme.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/pages/host-theme.css') ?>">
</head>
<body class="ui-app ui-host-app">
    <?php if (!$isAuthorized): ?>
        <main class="ui-host-auth-wrap">
            <section class="card ui-host-auth-card" aria-labelledby="hostAuthHeading">
                <h1 id="hostAuthHeading" class="ui-host-title" style="font-size:1.35rem;margin-bottom:8px;">Akses Host</h1>
                <p style="color:var(--text-secondary);font-size:0.9rem;line-height:1.5;margin:0;">
                    Otomatis terbuka di PC Host. Dari perangkat lain, masukkan PIN Host.
                </p>
                <?php if ($hasHostPin): ?>
                    <form id="hostPinForm" style="display:flex;flex-direction:column;gap:12px;margin-top:18px;text-align:left;">
                        <?php ui_render_input([
                            'id' => 'hostPinInput',
                            'label' => 'Host PIN',
                            'type' => 'password',
                            'placeholder' => 'Masukkan Host PIN...',
                            'autocomplete' => 'current-password',
                            'required' => true,
                        ]); ?>
                        <?php ui_render_button([
                            'label' => 'Buka Panel Host',
                            'type' => 'submit',
                            'variant' => 'primary',
                        ]); ?>
                    </form>
                    <div id="hostAuthError" class="ui-host-auth-error" role="alert"></div>
                    <script>
                        document.getElementById('hostPinForm').addEventListener('submit', async function (e) {
                            e.preventDefault();
                            var errEl = document.getElementById('hostAuthError');
                            errEl.style.display = 'none';
                            var pin = document.getElementById('hostPinInput').value;
                            var res = await fetch('api.php?action=host_auth', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ pin: pin })
                            });
                            var data = await res.json();
                            if (data.ok) {
                                location.reload();
                            } else {
                                errEl.textContent = data.error || 'PIN salah. Coba periksa kembali.';
                                errEl.style.display = 'block';
                            }
                        });
                    </script>
                <?php endif; ?>
                <div style="margin-top:18px;">
                    <?php ui_render_button([
                        'label' => 'Kembali ke Halaman Tamu',
                        'href' => 'index.php',
                    ]); ?>
                </div>
            </section>
        </main>
    <?php else: ?>
        <div class="ui-shell">
            <?php ui_render_sidebar([
                'id' => 'hostSidebar',
                'brandTitle' => 'Remote YT Music',
                'brandHref' => 'host.php',
                'navLabel' => 'Navigasi Panel Host',
                'navItems' => [
                    ['href' => '#sec-speaker', 'label' => 'Speaker & Kontrol', 'icon' => 'home', 'active' => true],
                    ['href' => '#sec-queue', 'label' => 'Kelola Antrean', 'icon' => 'queue', 'countId' => 'hostSidebarQueueCount', 'count' => '0'],
                    ['href' => '#sec-lan', 'label' => 'QR LAN & Radio', 'icon' => 'qr'],
                    ['href' => '#sec-ban', 'label' => 'Daftar Ban', 'icon' => 'ban'],
                    ['href' => '#sec-settings', 'label' => 'Pengaturan Tamu', 'icon' => 'settings'],
                    ['href' => '#sec-engine', 'label' => 'Engine & Aktivitas', 'icon' => 'radio'],
                ],
                'footerItems' => [
                    [
                        'id' => 'sidebarRecapBtn',
                        'icon' => 'chart',
                        'label' => 'Recap Ruangan',
                    ],
                    [
                        'href' => 'index.php',
                        'icon' => 'switch',
                        'label' => 'Buka Halaman Tamu',
                    ],
                ],
            ]); ?>

            <main class="ui-shell-main">
                <!-- TOP ACTION BAR -->
                <header class="ui-topbar">
                    <div class="ui-topbar-left">
                        <button
                            type="button"
                            id="openHostSidebarBtn"
                            class="ui-icon-btn ui-menu-btn ui-interactive"
                            aria-label="Buka menu navigasi"
                            aria-expanded="false"
                            aria-controls="hostSidebar"
                        >
                            <?= ui_icon('menu') ?>
                        </button>

                        <div class="ui-host-heading">
                            <h1 class="ui-host-title">Panel Host</h1>
                            <p class="ui-host-subtitle">Speaker PC, antrean, dan QR LAN</p>
                        </div>
                    </div>

                    <div class="ui-host-topbar-actions">
                        <div id="serviceStatusPill" class="pill" role="status" aria-live="polite">
                            <span class="pill-dot" aria-hidden="true"></span>
                            <span id="serviceStatusText">Memeriksa Service...</span>
                        </div>
                        <?php ui_render_button([
                            'id' => 'openRecapModalBtn',
                            'label' => 'Recap',
                            'icon' => 'chart',
                            'size' => 'sm',
                        ]); ?>
                        <?php ui_render_button([
                            'label' => 'Halaman Tamu',
                            'href' => 'index.php',
                            'variant' => 'primary',
                            'size' => 'sm',
                        ]); ?>
                    </div>
                </header>

                <!-- QUICK PANIC CONTROLS -->
                <section class="ui-host-panic" aria-label="Kontrol cepat speaker host">
                    <button id="panicToggleBtn" class="panic-btn ui-interactive" type="button">Play / Pause</button>
                    <button id="panicSkipBtn" class="panic-btn stop ui-interactive" type="button">Skip Lagu</button>
                    <button id="panicMuteBtn" class="panic-btn ui-interactive" type="button">Mute Speaker (Esc)</button>
                </section>

                <button id="unmutePrompt" class="ui-unmute-banner show" type="button">
                    <span>
                        <strong>Aktifkan suara Speaker PC.</strong>
                        Klik sekali agar browser mengizinkan audio.
                    </span>
                    <span class="ui-btn ui-btn--primary ui-btn--sm">Aktifkan Suara</span>
                </button>

                <div id="ytApiWarning" class="ui-warning-banner" role="alert">
                    YouTube Player gagal dimuat. Periksa koneksi atau matikan pemblokir skrip untuk <code>localhost</code>.
                </div>

                <!-- PRIMARY GRID: SPEAKER STAGE + QR LAN & AUTO-RADIO -->
                <div class="ui-host-grid">
                    <section id="sec-speaker" class="card">
                        <div class="card-title">
                            <h2>Speaker PC</h2>
                            <span id="hostSourceBadge" class="badge">Standby</span>
                        </div>

                        <div class="player-stage">
                            <div id="ytPlayer"></div>
                        </div>

                        <div class="ui-host-now-meta">
                            <div style="min-width:0;flex:1;">
                                <div id="hostTrackTitle" class="ui-host-track-title">Menunggu lagu...</div>
                                <div id="hostTrackArtist" class="ui-host-track-artist">Tambah lagu dari halaman tamu atau aktifkan Auto-Radio.</div>
                                <div id="hostErrorHint" class="ui-host-error-hint" role="status"></div>
                            </div>
                        </div>

                        <div class="ui-host-mode-controls">
                            <button id="hostShuffleBtn" class="btn btn-sm" type="button">Shuffle: OFF</button>
                            <button id="hostRepeatBtn" class="btn btn-sm" type="button">Repeat: OFF</button>
                            <?php ui_render_button([
                                'id' => 'hostLyricsBtn',
                                'label' => 'Lirik',
                                'icon' => 'lyrics',
                                'size' => 'sm',
                                'disabled' => true,
                                'title' => 'Tampilkan lirik sing-along layar penuh',
                            ]); ?>
                            <?php ui_render_button([
                                'id' => 'hostBanCurrentBtn',
                                'label' => 'Ban',
                                'icon' => 'ban',
                                'variant' => 'danger',
                                'size' => 'sm',
                                'class' => 'ui-host-ban-push',
                                'disabled' => true,
                                'title' => 'Ban lagu yang sedang diputar dan skip',
                            ]); ?>
                        </div>
                    </section>

                    <div id="sec-lan" class="ui-host-stack">
                        <!-- LAN & QR CODE -->
                        <section class="card">
                            <div class="card-title">
                                <h2>Koneksi LAN &amp; QR</h2>
                            </div>
                            <div class="qr-wrap">
                                <div id="qrBox" class="qr-box" aria-label="QR Code halaman tamu"></div>
                                <div class="ui-qr-meta">
                                    <?php ui_render_select([
                                        'id' => 'lanUrlSelect',
                                        'label' => 'Alamat Jaringan',
                                        'options' => $lanSelectOptions,
                                        'wrapperClass' => 'ui-field--spaced',
                                    ]); ?>
                                    <div class="ui-input-group">
                                        <?php ui_render_input([
                                            'id' => 'lanUrlDisplay',
                                            'label' => 'Alamat URL halaman tamu',
                                            'srOnlyLabel' => true,
                                            'readonly' => true,
                                            'inputStyle' => 'font-size:0.82rem;',
                                        ]); ?>
                                        <?php ui_render_button([
                                            'id' => 'copyLanUrlBtn',
                                            'label' => 'Copy',
                                            'variant' => 'primary',
                                        ]); ?>
                                    </div>
                                    <p class="ui-qr-help">
                                        Scan QR atau buka link dari Wi-Fi yang sama. Jika <strong>.local</strong> diblokir, pilih IP lokal.
                                    </p>
                                </div>
                            </div>
                        </section>

                        <!-- AUTO-RADIO CONFIG -->
                        <section class="card">
                            <div class="card-title">
                                <h2>Auto-Radio</h2>
                                <?php ui_render_button([
                                    'id' => 'refreshRadioBtn',
                                    'label' => 'Refresh Radio',
                                    'variant' => 'teal-soft',
                                    'size' => 'sm',
                                ]); ?>
                            </div>

                            <div class="ui-form-grid-2">
                                <?php ui_render_select([
                                    'id' => 'autoradioEnabledSelect',
                                    'label' => 'Status',
                                    'options' => [
                                        ['value' => '1', 'label' => 'Aktif'],
                                        ['value' => '0', 'label' => 'Nonaktif'],
                                    ],
                                ]); ?>
                                <?php ui_render_select([
                                    'id' => 'autoradioModeSelect',
                                    'label' => 'Strategi',
                                    'options' => [
                                        ['value' => 'same_vibe', 'label' => 'Ikuti lagu terakhir'],
                                        ['value' => 'last_request', 'label' => 'Ikuti request terakhir'],
                                        ['value' => 'artist_radio', 'label' => 'Fokus artis sejenis'],
                                        ['value' => 'ai_curator', 'label' => 'AI Curator (Groq)'],
                                        ['value' => 'locked', 'label' => 'Dikunci ke lagu pilihan', 'id' => 'lockedModeOpt', 'style' => 'display:none;'],
                                    ],
                                ]); ?>
                            </div>

                            <div class="ui-seed-box">
                                <div class="ui-seed-meta">
                                    <div class="ui-seed-label">Basis Radio Saat Ini</div>
                                    <div id="radioSeedSummary" class="ui-seed-value">Mengikuti lagu terakhir...</div>
                                </div>
                                <div class="ui-host-inline-row">
                                    <?php ui_render_button([
                                        'id' => 'useCurrentSeedBtn',
                                        'label' => 'Kunci Lagu Aktif',
                                        'size' => 'sm',
                                        'title' => 'Kunci feel radio ke lagu yang sedang diputar sekarang',
                                    ]); ?>
                                    <?php ui_render_button([
                                        'id' => 'unlockSeedBtn',
                                        'label' => 'Auto Ikuti',
                                        'size' => 'sm',
                                        'style' => 'display:none;',
                                        'title' => 'Kembali otomatis mengikuti lagu terakhir',
                                    ]); ?>
                                </div>
                            </div>
                        </section>
                    </div>
                </div>

                <!-- QUEUE MANAGER -->
                <section id="sec-queue" class="card">
                    <div class="card-title">
                        <h2>Antrean (<span id="hostQueueCount">0</span> Request · <span id="hostRadioCount">0</span> Radio)</h2>
                        <div class="ui-host-inline-row">
                            <?php ui_render_button([
                                'id' => 'clearRequestsBtn',
                                'label' => 'Hapus Request',
                                'size' => 'sm',
                            ]); ?>
                            <?php ui_render_button([
                                'id' => 'clearAllBtn',
                                'label' => 'Reset Semua',
                                'variant' => 'danger',
                                'size' => 'sm',
                            ]); ?>
                        </div>
                    </div>

                    <div id="hostQueueFilterBar" class="ui-queue-filter-bar" role="group" aria-label="Filter daftar antrean">
                        <button type="button" class="ui-pill is-active" data-queue-filter="all" aria-pressed="true">Semua</button>
                        <button type="button" class="ui-pill" data-queue-filter="request" aria-pressed="false">Request Tamu</button>
                        <button type="button" class="ui-pill" data-queue-filter="radio" aria-pressed="false">Auto-Radio</button>
                    </div>

                    <div id="hostQueueList" class="track-list"></div>
                </section>

                <!-- BANNED SONGS MANAGER -->
                <section id="sec-ban" class="card">
                    <div class="card-title">
                        <h2>Lagu Di-Ban (<span id="bannedCountText">0</span>)</h2>
                        <span class="ui-card-meta-hint">Diblokir dari request &amp; radio</span>
                    </div>
                    <form id="banForm" class="ui-input-group" style="margin-bottom:14px;">
                        <?php ui_render_input([
                            'id' => 'banUrlInput',
                            'label' => 'Link YouTube atau Video ID untuk di-ban',
                            'srOnlyLabel' => true,
                            'placeholder' => 'Link YouTube atau Video ID...',
                            'required' => true,
                            'wrapperStyle' => 'flex:2 1 220px;',
                        ]); ?>
                        <?php ui_render_input([
                            'id' => 'banReasonInput',
                            'label' => 'Alasan ban (opsional)',
                            'srOnlyLabel' => true,
                            'placeholder' => 'Alasan (opsional)...',
                            'maxlength' => 120,
                            'wrapperStyle' => 'flex:1 1 160px;',
                        ]); ?>
                        <?php ui_render_button([
                            'id' => 'banSubmitBtn',
                            'label' => 'Ban Lagu',
                            'type' => 'submit',
                            'icon' => 'ban',
                            'variant' => 'danger',
                        ]); ?>
                    </form>
                    <div id="bannedSongsList" class="track-list ui-host-scroll-list"></div>
                </section>

                <!-- HOST SETTINGS, PERMISSIONS & ENGINE -->
                <div class="ui-host-grid ui-host-grid--equal">
                    <section id="sec-settings" class="card">
                        <div class="card-title">
                            <h2>Pengaturan Tamu</h2>
                            <?php ui_render_button([
                                'id' => 'saveSettingsBtn',
                                'label' => 'Simpan',
                                'variant' => 'primary',
                                'size' => 'sm',
                            ]); ?>
                        </div>

                        <div class="ui-form-grid-2 ui-field--spaced">
                            <?php ui_render_range([
                                'id' => 'cooldownInput',
                                'label' => 'Cooldown (Detik)',
                                'valueId' => 'cooldownVal',
                                'valueText' => '0s',
                                'min' => 0,
                                'max' => 60,
                                'value' => 0,
                            ]); ?>
                            <?php ui_render_select([
                                'id' => 'cooldownScopeSelect',
                                'label' => 'Target Cooldown',
                                'options' => [
                                    ['value' => 'per_ip', 'label' => 'Per IP Teman'],
                                    ['value' => 'global', 'label' => 'Global'],
                                ],
                            ]); ?>
                        </div>

                        <div class="ui-form-grid-3 ui-field--spaced">
                            <?php ui_render_input([
                                'id' => 'maxPendingInput',
                                'label' => 'Maks Antre/IP',
                                'type' => 'number',
                                'min' => 1,
                                'max' => 50,
                                'value' => 15,
                            ]); ?>
                            <?php ui_render_input([
                                'id' => 'voteThresholdInput',
                                'label' => 'Vote Skip',
                                'type' => 'number',
                                'min' => 1,
                                'max' => 20,
                                'value' => 2,
                            ]); ?>
                            <?php ui_render_input([
                                'id' => 'radioBufferInput',
                                'label' => 'Preview Radio',
                                'type' => 'number',
                                'min' => 1,
                                'max' => 10,
                                'value' => 3,
                            ]); ?>
                        </div>

                        <?php ui_render_input([
                            'id' => 'mdnsHostInput',
                            'label' => 'Hostname .local',
                            'hint' => 'contoh: jdi-pc',
                            'maxlength' => 32,
                            'value' => (string) ($hostSettings['mdns_hostname'] ?? 'jdi-pc'),
                            'placeholder' => 'jdi-pc',
                            'wrapperClass' => 'ui-field--spaced',
                        ]); ?>

                        <div class="ui-checkbox-grid ui-field--spaced">
                            <?php ui_render_checkbox([
                                'id' => 'allowGuestPlaylistChk',
                                'label' => 'Izinkan import playlist',
                                'checked' => true,
                            ]); ?>
                            <?php ui_render_checkbox([
                                'id' => 'allowGuestSkipChk',
                                'label' => 'Izinkan langsung skip',
                            ]); ?>
                            <?php ui_render_checkbox([
                                'id' => 'allowGuestControlsChk',
                                'label' => 'Izinkan Play/Pause',
                            ]); ?>
                            <?php ui_render_checkbox([
                                'id' => 'allowGuestReorderChk',
                                'label' => 'Izinkan urutkan antrean',
                                'checked' => true,
                            ]); ?>
                            <?php ui_render_checkbox([
                                'id' => 'queueSfxEnabledChk',
                                'label' => 'Bunyi "Hihuu" saat tambah lagu',
                                'checked' => true,
                            ]); ?>
                            <div style="display:flex;align-items:center;">
                                <?php ui_render_button([
                                    'id' => 'testQueueSfxBtn',
                                    'label' => 'Tes Suara Hihuu',
                                    'size' => 'sm',
                                    'title' => 'Tes bunyi sound efek Hihuu',
                                ]); ?>
                            </div>
                        </div>

                        <div class="ui-input-group ui-host-divider">
                            <?php ui_render_input([
                                'id' => 'hostPinSettingInput',
                                'label' => 'Set PIN Host baru',
                                'srOnlyLabel' => true,
                                'type' => 'password',
                                'placeholder' => 'PIN Host baru (min. 4 karakter)',
                                'autocomplete' => 'new-password',
                            ]); ?>
                            <?php ui_render_button([
                                'id' => 'savePinBtn',
                                'label' => 'Set PIN',
                            ]); ?>
                            <?php ui_render_button([
                                'id' => 'clearPinBtn',
                                'label' => 'Hapus PIN',
                            ]); ?>
                        </div>
                    </section>

                    <section id="sec-engine" class="card">
                        <div class="card-title">
                            <h2>Engine &amp; Aktivitas</h2>
                            <?php ui_render_button([
                                'id' => 'restartServiceBtn',
                                'label' => 'Restart Service',
                                'size' => 'sm',
                            ]); ?>
                        </div>
                        <div id="serviceDetailText" class="ui-host-service-detail">Memeriksa service...</div>
                        <div class="ui-host-divider">
                            <h3 class="ui-host-subhead">Aktivitas Terakhir</h3>
                            <div id="hostActivityFeed" class="feed-list ui-host-scroll-list"></div>
                        </div>
                    </section>
                </div>
            </main>
        </div>

        <!-- FIXED BOTTOM PLAYER DOCK (REAL HOST TRANSPORT, SCRUBBER & VOLUME) -->
        <footer id="hostPlayerDock" class="ui-player-dock ui-host-dock" data-playing="false" aria-label="Kontrol Pemutar Speaker Host">
            <div class="ui-dock-ambient-bar" aria-hidden="true"></div>
            <div class="ui-player-dock-inner">
                <div class="ui-player-track">
                    <div class="ui-dock-art-wrap">
                        <span class="ui-dock-art-ring" aria-hidden="true"></span>
                        <img
                            id="hostDockThumb"
                            class="ui-player-thumb"
                            src="<?= $dockPlaceholder ?>"
                            width="48"
                            height="48"
                            referrerpolicy="no-referrer"
                            alt="Cover lagu sedang diputar"
                        >
                    </div>
                    <div class="ui-player-meta">
                        <div class="ui-dock-title-row">
                            <div id="hostDockTitle" class="ui-player-title">Menunggu lagu...</div>
                            <span class="ui-eq-bars" aria-hidden="true">
                                <i></i><i></i><i></i><i></i><i></i>
                            </span>
                        </div>
                        <div id="hostDockArtist" class="ui-player-artist">Speaker Host Standby</div>
                    </div>
                </div>

                <div class="ui-player-center">
                    <div class="ui-player-transport">
                        <button type="button" id="hostPrevBtn" class="ui-transport-btn ui-interactive" aria-label="Lagu sebelumnya" title="Prev">
                            <?= ui_icon('prev') ?>
                        </button>
                        <button type="button" id="hostPlayPauseBtn" class="ui-play-primary ui-dock-play-btn ui-interactive" aria-label="Putar atau jeda" title="Play / Pause">
                            <span class="ui-dock-play-ring" aria-hidden="true"></span>
                            <span class="ui-icon-play"><?= ui_icon('play') ?></span>
                            <span class="ui-icon-pause"><?= ui_icon('pause') ?></span>
                        </button>
                        <button type="button" id="hostNextBtn" class="ui-transport-btn ui-interactive" aria-label="Lagu berikutnya" title="Next">
                            <?= ui_icon('next') ?>
                        </button>
                    </div>

                    <div class="ui-scrubber-wrap">
                        <label for="hostSeekInput" class="ui-sr-only">Posisi pemutaran lagu</label>
                        <input id="hostSeekInput" class="ui-scrubber" type="range" min="0" max="100" value="0" step="1">
                        <div class="ui-scrubber-times">
                            <span id="hostElapsed">0:00</span>
                            <span id="hostDuration">0:00</span>
                        </div>
                    </div>
                </div>

                <div class="ui-player-utils">
                    <div class="ui-dock-volume">
                        <?= ui_icon('volume', 'ui-nav-icon') ?>
                        <label for="masterVolumeInput" class="ui-sr-only">Volume Speaker PC</label>
                        <input id="masterVolumeInput" class="ui-dock-volume-range" type="range" min="0" max="100" value="85" aria-label="Volume Speaker PC">
                        <span id="masterVolumeVal" class="ui-dock-volume-val">85%</span>
                    </div>
                </div>
            </div>
        </footer>
    <?php endif; ?>

    <div id="toast" class="toast" role="status" aria-live="polite"></div>

    <?php if ($isAuthorized): ?>
        <div id="recapModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="recapModalTitle">
            <div class="modal-card" style="max-width:860px;">
                <div class="card-title">
                    <h2 id="recapModalTitle">Recap Musik Ruangan</h2>
                    <?php ui_render_button([
                        'id' => 'closeRecapModalBtn',
                        'label' => 'Tutup',
                        'size' => 'sm',
                    ]); ?>
                </div>
                <div id="hostRecapContainer"></div>
            </div>
        </div>

        <script src="https://www.youtube.com/iframe_api"></script>
        <script src="assets/js/qrcode.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/qrcode.js') ?>"></script>
        <script src="assets/js/queue-dnd.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/queue-dnd.js') ?>"></script>
        <script src="assets/js/lyrics.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/lyrics.js') ?>"></script>
        <script src="assets/js/recap-story-export.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/recap-story-export.js') ?>"></script>
        <script src="assets/js/recap.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/recap.js') ?>"></script>
        <script src="assets/js/host.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/host.js') ?>"></script>
        <script src="assets/js/host-shell.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/host-shell.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
