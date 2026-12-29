(function () {
    'use strict';

    var state = {
        tab: 'search',
        searchType: 'song',
        exploreMood: 'for_you',
        exploreLoaded: false,
        lastExploreNowVid: '',
        cooldownEndMs: 0,
        lastQueue: null,
        settings: {},
        isHost: false,
        hostOnline: false,
        lastNowThumbVid: '',
        lastQueueSig: '',
        lastLogsSig: '',
        detectedDeviceName: '',
        queueMutationEpoch: 0,
        playbackAnchor: { baseSec: 0, atMs: 0, isPlaying: false, durationSec: 0 },
        modalPlaylist: null
    };

    var el = {
        hostOfflineBanner: document.getElementById('hostOfflineBanner'),
        speakerStatusPill: document.getElementById('speakerStatusPill'),
        speakerStatusText: document.getElementById('speakerStatusText'),
        autoRadioPill: document.getElementById('autoRadioPill'),
        nowThumb: document.getElementById('nowThumb'),
        nowSourceBadge: document.getElementById('nowSourceBadge'),
        nowStateBadge: document.getElementById('nowStateBadge'),
        nowTitle: document.getElementById('nowTitle'),
        nowArtist: document.getElementById('nowArtist'),
        nowElapsed: document.getElementById('nowElapsed'),
        nowDuration: document.getElementById('nowDuration'),
        nowProgressFill: document.getElementById('nowProgressFill'),
        guestLyricsBtn: document.getElementById('guestLyricsBtn'),
        guestToggleBtn: document.getElementById('guestToggleBtn'),
        voteSkipBtn: document.getElementById('voteSkipBtn'),
        nicknameInput: document.getElementById('nicknameInput'),
        cooldownBanner: document.getElementById('cooldownBanner'),
        cooldownTimer: document.getElementById('cooldownTimer'),
        queueCountBadge: document.getElementById('queueCountBadge'),
        tabSearchBtn: document.getElementById('tabSearchBtn'),
        tabExploreBtn: document.getElementById('tabExploreBtn'),
        tabQueueBtn: document.getElementById('tabQueueBtn'),
        tabActivityBtn: document.getElementById('tabActivityBtn'),
        tabRecapBtn: document.getElementById('tabRecapBtn'),
        searchSection: document.getElementById('searchSection'),
        exploreSection: document.getElementById('exploreSection'),
        queueSection: document.getElementById('queueSection'),
        activitySection: document.getElementById('activitySection'),
        recapSection: document.getElementById('recapSection'),
        guestRecapContainer: document.getElementById('guestRecapContainer'),
        searchForm: document.getElementById('searchForm'),
        searchInput: document.getElementById('searchInput'),
        searchSubmitBtn: document.getElementById('searchSubmitBtn'),
        searchTypeChips: document.getElementById('searchTypeChips'),
        searchResults: document.getElementById('searchResults'),
        refreshExploreBtn: document.getElementById('refreshExploreBtn'),
        exploreMoodChips: document.getElementById('exploreMoodChips'),
        exploreContainer: document.getElementById('exploreContainer'),
        requestCountText: document.getElementById('requestCountText'),
        requestList: document.getElementById('requestList'),
        autoradioStatusLabel: document.getElementById('autoradioStatusLabel'),
        autoradioList: document.getElementById('autoradioList'),
        historyList: document.getElementById('historyList'),
        activityFeed: document.getElementById('activityFeed'),
        playlistModal: document.getElementById('playlistModal'),
        plModalTitle: document.getElementById('plModalTitle'),
        plModalMeta: document.getElementById('plModalMeta'),
        plModalList: document.getElementById('plModalList'),
        plSelectAllBtn: document.getElementById('plSelectAllBtn'),
        plEnqueueSelectedBtn: document.getElementById('plEnqueueSelectedBtn'),
        closePlModalBtn: document.getElementById('closePlModalBtn'),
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

    function thumbTag(url, videoId, cls) {
        var fallback = videoId ? ('https://i.ytimg.com/vi/' + encodeURIComponent(videoId) + '/hqdefault.jpg') : '';
        var primary = url || fallback;
        return '<img class="' + esc(cls) + '" referrerpolicy="no-referrer" loading="lazy" src="' + esc(primary) + '" data-fb="' + esc(fallback) + '" onerror="if(this.dataset.fb&&this.src!==this.dataset.fb){this.src=this.dataset.fb;}else{this.onerror=null;}" alt="">';
    }

    function fmtSec(sec) {
        var s = Math.max(0, Math.floor(Number(sec) || 0));
        var m = Math.floor(s / 60);
        var rem = s % 60;
        return m + ':' + (rem < 10 ? '0' : '') + rem;
    }

    function getNickname() {
        var val = (el.nicknameInput.value || '').trim();
        if (!val || val.toLowerCase() === 'teman') return '';
        return val;
    }

    var savedNick = (localStorage.getItem('rytm_nickname') || '').trim();
    if (savedNick.toLowerCase() === 'teman') {
        savedNick = '';
        localStorage.removeItem('rytm_nickname');
    }
    el.nicknameInput.value = savedNick;
    el.nicknameInput.addEventListener('input', function () {
        var val = el.nicknameInput.value.trim();
        if (!val || val.toLowerCase() === 'teman') {
            localStorage.removeItem('rytm_nickname');
        } else {
            localStorage.setItem('rytm_nickname', val);
        }
    });

    async function apiJson(url, options) {
        var res = await fetch(url, options);
        var data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || ('HTTP ' + res.status));
        }
        return data;
    }

    var recapView = typeof window.createRecapView === 'function'
        ? window.createRecapView(el.guestRecapContainer, {
            onEnqueue: enqueueTrack
        })
        : null;

    function switchTab(tab) {
        state.tab = tab;
        var map = {
            search: [el.tabSearchBtn, el.searchSection],
            explore: [el.tabExploreBtn, el.exploreSection],
            queue: [el.tabQueueBtn, el.queueSection],
            activity: [el.tabActivityBtn, el.activitySection],
            recap: [el.tabRecapBtn, el.recapSection]
        };
        Object.keys(map).forEach(function (k) {
            map[k][0].classList.toggle('active', k === tab);
            map[k][1].style.display = k === tab ? '' : 'none';
        });
        if (tab === 'explore') {
            var curVid = (state.lastQueue && state.lastQueue.current) ? String(state.lastQueue.current.video_id || '') : '';
            if (!state.exploreLoaded || (state.exploreMood === 'for_you' && curVid !== state.lastExploreNowVid)) {
                loadExplore(false);
            }
        } else if (tab === 'recap' && recapView) {
            recapView.load();
        }
    }

    el.tabSearchBtn.addEventListener('click', function () { switchTab('search'); });
    el.tabExploreBtn.addEventListener('click', function () { switchTab('explore'); });
    el.tabQueueBtn.addEventListener('click', function () { switchTab('queue'); });
    el.tabActivityBtn.addEventListener('click', function () { switchTab('activity'); });
    el.tabRecapBtn.addEventListener('click', function () { switchTab('recap'); });

    function sourceBadgeHtml(item) {
        if (!item) return '<span class="badge">Standby</span>';
        if (item.source_type === 'autoradio') {
            return '<span class="badge badge-radio">Auto-Radio YT Music</span>';
        }
        if (item.source_type === 'playlist') {
            return '<span class="badge badge-playlist">Playlist • ' + esc(item.requested_by || 'Device') + '</span>';
        }
        return '<span class="badge badge-request">Req by ' + esc(item.requested_by || 'Device') + '</span>';
    }

    function renderNowPlaying(q) {
        var cur = q ? q.current : null;
        var ps = q ? (q.player_state || {}) : {};
        var vs = q ? (q.vote_skip || {}) : {};
        var s = state.settings || {};

        el.autoRadioPill.style.display = ps.autoradio_enabled ? 'inline-flex' : 'none';
        if (el.hostOfflineBanner) {
            el.hostOfflineBanner.style.display = state.hostOnline ? 'none' : 'flex';
        }

        if (!state.hostOnline) {
            el.speakerStatusPill.className = 'pill muted-state';
            el.speakerStatusText.textContent = 'Host Player Belum Dibuka';
        } else if (s.muted) {
            el.speakerStatusPill.className = 'pill muted-state';
            el.speakerStatusText.textContent = 'Speaker Host Mute';
        } else {
            el.speakerStatusPill.className = 'pill online';
            el.speakerStatusText.textContent = 'Speaker PC Aktif (' + Math.round((s.master_volume || 0.85) * 100) + '%)';
        }

        el.guestToggleBtn.style.display = (state.isHost || s.allow_guest_controls) ? '' : 'none';

        if (!cur) {
            state.lastNowThumbVid = '';
            state.playbackAnchor = { baseSec: 0, atMs: Date.now(), isPlaying: false, durationSec: 0 };
            if (el.guestLyricsBtn) el.guestLyricsBtn.disabled = true;
            el.nowTitle.textContent = 'Belum ada lagu diputar';
            el.nowArtist.textContent = 'Cari lagu atau tempel link YouTube Music untuk mulai';
            el.nowSourceBadge.outerHTML = '<span id="nowSourceBadge" class="badge">Standby</span>';
            el.nowSourceBadge = document.getElementById('nowSourceBadge');
            el.nowStateBadge.textContent = 'Idle';
            el.nowElapsed.textContent = '0:00';
            el.nowDuration.textContent = '0:00';
            el.nowProgressFill.style.width = '0%';
            el.voteSkipBtn.disabled = true;
            el.voteSkipBtn.textContent = 'Vote Skip';
            if (lyricsOverlay) lyricsOverlay.sync(buildLyricsContext(q), getLyricsHandlers());
            return;
        }

        if (el.guestLyricsBtn) el.guestLyricsBtn.disabled = false;

        if (cur.video_id !== state.lastNowThumbVid) {
            state.lastNowThumbVid = cur.video_id || '';
            var fb = cur.video_id ? ('https://i.ytimg.com/vi/' + encodeURIComponent(cur.video_id) + '/hqdefault.jpg') : '';
            el.nowThumb.onerror = function () {
                if (fb && el.nowThumb.src !== fb) el.nowThumb.src = fb;
                else el.nowThumb.onerror = null;
            };
            el.nowThumb.src = cur.thumbnail_url || fb;
        }
        el.nowTitle.textContent = cur.title || 'Untitled';
        el.nowArtist.textContent = cur.artist || 'YouTube Music';

        var cls = 'badge badge-request';
        var label = 'Req by ' + (cur.requested_by || 'Device');
        if (cur.source_type === 'autoradio') {
            cls = 'badge badge-radio';
            label = 'Auto-Radio YT Music';
        } else if (cur.source_type === 'playlist') {
            cls = 'badge badge-playlist';
            label = 'Playlist • ' + (cur.requested_by || 'Device');
        }
        el.nowSourceBadge.className = cls;
        el.nowSourceBadge.textContent = label;
        el.nowStateBadge.textContent = !state.hostOnline ? 'Menunggu Host' : (ps.is_playing ? 'Memutar' : 'Dijeda');

        var elapsed = Number(ps.playback_time || 0);
        if (state.hostOnline && ps.is_playing && ps.updated_at_ms && ps.server_now_ms) {
            var drift = (ps.server_now_ms - ps.updated_at_ms) / 1000;
            if (drift > 0 && drift < 120) elapsed += drift;
        }
        var total = Number(cur.duration_sec || 0);
        if (total > 0 && elapsed > total) elapsed = total;
        state.playbackAnchor = {
            baseSec: elapsed,
            atMs: Date.now(),
            isPlaying: !!(state.hostOnline && ps.is_playing),
            durationSec: total
        };
        el.nowElapsed.textContent = fmtSec(elapsed);
        el.nowDuration.textContent = cur.duration_text || fmtSec(total);
        el.nowProgressFill.style.width = total > 0 ? Math.min(100, (elapsed / total) * 100).toFixed(1) + '%' : '0%';

        el.voteSkipBtn.disabled = false;
        if (state.isHost || s.allow_guest_skip) {
            el.voteSkipBtn.textContent = 'Skip Lagu';
        } else {
            el.voteSkipBtn.textContent = (vs.has_voted ? 'Voted ' : 'Vote Skip ') + '(' + (vs.count || 0) + '/' + (vs.threshold || 2) + ')';
        }
        if (lyricsOverlay) lyricsOverlay.sync(buildLyricsContext(q), getLyricsHandlers());
    }

    var lyricsOverlay = typeof window.getLyricsOverlay === 'function' ? window.getLyricsOverlay() : null;

    function getEstimatedElapsedSec() {
        var a = state.playbackAnchor;
        var sec = a.baseSec + (a.isPlaying ? (Date.now() - a.atMs) / 1000 : 0);
        if (a.durationSec > 0 && sec > a.durationSec) sec = a.durationSec;
        return Math.max(0, sec);
    }

    function buildLyricsContext(q) {
        var cur = q ? q.current : null;
        var ps = q ? (q.player_state || {}) : {};
        var vs = q ? (q.vote_skip || {}) : {};
        var s = state.settings || {};
        var skipLbl = !cur ? 'Vote Skip' : ((state.isHost || s.allow_guest_skip)
            ? 'Skip Lagu'
            : ((vs.has_voted ? 'Voted ' : 'Vote Skip ') + '(' + (vs.count || 0) + '/' + (vs.threshold || 2) + ')'));
        return {
            track: cur,
            elapsedSec: getEstimatedElapsedSec(),
            isPlaying: !!(state.hostOnline && ps.is_playing),
            hostOnline: state.hostOnline,
            canControl: !!(state.isHost || s.allow_guest_controls),
            skipLabel: skipLbl,
            skipDisabled: !cur,
            canSeek: false
        };
    }

    function getLyricsHandlers() {
        return {
            onTogglePlay: function () {
                el.guestToggleBtn.click();
            },
            onVoteSkip: function () {
                el.voteSkipBtn.click();
            }
        };
    }

    function renderQueue(q) {
        if (!q) return;
        if (guestDnd && guestDnd.isDragging()) return;
        var reqs = q.requests || [];
        var radios = q.autoradio || [];
        var hist = q.history || [];
        var ps = q.player_state || {};
        var canReorder = !!(state.isHost || state.settings.allow_guest_reorder !== false);
        var allowDrag = canReorder && reqs.length > 1;

        var sig = JSON.stringify([
            ps.autoradio_enabled,
            ps.autoradio_mode,
            allowDrag,
            reqs.map(function (x) { return [x.id, x.video_id, x.requested_by]; }),
            radios.map(function (x) { return [x.id, x.video_id]; }),
            hist.slice(0, 12).map(function (x) { return [x.id, x.status, !!x.is_banned]; })
        ]);
        if (sig === state.lastQueueSig) return;
        state.lastQueueSig = sig;

        el.queueCountBadge.textContent = String(reqs.length);
        el.requestCountText.textContent = reqs.length + ' lagu menunggu' + (allowDrag ? ' • Geser ⋮⋮ untuk urutkan' : '');

        el.requestList.innerHTML = reqs.length === 0
            ? '<div class="empty-box">Belum ada request teman yang menunggu.</div>'
            : reqs.map(function (it, idx) {
                return '<div class="track-row" data-id="' + it.id + '"' + (allowDrag ? ' data-draggable="1"' : '') + '>' +
                    (allowDrag ? '<button class="drag-handle" type="button" aria-label="Geser untuk urutkan" title="Geser untuk urutkan">⋮⋮</button>' : '') +
                    '<span class="queue-rank">' + (idx + 1) + '</span>' +
                    thumbTag(it.thumbnail_url, it.video_id, 'track-thumb') +
                    '<div class="track-info">' +
                        '<div class="track-title">' + esc(it.title) + '</div>' +
                        '<div class="track-sub">' + esc(it.artist || 'YouTube Music') + (it.duration_text ? ' • ' + esc(it.duration_text) : '') + '</div>' +
                    '</div>' +
                    sourceBadgeHtml(it) +
                '</div>';
            }).join('');

        var seed = q.autoradio_seed || {};
        var modeLabels = {
            same_vibe: 'Genre & Feel Sama',
            last_request: 'Feel Request Terakhir',
            artist_radio: 'Artis Sejenis',
            ai_curator: '✨ AI Curator (Groq)',
            locked: 'Terkunci'
        };
        var modeText = modeLabels[ps.autoradio_mode] || 'Genre & Feel Sama';
        el.autoradioStatusLabel.textContent = ps.autoradio_enabled
            ? (seed.title ? (modeText + ': ' + seed.title) : ('Aktif (' + modeText + ')'))
            : 'Nonaktif';
        el.autoradioList.innerHTML = !ps.autoradio_enabled
            ? '<div class="empty-box">Auto-Radio sedang dimatikan oleh Host.</div>'
            : (radios.length === 0
                ? '<div class="empty-box">Menyiapkan rekomendasi Auto-Radio YT Music...</div>'
                : radios.map(function (it) {
                    return '<div class="track-row">' +
                        thumbTag(it.thumbnail_url, it.video_id, 'track-thumb') +
                        '<div class="track-info">' +
                            '<div class="track-title">' + esc(it.title) + '</div>' +
                            '<div class="track-sub">' + esc(it.artist || 'YouTube Music') + (it.duration_text ? ' • ' + esc(it.duration_text) : '') + '</div>' +
                        '</div>' +
                        '<span class="badge badge-radio">Auto-Radio</span>' +
                    '</div>';
                }).join(''));

        el.historyList.innerHTML = hist.length === 0
            ? '<div class="empty-box">Belum ada riwayat pemutaran.</div>'
            : hist.slice(0, 12).map(function (it) {
                var actHtml = it.is_banned
                    ? '<span class="badge badge-banned">🚫 Di-Ban</span>'
                    : '<button class="btn btn-sm re-req-btn" type="button" data-track=\'' + esc(JSON.stringify({
                        videoId: it.video_id,
                        title: it.title,
                        artist: it.artist,
                        durationText: it.duration_text,
                        durationSec: it.duration_sec,
                        thumbnail: it.thumbnail_url
                    })) + '\'>+ Putar Lagi</button>';
                return '<div class="track-row">' +
                    thumbTag(it.thumbnail_url, it.video_id, 'track-thumb') +
                    '<div class="track-info">' +
                        '<div class="track-title">' + esc(it.title) + '</div>' +
                        '<div class="track-sub">' + esc(it.artist || '') + ' • ' + esc(it.status) + '</div>' +
                    '</div>' +
                    actHtml +
                '</div>';
            }).join('');
    }

    function renderActivity(logs) {
        var sig = JSON.stringify((logs || []).slice(0, 15).map(function (l) { return l.id; }));
        if (sig === state.lastLogsSig) return;
        state.lastLogsSig = sig;
        el.activityFeed.innerHTML = (!logs || logs.length === 0)
            ? '<div class="empty-box">Belum ada aktivitas.</div>'
            : logs.map(function (l) {
                var d = new Date(l.created_at);
                var t = isNaN(d.getTime()) ? '' : d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
                return '<div class="feed-item">' +
                    '<span><strong>' + esc(l.actor_name) + '</strong> • ' + esc(l.track_title) + (l.detail ? ' <span style="color:var(--muted);">(' + esc(l.detail) + ')</span>' : '') + '</span>' +
                    '<span style="color:var(--muted);font-size:0.74rem;flex-shrink:0;">' + esc(t) + '</span>' +
                '</div>';
            }).join('');
    }

    function highlightLyricSnippet(snippet, query) {
        var raw = String(snippet || '');
        if (!raw) return '';
        var tokens = String(query || '')
            .toLowerCase()
            .replace(/\b(lirik|lyrics|lyric)\b/gi, ' ')
            .replace(/['’`]/g, '')
            .replace(/[^a-z0-9\s]/g, ' ')
            .split(/\s+/)
            .filter(function (w) { return w.length >= 2; });
        if (tokens.length === 0) return esc(raw);

        var uniq = [];
        tokens.forEach(function (t) {
            if (uniq.indexOf(t) === -1) uniq.push(t);
        });
        uniq.sort(function (a, b) { return b.length - a.length; });
        var pattern = uniq.map(function (t) {
            return t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }).join('|');
        if (!pattern) return esc(raw);

        var re = new RegExp('(' + pattern + ')', 'gi');
        var out = '';
        var lastIdx = 0;
        var m;
        while ((m = re.exec(raw)) !== null) {
            if (m.index > lastIdx) {
                out += esc(raw.slice(lastIdx, m.index));
            }
            out += '<mark>' + esc(m[0]) + '</mark>';
            lastIdx = m.index + m[0].length;
            if (m[0].length === 0) re.lastIndex++;
        }
        if (lastIdx < raw.length) {
            out += esc(raw.slice(lastIdx));
        }
        return out;
    }

    function updateSearchPlaceholder() {
        if (state.searchType === 'lyrics') {
            el.searchInput.placeholder = 'Ketik potongan lirik lagu... (contoh: bila nanti saatnya telah tiba)';
        } else if (state.searchType === 'ai') {
            el.searchInput.placeholder = 'Ceritakan mood/vibe atau lagu yang lupa judulnya... (contoh: indie hujan sore santai)';
        } else {
            el.searchInput.placeholder = 'Cari lagu, artis, atau tempel link YouTube / YT Music / Playlist...';
        }
    }

    function renderSearchItems(items, query, meta) {
        if (!items || items.length === 0) {
            el.searchResults.innerHTML = '<div class="empty-box">' +
                (state.searchType === 'lyrics'
                    ? 'Tidak ada lagu yang cocok dengan potongan lirik tersebut. Coba penggalan lirik lain.'
                    : (state.searchType === 'ai'
                        ? 'AI DJ belum menemukan lagu yang cocok di YouTube Music. Coba deskripsi lain.'
                        : 'Tidak ada hasil ditemukan. Coba kata kunci lain.')) +
            '</div>';
            return;
        }

        var bannerHtml = '';
        if (meta && meta.mode === 'ai_dj' && meta.summary) {
            var aiTag = meta.ai_mode === 'guess' ? '✨ Tebakan AI DJ' : '✨ Racikan AI DJ';
            bannerHtml = '<div style="padding:10px 12px;margin-bottom:10px;border-radius:10px;background:rgba(59,130,246,0.12);border:1px solid rgba(96,165,250,0.32);font-size:0.84rem;">' +
                '<strong style="color:#93c5fd;">' + aiTag + ':</strong> ' + esc(meta.summary) +
            '</div>';
        }

        el.searchResults.innerHTML = bannerHtml + items.map(function (item) {
            var isPl = !item.videoId && !!item.playlistId;
            var btnHtml = '';
            if (isPl) {
                btnHtml = '<button class="btn btn-blue btn-sm open-pl-btn" type="button" data-pl="' + esc(item.playlistId) + '">Buka Playlist</button>';
            } else if (item.queue_status === 'banned') {
                btnHtml = '<span class="badge badge-banned">🚫 Di-Ban</span>';
            } else if (item.queue_status === 'playing') {
                btnHtml = '<span class="badge badge-request">Sedang Diputar</span>';
            } else if (item.queue_status === 'pending') {
                btnHtml = '<span class="badge badge-playlist">Di Antrean</span>';
            } else {
                btnHtml = '<button class="btn btn-primary btn-sm add-track-btn" type="button" data-track=\'' + esc(JSON.stringify(item)) + '\'>+ Antrekan</button>';
            }

            var snippetHtml = '';
            if (item.lyricMatched && item.lyricSnippet) {
                snippetHtml = '<div class="track-lyric-snippet">' +
                    '<span class="badge badge-lyric-match">🎤 Cocok Lirik</span>' +
                    '<span class="track-lyric-quote">“' + highlightLyricSnippet(item.lyricSnippet, query) + '”</span>' +
                '</div>';
            } else if (item.ai_reason) {
                snippetHtml = '<div style="font-size:0.74rem;color:#93c5fd;margin-top:3px;">✨ ' + esc(item.ai_reason) + '</div>';
            }

            return '<div class="track-row">' +
                thumbTag(item.thumbnail || '', item.videoId, 'track-thumb') +
                '<div class="track-info">' +
                    '<div class="track-title">' + esc(item.title) + '</div>' +
                    '<div class="track-sub">' + esc(item.artist || item.itemType || '') + (item.durationText ? ' • ' + esc(item.durationText) : '') + '</div>' +
                    snippetHtml +
                '</div>' +
                '<div class="track-actions">' + btnHtml + '</div>' +
            '</div>';
        }).join('');
    }

    async function doSearch() {
        var q = el.searchInput.value.trim();
        if (!q) return;
        el.searchSubmitBtn.disabled = true;
        el.searchResults.innerHTML = '<div class="empty-box">' +
            (state.searchType === 'lyrics'
                ? '🎤 Mencari lagu &amp; mencocokkan lirik...'
                : (state.searchType === 'ai'
                    ? '✨ AI DJ sedang meracik rekomendasi sesuai mood &amp; selera ruangan...'
                    : 'Mencari di YouTube Music...')) +
        '</div>';

        try {
            var data = await apiJson('api.php?action=search&q=' + encodeURIComponent(q) + '&type=' + encodeURIComponent(state.searchType));
            if (data.mode === 'url_playlist' && data.playlist) {
                renderSearchItems([{
                    videoId: '',
                    playlistId: data.playlist.playlistId,
                    itemType: 'playlist',
                    title: data.playlist.title,
                    artist: (data.playlist.author || 'Playlist') + ' • ' + data.playlist.trackCount + ' lagu',
                    thumbnail: data.playlist.thumbnail
                }], q);
                openPlaylistModal(data.playlist);
            } else if (data.mode === 'url_video' && data.track) {
                var arr = [data.track];
                renderSearchItems(arr, q);
                if (data.playlist_id) {
                    var extra = document.createElement('div');
                    extra.style.marginTop = '8px';
                    extra.innerHTML = '<button class="btn btn-blue btn-sm open-pl-btn" type="button" data-pl="' + esc(data.playlist_id) + '">Link ini juga memuat Playlist/Mix — Buka Playlist</button>';
                    el.searchResults.appendChild(extra);
                }
            } else {
                renderSearchItems(data.items || [], q, data);
            }
        } catch (err) {
            el.searchResults.innerHTML = '<div class="empty-box" style="color:#fecaca;">' + esc(err.message) + '</div>';
        } finally {
            el.searchSubmitBtn.disabled = false;
        }
    }

    el.searchForm.addEventListener('submit', function (e) {
        e.preventDefault();
        doSearch();
    });

    el.searchTypeChips.addEventListener('click', function (e) {
        var btn = e.target.closest('.chip');
        if (!btn) return;
        state.searchType = btn.dataset.type || 'song';
        Array.prototype.forEach.call(el.searchTypeChips.querySelectorAll('.chip'), function (c) {
            c.classList.toggle('active', c === btn);
        });
        updateSearchPlaceholder();
        if (el.searchInput.value.trim()) {
            doSearch();
        } else if (state.searchType === 'lyrics') {
            el.searchResults.innerHTML = '<div class="empty-box">🎤 Ketik sepenggal lirik lagu yang kamu ingat di atas, kami akan mencarikan lagunya dan mencocokkan liriknya!</div>';
        } else if (state.searchType === 'ai') {
            el.searchResults.innerHTML = '<div class="empty-box">✨ Ketik suasana/mood (misal: <em>"lagu indie hujan sore santai"</em>) atau deskripsi lagu yang lupa judulnya, lalu tekan <strong>Cari</strong>!</div>';
        }
    });

    async function loadExplore(forceRefresh) {
        el.refreshExploreBtn.disabled = true;
        el.exploreContainer.innerHTML = '<div class="empty-box">Memuat rekomendasi YouTube Music...</div>';
        try {
            var qs = 'api.php?action=explore&mood=' + encodeURIComponent(state.exploreMood || 'for_you')
                + (forceRefresh ? '&refresh=1' : '');
            var data = await apiJson(qs);
            state.exploreLoaded = true;
            state.lastExploreNowVid = (state.lastQueue && state.lastQueue.current) ? String(state.lastQueue.current.video_id || '') : '';
            var sections = data.sections || [];
            if (sections.length === 0) {
                el.exploreContainer.innerHTML = '<div class="empty-box">Tidak ada konten Explore untuk kategori ini saat ini.</div>';
                return;
            }
            el.exploreContainer.innerHTML = sections.map(function (sec) {
                var cards = (sec.items || []).map(function (item) {
                    var isPl = !item.videoId && !!item.playlistId;
                    var btn = '';
                    if (isPl) {
                        btn = '<button class="btn btn-blue btn-sm open-pl-btn" type="button" data-pl="' + esc(item.playlistId) + '">Lihat Playlist</button>';
                    } else if (item.queue_status === 'banned') {
                        btn = '<span class="badge badge-banned">🚫 Di-Ban</span>';
                    } else if (item.queue_status === 'playing') {
                        btn = '<span class="badge badge-request">Sedang Diputar</span>';
                    } else if (item.queue_status === 'pending') {
                        btn = '<span class="badge badge-playlist">Di Antrean</span>';
                    } else {
                        btn = '<button class="btn btn-primary btn-sm add-track-btn" type="button" data-track=\'' + esc(JSON.stringify(item)) + '\'>+ Antrekan</button>';
                    }
                    var reasonHtml = (!isPl && item.taste_reason)
                        ? '<div style="font-size:0.71rem;color:#93c5fd;margin-bottom:5px;">✨ ' + esc(item.taste_reason) + '</div>'
                        : '';
                    return '<div class="explore-card">' +
                        thumbTag(item.thumbnail || '', item.videoId, '') +
                        '<div class="explore-card-title">' + esc(item.title) + '</div>' +
                        '<div class="explore-card-sub">' + esc(item.artist || item.itemType || '') + '</div>' +
                        reasonHtml +
                        btn +
                    '</div>';
                }).join('');
                return '<div style="margin-bottom:20px;"><h3 style="margin:0 0 10px;font-size:0.96rem;">' + esc(sec.title) + '</h3><div class="explore-grid">' + cards + '</div></div>';
            }).join('');
        } catch (err) {
            el.exploreContainer.innerHTML = '<div class="empty-box" style="color:#fecaca;">' + esc(err.message) + '</div>';
        } finally {
            el.refreshExploreBtn.disabled = false;
        }
    }

    el.refreshExploreBtn.addEventListener('click', function () {
        loadExplore(true);
    });

    if (el.exploreMoodChips) {
        el.exploreMoodChips.addEventListener('click', function (e) {
            var btn = e.target.closest('.chip');
            if (!btn) return;
            state.exploreMood = btn.dataset.mood || 'for_you';
            Array.prototype.forEach.call(el.exploreMoodChips.querySelectorAll('.chip'), function (c) {
                c.classList.toggle('active', c === btn);
            });
            loadExplore(false);
        });
    }

    async function enqueueTrack(trackObj, triggerBtn) {
        if (triggerBtn) triggerBtn.disabled = true;
        try {
            var data = await apiJson('api.php?action=enqueue_track', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    videoId: trackObj.videoId,
                    title: trackObj.title,
                    artist: trackObj.artist,
                    album: trackObj.album || '',
                    durationText: trackObj.durationText || '',
                    durationSec: trackObj.durationSec || 0,
                    thumbnail: trackObj.thumbnail || '',
                    client_name: getNickname()
                })
            });
            state.lastQueue = data.queue;
            renderNowPlaying(data.queue);
            renderQueue(data.queue);
            if (triggerBtn) {
                triggerBtn.textContent = 'Di Antrean';
                triggerBtn.className = 'btn btn-green btn-sm';
            }
            showToast(data.promoted ? 'Lagu dipromosikan dari Auto-Radio!' : 'Ditambahkan ke antrean: ' + trackObj.title);
        } catch (err) {
            if (triggerBtn) triggerBtn.disabled = false;
            showToast(err.message, true);
        }
    }

    async function openPlaylistModal(plOrId) {
        el.playlistModal.classList.add('open');
        el.plModalTitle.textContent = 'Memuat playlist...';
        el.plModalMeta.textContent = '';
        el.plModalList.innerHTML = '<div class="empty-box">Mengambil daftar lagu...</div>';

        try {
            var pl = typeof plOrId === 'string'
                ? await apiJson('api.php?action=inspect_playlist&id=' + encodeURIComponent(plOrId))
                : plOrId;
            state.modalPlaylist = pl;
            el.plModalTitle.textContent = pl.title || 'Playlist';
            el.plModalMeta.textContent = (pl.author ? pl.author + ' • ' : '') + (pl.items || []).length + ' lagu';

            el.plModalList.innerHTML = (pl.items || []).map(function (it, i) {
                var isBanned = it.queue_status === 'banned';
                var checked = (!isBanned && i < 15) ? 'checked' : '';
                var disabled = isBanned ? 'disabled' : '';
                var extraBadge = isBanned ? '<span class="badge badge-banned">🚫 Di-Ban</span>' : '';
                return '<label class="track-row" style="cursor:' + (isBanned ? 'not-allowed' : 'pointer') + ';opacity:' + (isBanned ? '0.65' : '1') + ';">' +
                    '<input type="checkbox" class="pl-track-chk" value="' + esc(it.videoId) + '" ' + checked + ' ' + disabled + '>' +
                    thumbTag(it.thumbnail || '', it.videoId, 'track-thumb') +
                    '<div class="track-info">' +
                        '<div class="track-title">' + esc(it.title) + '</div>' +
                        '<div class="track-sub">' + esc(it.artist || '') + (it.durationText ? ' • ' + esc(it.durationText) : '') + '</div>' +
                    '</div>' +
                    extraBadge +
                '</label>';
            }).join('');
        } catch (err) {
            el.plModalList.innerHTML = '<div class="empty-box" style="color:#fecaca;">' + esc(err.message) + '</div>';
        }
    }

    el.closePlModalBtn.addEventListener('click', function () {
        el.playlistModal.classList.remove('open');
    });

    el.plSelectAllBtn.addEventListener('click', function () {
        var boxes = el.plModalList.querySelectorAll('.pl-track-chk:not(:disabled)');
        var allChecked = boxes.length > 0 && Array.prototype.every.call(boxes, function (b) { return b.checked; });
        Array.prototype.forEach.call(boxes, function (b) { b.checked = !allChecked; });
    });

    el.plEnqueueSelectedBtn.addEventListener('click', async function () {
        if (!state.modalPlaylist) return;
        var ids = Array.prototype.filter.call(el.plModalList.querySelectorAll('.pl-track-chk:not(:disabled)'), function (b) {
            return b.checked;
        }).map(function (b) { return b.value; });

        if (ids.length === 0) {
            showToast('Pilih minimal 1 lagu dulu.', true);
            return;
        }
        el.plEnqueueSelectedBtn.disabled = true;
        try {
            var res = await apiJson('api.php?action=enqueue_playlist', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    playlist_id: state.modalPlaylist.playlistId,
                    video_ids: ids,
                    client_name: getNickname()
                })
            });
            el.playlistModal.classList.remove('open');
            renderNowPlaying(res.queue);
            renderQueue(res.queue);
            var notes = [];
            if (res.skipped_duplicates > 0) notes.push(res.skipped_duplicates + ' duplikat');
            if (res.skipped_banned > 0) notes.push(res.skipped_banned + ' di-ban');
            showToast(res.added_count + ' lagu ditambahkan ke antrean!' + (notes.length ? ' (' + notes.join(', ') + ' dilewati)' : ''));
        } catch (err) {
            showToast(err.message, true);
        } finally {
            el.plEnqueueSelectedBtn.disabled = false;
        }
    });

    document.addEventListener('click', function (e) {
        var addBtn = e.target.closest('.add-track-btn, .re-req-btn');
        if (addBtn) {
            try {
                var track = JSON.parse(addBtn.dataset.track || '{}');
                enqueueTrack(track, addBtn);
            } catch (err) {
                showToast('Data lagu tidak valid', true);
            }
            return;
        }
        var plBtn = e.target.closest('.open-pl-btn');
        if (plBtn) {
            openPlaylistModal(plBtn.dataset.pl || '');
        }
    });

    el.voteSkipBtn.addEventListener('click', async function () {
        el.voteSkipBtn.disabled = true;
        try {
            var res = await apiJson('api.php?action=vote_skip', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ client_name: getNickname() })
            });
            renderNowPlaying(res.queue);
            renderQueue(res.queue);
            showToast(res.skipped ? 'Lagu dilewati!' : ('Vote skip tercatat (' + res.vote_count + '/' + res.threshold + ')'));
        } catch (err) {
            showToast(err.message, true);
        } finally {
            el.voteSkipBtn.disabled = false;
        }
    });

    el.guestToggleBtn.addEventListener('click', async function () {
        try {
            var res = await apiJson('api.php?action=guest_playback', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ op: 'toggle', client_name: getNickname() })
            });
            renderNowPlaying(res.queue);
        } catch (err) {
            showToast(err.message, true);
        }
    });

    var guestDnd = typeof window.attachQueueDragReorder === 'function'
        ? window.attachQueueDragReorder(el.requestList, {
            onDragStart: function () {
                state.queueMutationEpoch++;
            },
            onReorder: async function (orderedIds, movedId) {
                state.queueMutationEpoch++;
                var myEpoch = state.queueMutationEpoch;
                try {
                    var res = await apiJson('api.php?action=queue_reorder', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            ordered_ids: orderedIds,
                            moved_id: movedId,
                            client_name: getNickname()
                        })
                    });
                    if (myEpoch === state.queueMutationEpoch) {
                        state.lastQueue = res.queue;
                        state.lastQueueSig = '';
                        renderQueue(res.queue);
                    }
                    showToast('Urutan antrean diperbarui');
                } catch (err) {
                    showToast(err.message, true);
                    state.lastQueueSig = '';
                    pollState();
                }
            }
        })
        : null;

    async function pollState() {
        var epochAtStart = state.queueMutationEpoch;
        try {
            var data = await apiJson('api.php?action=state');
            state.isHost = !!data.is_host;
            state.hostOnline = !!data.host_online;
            state.settings = data.settings || {};
            state.detectedDeviceName = String(data.detected_device_name || '');
            if (el.nicknameInput && state.detectedDeviceName) {
                el.nicknameInput.placeholder = 'Device: ' + state.detectedDeviceName;
            }
            if ((data.remaining_cooldown_ms || 0) > 0) {
                state.cooldownEndMs = Date.now() + data.remaining_cooldown_ms;
            }
            renderNowPlaying(data.queue);
            if (epochAtStart === state.queueMutationEpoch && (!guestDnd || !guestDnd.isDragging())) {
                state.lastQueue = data.queue;
                renderQueue(data.queue);
            }
            renderActivity(data.recent_logs || []);
        } catch (err) {
            // Silent retry on transient polling failure.
        }
    }

    if (el.guestLyricsBtn) {
        el.guestLyricsBtn.addEventListener('click', function () {
            if (!lyricsOverlay || !state.lastQueue || !state.lastQueue.current) return;
            lyricsOverlay.open(buildLyricsContext(state.lastQueue), getLyricsHandlers());
        });
    }

    setInterval(function () {
        var rem = state.cooldownEndMs - Date.now();
        if (rem > 0) {
            el.cooldownBanner.classList.add('show');
            el.cooldownTimer.textContent = (rem / 1000).toFixed(1);
        } else {
            el.cooldownBanner.classList.remove('show');
        }
        if (state.playbackAnchor.isPlaying) {
            var est = getEstimatedElapsedSec();
            var tot = state.playbackAnchor.durationSec;
            el.nowElapsed.textContent = fmtSec(est);
            if (tot > 0) {
                el.nowProgressFill.style.width = Math.min(100, (est / tot) * 100).toFixed(1) + '%';
            }
            if (lyricsOverlay && lyricsOverlay.isOpen()) {
                lyricsOverlay.tickTime(est);
            }
        } else if (lyricsOverlay && lyricsOverlay.isOpen()) {
            lyricsOverlay.tickTime(state.playbackAnchor.baseSec);
        }
    }, 150);

    pollState();
    setInterval(pollState, 2200);
})();
