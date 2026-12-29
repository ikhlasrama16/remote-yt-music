<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Bootstrap.php';

use App\Bootstrap;
use App\Database;
use App\NetworkHelper;

$db = new Database(Bootstrap::baseDir());
$isAuthorized = Bootstrap::isHostAuthorized($db);
$hasHostPin = $db->getRawSetting('host_pin_hash', '') !== '';
$hostSettings = $db->getSettings();
$lanUrls = NetworkHelper::getLanUrls('/remote-yt-music/', (string)($hostSettings['mdns_hostname'] ?? NetworkHelper::DEFAULT_HOSTNAME));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Host Speaker &amp; Panel — Remote YT Music</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <a href="index.php" class="brand">
                <span class="brand-dot" aria-hidden="true">▶</span>
                <div>
                    <div class="brand-title">Host Speaker &amp; Control Panel</div>
                    <div class="brand-sub">Pemutar Utama YT Music + Auto-Radio + QR LAN</div>
                </div>
            </a>

            <div class="status-group">
                <div id="serviceStatusPill" class="pill">
                    <span class="pill-dot"></span>
                    <span id="serviceStatusText">Memeriksa Service...</span>
                </div>
                <?php if ($isAuthorized): ?>
                    <button id="openRecapModalBtn" class="btn btn-sm" type="button">✨ Recap</button>
                <?php endif; ?>
                <a href="index.php" class="btn btn-sm">Buka Halaman Tamu</a>
            </div>
        </div>
    </header>

    <main class="container">
        <?php if (!$isAuthorized): ?>
            <div class="card" style="max-width:440px;margin:40px auto;text-align:center;">
                <h2 style="margin-top:0;">Akses Khusus Host PC</h2>
                <p style="color:var(--muted);font-size:0.9rem;line-height:1.5;">
                    Panel Host otomatis terbuka dari PC ini (<code>http://localhost/remote-yt-music/host.php</code>). Dari perangkat lain di LAN, masukkan Host PIN.
                </p>
                <?php if ($hasHostPin): ?>
                    <form id="hostPinForm" style="display:flex;flex-direction:column;gap:10px;margin-top:16px;">
                        <input id="hostPinInput" class="input" type="password" placeholder="Masukkan Host PIN..." required>
                        <button class="btn btn-primary" type="submit">Buka Panel Host</button>
                    </form>
                    <script>
                        document.getElementById('hostPinForm').addEventListener('submit', async function (e) {
                            e.preventDefault();
                            var pin = document.getElementById('hostPinInput').value;
                            var res = await fetch('api.php?action=host_auth', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ pin: pin })
                            });
                            var data = await res.json();
                            if (data.ok) location.reload();
                            else alert(data.error || 'PIN salah');
                        });
                    </script>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- PANIC BAR -->
            <div class="panic-bar">
                <button id="panicToggleBtn" class="panic-btn" type="button">PLAY / PAUSE</button>
                <button id="panicSkipBtn" class="panic-btn stop" type="button">SKIP LAGU</button>
                <button id="panicMuteBtn" class="panic-btn" type="button">MUTE SPEAKER PC (ESC)</button>
            </div>

            <div class="host-grid">
                <!-- HOST SPEAKER PLAYER DECK -->
                <section class="card">
                    <div class="card-title">
                        <span>Host Speaker Player</span>
                        <span id="hostSourceBadge" class="badge">Standby</span>
                    </div>

                    <div id="unmutePrompt" class="cooldown-banner show" style="margin-bottom:10px;cursor:pointer;text-align:center;background:rgba(255,45,85,0.2);border-color:rgba(255,45,85,0.55);color:#ffe4e6;">
                        🔊 <strong>KLIK DI SINI UNTUK AKTIFKAN SUARA SPEAKER PC</strong> (Browser menahan suara autoplay sebelum ada klik pertama di tab Host ini)
                    </div>
                    <div id="ytApiWarning" class="cooldown-banner" style="margin-bottom:10px;display:none;background:rgba(239,68,68,0.22);border-color:rgba(239,68,68,0.6);color:#fecaca;">
                        YouTube Player API gagal termuat. Jika memakai <strong>Brave</strong>, matikan <strong>Brave Shields</strong> untuk <code>localhost</code> atau periksa koneksi internet.
                    </div>

                    <div class="player-stage">
                        <div id="ytPlayer"></div>
                    </div>

                    <div style="margin-top:12px;">
                        <div id="hostTrackTitle" style="font-weight:700;font-size:1rem;">Menunggu lagu...</div>
                        <div id="hostTrackArtist" style="font-size:0.84rem;color:var(--muted);margin-top:2px;">Tambahkan lagu dari halaman tamu atau nyalakan Auto-Radio</div>
                        <div id="hostErrorHint" style="font-size:0.78rem;color:#fcd34d;margin-top:4px;display:none;"></div>
                    </div>

                    <div class="progress-wrap" style="margin-top:10px;">
                        <span id="hostElapsed">0:00</span>
                        <input id="hostSeekInput" type="range" min="0" max="100" value="0" style="flex:1;">
                        <span id="hostDuration">0:00</span>
                    </div>

                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;align-items:center;">
                        <button id="hostPrevBtn" class="btn btn-sm" type="button">Prev</button>
                        <button id="hostPlayPauseBtn" class="btn btn-primary btn-sm" type="button">Play / Pause</button>
                        <button id="hostNextBtn" class="btn btn-sm" type="button">Next</button>
                        <button id="hostShuffleBtn" class="btn btn-sm" type="button">Shuffle: OFF</button>
                        <button id="hostRepeatBtn" class="btn btn-sm" type="button">Repeat: OFF</button>
                        <button id="hostLyricsBtn" class="btn btn-blue btn-sm" type="button" disabled title="Tampilkan lirik sing-along layar penuh">🎤 Lirik</button>
                        <button id="hostBanCurrentBtn" class="btn btn-ban btn-sm" type="button" disabled title="Ban lagu yang sedang diputar dan skip">🚫 Ban Lagu Ini</button>
                    </div>

                    <div class="field-row" style="margin-top:12px;margin-bottom:0;">
                        <label class="field-label" for="masterVolumeInput">
                            <span>Volume Speaker PC</span>
                            <span id="masterVolumeVal">85%</span>
                        </label>
                        <input id="masterVolumeInput" type="range" min="0" max="100" value="85">
                    </div>
                </section>

                <!-- LAN & QR CODE + AUTO-RADIO ENGINE -->
                <div style="display:flex;flex-direction:column;gap:14px;">
                    <section class="card">
                        <div class="card-title">
                            <span>Sambungkan Teman (LAN / Wi-Fi)</span>
                        </div>
                        <div class="qr-wrap">
                            <div id="qrBox" class="qr-box"></div>
                            <div style="flex:1;min-width:200px;">
                                <div class="field-row">
                                    <label class="field-label" for="lanUrlSelect"><span>Pilih Alamat / IP Jaringan</span></label>
                                    <select id="lanUrlSelect" class="select">
                                        <?php foreach ($lanUrls as $item): ?>
                                            <?php
                                                $labelText = ($item['kind'] ?? 'ip') === 'mdns'
                                                    ? ('🌐 ' . $item['adapter'] . ' — ' . $item['ip'])
                                                    : ($item['adapter'] . ' — ' . $item['ip'] . ($item['virtual'] ? ' (Virtual)' : ''));
                                            ?>
                                            <option value="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>" data-kind="<?= htmlspecialchars((string)($item['kind'] ?? 'ip'), ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($labelText, ENT_QUOTES, 'UTF-8') ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <?php if (empty($lanUrls)): ?>
                                            <option value="http://localhost/remote-yt-music/">http://localhost/remote-yt-music/</option>
                                        <?php endif; ?>
                                    </select>
                                </div>
                                <div style="display:flex;gap:8px;">
                                    <input id="lanUrlDisplay" class="input" type="text" readonly style="flex:1;font-size:0.82rem;">
                                    <button id="copyLanUrlBtn" class="btn btn-primary btn-sm" type="button">Copy</button>
                                </div>
                                <p style="font-size:0.78rem;color:var(--muted);margin:9px 0 0;">
                                    Scan QR Code atau buka link di atas dari HP/PC teman satu Wi-Fi/LAN. Alamat <strong>.local</strong> tetap sama walau IP PC berubah (jika diblokir Wi-Fi, pilih IP Ethernet/Wi-Fi).
                                </p>
                            </div>
                        </div>
                    </section>

                    <!-- AUTO-RADIO CONFIG -->
                    <section class="card">
                        <div class="card-title">
                            <span>Auto-Radio YT Music (Saat Antrean Habis)</span>
                            <button id="refreshRadioBtn" class="btn btn-blue btn-sm" type="button">Refresh Radio</button>
                        </div>

                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                            <div class="field-row" style="margin-bottom:0;">
                                <label class="field-label" for="autoradioEnabledSelect"><span>Status Auto-Radio</span></label>
                                <select id="autoradioEnabledSelect" class="select">
                                    <option value="1">Aktif (Endless YT Music)</option>
                                    <option value="0">Nonaktif (Berhenti saat habis)</option>
                                </select>
                            </div>
                            <div class="field-row" style="margin-bottom:0;">
                                <label class="field-label" for="autoradioModeSelect"><span>Strategi Auto-Radio</span></label>
                                <select id="autoradioModeSelect" class="select">
                                    <option value="same_vibe">Otomatis: Genre &amp; Feel Lagu Terakhir</option>
                                    <option value="last_request">Ikuti Genre/Feel Request Terakhir</option>
                                    <option value="artist_radio">Fokus Artis &amp; Musisi Sejenis</option>
                                    <option value="ai_curator">✨ AI Curator (Groq + Selera Ruangan)</option>
                                    <option value="locked" id="lockedModeOpt" style="display:none;">Dikunci ke Lagu Pilihan</option>
                                </select>
                            </div>
                        </div>

                        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:9px 11px;background:var(--bg-soft);border:1px solid var(--border);border-radius:10px;">
                            <div style="min-width:160px;flex:1;">
                                <div style="font-size:0.74rem;color:var(--muted);font-weight:600;">Basis Genre / Feel Radio Saat Ini</div>
                                <div id="radioSeedSummary" style="font-size:0.86rem;font-weight:700;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Mengikuti lagu terakhir...</div>
                            </div>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <button id="useCurrentSeedBtn" class="btn btn-sm" type="button" title="Kunci feel radio ke lagu yang sedang diputar sekarang">Kunci Lagu Aktif</button>
                                <button id="unlockSeedBtn" class="btn btn-sm" type="button" style="display:none;" title="Kembali otomatis mengikuti lagu terakhir">Auto Ikuti</button>
                            </div>
                        </div>
                    </section>
                </div>
            </div>

            <!-- QUEUE MANAGER -->
            <section class="card" style="margin-bottom:14px;">
                <div class="card-title">
                    <span>Kelola Antrean (<span id="hostQueueCount">0</span> Request + <span id="hostRadioCount">0</span> Auto-Radio)</span>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <button id="clearRequestsBtn" class="btn btn-sm" type="button">Hapus Request</button>
                        <button id="clearAllBtn" class="btn btn-danger btn-sm" type="button">Reset Semua</button>
                    </div>
                </div>
                <div id="hostQueueList" class="track-list"></div>
            </section>

            <!-- BANNED SONGS MANAGER -->
            <section class="card" style="margin-bottom:14px;">
                <div class="card-title">
                    <span>🚫 Daftar Lagu Di-Ban (<span id="bannedCountText">0</span>)</span>
                    <span style="font-size:0.76rem;color:var(--muted);">Diblokir dari request teman &amp; Auto-Radio</span>
                </div>
                <form id="banForm" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
                    <input id="banUrlInput" class="input" type="text" placeholder="Tempel link YouTube / YT Music atau Video ID untuk di-ban..." style="flex:2;min-width:210px;" required>
                    <input id="banReasonInput" class="input" type="text" maxlength="120" placeholder="Alasan (opsional)..." style="flex:1;min-width:150px;">
                    <button id="banSubmitBtn" class="btn btn-ban" type="submit">🚫 Ban Lagu</button>
                </form>
                <div id="bannedSongsList" class="track-list" style="max-height:280px;overflow-y:auto;"></div>
            </section>

            <!-- HOST SETTINGS, PERMISSIONS & SERVICE -->
            <div class="host-grid">
                <section class="card">
                    <div class="card-title">
                        <span>Pengaturan Tamu &amp; Anti-Spam</span>
                        <button id="saveSettingsBtn" class="btn btn-primary btn-sm" type="button">Simpan</button>
                    </div>

                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div class="field-row">
                            <label class="field-label" for="cooldownInput">
                                <span>Cooldown (Detik)</span>
                                <span id="cooldownVal">0s</span>
                            </label>
                            <input id="cooldownInput" type="range" min="0" max="60" value="0">
                        </div>
                        <div class="field-row">
                            <label class="field-label" for="cooldownScopeSelect"><span>Target Cooldown</span></label>
                            <select id="cooldownScopeSelect" class="select">
                                <option value="per_ip">Per IP Teman</option>
                                <option value="global">Global</option>
                            </select>
                        </div>
                    </div>

                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;">
                        <div class="field-row">
                            <label class="field-label" for="maxPendingInput"><span>Maks Antre/IP</span></label>
                            <input id="maxPendingInput" class="input" type="number" min="1" max="50" value="15">
                        </div>
                        <div class="field-row">
                            <label class="field-label" for="voteThresholdInput"><span>Vote Skip</span></label>
                            <input id="voteThresholdInput" class="input" type="number" min="1" max="20" value="2">
                        </div>
                        <div class="field-row">
                            <label class="field-label" for="radioBufferInput"><span>Preview Radio</span></label>
                            <input id="radioBufferInput" class="input" type="number" min="1" max="10" value="3">
                        </div>
                    </div>

                    <div class="field-row">
                        <label class="field-label" for="mdnsHostInput">
                            <span>Hostname .local (Anti Ganti IP)</span>
                            <span style="font-size:0.74rem;color:var(--muted);">contoh: jdi-pc → jdi-pc.local</span>
                        </label>
                        <input id="mdnsHostInput" class="input" type="text" maxlength="32" value="<?= htmlspecialchars((string)($hostSettings['mdns_hostname'] ?? 'jdi-pc'), ENT_QUOTES, 'UTF-8') ?>" placeholder="jdi-pc">
                    </div>

                    <div style="display:flex;flex-wrap:wrap;gap:14px;margin:6px 0 12px;font-size:0.84rem;">
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                            <input id="allowGuestPlaylistChk" type="checkbox" checked>
                            Teman boleh import playlist
                        </label>
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                            <input id="allowGuestSkipChk" type="checkbox">
                            Teman boleh langsung skip
                        </label>
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                            <input id="allowGuestControlsChk" type="checkbox">
                            Teman boleh Play/Pause
                        </label>
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                            <input id="allowGuestReorderChk" type="checkbox" checked>
                            Teman boleh urutkan antrean
                        </label>
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                            <input id="queueSfxEnabledChk" type="checkbox" checked>
                            Sound efek "Hihuu" saat teman tambah lagu
                        </label>
                        <button id="testQueueSfxBtn" class="btn btn-sm" type="button" title="Tes bunyi sound efek Hihuu">🔊 Tes Hihuu</button>
                    </div>

                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;border-top:1px solid var(--border);padding-top:10px;">
                        <input id="hostPinSettingInput" class="input" type="password" placeholder="Set PIN Host baru (min 4 karakter)" style="flex:1;min-width:160px;">
                        <button id="savePinBtn" class="btn btn-sm" type="button">Set PIN</button>
                        <button id="clearPinBtn" class="btn btn-sm" type="button">Hapus PIN</button>
                    </div>
                </section>

                <section class="card">
                    <div class="card-title">
                        <span>Engine YT Music &amp; Aktivitas</span>
                        <button id="restartServiceBtn" class="btn btn-sm" type="button">Restart Service</button>
                    </div>
                    <div id="serviceDetailText" style="font-size:0.82rem;color:var(--muted);margin-bottom:10px;">Memeriksa Node YT Music service...</div>
                    <div style="border-top:1px solid var(--border);padding-top:10px;">
                        <div style="font-size:0.82rem;font-weight:700;color:var(--muted);margin-bottom:8px;">Aktivitas Terakhir</div>
                        <div id="hostActivityFeed" class="feed-list" style="max-height:200px;"></div>
                    </div>
                </section>
            </div>
        <?php endif; ?>
    </main>

    <div id="toast" class="toast"></div>

    <?php if ($isAuthorized): ?>
        <div id="recapModal" class="modal-backdrop">
            <div class="modal-card" style="max-width:860px;">
                <div class="card-title">
                    <span>✨ Recap Musik Ruangan</span>
                    <button id="closeRecapModalBtn" class="btn btn-sm" type="button">Tutup</button>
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
    <?php endif; ?>
</body>
</html>
