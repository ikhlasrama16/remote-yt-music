(function () {
    'use strict';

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

    function cleanSourceLabel(raw, fallback) {
        var text = String(raw || fallback || '').trim();
        text = text.replace(/^sumber:\s*/i, '').trim();
        return text || (fallback || 'YouTube Music');
    }

    var ICONS = {
        search: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="6.5" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M16 16l4 4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
        close: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        play: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7.5 5.5l11 6.5-11 6.5V5.5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>',
        pause: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8.5 5.5v13m7-13v13" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/></svg>',
        next: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M18 6v12M6 6.5L14.5 12 6 17.5v-11z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    };

    var SIZE_ORDER = ['sm', 'md', 'lg'];
    var clientCache = {};
    var overlaySingleton = null;

    function createLyricsSingleton() {
        if (overlaySingleton) return overlaySingleton;

        var savedSize = localStorage.getItem('rytm_lyrics_size') || 'md';
        if (SIZE_ORDER.indexOf(savedSize) === -1) savedSize = 'md';

        var root = document.createElement('div');
        root.className = 'lyrics-overlay size-' + savedSize;
        root.setAttribute('data-playing', 'false');
        root.innerHTML =
            '<div class="lyrics-backdrop">' +
                '<img class="lyrics-bg-art" referrerpolicy="no-referrer" alt="">' +
                '<div class="lyrics-bg-scrim"></div>' +
            '</div>' +
            '<div class="lyrics-shell" role="dialog" aria-modal="true" aria-label="Lirik Lagu">' +
                '<header class="lyrics-header">' +
                    '<div class="lyrics-track-meta">' +
                        '<img class="lyrics-cover" width="44" height="44" referrerpolicy="no-referrer" alt="">' +
                        '<div class="lyrics-track-text">' +
                            '<div class="lyrics-track-title">Memuat lirik...</div>' +
                            '<div class="lyrics-track-sub"></div>' +
                        '</div>' +
                    '</div>' +
                    '<div class="lyrics-header-actions">' +
                        '<span class="lyrics-sync-badge" style="display:none;"></span>' +
                        '<div class="lyrics-offset-group" style="display:none;">' +
                            '<button class="ui-btn ui-btn--sm lyrics-nudge-down" type="button" title="Majukan lirik 0.5 detik">-0.5s</button>' +
                            '<button class="ui-btn ui-btn--sm lyrics-nudge-reset" type="button" title="Reset sinkronisasi">0.0s</button>' +
                            '<button class="ui-btn ui-btn--sm lyrics-nudge-up" type="button" title="Mundurkan lirik 0.5 detik">+0.5s</button>' +
                        '</div>' +
                        '<button class="ui-btn ui-btn--sm lyrics-size-btn" type="button" title="Ubah ukuran teks lirik">Aa</button>' +
                        '<button class="ui-btn ui-btn--sm lyrics-search-toggle-btn" type="button" title="Cari atau ganti sumber lirik">' + ICONS.search + '<span>Cari</span></button>' +
                        '<button class="lyrics-close-btn" type="button" aria-label="Tutup Lirik" title="Tutup (Esc)">' + ICONS.close + '</button>' +
                    '</div>' +
                '</header>' +
                '<div class="lyrics-search-panel" style="display:none;">' +
                    '<form class="lyrics-search-form">' +
                        '<label class="ui-sr-only" for="lyricsManualSearchInput">Cari judul lagu atau artis</label>' +
                        '<input id="lyricsManualSearchInput" class="ui-input lyrics-search-input" type="search" placeholder="Cari judul lagu atau artis..." autocomplete="off">' +
                        '<button class="ui-btn ui-btn--primary ui-btn--sm lyrics-search-submit" type="submit">Cari</button>' +
                        '<button class="ui-btn ui-btn--sm lyrics-search-close" type="button">Tutup</button>' +
                    '</form>' +
                    '<div class="lyrics-search-results"></div>' +
                '</div>' +
                '<div class="lyrics-body-grid">' +
                    '<aside class="lyrics-art-panel" aria-label="Info lagu">' +
                        '<div class="lyrics-art-frame">' +
                            '<span class="lyrics-art-halo" aria-hidden="true"></span>' +
                            '<img class="lyrics-stage-cover" width="260" height="260" referrerpolicy="no-referrer" alt="">' +
                        '</div>' +
                        '<div class="lyrics-art-meta">' +
                            '<div class="lyrics-art-title-row">' +
                                '<h2 class="lyrics-art-title">Memuat lirik...</h2>' +
                                '<span class="ui-eq-bars" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></span>' +
                            '</div>' +
                            '<p class="lyrics-art-sub"></p>' +
                        '</div>' +
                        '<p class="lyrics-art-hint">Klik baris lirik untuk fokus sing-along. Spasi untuk Play/Pause.</p>' +
                    '</aside>' +
                    '<div class="lyrics-stage-wrap">' +
                        '<div class="lyrics-stage"></div>' +
                        '<button class="ui-btn ui-btn--primary ui-btn--sm lyrics-follow-btn" type="button" style="display:none;">Ikuti Lirik Aktif</button>' +
                    '</div>' +
                '</div>' +
                '<footer class="lyrics-footer">' +
                    '<div class="lyrics-progress-row">' +
                        '<span class="lyrics-elapsed">0:00</span>' +
                        '<div class="lyrics-progress-bar"><div class="lyrics-progress-fill"></div></div>' +
                        '<span class="lyrics-duration">0:00</span>' +
                    '</div>' +
                    '<div class="lyrics-footer-controls">' +
                        '<span class="lyrics-source-note"></span>' +
                        '<div class="lyrics-footer-btns">' +
                            '<button class="lyrics-play-btn ui-interactive" type="button" style="display:none;" aria-label="Putar atau jeda" title="Play / Pause (Spasi)">' +
                                '<span class="ui-icon-play">' + ICONS.play + '</span>' +
                                '<span class="ui-icon-pause">' + ICONS.pause + '</span>' +
                            '</button>' +
                            '<button class="ui-btn ui-btn--danger ui-btn--sm lyrics-skip-btn" type="button" style="display:none;">Skip Lagu</button>' +
                        '</div>' +
                    '</div>' +
                '</footer>' +
            '</div>';
        document.body.appendChild(root);

        var bgArtEl = root.querySelector('.lyrics-bg-art');
        var coverEl = root.querySelector('.lyrics-cover');
        var stageCoverEl = root.querySelector('.lyrics-stage-cover');
        var titleEl = root.querySelector('.lyrics-track-title');
        var subEl = root.querySelector('.lyrics-track-sub');
        var artTitleEl = root.querySelector('.lyrics-art-title');
        var artSubEl = root.querySelector('.lyrics-art-sub');
        var artHintEl = root.querySelector('.lyrics-art-hint');
        var syncBadgeEl = root.querySelector('.lyrics-sync-badge');
        var offsetGroupEl = root.querySelector('.lyrics-offset-group');
        var nudgeDownBtn = root.querySelector('.lyrics-nudge-down');
        var nudgeResetBtn = root.querySelector('.lyrics-nudge-reset');
        var nudgeUpBtn = root.querySelector('.lyrics-nudge-up');
        var sizeBtn = root.querySelector('.lyrics-size-btn');
        var searchToggleBtn = root.querySelector('.lyrics-search-toggle-btn');
        var searchPanelEl = root.querySelector('.lyrics-search-panel');
        var searchFormEl = root.querySelector('.lyrics-search-form');
        var searchInputEl = root.querySelector('.lyrics-search-input');
        var searchSubmitBtn = root.querySelector('.lyrics-search-submit');
        var searchCloseBtn = root.querySelector('.lyrics-search-close');
        var searchResultsEl = root.querySelector('.lyrics-search-results');
        var closeBtn = root.querySelector('.lyrics-close-btn');
        var stageEl = root.querySelector('.lyrics-stage');
        var followBtn = root.querySelector('.lyrics-follow-btn');
        var elapsedEl = root.querySelector('.lyrics-elapsed');
        var durationEl = root.querySelector('.lyrics-duration');
        var progressBarEl = root.querySelector('.lyrics-progress-bar');
        var progressFillEl = root.querySelector('.lyrics-progress-fill');
        var sourceNoteEl = root.querySelector('.lyrics-source-note');
        var playBtn = root.querySelector('.lyrics-play-btn');
        var skipBtn = root.querySelector('.lyrics-skip-btn');

        var st = {
            open: false,
            track: null,
            videoId: '',
            lyrics: null,
            activeIdx: -2,
            spotlightIdx: -1,
            autoScroll: true,
            offsetSec: 0,
            offsetsByVid: {},
            size: savedSize,
            fetchSeq: 0,
            lastElapsedSec: 0,
            isPlaying: false,
            hostOnline: false,
            canSeek: false,
            lineEls: [],
            plainLineEls: [],
            options: {}
        };

        function updateFollowVisibility() {
            var show = !!(st.lyrics && st.lyrics.synced && !st.autoScroll);
            followBtn.style.display = show ? 'inline-flex' : 'none';
        }

        function updateOffsetLabel() {
            var v = Math.round(st.offsetSec * 10) / 10;
            nudgeResetBtn.textContent = (v > 0 ? '+' : '') + v.toFixed(1) + 's';
        }

        function setThumb(url, videoId) {
            var fb = videoId ? ('https://i.ytimg.com/vi/' + encodeURIComponent(videoId) + '/hqdefault.jpg') : '';
            var src = url || fb;
            [coverEl, stageCoverEl, bgArtEl].forEach(function (img) {
                if (!img) return;
                img.onerror = function () {
                    if (fb && img.src !== fb) img.src = fb;
                    else img.onerror = null;
                };
                img.src = src;
            });
        }

        function scrollLineIntoCenter(lineEl, immediate) {
            if (!lineEl) return;
            var targetTop = lineEl.offsetTop - (stageEl.clientHeight * 0.38) + (lineEl.clientHeight / 2);
            stageEl.scrollTo({
                top: Math.max(0, targetTop),
                behavior: immediate ? 'auto' : 'smooth'
            });
        }

        function scrollToActiveLine(immediate) {
            if (!st.autoScroll || st.activeIdx < 0 || !st.lineEls[st.activeIdx]) return;
            scrollLineIntoCenter(st.lineEls[st.activeIdx], immediate);
        }

        function setPlainSpotlight(idx) {
            if (!st.plainLineEls.length) return;
            if (idx < 0 || idx >= st.plainLineEls.length) {
                st.spotlightIdx = -1;
            } else {
                st.spotlightIdx = idx;
            }
            var hasSpot = st.spotlightIdx >= 0;
            for (var i = 0; i < st.plainLineEls.length; i++) {
                var elLine = st.plainLineEls[i];
                var isSpot = i === st.spotlightIdx;
                elLine.classList.toggle('is-spotlight', isSpot);
                elLine.classList.toggle('is-dimmed', hasSpot && !isSpot);
            }
            if (hasSpot) {
                scrollLineIntoCenter(st.plainLineEls[st.spotlightIdx], false);
            }
        }

        function renderLyricsBody() {
            st.lineEls = [];
            st.plainLineEls = [];
            st.activeIdx = -2;
            st.spotlightIdx = -1;
            var data = st.lyrics;

            if (!st.track) {
                syncBadgeEl.style.display = 'none';
                offsetGroupEl.style.display = 'none';
                sourceNoteEl.textContent = '';
                stageEl.innerHTML = '<div class="lyrics-empty">Belum ada lagu diputar.</div>';
                return;
            }

            if (!data) {
                syncBadgeEl.style.display = 'none';
                offsetGroupEl.style.display = 'none';
                sourceNoteEl.textContent = 'Mencari lirik...';
                stageEl.innerHTML = '<div class="lyrics-empty"><div class="lyrics-pulse">♪</div>Mencari lirik untuk "' + esc(st.track.title) + '"...</div>';
                return;
            }

            if (!data.found) {
                syncBadgeEl.style.display = 'inline-flex';
                syncBadgeEl.textContent = 'Tidak ditemukan';
                offsetGroupEl.style.display = 'none';
                sourceNoteEl.textContent = '';
                stageEl.innerHTML =
                    '<div class="lyrics-empty">' +
                        '<strong>Lirik tidak ditemukan otomatis</strong>' +
                        '<p style="margin:0;color:var(--text-secondary);font-size:0.86rem;max-width:380px;">Coba cari manual berdasarkan judul lagu atau artis.</p>' +
                        '<div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin-top:6px;">' +
                            '<button class="ui-btn ui-btn--primary ui-btn--sm lyrics-open-search-btn" type="button">' + ICONS.search + '<span>Cari Lirik Manual</span></button>' +
                            '<button class="ui-btn ui-btn--sm lyrics-retry-btn" type="button">Coba Ulang</button>' +
                        '</div>' +
                    '</div>';
                return;
            }

            if (data.synced && Array.isArray(data.lines) && data.lines.length > 0) {
                syncBadgeEl.style.display = 'inline-flex';
                syncBadgeEl.textContent = 'Live Sync';
                offsetGroupEl.style.display = 'inline-flex';
                updateOffsetLabel();
                var srcLabel = cleanSourceLabel(data.source, 'LRCLIB (Synced)');
                sourceNoteEl.textContent = 'Sumber: ' + srcLabel + (st.canSeek ? ' • Klik baris untuk lompat' : '');
                if (artHintEl) {
                    artHintEl.textContent = st.canSeek
                        ? 'Klik baris lirik untuk lompat. Spasi untuk Play/Pause.'
                        : 'Sinkron otomatis mengikuti lagu. Spasi untuk Play/Pause.';
                }

                var introHtml = '<div class="lyrics-intro-pill">Bersiap bernyanyi...</div>';
                var linesHtml = data.lines.map(function (ln, idx) {
                    var cls = 'lyrics-line' + (ln.isBreak ? ' is-break' : '') + (st.canSeek ? ' is-clickable' : '');
                    return '<div class="' + cls + '" data-idx="' + idx + '" data-ms="' + Number(ln.timeMs || 0) + '">' + esc(ln.text) + '</div>';
                }).join('');

                stageEl.innerHTML = '<div class="lyrics-lines-wrap">' + introHtml + linesHtml + '</div>';
                st.lineEls = Array.prototype.slice.call(stageEl.querySelectorAll('.lyrics-line'));
                stageEl.scrollTop = 0;
                updateActiveLine(st.lastElapsedSec, true);
                return;
            }

            // Unsynced plain lyrics with interactive tap-to-spotlight sing-along
            syncBadgeEl.style.display = 'inline-flex';
            syncBadgeEl.textContent = 'Teks Lirik';
            offsetGroupEl.style.display = 'none';
            var plainSrc = cleanSourceLabel(data.source, 'YouTube Music');
            sourceNoteEl.textContent = 'Sumber: ' + plainSrc + ' • Klik baris atau pakai panah atas/bawah untuk sorot';
            if (artHintEl) {
                artHintEl.textContent = 'Klik baris lirik atau tekan panah atas/bawah untuk sorot sing-along.';
            }

            var plain = data.plainLines || [];
            var plainIdx = 0;
            var plainHtml = plain.map(function (line) {
                if (!String(line || '').trim()) {
                    return '<div class="lyrics-plain-gap"></div>';
                }
                var out = '<div class="lyrics-plain-line" data-plain-idx="' + plainIdx + '">' + esc(line) + '</div>';
                plainIdx += 1;
                return out;
            }).join('');

            stageEl.innerHTML = '<div class="lyrics-lines-wrap is-plain">' + plainHtml + '</div>';
            st.plainLineEls = Array.prototype.slice.call(stageEl.querySelectorAll('.lyrics-plain-line'));
            stageEl.scrollTop = 0;
        }

        function updateActiveLine(elapsedSec, forceScroll) {
            if (!st.open || !st.lyrics || !st.lyrics.synced || !st.lineEls.length) return;
            var lines = st.lyrics.lines;
            var targetMs = (Number(elapsedSec || 0) + st.offsetSec) * 1000;

            var newIdx = -1;
            for (var i = 0; i < lines.length; i++) {
                if (lines[i].timeMs <= targetMs) {
                    newIdx = i;
                } else {
                    break;
                }
            }

            if (newIdx === st.activeIdx && !forceScroll) return;
            st.activeIdx = newIdx;

            var introEl = stageEl.querySelector('.lyrics-intro-pill');
            if (introEl) {
                introEl.classList.toggle('is-visible', newIdx === -1);
            }

            for (var j = 0; j < st.lineEls.length; j++) {
                var elLine = st.lineEls[j];
                elLine.classList.toggle('is-active', j === newIdx);
                elLine.classList.toggle('is-past', newIdx >= 0 && j < newIdx);
                elLine.classList.toggle('is-upcoming', j > newIdx);
            }

            if (st.autoScroll && newIdx >= 0) {
                scrollToActiveLine(forceScroll);
            }
        }

        async function fetchLyricsForTrack(track, forceRefresh) {
            if (!track || !track.video_id) return;
            var vid = String(track.video_id);
            if (!forceRefresh && Object.prototype.hasOwnProperty.call(clientCache, vid)) {
                st.lyrics = clientCache[vid];
                renderLyricsBody();
                return;
            }

            var mySeq = ++st.fetchSeq;
            st.lyrics = null;
            renderLyricsBody();

            try {
                var qs = 'api.php?action=lyrics&video_id=' + encodeURIComponent(vid)
                    + '&title=' + encodeURIComponent(track.title || '')
                    + '&artist=' + encodeURIComponent(track.artist || '')
                    + '&duration_sec=' + encodeURIComponent(String(track.duration_sec || 0))
                    + (forceRefresh ? '&refresh=1' : '');
                var res = await fetch(qs);
                var data = await res.json();
                if (!res.ok || !data.ok) {
                    throw new Error(data.error || ('HTTP ' + res.status));
                }
                if (mySeq !== st.fetchSeq || vid !== st.videoId) return;
                clientCache[vid] = data;
                st.lyrics = data;
                renderLyricsBody();
            } catch (err) {
                if (mySeq !== st.fetchSeq || vid !== st.videoId) return;
                st.lyrics = { found: false, synced: false, lines: [], plainLines: [], error: err.message };
                renderLyricsBody();
            }
        }

        function applyPlayback(playback) {
            playback = playback || {};
            var track = playback.track || null;
            st.lastElapsedSec = Number(playback.elapsedSec || 0);
            st.isPlaying = !!playback.isPlaying;
            st.hostOnline = playback.hostOnline !== false;
            st.canSeek = !!playback.canSeek;

            root.setAttribute('data-playing', st.isPlaying ? 'true' : 'false');
            if (progressBarEl) {
                progressBarEl.classList.toggle('is-seekable', st.canSeek && typeof st.options.onSeek === 'function');
            }

            if (!track) {
                if (st.videoId !== '') {
                    st.track = null;
                    st.videoId = '';
                    st.lyrics = null;
                    titleEl.textContent = 'Belum ada lagu diputar';
                    subEl.textContent = 'Pilih lagu untuk mulai sing-along';
                    if (artTitleEl) artTitleEl.textContent = 'Belum ada lagu diputar';
                    if (artSubEl) artSubEl.textContent = 'Pilih lagu untuk mulai sing-along';
                    renderLyricsBody();
                }
                elapsedEl.textContent = '0:00';
                durationEl.textContent = '0:00';
                progressFillEl.style.width = '0%';
                playBtn.style.display = 'none';
                skipBtn.style.display = 'none';
                return;
            }

            var vid = String(track.video_id || '');
            var trackChanged = vid !== st.videoId;
            st.track = track;

            if (trackChanged) {
                st.videoId = vid;
                st.autoScroll = true;
                st.offsetSec = st.offsetsByVid[vid] || 0;
                closeSearchPanel();
                if (searchResultsEl) searchResultsEl.innerHTML = '';
                if (searchInputEl) searchInputEl.value = '';
                updateFollowVisibility();
                setThumb(track.thumbnail_url, vid);
                var tTitle = track.title || 'Untitled';
                var tArtist = track.artist || 'YouTube Music';
                titleEl.textContent = tTitle;
                subEl.textContent = tArtist;
                if (artTitleEl) artTitleEl.textContent = tTitle;
                if (artSubEl) artSubEl.textContent = tArtist;
                if (st.open) {
                    fetchLyricsForTrack(track, false);
                }
            }

            var total = Number(track.duration_sec || 0);
            var elapsed = st.lastElapsedSec;
            if (total > 0 && elapsed > total) elapsed = total;
            elapsedEl.textContent = fmtSec(elapsed);
            durationEl.textContent = track.duration_text || fmtSec(total);
            progressFillEl.style.width = total > 0 ? Math.min(100, (elapsed / total) * 100).toFixed(1) + '%' : '0%';

            if (playback.canControl && typeof st.options.onTogglePlay === 'function') {
                playBtn.style.display = 'inline-flex';
                playBtn.setAttribute('aria-pressed', st.isPlaying ? 'true' : 'false');
                playBtn.setAttribute('aria-label', st.isPlaying ? 'Jeda lagu' : 'Putar lagu');
                playBtn.title = st.isPlaying ? 'Jeda (Spasi)' : 'Putar (Spasi)';
            } else {
                playBtn.style.display = 'none';
            }

            if (typeof st.options.onVoteSkip === 'function') {
                skipBtn.style.display = 'inline-flex';
                skipBtn.textContent = playback.skipLabel || 'Skip Lagu';
                skipBtn.disabled = !!playback.skipDisabled;
            } else {
                skipBtn.style.display = 'none';
            }

            if (st.open) {
                updateActiveLine(elapsed, false);
            }
        }

        function pauseAutoScroll() {
            if (st.lyrics && st.lyrics.synced && st.autoScroll) {
                st.autoScroll = false;
                updateFollowVisibility();
            }
        }

        stageEl.addEventListener('wheel', pauseAutoScroll, { passive: true });
        stageEl.addEventListener('touchstart', pauseAutoScroll, { passive: true });
        stageEl.addEventListener('pointerdown', function (e) {
            if (!e.target.closest('.lyrics-line.is-clickable')) {
                pauseAutoScroll();
            }
        }, { passive: true });

        if (progressBarEl) {
            progressBarEl.addEventListener('click', function (e) {
                if (!st.canSeek || typeof st.options.onSeek !== 'function' || !st.track) return;
                var total = Number(st.track.duration_sec || 0);
                if (total <= 0) return;
                var rect = progressBarEl.getBoundingClientRect();
                var ratio = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
                st.options.onSeek(ratio * total);
            });
        }

        async function runManualSearch() {
            var q = (searchInputEl.value || '').trim();
            if (!q) return;
            searchSubmitBtn.disabled = true;
            searchResultsEl.innerHTML = '<div style="padding:10px;color:var(--text-secondary);font-size:0.82rem;">Mencari lirik...</div>';
            try {
                var res = await fetch('api.php?action=lyrics_search&q=' + encodeURIComponent(q));
                var data = await res.json();
                if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                var items = data.items || [];
                if (items.length === 0) {
                    searchResultsEl.innerHTML = '<div style="padding:10px;color:var(--text-muted);font-size:0.82rem;">Tidak ada hasil untuk "' + esc(q) + '". Coba kata kunci lebih pendek.</div>';
                    return;
                }
                searchResultsEl.innerHTML = items.map(function (it) {
                    var badge = it.synced
                        ? '<span class="lyrics-sync-badge">Synced</span>'
                        : '<span class="badge">' + esc(cleanSourceLabel(it.source, 'Teks')) + '</span>';
                    var dur = it.durationSec > 0 ? (' • ' + fmtSec(it.durationSec)) : '';
                    return '<div class="lyrics-search-row">' +
                        '<div style="min-width:0;flex:1;">' +
                            '<div class="lyrics-search-title">' + esc(it.title) + '</div>' +
                            '<div class="lyrics-search-sub">' + esc(it.artist || 'Unknown') + dur + '</div>' +
                        '</div>' +
                        badge +
                        '<button class="ui-btn ui-btn--primary ui-btn--sm lyrics-pick-btn" type="button" data-pick=\'' + esc(JSON.stringify(it)) + '\'>Pakai</button>' +
                    '</div>';
                }).join('');
            } catch (err) {
                searchResultsEl.innerHTML = '<div style="padding:10px;color:#fecaca;font-size:0.82rem;">' + esc(err.message) + '</div>';
            } finally {
                searchSubmitBtn.disabled = false;
            }
        }

        function openSearchPanel(autoSearch) {
            if (!searchPanelEl) return;
            searchPanelEl.style.display = '';
            if (st.track && !searchInputEl.value) {
                searchInputEl.value = String(st.track.title || '').replace(/\([^)]*\)|\[[^\]]*\]/g, '').trim();
            }
            searchInputEl.focus();
            if (autoSearch && searchInputEl.value.trim()) {
                runManualSearch();
            }
        }

        function closeSearchPanel() {
            if (searchPanelEl) searchPanelEl.style.display = 'none';
        }

        if (searchToggleBtn) {
            searchToggleBtn.addEventListener('click', function () {
                if (searchPanelEl.style.display === 'none') {
                    searchInputEl.value = st.track ? String(st.track.title || '').replace(/\([^)]*\)|\[[^\]]*\]/g, '').trim() : '';
                    openSearchPanel(false);
                } else {
                    closeSearchPanel();
                }
            });
        }
        if (searchCloseBtn) {
            searchCloseBtn.addEventListener('click', closeSearchPanel);
        }
        if (searchFormEl) {
            searchFormEl.addEventListener('submit', function (e) {
                e.preventDefault();
                runManualSearch();
            });
        }
        if (searchResultsEl) {
            searchResultsEl.addEventListener('click', async function (e) {
                var pickBtn = e.target.closest('.lyrics-pick-btn');
                if (!pickBtn || !st.videoId) return;
                pickBtn.disabled = true;
                try {
                    var pick = JSON.parse(pickBtn.dataset.pick || '{}');
                    var res = await fetch('api.php?action=lyrics_pick', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            video_id: st.videoId,
                            kind: pick.kind,
                            lrclib_id: pick.lrclibId || 0,
                            ytm_vid: pick.videoId || ''
                        })
                    });
                    var data = await res.json();
                    if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                    clientCache[st.videoId] = data;
                    st.lyrics = data;
                    st.autoScroll = true;
                    closeSearchPanel();
                    renderLyricsBody();
                } catch (err) {
                    pickBtn.disabled = false;
                    searchResultsEl.insertAdjacentHTML('afterbegin', '<div style="padding:6px 10px;color:#fecaca;font-size:0.8rem;">' + esc(err.message) + '</div>');
                }
            });
        }

        stageEl.addEventListener('click', function (e) {
            var openSearchBtn = e.target.closest('.lyrics-open-search-btn');
            if (openSearchBtn) {
                searchInputEl.value = st.track ? String(st.track.title || '').replace(/\([^)]*\)|\[[^\]]*\]/g, '').trim() : '';
                openSearchPanel(true);
                return;
            }
            var retryBtn = e.target.closest('.lyrics-retry-btn');
            if (retryBtn && st.track) {
                fetchLyricsForTrack(st.track, true);
                return;
            }
            var lineEl = e.target.closest('.lyrics-line.is-clickable');
            if (lineEl && st.canSeek && typeof st.options.onSeek === 'function') {
                var targetSec = Math.max(0, Number(lineEl.dataset.ms || 0) / 1000 - st.offsetSec);
                st.autoScroll = true;
                updateFollowVisibility();
                st.options.onSeek(targetSec);
                return;
            }
            var plainEl = e.target.closest('.lyrics-plain-line');
            if (plainEl) {
                var pIdx = Number(plainEl.dataset.plainIdx);
                setPlainSpotlight(pIdx === st.spotlightIdx ? -1 : pIdx);
            }
        });

        followBtn.addEventListener('click', function () {
            st.autoScroll = true;
            updateFollowVisibility();
            scrollToActiveLine(false);
        });

        nudgeDownBtn.addEventListener('click', function () {
            st.offsetSec = Math.max(-15, Math.round((st.offsetSec - 0.5) * 10) / 10);
            if (st.videoId) st.offsetsByVid[st.videoId] = st.offsetSec;
            updateOffsetLabel();
            updateActiveLine(st.lastElapsedSec, false);
        });

        nudgeUpBtn.addEventListener('click', function () {
            st.offsetSec = Math.min(15, Math.round((st.offsetSec + 0.5) * 10) / 10);
            if (st.videoId) st.offsetsByVid[st.videoId] = st.offsetSec;
            updateOffsetLabel();
            updateActiveLine(st.lastElapsedSec, false);
        });

        nudgeResetBtn.addEventListener('click', function () {
            st.offsetSec = 0;
            if (st.videoId) st.offsetsByVid[st.videoId] = 0;
            updateOffsetLabel();
            updateActiveLine(st.lastElapsedSec, false);
        });

        sizeBtn.addEventListener('click', function () {
            var nextIdx = (SIZE_ORDER.indexOf(st.size) + 1) % SIZE_ORDER.length;
            root.classList.remove('size-' + st.size);
            st.size = SIZE_ORDER[nextIdx];
            root.classList.add('size-' + st.size);
            localStorage.setItem('rytm_lyrics_size', st.size);
            if (st.lyrics && st.lyrics.synced) {
                scrollToActiveLine(true);
            } else if (st.spotlightIdx >= 0 && st.plainLineEls[st.spotlightIdx]) {
                scrollLineIntoCenter(st.plainLineEls[st.spotlightIdx], true);
            }
        });

        playBtn.addEventListener('click', function () {
            if (typeof st.options.onTogglePlay === 'function') st.options.onTogglePlay();
        });

        skipBtn.addEventListener('click', function () {
            if (typeof st.options.onVoteSkip === 'function') st.options.onVoteSkip();
        });

        function close() {
            st.open = false;
            root.classList.remove('open');
        }

        closeBtn.addEventListener('click', close);
        document.addEventListener('keydown', function (e) {
            if (!st.open) return;
            if (e.key === 'Escape') {
                if (searchPanelEl && searchPanelEl.style.display !== 'none') {
                    closeSearchPanel();
                } else {
                    close();
                }
                return;
            }
            var tag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
            if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

            if (e.key === 'ArrowDown' && st.plainLineEls.length > 0 && !(st.lyrics && st.lyrics.synced)) {
                e.preventDefault();
                setPlainSpotlight(Math.min(st.plainLineEls.length - 1, st.spotlightIdx + 1));
            } else if (e.key === 'ArrowUp' && st.plainLineEls.length > 0 && !(st.lyrics && st.lyrics.synced)) {
                e.preventDefault();
                setPlainSpotlight(Math.max(0, st.spotlightIdx - 1));
            }
        });

        overlaySingleton = {
            open: function (playback, options) {
                st.options = options || st.options || {};
                st.open = true;
                st.autoScroll = true;
                root.classList.add('open');
                applyPlayback(playback);
                if (st.track && (!st.lyrics || st.lyrics.videoId !== st.videoId)) {
                    fetchLyricsForTrack(st.track, false);
                } else {
                    updateFollowVisibility();
                    scrollToActiveLine(true);
                }
            },
            close: close,
            isOpen: function () {
                return st.open;
            },
            sync: function (playback, options) {
                if (options) st.options = options;
                applyPlayback(playback);
            },
            tickTime: function (elapsedSec) {
                if (!st.open) return;
                st.lastElapsedSec = Number(elapsedSec || 0);
                var total = st.track ? Number(st.track.duration_sec || 0) : 0;
                var shown = total > 0 && st.lastElapsedSec > total ? total : st.lastElapsedSec;
                elapsedEl.textContent = fmtSec(shown);
                progressFillEl.style.width = total > 0 ? Math.min(100, (shown / total) * 100).toFixed(1) + '%' : '0%';
                updateActiveLine(shown, false);
            }
        };

        return overlaySingleton;
    }

    window.getLyricsOverlay = createLyricsSingleton;
})();
