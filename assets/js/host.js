(function () {
    'use strict';

    var player = null;
    var playerReady = false;
    var speakerUnlocked = false;
    var currentQueueId = null;
    var currentVideoId = null;
    var lastCommandSeq = -1;
    var isAdvancing = false;
    var isReportingError = false;
    var isSeekingUi = false;
    var settingsPopulated = false;
    var currentTrackMeta = null;
    var mutedState = false;
    var masterVol = 0.85;
    var duckMultiplier = 1;
    var sfxDucking = false;
    var sfxDuckTimer = null;
    var queueSfxEnabled = true;
    var queueSfxAudio = null;
    var lastSeenActivityLogId = null;
    var lastQueueSfxPlayedAt = 0;
    var lastHostRecapEnqueueAt = 0;
    var shuffleState = false;
    var repeatState = 'off';
    var lastHostQueueSig = '';
    var lastHostLogsSig = '';
    var lastBannedSig = '';
    var hostQueueEpoch = 0;

    var el = {
        serviceStatusPill: document.getElementById('serviceStatusPill'),
        serviceStatusText: document.getElementById('serviceStatusText'),
        serviceDetailText: document.getElementById('serviceDetailText'),
        restartServiceBtn: document.getElementById('restartServiceBtn'),
        panicToggleBtn: document.getElementById('panicToggleBtn'),
        panicSkipBtn: document.getElementById('panicSkipBtn'),
        panicMuteBtn: document.getElementById('panicMuteBtn'),
        unmutePrompt: document.getElementById('unmutePrompt'),
        ytApiWarning: document.getElementById('ytApiWarning'),
        hostSourceBadge: document.getElementById('hostSourceBadge'),
        hostTrackTitle: document.getElementById('hostTrackTitle'),
        hostTrackArtist: document.getElementById('hostTrackArtist'),
        hostErrorHint: document.getElementById('hostErrorHint'),
        hostElapsed: document.getElementById('hostElapsed'),
        hostDuration: document.getElementById('hostDuration'),
        hostSeekInput: document.getElementById('hostSeekInput'),
        hostPrevBtn: document.getElementById('hostPrevBtn'),
        hostPlayPauseBtn: document.getElementById('hostPlayPauseBtn'),
        hostNextBtn: document.getElementById('hostNextBtn'),
        hostShuffleBtn: document.getElementById('hostShuffleBtn'),
        hostRepeatBtn: document.getElementById('hostRepeatBtn'),
        hostLyricsBtn: document.getElementById('hostLyricsBtn'),
        hostBanCurrentBtn: document.getElementById('hostBanCurrentBtn'),
        masterVolumeInput: document.getElementById('masterVolumeInput'),
        masterVolumeVal: document.getElementById('masterVolumeVal'),
        qrBox: document.getElementById('qrBox'),
        lanUrlSelect: document.getElementById('lanUrlSelect'),
        lanUrlDisplay: document.getElementById('lanUrlDisplay'),
        copyLanUrlBtn: document.getElementById('copyLanUrlBtn'),
        autoradioEnabledSelect: document.getElementById('autoradioEnabledSelect'),
        autoradioModeSelect: document.getElementById('autoradioModeSelect'),
        lockedModeOpt: document.getElementById('lockedModeOpt'),
        radioSeedSummary: document.getElementById('radioSeedSummary'),
        useCurrentSeedBtn: document.getElementById('useCurrentSeedBtn'),
        unlockSeedBtn: document.getElementById('unlockSeedBtn'),
        refreshRadioBtn: document.getElementById('refreshRadioBtn'),
        hostQueueCount: document.getElementById('hostQueueCount'),
        hostRadioCount: document.getElementById('hostRadioCount'),
        clearRequestsBtn: document.getElementById('clearRequestsBtn'),
        clearAllBtn: document.getElementById('clearAllBtn'),
        hostQueueList: document.getElementById('hostQueueList'),
        bannedCountText: document.getElementById('bannedCountText'),
        banForm: document.getElementById('banForm'),
        banUrlInput: document.getElementById('banUrlInput'),
        banReasonInput: document.getElementById('banReasonInput'),
        banSubmitBtn: document.getElementById('banSubmitBtn'),
        bannedSongsList: document.getElementById('bannedSongsList'),
        cooldownInput: document.getElementById('cooldownInput'),
        cooldownVal: document.getElementById('cooldownVal'),
        cooldownScopeSelect: document.getElementById('cooldownScopeSelect'),
        maxPendingInput: document.getElementById('maxPendingInput'),
        voteThresholdInput: document.getElementById('voteThresholdInput'),
        radioBufferInput: document.getElementById('radioBufferInput'),
        mdnsHostInput: document.getElementById('mdnsHostInput'),
        allowGuestPlaylistChk: document.getElementById('allowGuestPlaylistChk'),
        allowGuestSkipChk: document.getElementById('allowGuestSkipChk'),
        allowGuestControlsChk: document.getElementById('allowGuestControlsChk'),
        allowGuestReorderChk: document.getElementById('allowGuestReorderChk'),
        queueSfxEnabledChk: document.getElementById('queueSfxEnabledChk'),
        testQueueSfxBtn: document.getElementById('testQueueSfxBtn'),
        saveSettingsBtn: document.getElementById('saveSettingsBtn'),
        hostPinSettingInput: document.getElementById('hostPinSettingInput'),
        savePinBtn: document.getElementById('savePinBtn'),
        clearPinBtn: document.getElementById('clearPinBtn'),
        hostActivityFeed: document.getElementById('hostActivityFeed'),
        openRecapModalBtn: document.getElementById('openRecapModalBtn'),
        recapModal: document.getElementById('recapModal'),
        closeRecapModalBtn: document.getElementById('closeRecapModalBtn'),
        hostRecapContainer: document.getElementById('hostRecapContainer'),
        toast: document.getElementById('toast')
    };

    var toastTimer = null;
    function showToast(msg, isError) {
        el.toast.textContent = msg;
        el.toast.className = 'toast show' + (isError ? ' error' : '');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            el.toast.classList.remove('show');
        }, 2600);
    }

    function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function fmtSec(sec) {
        var s = Math.max(0, Math.floor(Number(sec) || 0));
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    async function apiJson(url, options) {
        var res = await fetch(url, options);
        var data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || ('HTTP ' + res.status));
        }
        return data;
    }

    // QR Code LAN Setup
    var lastLanUrlsSig = '';
    function syncLanUrlOptions(lanUrls) {
        if (!Array.isArray(lanUrls) || lanUrls.length === 0 || !el.lanUrlSelect) return;
        var sig = JSON.stringify(lanUrls.map(function (u) { return [u.url, u.adapter, u.ip]; }));
        if (sig === lastLanUrlsSig) return;
        var prevVal = el.lanUrlSelect.value;
        var prevSelectedKind = '';
        if (el.lanUrlSelect.selectedOptions && el.lanUrlSelect.selectedOptions[0]) {
            prevSelectedKind = el.lanUrlSelect.selectedOptions[0].dataset.kind || '';
        }
        lastLanUrlsSig = sig;
        el.lanUrlSelect.innerHTML = lanUrls.map(function (item) {
            var lbl = item.kind === 'mdns'
                ? (item.adapter + ' - ' + item.ip)
                : (item.adapter + ' - ' + item.ip + (item.virtual ? ' (Virtual)' : ''));
            return '<option value="' + esc(item.url) + '" data-kind="' + esc(item.kind || 'ip') + '">' + esc(lbl) + '</option>';
        }).join('');
        if (prevSelectedKind === 'mdns') {
            el.lanUrlSelect.selectedIndex = 0;
        } else if (prevVal && Array.prototype.some.call(el.lanUrlSelect.options, function (o) { return o.value === prevVal; })) {
            el.lanUrlSelect.value = prevVal;
        }
        updateQr();
    }

    function updateQr() {
        var url = el.lanUrlSelect.value;
        el.lanUrlDisplay.value = url;
        if (typeof window.renderQrSvg === 'function') {
            el.qrBox.innerHTML = window.renderQrSvg(url, 146);
        }
    }
    el.lanUrlSelect.addEventListener('change', updateQr);
    el.copyLanUrlBtn.addEventListener('click', function () {
        el.lanUrlDisplay.select();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(el.lanUrlDisplay.value).then(function () {
                showToast('Link LAN disalin!');
            });
        } else {
            document.execCommand('copy');
            showToast('Link LAN disalin!');
        }
    });
    updateQr();

    // YouTube IFrame API bootstrap
    window.onYouTubeIframeAPIReady = function () {
        if (el.ytApiWarning) el.ytApiWarning.style.display = 'none';
        player = new YT.Player('ytPlayer', {
            width: '100%',
            height: '100%',
            playerVars: {
                autoplay: 1,
                mute: 1,
                controls: 1,
                rel: 0,
                playsinline: 1
            },
            events: {
                onReady: function () {
                    playerReady = true;
                    applyAudioVolume();
                    loadHostInfo(true);
                },
                onStateChange: onYtStateChange,
                onError: onYtError
            }
        });
    };

    setTimeout(function () {
        if (!playerReady && el.ytApiWarning) {
            el.ytApiWarning.style.display = 'block';
        }
    }, 5000);

    function getEffectiveVolumePct() {
        var basePct = Math.round(masterVol * 100);
        var effMult = Math.min(duckMultiplier, sfxDucking ? 0.35 : 1);
        if (effMult < 1 && basePct > 0) {
            return Math.max(3, Math.round(basePct * effMult));
        }
        return basePct;
    }

    try {
        queueSfxAudio = new Audio('assets/audio/hihuu.mp3?v=1');
        queueSfxAudio.preload = 'auto';
    } catch (e) {
        queueSfxAudio = null;
    }

    function stopSfxDucking() {
        if (sfxDuckTimer) {
            clearTimeout(sfxDuckTimer);
            sfxDuckTimer = null;
        }
        if (sfxDucking) {
            sfxDucking = false;
            applyAudioVolume();
        }
    }

    function playQueueSfx(isManualTest) {
        if (!isManualTest && (!queueSfxEnabled || mutedState)) return;
        var now = Date.now();
        if (!isManualTest && (now - lastQueueSfxPlayedAt) < 1200) return;
        lastQueueSfxPlayedAt = now;

        try {
            if (!queueSfxAudio) {
                queueSfxAudio = new Audio('assets/audio/hihuu.mp3?v=1');
                queueSfxAudio.preload = 'auto';
            }
            var targetVol = Math.max(0.3, Math.min(1, masterVol > 0 ? masterVol : 0.85));
            queueSfxAudio.volume = targetVol;
            queueSfxAudio.currentTime = 0;
            queueSfxAudio.onended = stopSfxDucking;
            queueSfxAudio.onerror = stopSfxDucking;

            sfxDucking = true;
            applyAudioVolume();
            if (sfxDuckTimer) clearTimeout(sfxDuckTimer);
            sfxDuckTimer = setTimeout(stopSfxDucking, 3000);

            var playPromise = queueSfxAudio.play();
            if (playPromise && typeof playPromise.catch === 'function') {
                playPromise.catch(function () {
                    stopSfxDucking();
                    if (isManualTest) {
                        showToast('Audio ditahan browser. Klik banner aktifkan speaker dulu.', true);
                    }
                });
            }
        } catch (e) {
            stopSfxDucking();
        }
    }

    function applyAudioVolume() {
        if (!playerReady || !player) return;
        try {
            if (mutedState || !speakerUnlocked) {
                player.mute();
            } else {
                player.unMute();
                player.setVolume(getEffectiveVolumePct());
            }
        } catch (e) {}
        checkBrowserMuteBanner();
    }

    function setDuckMultiplier(isDucked) {
        var nextMult = isDucked ? 0.15 : 1;
        if (duckMultiplier === nextMult) return;
        duckMultiplier = nextMult;
        applyAudioVolume();
    }

    document.documentElement.dataset.monitorDuckNative = '1';
    if (document.documentElement.dataset.monitorDuckState === '1') {
        duckMultiplier = 0.15;
    }

    window.addEventListener('message', function (e) {
        if (e.source === window && e.data && e.data.source === 'monitor-ducking-ext') {
            setDuckMultiplier(!!e.data.duck);
        }
    });

    window.addEventListener('monitor-duck-state', function (e) {
        if (e && e.detail) {
            setDuckMultiplier(!!e.detail.duck);
        }
    });

    try {
        window.postMessage({ source: 'remote-yt-host-ready' }, '*');
    } catch (e) {}

    function checkBrowserMuteBanner() {
        if (!el.unmutePrompt) return;
        if (mutedState) {
            el.unmutePrompt.classList.remove('show');
            return;
        }
        var ytMuted = !speakerUnlocked;
        if (playerReady && player && typeof player.isMuted === 'function') {
            try { ytMuted = ytMuted || player.isMuted(); } catch (e) {}
        }
        el.unmutePrompt.classList.toggle('show', ytMuted);
    }

    function unlockSpeaker(forcePlay) {
        speakerUnlocked = true;
        if (el.unmutePrompt) el.unmutePrompt.classList.remove('show');
        if (!playerReady || !player) return;
        try {
            if (!mutedState) {
                player.unMute();
                player.setVolume(getEffectiveVolumePct());
            }
            if (forcePlay && currentQueueId) {
                var st = typeof player.getPlayerState === 'function' ? player.getPlayerState() : -1;
                if (st !== YT.PlayerState.PLAYING && st !== YT.PlayerState.BUFFERING) {
                    player.playVideo();
                }
            }
        } catch (e) {}
    }

    el.unmutePrompt.addEventListener('click', function (e) {
        e.stopPropagation();
        unlockSpeaker(true);
        if (currentQueueId && (!currentTrackMeta || (player && player.getPlayerState && player.getPlayerState() !== YT.PlayerState.PLAYING))) {
            togglePlay(true);
        }
        showToast('Speaker PC aktif!');
    });

    document.addEventListener('pointerdown', function () {
        if (!speakerUnlocked) unlockSpeaker(false);
    }, { passive: true });

    function onYtStateChange(event) {
        if (event.data === YT.PlayerState.ENDED) {
            advanceTrack(true);
        } else if (event.data === YT.PlayerState.PLAYING || event.data === YT.PlayerState.PAUSED) {
            document.documentElement.dataset.hostPlaying = event.data === YT.PlayerState.PLAYING ? '1' : '0';
            if (event.data === YT.PlayerState.PLAYING) applyAudioVolume();
            syncPlaybackNow();
        }
    }

    async function onYtError(event) {
        if (!currentQueueId || isReportingError) return;
        isReportingError = true;
        try {
            var res = await apiJson('api.php?action=player_error', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    queue_id: currentQueueId,
                    error_code: Number(event.data || 0)
                })
            });
            if (res.recovered) {
                showToast('Embed diblokir. Otomatis dialihkan ke versi alternatif.');
            } else {
                showToast('Lagu dilewati karena error pemutaran (' + event.data + ')', true);
            }
            applySnapshot(res.queue);
        } catch (err) {
            showToast(err.message, true);
        } finally {
            setTimeout(function () { isReportingError = false; }, 1200);
        }
    }

    async function advanceTrack(fromNaturalEnd) {
        if (isAdvancing) return;
        isAdvancing = true;
        try {
            var res = await apiJson('api.php?action=player_next', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    expected_queue_id: currentQueueId,
                    from_natural_end: !!fromNaturalEnd
                })
            });
            applySnapshot(res.queue);
        } catch (err) {
            showToast(err.message, true);
        } finally {
            setTimeout(function () { isAdvancing = false; }, 900);
        }
    }

    function updateMediaSession(track) {
        if (!('mediaSession' in navigator) || !track) return;
        try {
            navigator.mediaSession.metadata = new MediaMetadata({
                title: track.title || 'YT Music',
                artist: track.artist || 'Remote YT Music',
                artwork: track.thumbnail_url ? [{ src: track.thumbnail_url, sizes: '512x512', type: 'image/jpeg' }] : []
            });
            navigator.mediaSession.setActionHandler('play', function () { togglePlay(true); });
            navigator.mediaSession.setActionHandler('pause', function () { togglePlay(false); });
            navigator.mediaSession.setActionHandler('nexttrack', function () { advanceTrack(false); });
            navigator.mediaSession.setActionHandler('previoustrack', function () { prevTrack(); });
        } catch (e) {}
    }

    function syncPlayerWithSnapshot(q) {
        var cur = q ? q.current : null;
        var ps = q ? (q.player_state || {}) : {};

        if (!cur) {
            currentQueueId = null;
            currentVideoId = null;
            lastCommandSeq = Number(ps.command_seq || 0);
            if (playerReady && player) {
                try { player.stopVideo(); } catch (e) {}
            }
            return;
        }

        var trackChanged = Number(cur.id) !== Number(currentQueueId) || String(cur.video_id) !== String(currentVideoId);
        var seqChanged = Number(ps.command_seq || 0) !== lastCommandSeq;

        if (!playerReady || !player) return;

        if (trackChanged) {
            currentQueueId = Number(cur.id);
            currentVideoId = String(cur.video_id);
            lastCommandSeq = Number(ps.command_seq || 0);
            updateMediaSession(cur);

            var startAt = Number(ps.playback_time || 0);
            if (ps.is_playing && ps.updated_at_ms && ps.server_now_ms) {
                var drift = (ps.server_now_ms - ps.updated_at_ms) / 1000;
                if (drift > 0 && drift < 120) startAt += drift;
            }
            try {
                if (ps.is_playing) {
                    player.loadVideoById({ videoId: currentVideoId, startSeconds: Math.floor(startAt) });
                } else {
                    player.cueVideoById({ videoId: currentVideoId, startSeconds: Math.floor(startAt) });
                }
                applyAudioVolume();
            } catch (e) {}
            return;
        }

        if (seqChanged) {
            lastCommandSeq = Number(ps.command_seq || 0);
            var cmd = ps.last_command || '';
            try {
                if (cmd === 'replay') {
                    player.seekTo(0, true);
                    player.playVideo();
                } else if (cmd === 'seek') {
                    player.seekTo(Number(ps.playback_time || 0), true);
                } else if (ps.is_playing) {
                    player.playVideo();
                } else {
                    player.pauseVideo();
                }
            } catch (e) {}
        }
    }

    function applySnapshot(q, skipQueueRender) {
        if (!q) return;
        var cur = q.current;
        var ps = q.player_state || {};
        currentTrackMeta = cur;

        shuffleState = !!ps.shuffle_mode;
        repeatState = ps.repeat_mode || 'off';
        el.hostShuffleBtn.textContent = 'Shuffle: ' + (shuffleState ? 'ON' : 'OFF');
        el.hostShuffleBtn.className = 'btn btn-sm ' + (shuffleState ? 'btn-green' : '');
        el.hostRepeatBtn.textContent = 'Repeat: ' + repeatState.toUpperCase();
        el.hostRepeatBtn.className = 'btn btn-sm ' + (repeatState !== 'off' ? 'btn-blue' : '');

        if (!cur) {
            if (el.hostLyricsBtn) el.hostLyricsBtn.disabled = true;
            if (el.hostBanCurrentBtn) el.hostBanCurrentBtn.disabled = true;
            el.hostSourceBadge.className = 'badge';
            el.hostSourceBadge.textContent = 'Standby';
            el.hostTrackTitle.textContent = 'Belum ada lagu diputar';
            el.hostTrackArtist.textContent = 'Tambah lagu dari halaman tamu atau aktifkan Auto-Radio.';
            el.hostErrorHint.style.display = 'none';
            el.hostElapsed.textContent = '0:00';
            el.hostDuration.textContent = '0:00';
            el.hostSeekInput.value = '0';
        } else {
            if (el.hostLyricsBtn) el.hostLyricsBtn.disabled = false;
            if (el.hostBanCurrentBtn) el.hostBanCurrentBtn.disabled = false;
            el.hostTrackTitle.textContent = cur.title || 'Untitled';
            el.hostTrackArtist.textContent = cur.artist || 'YouTube Music';
            if (cur.source_type === 'autoradio') {
                el.hostSourceBadge.className = 'badge badge-radio';
                el.hostSourceBadge.textContent = 'Auto-Radio YT Music';
            } else if (cur.source_type === 'playlist') {
                el.hostSourceBadge.className = 'badge badge-playlist';
                el.hostSourceBadge.textContent = 'Playlist • ' + (cur.requested_by || 'Device');
            } else {
                el.hostSourceBadge.className = 'badge badge-request';
                el.hostSourceBadge.textContent = 'Req by ' + (cur.requested_by || 'Device');
            }

            if (ps.last_error) {
                el.hostErrorHint.style.display = 'block';
                el.hostErrorHint.textContent = ps.last_error;
            } else {
                el.hostErrorHint.style.display = 'none';
            }
        }

        if (!skipQueueRender) {
            renderHostQueue(q);
        }
        updateRadioSeedDisplay(q);
        syncPlayerWithSnapshot(q);
        if (hostLyricsOverlay) {
            hostLyricsOverlay.sync(buildHostLyricsContext(q), getHostLyricsHandlers());
        }
    }

    function updateRadioSeedDisplay(q) {
        if (!q) return;
        var ps = q.player_state || {};
        var seed = q.autoradio_seed || {};
        var isLocked = (ps.autoradio_mode === 'locked' && !!ps.autoradio_seed_video_id);

        if (el.lockedModeOpt) {
            el.lockedModeOpt.style.display = isLocked ? '' : 'none';
        }
        if (el.unlockSeedBtn) {
            el.unlockSeedBtn.style.display = isLocked ? 'inline-flex' : 'none';
        }
        if (el.autoradioModeSelect && ps.autoradio_mode && document.activeElement !== el.autoradioModeSelect) {
            el.autoradioModeSelect.value = ps.autoradio_mode;
        }
        if (el.radioSeedSummary) {
            if (seed.title) {
                var label = seed.title + (seed.artist ? ' - ' + seed.artist : '');
                el.radioSeedSummary.textContent = (isLocked ? '[Dikunci] ' : '') + label;
            } else {
                el.radioSeedSummary.textContent = 'Belum ada lagu (ikut lagu pertama)';
            }
        }
    }

    var hostDnd = typeof window.attachQueueDragReorder === 'function'
        ? window.attachQueueDragReorder(el.hostQueueList, {
            onDragStart: function () {
                hostQueueEpoch++;
            },
            onReorder: async function (orderedIds, movedId) {
                hostQueueEpoch++;
                var myEpoch = hostQueueEpoch;
                try {
                    var res = await apiJson('api.php?action=queue_reorder', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            ordered_ids: orderedIds,
                            moved_id: movedId,
                            client_name: 'Host'
                        })
                    });
                    if (myEpoch === hostQueueEpoch) {
                        lastHostQueueSig = '';
                        applySnapshot(res.queue);
                    }
                    showToast('Urutan antrean diperbarui');
                } catch (err) {
                    showToast(err.message, true);
                    lastHostQueueSig = '';
                    loadHostInfo(false);
                }
            }
        })
        : null;

    function renderHostQueue(q) {
        if (hostDnd && hostDnd.isDragging()) return;
        var reqs = q.requests || [];
        var radios = q.autoradio || [];
        el.hostQueueCount.textContent = String(reqs.length);
        el.hostRadioCount.textContent = String(radios.length);

        var combined = reqs.concat(radios);
        var allowDrag = reqs.length > 1;
        var sig = JSON.stringify([
            allowDrag,
            combined.map(function (x) { return [x.id, x.video_id, x.source_type, x.requested_by]; })
        ]);
        if (sig === lastHostQueueSig) return;
        lastHostQueueSig = sig;

        if (combined.length === 0) {
            el.hostQueueList.innerHTML = '<div class="empty-box">Antrean kosong. Tambahkan lagu atau aktifkan Auto-Radio.</div>';
            return;
        }

        el.hostQueueList.innerHTML = combined.map(function (it, idx) {
            var isRadio = it.source_type === 'autoradio';
            var canDragRow = allowDrag && !isRadio;
            var badge = isRadio
                ? '<span class="badge badge-radio">Auto-Radio</span>'
                : '<span class="badge badge-request">' + esc(it.requested_by || 'Device') + '</span>';
            var fb = it.video_id ? ('https://i.ytimg.com/vi/' + encodeURIComponent(it.video_id) + '/hqdefault.jpg') : '';
            return '<div class="track-row" data-id="' + it.id + '"' + (canDragRow ? ' data-draggable="1"' : '') + '>' +
                (canDragRow ? '<button class="drag-handle" type="button" aria-label="Geser untuk urutkan" title="Geser untuk urutkan">⋮⋮</button>' : '') +
                '<span class="queue-rank">' + (idx + 1) + '</span>' +
                '<img class="track-thumb" referrerpolicy="no-referrer" loading="lazy" src="' + esc(it.thumbnail_url || fb) + '" data-fb="' + esc(fb) + '" onerror="if(this.dataset.fb&&this.src!==this.dataset.fb){this.src=this.dataset.fb;}else{this.onerror=null;}" alt="">' +
                '<div class="track-info">' +
                    '<div class="track-title">' + esc(it.title) + '</div>' +
                    '<div class="track-sub">' + esc(it.artist || 'YouTube Music') + (it.duration_text ? ' • ' + esc(it.duration_text) : '') + '</div>' +
                '</div>' +
                badge +
                '<div class="track-actions">' +
                    '<button class="btn btn-sm btn-green h-play-btn" type="button" data-id="' + it.id + '">Putar</button>' +
                    '<button class="btn btn-sm btn-blue h-next-btn" type="button" data-id="' + it.id + '">Next</button>' +
                    '<button class="btn btn-sm btn-danger h-del-btn" type="button" data-id="' + it.id + '">Hapus</button>' +
                    '<button class="btn btn-sm btn-ban h-ban-btn" type="button" data-id="' + it.id + '" title="Ban lagu ini dan hapus dari antrean">Ban</button>' +
                '</div>' +
            '</div>';
        }).join('');
    }

    function renderBannedSongs(list) {
        if (!el.bannedSongsList || !el.bannedCountText) return;
        var items = list || [];
        el.bannedCountText.textContent = String(items.length);
        var sig = JSON.stringify(items.map(function (b) { return [b.id, b.video_id, b.reason]; }));
        if (sig === lastBannedSig) return;
        lastBannedSig = sig;

        if (items.length === 0) {
            el.bannedSongsList.innerHTML = '<div class="empty-box">Belum ada lagu yang di-ban.</div>';
            return;
        }

        el.bannedSongsList.innerHTML = items.map(function (b) {
            var fb = b.video_id ? ('https://i.ytimg.com/vi/' + encodeURIComponent(b.video_id) + '/hqdefault.jpg') : '';
            return '<div class="track-row">' +
                '<img class="track-thumb" referrerpolicy="no-referrer" loading="lazy" src="' + esc(b.thumbnail_url || fb) + '" data-fb="' + esc(fb) + '" onerror="if(this.dataset.fb&&this.src!==this.dataset.fb){this.src=this.dataset.fb;}else{this.onerror=null;}" alt="">' +
                '<div class="track-info">' +
                    '<div class="track-title">' + esc(b.title) + '</div>' +
                    '<div class="track-sub">' + esc(b.artist || 'YouTube Music') + (b.reason ? ' • Alasan: ' + esc(b.reason) : '') + '</div>' +
                '</div>' +
                '<span class="badge badge-banned">Di-Ban</span>' +
                '<div class="track-actions">' +
                    '<button class="btn btn-sm btn-green h-unban-btn" type="button" data-id="' + b.id + '">Unban</button>' +
                '</div>' +
            '</div>';
        }).join('');
    }

    function syncMuteUi() {
        el.panicMuteBtn.classList.toggle('is-muted', mutedState);
        el.panicMuteBtn.textContent = mutedState ? 'Unmute Speaker (Mute)' : 'Mute Speaker (Esc)';
    }

    async function loadHostInfo(populateInputs) {
        var epochAtStart = hostQueueEpoch;
        try {
            var data = await apiJson('api.php?action=host_info');
            var svc = data.service || {};
            var s = data.settings || {};
            var ps = (data.queue && data.queue.player_state) ? data.queue.player_state : {};

            mutedState = !!s.muted;
            masterVol = Number(s.master_volume || 0.85);
            queueSfxEnabled = s.queue_sfx_enabled !== false;
            syncMuteUi();
            applyAudioVolume();

            var aiStatus = data.ai_enabled
                ? (' • AI Groq Aktif (' + (data.ai_model || 'llama') + ')')
                : ' • AI Groq Nonaktif (isi GROQ_API_KEY di .env)';
            if (svc.ok && svc.innertube_ready) {
                el.serviceStatusPill.className = 'pill online';
                el.serviceStatusText.textContent = 'YT Music Service Aktif';
                el.serviceDetailText.textContent = 'Node ytmusic-service aktif • PID ' + svc.pid + ' • Uptime ' + svc.uptime_seconds + 'd' + aiStatus;
            } else if (svc.ok) {
                el.serviceStatusPill.className = 'pill';
                el.serviceStatusText.textContent = 'Menyiapkan InnerTube...';
                el.serviceDetailText.textContent = 'Node service berjalan, menunggu InnerTube siap...' + aiStatus;
            } else {
                el.serviceStatusPill.className = 'pill';
                el.serviceStatusText.textContent = 'Service Standby';
                el.serviceDetailText.textContent = 'Aktif otomatis saat pencarian atau radio dipakai.' + aiStatus;
            }

            if (populateInputs && !settingsPopulated) {
                settingsPopulated = true;
                var pct = Math.round(masterVol * 100);
                el.masterVolumeInput.value = String(pct);
                el.masterVolumeVal.textContent = pct + '%';

                el.autoradioEnabledSelect.value = ps.autoradio_enabled ? '1' : '0';
                el.autoradioModeSelect.value = ps.autoradio_mode || 'same_vibe';

                el.cooldownInput.value = String(s.cooldown_seconds || 0);
                el.cooldownVal.textContent = (s.cooldown_seconds || 0) + 's';
                el.cooldownScopeSelect.value = s.cooldown_scope || 'per_ip';
                el.maxPendingInput.value = String(s.max_pending_per_ip || 15);
                el.voteThresholdInput.value = String(s.vote_skip_threshold || 2);
                el.radioBufferInput.value = String(s.autoradio_buffer_size || 3);
                if (el.mdnsHostInput) el.mdnsHostInput.value = s.mdns_hostname || 'jdi-pc';
                el.allowGuestPlaylistChk.checked = !!s.allow_guest_playlist;
                el.allowGuestSkipChk.checked = !!s.allow_guest_skip;
                el.allowGuestControlsChk.checked = !!s.allow_guest_controls;
                el.allowGuestReorderChk.checked = s.allow_guest_reorder !== false;
                if (el.queueSfxEnabledChk) el.queueSfxEnabledChk.checked = s.queue_sfx_enabled !== false;
                if (Array.isArray(data.lan_urls)) {
                    syncLanUrlOptions(data.lan_urls);
                }
            }

            var logs = data.recent_logs || [];
            var maxLogId = 0;
            for (var li = 0; li < logs.length; li++) {
                var lid = Number(logs[li].id || 0);
                if (lid > maxLogId) maxLogId = lid;
            }
            if (lastSeenActivityLogId === null) {
                lastSeenActivityLogId = maxLogId;
            } else if (maxLogId > lastSeenActivityLogId) {
                var prevSeenId = lastSeenActivityLogId;
                lastSeenActivityLogId = maxLogId;
                var newEnqueues = logs.filter(function (l) {
                    if (Number(l.id || 0) <= prevSeenId) return false;
                    if (l.action_type !== 'enqueue' && l.action_type !== 'playlist') return false;
                    if (l.actor_name === 'Host' && (Date.now() - lastHostRecapEnqueueAt) < 4000) return false;
                    return true;
                });
                if (newEnqueues.length > 0) {
                    var newest = newEnqueues[0];
                    playQueueSfx(false);
                    var actor = newest.actor_name || 'Device';
                    var msg = newest.action_type === 'playlist'
                        ? ('🔊 ' + actor + ' menambahkan playlist: ' + (newest.track_title || ''))
                        : ('🔊 ' + actor + ' menambahkan ke antrean: ' + (newest.track_title || ''));
                    showToast(msg);
                }
            }

            var logsSig = JSON.stringify(logs.slice(0, 12).map(function (l) { return l.id; }));
            if (logsSig !== lastHostLogsSig) {
                lastHostLogsSig = logsSig;
                el.hostActivityFeed.innerHTML = logs.length === 0
                    ? '<div class="empty-box">Belum ada aktivitas.</div>'
                    : logs.slice(0, 12).map(function (l) {
                        return '<div class="feed-item"><span><strong>' + esc(l.actor_name) + '</strong> • ' + esc(l.track_title) + '</span><span style="color:var(--muted);font-size:0.74rem;">' + esc(l.detail) + '</span></div>';
                    }).join('');
            }

            var skipQueueRender = epochAtStart !== hostQueueEpoch || (hostDnd && hostDnd.isDragging());
            renderBannedSongs(data.banned_songs || []);
            applySnapshot(data.queue, skipQueueRender);
        } catch (err) {
            // Transient poll failure.
        }
    }

    async function syncPlaybackNow() {
        if (!playerReady || !player || !currentQueueId) return;
        try {
            var st = player.getPlayerState();
            var playing = st === YT.PlayerState.PLAYING;
            document.documentElement.dataset.hostPlaying = playing ? '1' : '0';
            var curTime = Number(player.getCurrentTime() || 0);
            var durSec = Math.round(Number(player.getDuration() || 0));
            await apiJson('api.php?action=player_sync', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    queue_id: currentQueueId,
                    is_playing: playing,
                    playback_time: curTime,
                    duration_sec: durSec
                })
            });
        } catch (e) {}
    }

    async function togglePlay(forcePlaying) {
        var payload = {};
        if (typeof forcePlaying === 'boolean') payload.is_playing = forcePlaying;
        var res = await apiJson('api.php?action=player_toggle', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        applySnapshot(res.queue);
    }

    async function prevTrack() {
        var res = await apiJson('api.php?action=player_prev', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
        applySnapshot(res.queue);
    }

    async function saveAllSettings(extra) {
        var payload = Object.assign({
            master_volume: Number(el.masterVolumeInput.value) / 100,
            muted: mutedState,
            cooldown_seconds: Number(el.cooldownInput.value),
            cooldown_scope: el.cooldownScopeSelect.value,
            max_pending_per_ip: Number(el.maxPendingInput.value),
            vote_skip_threshold: Number(el.voteThresholdInput.value),
            autoradio_buffer_size: Number(el.radioBufferInput.value),
            mdns_hostname: el.mdnsHostInput ? el.mdnsHostInput.value.trim() : 'jdi-pc',
            allow_guest_playlist: el.allowGuestPlaylistChk.checked,
            allow_guest_skip: el.allowGuestSkipChk.checked,
            allow_guest_controls: el.allowGuestControlsChk.checked,
            allow_guest_reorder: el.allowGuestReorderChk.checked,
            queue_sfx_enabled: el.queueSfxEnabledChk ? el.queueSfxEnabledChk.checked : queueSfxEnabled,
            autoradio_enabled: el.autoradioEnabledSelect.value === '1',
            autoradio_mode: el.autoradioModeSelect.value
        }, extra || {});

        var res = await apiJson('api.php?action=save_settings', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        if (res.settings && el.mdnsHostInput) {
            el.mdnsHostInput.value = res.settings.mdns_hostname || 'jdi-pc';
        }
        if (Array.isArray(res.lan_urls)) {
            syncLanUrlOptions(res.lan_urls);
        }
        applySnapshot(res.queue);
        return res;
    }

    // Event bindings
    el.panicToggleBtn.addEventListener('click', function () { unlockSpeaker(false); togglePlay(); });
    el.hostPlayPauseBtn.addEventListener('click', function () { unlockSpeaker(false); togglePlay(); });
    el.panicSkipBtn.addEventListener('click', function () { unlockSpeaker(false); advanceTrack(false); });
    el.hostNextBtn.addEventListener('click', function () { unlockSpeaker(false); advanceTrack(false); });
    el.hostPrevBtn.addEventListener('click', function () { unlockSpeaker(false); prevTrack(); });

    el.panicMuteBtn.addEventListener('click', async function () {
        mutedState = !mutedState;
        syncMuteUi();
        applyAudioVolume();
        await saveAllSettings({ muted: mutedState });
        showToast(mutedState ? 'Speaker PC di-mute!' : 'Speaker PC aktif!');
    });

    var hostRecapView = (typeof window.createRecapView === 'function' && el.hostRecapContainer)
        ? window.createRecapView(el.hostRecapContainer, {
            onEnqueue: async function (trackObj, triggerBtn) {
                if (triggerBtn) triggerBtn.disabled = true;
                lastHostRecapEnqueueAt = Date.now();
                try {
                    var res = await apiJson('api.php?action=enqueue_track', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            videoId: trackObj.videoId,
                            title: trackObj.title,
                            artist: trackObj.artist,
                            thumbnail: trackObj.thumbnail || '',
                            client_name: 'Host'
                        })
                    });
                    applySnapshot(res.queue);
                    if (triggerBtn) {
                        triggerBtn.textContent = 'Di Antrean';
                        triggerBtn.className = 'btn btn-green btn-sm';
                    }
                    showToast('Ditambahkan ke antrean: ' + trackObj.title);
                } catch (err) {
                    if (triggerBtn) triggerBtn.disabled = false;
                    showToast(err.message, true);
                }
            }
        })
        : null;

    if (el.openRecapModalBtn && el.recapModal) {
        el.openRecapModalBtn.addEventListener('click', function () {
            el.recapModal.classList.add('open');
            if (hostRecapView) hostRecapView.load();
        });
    }
    if (el.closeRecapModalBtn && el.recapModal) {
        el.closeRecapModalBtn.addEventListener('click', function () {
            el.recapModal.classList.remove('open');
        });
    }
    if (el.recapModal) {
        el.recapModal.addEventListener('click', function (e) {
            if (e.target === el.recapModal) {
                el.recapModal.classList.remove('open');
            }
        });
    }

    var hostLyricsOverlay = typeof window.getLyricsOverlay === 'function' ? window.getLyricsOverlay() : null;

    function buildHostLyricsContext(q) {
        var cur = q ? q.current : currentTrackMeta;
        var ps = q ? (q.player_state || {}) : {};
        var elapsed = (playerReady && player && typeof player.getCurrentTime === 'function')
            ? Number(player.getCurrentTime() || 0)
            : Number(ps.playback_time || 0);
        var isPlayingNow = q
            ? !!ps.is_playing
            : !!(playerReady && player && typeof player.getPlayerState === 'function' && player.getPlayerState() === YT.PlayerState.PLAYING);
        return {
            track: cur,
            elapsedSec: elapsed,
            isPlaying: isPlayingNow,
            hostOnline: true,
            canControl: true,
            skipLabel: 'Skip Lagu',
            skipDisabled: !cur,
            canSeek: true
        };
    }

    function getHostLyricsHandlers() {
        return {
            onTogglePlay: function () {
                unlockSpeaker(false);
                togglePlay();
            },
            onVoteSkip: function () {
                unlockSpeaker(false);
                advanceTrack(false);
            },
            onSeek: async function (targetSec) {
                if (!playerReady || !player) return;
                player.seekTo(targetSec, true);
                try {
                    await apiJson('api.php?action=player_seek', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ playback_time: targetSec })
                    });
                } catch (_) {}
            }
        };
    }

    if (el.hostLyricsBtn) {
        el.hostLyricsBtn.addEventListener('click', function () {
            if (!hostLyricsOverlay || !currentTrackMeta) return;
            hostLyricsOverlay.open(buildHostLyricsContext(null), getHostLyricsHandlers());
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (hostLyricsOverlay && hostLyricsOverlay.isOpen()) {
                return;
            }
            if (typeof window.isRecapIgExportOpen === 'function' && window.isRecapIgExportOpen()) {
                return;
            }
            if (typeof window.isRecapStoryOpen === 'function' && window.isRecapStoryOpen()) {
                return;
            }
            if (el.recapModal && el.recapModal.classList.contains('open')) {
                el.recapModal.classList.remove('open');
                return;
            }
            el.panicMuteBtn.click();
        }
    });

    el.masterVolumeInput.addEventListener('input', function () {
        el.masterVolumeVal.textContent = el.masterVolumeInput.value + '%';
        masterVol = Number(el.masterVolumeInput.value) / 100;
        applyAudioVolume();
    });
    el.masterVolumeInput.addEventListener('change', function () {
        saveAllSettings().then(function () { showToast('Volume disimpan'); });
    });

    el.cooldownInput.addEventListener('input', function () {
        el.cooldownVal.textContent = el.cooldownInput.value + 's';
    });

    el.hostShuffleBtn.addEventListener('click', async function () {
        shuffleState = !shuffleState;
        await saveAllSettings({ shuffle_mode: shuffleState });
        showToast('Shuffle ' + (shuffleState ? 'aktif' : 'nonaktif'));
    });

    el.hostRepeatBtn.addEventListener('click', async function () {
        var order = ['off', 'all', 'one'];
        repeatState = order[(order.indexOf(repeatState) + 1) % order.length];
        await saveAllSettings({ repeat_mode: repeatState });
        showToast('Repeat: ' + repeatState.toUpperCase());
    });

    el.autoradioEnabledSelect.addEventListener('change', function () {
        saveAllSettings().then(function () { showToast('Status Auto-Radio diperbarui'); });
    });
    el.autoradioModeSelect.addEventListener('change', function () {
        saveAllSettings().then(function () { showToast('Strategi Auto-Radio diperbarui'); });
    });

    el.useCurrentSeedBtn.addEventListener('click', async function () {
        if (!currentTrackMeta) {
            showToast('Tidak ada lagu yang sedang diputar', true);
            return;
        }
        await saveAllSettings({
            autoradio_mode: 'locked',
            autoradio_seed_video_id: currentTrackMeta.video_id,
            autoradio_seed_label: currentTrackMeta.title + (currentTrackMeta.artist ? ' - ' + currentTrackMeta.artist : '')
        });
        showToast('Radio dikunci ke feel: ' + currentTrackMeta.title);
    });

    el.unlockSeedBtn.addEventListener('click', async function () {
        await saveAllSettings({
            autoradio_mode: 'same_vibe',
            autoradio_seed_video_id: '',
            autoradio_seed_label: ''
        });
        showToast('Radio kembali otomatis mengikuti lagu terakhir');
    });

    el.refreshRadioBtn.addEventListener('click', async function () {
        el.refreshRadioBtn.disabled = true;
        try {
            var res = await apiJson('api.php?action=radio_refresh', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
            applySnapshot(res.queue);
            showToast('Preview Auto-Radio diperbarui (' + res.added + ' lagu)');
        } catch (err) {
            showToast(err.message, true);
        } finally {
            el.refreshRadioBtn.disabled = false;
        }
    });

    el.saveSettingsBtn.addEventListener('click', async function () {
        try {
            await saveAllSettings();
            showToast('Pengaturan disimpan!');
        } catch (err) {
            showToast(err.message, true);
        }
    });

    if (el.queueSfxEnabledChk) {
        el.queueSfxEnabledChk.addEventListener('change', async function () {
            queueSfxEnabled = el.queueSfxEnabledChk.checked;
            try {
                await saveAllSettings({ queue_sfx_enabled: queueSfxEnabled });
                showToast(queueSfxEnabled ? 'Sound efek "Hihuu" aktif!' : 'Sound efek "Hihuu" dimatikan');
            } catch (err) {
                showToast(err.message, true);
            }
        });
    }

    if (el.testQueueSfxBtn) {
        el.testQueueSfxBtn.addEventListener('click', function () {
            unlockSpeaker(false);
            playQueueSfx(true);
        });
    }

    el.savePinBtn.addEventListener('click', async function () {
        try {
            await apiJson('api.php?action=set_pin', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ pin: el.hostPinSettingInput.value })
            });
            el.hostPinSettingInput.value = '';
            showToast('PIN Host diperbarui!');
        } catch (err) {
            showToast(err.message, true);
        }
    });

    el.clearPinBtn.addEventListener('click', async function () {
        await apiJson('api.php?action=set_pin', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ pin: '' })
        });
        showToast('PIN Host dihapus');
    });

    el.clearRequestsBtn.addEventListener('click', async function () {
        var res = await apiJson('api.php?action=queue_clear', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ scope: 'requests' })
        });
        applySnapshot(res.queue);
        showToast('Antrean request dibersihkan');
    });

    el.clearAllBtn.addEventListener('click', async function () {
        var res = await apiJson('api.php?action=queue_clear', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ scope: 'all' })
        });
        applySnapshot(res.queue);
        showToast('Semua antrean direset');
    });

    el.restartServiceBtn.addEventListener('click', async function () {
        el.restartServiceBtn.disabled = true;
        try {
            await apiJson('api.php?action=service_restart', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
            showToast('YT Music Service berhasil direstart');
            loadHostInfo(false);
        } catch (err) {
            showToast(err.message, true);
        } finally {
            el.restartServiceBtn.disabled = false;
        }
    });

    el.hostQueueList.addEventListener('click', async function (e) {
        var playBtn = e.target.closest('.h-play-btn');
        var nextBtn = e.target.closest('.h-next-btn');
        var delBtn = e.target.closest('.h-del-btn');
        var banBtn = e.target.closest('.h-ban-btn');
        try {
            if (playBtn) {
                var r1 = await apiJson('api.php?action=queue_play_now', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: Number(playBtn.dataset.id) })
                });
                applySnapshot(r1.queue);
            } else if (nextBtn) {
                var r2 = await apiJson('api.php?action=queue_move_next', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: Number(nextBtn.dataset.id) })
                });
                applySnapshot(r2.queue);
                showToast('Lagu dinaikkan ke urutan berikutnya');
            } else if (delBtn) {
                var r3 = await apiJson('api.php?action=queue_remove', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: Number(delBtn.dataset.id) })
                });
                applySnapshot(r3.queue);
            } else if (banBtn) {
                banBtn.disabled = true;
                var r4 = await apiJson('api.php?action=ban_song', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ queue_id: Number(banBtn.dataset.id) })
                });
                renderBannedSongs(r4.banned_songs || []);
                applySnapshot(r4.queue);
                showToast('Lagu di-ban: ' + ((r4.banned && r4.banned.title) || 'Berhasil'));
            }
        } catch (err) {
            if (banBtn) banBtn.disabled = false;
            showToast(err.message, true);
        }
    });

    if (el.hostBanCurrentBtn) {
        el.hostBanCurrentBtn.addEventListener('click', async function () {
            if (!currentTrackMeta || !currentQueueId) return;
            el.hostBanCurrentBtn.disabled = true;
            try {
                var res = await apiJson('api.php?action=ban_song', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ queue_id: currentQueueId })
                });
                renderBannedSongs(res.banned_songs || []);
                applySnapshot(res.queue);
                showToast('Lagu di-ban & dilewati: ' + ((res.banned && res.banned.title) || 'Berhasil'));
            } catch (err) {
                showToast(err.message, true);
                el.hostBanCurrentBtn.disabled = !currentQueueId;
            }
        });
    }

    if (el.banForm) {
        el.banForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            var rawUrl = (el.banUrlInput.value || '').trim();
            if (!rawUrl) return;
            el.banSubmitBtn.disabled = true;
            try {
                var res = await apiJson('api.php?action=ban_song', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        url: rawUrl,
                        reason: (el.banReasonInput.value || '').trim()
                    })
                });
                el.banUrlInput.value = '';
                el.banReasonInput.value = '';
                renderBannedSongs(res.banned_songs || []);
                applySnapshot(res.queue);
                showToast('Lagu ditambahkan ke daftar ban: ' + ((res.banned && res.banned.title) || 'Berhasil'));
            } catch (err) {
                showToast(err.message, true);
            } finally {
                el.banSubmitBtn.disabled = false;
            }
        });
    }

    if (el.bannedSongsList) {
        el.bannedSongsList.addEventListener('click', async function (e) {
            var unbanBtn = e.target.closest('.h-unban-btn');
            if (!unbanBtn) return;
            unbanBtn.disabled = true;
            try {
                var res = await apiJson('api.php?action=unban_song', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: Number(unbanBtn.dataset.id) })
                });
                renderBannedSongs(res.banned_songs || []);
                applySnapshot(res.queue);
                showToast('Lagu dibuka kembali dari daftar ban');
            } catch (err) {
                unbanBtn.disabled = false;
                showToast(err.message, true);
            }
        });
    }

    el.hostSeekInput.addEventListener('mousedown', function () { isSeekingUi = true; });
    el.hostSeekInput.addEventListener('touchstart', function () { isSeekingUi = true; });
    el.hostSeekInput.addEventListener('change', async function () {
        isSeekingUi = false;
        if (!playerReady || !player) return;
        var dur = Number(player.getDuration() || 0);
        if (dur <= 0) return;
        var target = (Number(el.hostSeekInput.value) / 100) * dur;
        player.seekTo(target, true);
        await apiJson('api.php?action=player_seek', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ playback_time: target })
        });
    });

    setInterval(function () {
        if (!playerReady || !player || !currentQueueId) return;
        try {
            var cur = Number(player.getCurrentTime() || 0);
            var dur = Number(player.getDuration() || (currentTrackMeta ? currentTrackMeta.duration_sec : 0) || 0);
            el.hostElapsed.textContent = fmtSec(cur);
            el.hostDuration.textContent = fmtSec(dur);
            if (!isSeekingUi && dur > 0) {
                el.hostSeekInput.value = String(Math.min(100, Math.round((cur / dur) * 100)));
            }
            if (hostLyricsOverlay && hostLyricsOverlay.isOpen()) {
                hostLyricsOverlay.tickTime(cur);
            }
        } catch (e) {}
    }, 200);

    loadHostInfo(true);
    setInterval(function () { loadHostInfo(false); }, 2000);
    setInterval(syncPlaybackNow, 2500);

    if (window.YT && window.YT.Player && !player) {
        window.onYouTubeIframeAPIReady();
    }
})();
