<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Bootstrap.php';

use App\Bootstrap;
use App\Database;

$db = new Database(Bootstrap::baseDir());
$isHost = Bootstrap::isHostAuthorized($db);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Remote YT Music — LAN Party Queue</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <a href="index.php" class="brand">
                <span class="brand-dot" aria-hidden="true">▶</span>
                <div>
                    <div class="brand-title">Remote YT Music</div>
                    <div class="brand-sub">Tambah lagu &amp; playlist dari LAN, putar di speaker Host PC</div>
                </div>
            </a>

            <div class="status-group">
                <div id="speakerStatusPill" class="pill online">
                    <span class="pill-dot"></span>
                    <span id="speakerStatusText">Menghubungkan...</span>
                </div>
                <div id="autoRadioPill" class="pill radio-pill" style="display:none;">
                    Auto-Radio YT Music
                </div>
                <a href="host.php" class="btn btn-sm" title="Panel Kontrol Host PC">
                    <?= $isHost ? 'Host Player & Panel' : 'Host' ?>
                </a>
            </div>
        </div>
    </header>

    <main class="container">
        <div id="hostOfflineBanner" class="cooldown-banner" style="display:none;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
            <span>
                <strong>Speaker Host belum aktif:</strong> halaman pemutar (<code>host.php</code>) belum dibuka di PC Host sehingga suara belum keluar ke speaker.
            </span>
            <a href="host.php" target="_blank" class="btn btn-primary btn-sm" style="flex-shrink:0;">Buka Host Player</a>
        </div>

        <!-- NOW PLAYING HERO -->
        <section class="now-hero">
            <img id="nowThumb" class="now-thumb" referrerpolicy="no-referrer" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='80' height='80'%3E%3Crect width='80' height='80' fill='%231c2436'/%3E%3Ctext x='50%25' y='54%25' text-anchor='middle' fill='%2394a3b8' font-size='26'%3E♪%3C/text%3E%3C/svg%3E" alt="Cover">
            <div class="now-meta">
                <div class="now-badges">
                    <span id="nowSourceBadge" class="badge">Standby</span>
                    <span id="nowStateBadge" class="badge">Siap</span>
                </div>
                <div id="nowTitle" class="now-title">Belum ada lagu diputar</div>
                <div id="nowArtist" class="now-artist">Cari lagu atau tempel link YouTube Music di bawah</div>
                <div class="progress-wrap">
                    <span id="nowElapsed">0:00</span>
                    <div class="progress-bar"><div id="nowProgressFill" class="progress-fill"></div></div>
                    <span id="nowDuration">0:00</span>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <button id="guestLyricsBtn" class="btn btn-blue btn-sm" type="button" disabled>🎤 Lirik</button>
                <button id="guestToggleBtn" class="btn btn-sm" type="button" style="display:none;">Play / Pause</button>
                <button id="voteSkipBtn" class="btn btn-danger btn-sm" type="button" disabled>Vote Skip (0/2)</button>
            </div>
        </section>

        <!-- TOOLBAR & NICKNAME -->
        <div class="toolbar">
            <div class="tabs" role="tablist">
                <button id="tabSearchBtn" class="tab-btn active" type="button" data-tab="search">Cari &amp; Link</button>
                <button id="tabExploreBtn" class="tab-btn" type="button" data-tab="explore">Explore YT Music</button>
                <button id="tabQueueBtn" class="tab-btn" type="button" data-tab="queue">
                    Antrean <span id="queueCountBadge" class="badge">0</span>
                </button>
                <button id="tabActivityBtn" class="tab-btn" type="button" data-tab="activity">Aktivitas</button>
                <button id="tabRecapBtn" class="tab-btn" type="button" data-tab="recap">✨ Recap</button>
            </div>

            <div style="display:flex;align-items:center;gap:8px;">
                <input id="nicknameInput" class="input" type="text" maxlength="24" placeholder="Nama / auto device..." title="Kosongkan untuk memakai nama device otomatis, atau ketik nama kamu" style="width:180px;padding:7px 11px;font-size:0.84rem;">
            </div>
        </div>

        <div id="cooldownBanner" class="cooldown-banner">
            Cooldown aktif — tunggu <strong id="cooldownTimer">0.0</strong> detik sebelum menambah lagu lagi.
        </div>

        <!-- TAB 1: SEARCH & URL PASTE -->
        <section id="searchSection">
            <form id="searchForm" class="search-row">
                <input id="searchInput" class="input" type="search" placeholder="Cari lagu, artis, atau tempel link YouTube / YT Music / Playlist..." autocomplete="off">
                <button id="searchSubmitBtn" class="btn btn-primary" type="submit">Cari</button>
            </form>

            <div id="searchTypeChips" class="chips">
                <button class="chip active" type="button" data-type="song">Lagu</button>
                <button class="chip" type="button" data-type="lyrics">🎤 Lirik</button>
                <button class="chip" type="button" data-type="ai">✨ AI DJ</button>
                <button class="chip" type="button" data-type="video">Video</button>
                <button class="chip" type="button" data-type="playlist">Playlist</button>
                <button class="chip" type="button" data-type="all">Semua</button>
            </div>

            <div id="searchResults" class="track-list">
                <div class="empty-box">
                    Ketik judul lagu/artis di atas atau tempel link YouTube / YouTube Music untuk mulai mengantrekan lagu!
                </div>
            </div>
        </section>

        <!-- TAB 2: EXPLORE YT MUSIC -->
        <section id="exploreSection" style="display:none;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
                <span style="font-size:0.85rem;color:var(--muted);">Rekomendasi sesuai lagu yang diputar, Charts Indonesia, &amp; Mood YouTube Music</span>
                <button id="refreshExploreBtn" class="btn btn-sm" type="button">Muat Ulang</button>
            </div>
            <div id="exploreMoodChips" class="chips">
                <button class="chip active" type="button" data-mood="for_you">✨ Untuk Ruangan</button>
                <button class="chip" type="button" data-mood="charts">🔥 Charts ID</button>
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
                <div class="empty-box">Memuat katalog Explore YouTube Music...</div>
            </div>
        </section>

        <!-- TAB 3: QUEUE (REQUESTS + AUTO-RADIO PREVIEW + HISTORY) -->
        <section id="queueSection" style="display:none;">
            <div class="card" style="margin-bottom:14px;">
                <div class="card-title">
                    <span>Request Teman (Prioritas Utama)</span>
                    <span id="requestCountText" style="font-size:0.78rem;color:var(--muted);">0 lagu</span>
                </div>
                <div id="requestList" class="track-list"></div>
            </div>

            <div class="card" style="margin-bottom:14px;">
                <div class="card-title">
                    <span>Auto-Radio YT Music Berikutnya</span>
                    <span id="autoradioStatusLabel" class="badge badge-radio">Aktif</span>
                </div>
                <p style="margin:0 0 10px;font-size:0.8rem;color:var(--muted);">
                    Jika request teman habis, Host otomatis memutar lagu-lagu terkait dari YouTube Music berikut ini (request baru tetap didahulukan).
                </p>
                <div id="autoradioList" class="track-list"></div>
            </div>

            <div class="card">
                <div class="card-title">
                    <span>Baru Saja Diputar</span>
                </div>
                <div id="historyList" class="track-list"></div>
            </div>
        </section>

        <!-- TAB 4: ACTIVITY -->
        <section id="activitySection" style="display:none;">
            <div class="card">
                <div class="card-title">
                    <span>Aktivitas Sesi LAN</span>
                    <span style="font-size:0.76rem;color:var(--muted);">Live update</span>
                </div>
                <div id="activityFeed" class="feed-list"></div>
            </div>
        </section>

        <!-- TAB 5: RECAP -->
        <section id="recapSection" style="display:none;">
            <div id="guestRecapContainer"></div>
        </section>
    </main>

    <!-- PLAYLIST PREVIEW MODAL -->
    <div id="playlistModal" class="modal-backdrop">
        <div class="modal-card">
            <div class="card-title">
                <span id="plModalTitle">Preview Playlist</span>
                <button id="closePlModalBtn" class="btn btn-sm" type="button">Tutup</button>
            </div>
            <div id="plModalMeta" style="font-size:0.82rem;color:var(--muted);margin-bottom:12px;"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
                <button id="plSelectAllBtn" class="btn btn-sm" type="button">Pilih Semua</button>
                <button id="plEnqueueSelectedBtn" class="btn btn-primary btn-sm" type="button">Tambah ke Antrean</button>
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
</body>
</html>
