(function () {
    'use strict';

    function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function fmtDurationWords(totalSec) {
        var s = Math.max(0, Math.floor(Number(totalSec) || 0));
        if (s <= 0) return '0 mnt';
        var h = Math.floor(s / 3600);
        var m = Math.floor((s % 3600) / 60);
        if (h > 0) {
            return h + 'j ' + m + 'm';
        }
        return Math.max(1, m) + ' mnt';
    }

    function fmtHour(hr) {
        if (hr === null || hr === undefined || hr === '') return '-';
        var h = Math.max(0, Math.min(23, Number(hr) || 0));
        return (h < 10 ? '0' : '') + h + ':00';
    }

    function thumbUrl(url, videoId) {
        var fb = videoId ? ('https://i.ytimg.com/vi/' + encodeURIComponent(videoId) + '/hqdefault.jpg') : '';
        return { primary: url || fb, fallback: fb };
    }

    function thumbImg(url, videoId, cls) {
        var t = thumbUrl(url, videoId);
        return '<img class="' + esc(cls) + '" referrerpolicy="no-referrer" loading="lazy" src="' + esc(t.primary) + '" data-fb="' + esc(t.fallback) + '" onerror="if(this.dataset.fb&&this.src!==this.dataset.fb){this.src=this.dataset.fb;}else{this.onerror=null;}" alt="">';
    }

    function trackPayloadAttr(item) {
        return esc(JSON.stringify({
            videoId: item.video_id,
            title: item.title,
            artist: item.artist || '',
            durationText: '',
            durationSec: 0,
            thumbnail: item.thumbnail_url || ''
        }));
    }

    var ICONS = {
        play: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7.5 5.5l11 6.5-11 6.5V5.5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>',
        share: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="4" y="4" width="16" height="16" rx="4" fill="none" stroke="currentColor" stroke-width="1.75"/><circle cx="12" cy="12" r="3.5" fill="none" stroke="currentColor" stroke-width="1.75"/><circle cx="16.8" cy="7.2" r="1" fill="currentColor"/></svg>',
        refresh: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 12a8 8 0 1 1-2.3-5.6L20 8.5M20 4v4.5h-4.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        chevron: '<svg viewBox="0 0 24 24" class="ui-select-chevron" aria-hidden="true" focusable="false"><path d="M6 14l6-6 6 6" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        close: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>'
    };

    function trackActionHtml(item, isPrimary) {
        if (item.queue_status === 'banned') {
            return '<span class="recap-status-pill recap-status-pill--banned">Di-Ban</span>';
        }
        if (item.queue_status === 'playing') {
            return '<span class="recap-status-pill recap-status-pill--playing">Sedang Diputar</span>';
        }
        if (item.queue_status === 'pending') {
            return '<span class="recap-status-pill recap-status-pill--queued">✓ Di Antrean</span>';
        }
        var cls = isPrimary
            ? 'ui-btn ui-btn--primary ui-btn--sm recap-enqueue-btn'
            : 'ui-btn ui-btn--sm recap-enqueue-btn';
        return '<button class="' + cls + '" type="button" data-track=\'' + trackPayloadAttr(item) + '\'>+ Putar Lagi</button>';
    }

    // Shared Wrapped Story modal singleton
    var storySingleton = null;

    function ensureStoryModal() {
        if (storySingleton) return storySingleton;

        var overlay = document.createElement('div');
        overlay.className = 'recap-story-overlay';
        overlay.innerHTML =
            '<div class="recap-story-frame" role="dialog" aria-modal="true" aria-label="Wrapped Recap Story">' +
                '<div class="recap-story-bars"></div>' +
                '<div class="recap-story-topbar">' +
                    '<span class="recap-story-label"></span>' +
                    '<div style="display:flex;align-items:center;gap:8px;">' +
                        '<button class="ui-btn ui-btn--sm recap-story-ig-btn" type="button">' + ICONS.share + '<span>Story IG</span></button>' +
                        '<button class="recap-story-close" type="button" aria-label="Tutup Story">' + ICONS.close + '</button>' +
                    '</div>' +
                '</div>' +
                '<div class="recap-story-stage"></div>' +
                '<div class="recap-story-nav">' +
                    '<button class="ui-btn ui-btn--sm recap-story-prev" type="button">Sebelumnya</button>' +
                    '<span class="recap-story-step">1 / 5</span>' +
                    '<button class="ui-btn ui-btn--primary ui-btn--sm recap-story-next" type="button">Lanjut</button>' +
                '</div>' +
            '</div>';
        document.body.appendChild(overlay);

        var barsEl = overlay.querySelector('.recap-story-bars');
        var labelEl = overlay.querySelector('.recap-story-label');
        var stageEl = overlay.querySelector('.recap-story-stage');
        var stepEl = overlay.querySelector('.recap-story-step');
        var prevBtn = overlay.querySelector('.recap-story-prev');
        var nextBtn = overlay.querySelector('.recap-story-next');
        var closeBtn = overlay.querySelector('.recap-story-close');
        var storyIgBtn = overlay.querySelector('.recap-story-ig-btn');
        var frameEl = overlay.querySelector('.recap-story-frame');

        var state = {
            recap: null,
            slides: [],
            idx: 0,
            timer: null,
            onEnqueue: null
        };

        function stopTimer() {
            if (state.timer) {
                clearInterval(state.timer);
                state.timer = null;
            }
        }

        function close() {
            stopTimer();
            overlay.classList.remove('open');
        }

        function renderSlide() {
            if (!state.slides.length) return;
            var s = state.slides[state.idx];
            frameEl.className = 'recap-story-frame ' + s.theme;
            barsEl.innerHTML = state.slides.map(function (_, i) {
                var cls = i < state.idx ? 'done' : (i === state.idx ? 'active' : '');
                return '<div class="recap-story-bar"><span class="' + cls + '"></span></div>';
            }).join('');
            stageEl.innerHTML = s.html;
            stepEl.textContent = (state.idx + 1) + ' / ' + state.slides.length;
            prevBtn.disabled = state.idx === 0;
            nextBtn.textContent = state.idx === state.slides.length - 1 ? 'Selesai' : 'Lanjut';

            stopTimer();
            state.timer = setInterval(function () {
                if (!overlay.classList.contains('open')) {
                    stopTimer();
                    return;
                }
                if (state.idx < state.slides.length - 1) {
                    state.idx++;
                    renderSlide();
                } else {
                    stopTimer();
                }
            }, 6500);
        }

        prevBtn.addEventListener('click', function () {
            if (state.idx > 0) {
                state.idx--;
                renderSlide();
            }
        });

        nextBtn.addEventListener('click', function () {
            if (state.idx < state.slides.length - 1) {
                state.idx++;
                renderSlide();
            } else {
                close();
            }
        });

        closeBtn.addEventListener('click', close);
        if (storyIgBtn) {
            storyIgBtn.addEventListener('click', function () {
                if (!state.recap || typeof window.openRecapIgExport !== 'function') return;
                stopTimer();
                var curSlide = state.slides[state.idx];
                window.openRecapIgExport(state.recap, curSlide ? curSlide.exportTpl : 'ringkas');
            });
        }
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) close();
        });

        stageEl.addEventListener('click', function (e) {
            var enqBtn = e.target.closest('.recap-enqueue-btn');
            if (enqBtn && typeof state.onEnqueue === 'function') {
                e.stopPropagation();
                stopTimer();
                try {
                    var track = JSON.parse(enqBtn.dataset.track || '{}');
                    state.onEnqueue(track, enqBtn);
                } catch (_) {}
                return;
            }
            if (e.target.closest('button, a, select, input')) return;
            var rect = stageEl.getBoundingClientRect();
            var relX = e.clientX - rect.left;
            if (relX < rect.width * 0.35) {
                if (state.idx > 0) {
                    state.idx--;
                    renderSlide();
                }
            } else if (state.idx < state.slides.length - 1) {
                state.idx++;
                renderSlide();
            } else {
                close();
            }
        });

        document.addEventListener('keydown', function (e) {
            if (!overlay.classList.contains('open')) return;
            if (typeof window.isRecapIgExportOpen === 'function' && window.isRecapIgExportOpen()) return;
            if (e.key === 'Escape') {
                close();
            } else if (e.key === 'ArrowRight') {
                if (state.idx < state.slides.length - 1) {
                    state.idx++;
                    renderSlide();
                } else {
                    close();
                }
            } else if (e.key === 'ArrowLeft') {
                if (state.idx > 0) {
                    state.idx--;
                    renderSlide();
                }
            }
        });

        function buildSlides(recap) {
            var sum = recap.summary || {};
            var songs = recap.top_songs || [];
            var artists = recap.top_artists || [];
            var reqs = recap.top_requesters || [];
            var vibe = sum.vibe || {};
            var top1 = songs[0] || null;
            var artist1 = artists[0] || null;
            var dj1 = reqs[0] || null;

            var slides = [];

            slides.push({
                theme: 'theme-1',
                exportTpl: 'ringkas',
                html:
                    '<div class="story-eyebrow">WRAPPED RECAP • ' + esc(recap.selected_month_label) + '</div>' +
                    '<h2 class="story-big-num">' + esc(sum.total_plays || 0) + '<span>lagu diputar</span></h2>' +
                    '<p class="story-lead">Total <strong>' + esc(fmtDurationWords(sum.known_duration_sec)) + '</strong> musik menemani ruangan dengan <strong>' + esc(sum.unique_songs || 0) + ' lagu unik</strong> dari <strong>' + esc(sum.unique_artists || 0) + ' artis</strong>.</p>' +
                    (sum.peak_day ? '<div class="story-pill-box">Hari paling ramai: <strong>' + esc(sum.peak_day.label) + '</strong> (' + esc(sum.peak_day.plays) + ' lagu)</div>' : '')
            });

            if (top1) {
                slides.push({
                    theme: 'theme-2',
                    exportTpl: 'top1',
                    html:
                        '<div class="story-eyebrow">#1 LAGU PALING SERING DIPUTAR</div>' +
                        '<div class="story-cover-wrap">' + thumbImg(top1.thumbnail_url, top1.video_id, 'story-cover') + '</div>' +
                        '<h2 class="story-title">' + esc(top1.title) + '</h2>' +
                        '<div class="story-sub">' + esc(top1.artist || 'YouTube Music') + '</div>' +
                        '<div class="story-pill-box">Diputar <strong>' + esc(top1.plays) + 'x</strong> periode ini</div>' +
                        '<div style="margin-top:12px;">' + trackActionHtml(top1) + '</div>'
                });
            }

            if (songs.length > 0) {
                slides.push({
                    theme: 'theme-3',
                    exportTpl: 'top5',
                    html:
                        '<div class="story-eyebrow">TOP 5 LAGU • ' + esc(recap.selected_month_label) + '</div>' +
                        '<div class="story-rank-list">' +
                        songs.slice(0, 5).map(function (it, i) {
                            return '<div class="story-rank-item">' +
                                '<span class="story-rank-num">' + (i + 1) + '</span>' +
                                thumbImg(it.thumbnail_url, it.video_id, 'story-mini-thumb') +
                                '<div class="story-rank-meta">' +
                                    '<div class="story-rank-title">' + esc(it.title) + '</div>' +
                                    '<div class="story-rank-sub">' + esc(it.artist || 'YouTube Music') + '</div>' +
                                '</div>' +
                                '<span class="story-count-tag">' + esc(it.plays) + 'x</span>' +
                            '</div>';
                        }).join('') +
                        '</div>'
                });
            }

            if (artist1) {
                slides.push({
                    theme: 'theme-4',
                    exportTpl: 'ringkas',
                    html:
                        '<div class="story-eyebrow">ARTIS TERFAVORIT</div>' +
                        '<div class="story-cover-wrap">' + thumbImg(artist1.thumbnail_url, '', 'story-cover round') + '</div>' +
                        '<h2 class="story-title">' + esc(artist1.artist) + '</h2>' +
                        '<div class="story-sub">' + esc(artist1.plays) + 'x diputar • ' + esc(artist1.unique_tracks) + ' judul lagu</div>' +
                        '<div class="story-rank-list" style="margin-top:12px;">' +
                        artists.slice(1, 5).map(function (ar, i) {
                            return '<div class="story-rank-item">' +
                                '<span class="story-rank-num">' + (i + 2) + '</span>' +
                                '<div class="story-rank-meta">' +
                                    '<div class="story-rank-title">' + esc(ar.artist) + '</div>' +
                                    '<div class="story-rank-sub">' + esc(ar.unique_tracks) + ' lagu • ' + esc(ar.top_song || '') + '</div>' +
                                '</div>' +
                                '<span class="story-count-tag">' + esc(ar.plays) + 'x</span>' +
                            '</div>';
                        }).join('') +
                        '</div>'
                });
            }

            slides.push({
                theme: 'theme-5',
                exportTpl: 'vibe',
                html:
                    '<div class="story-eyebrow">VIBE RUANGAN • ' + esc(vibe.badge || 'Recap') + '</div>' +
                    '<h2 class="story-title" style="font-size:1.45rem;">' + esc(vibe.title || 'LAN Party DJ') + '</h2>' +
                    '<p class="story-lead">' + esc(vibe.desc || '') + '</p>' +
                    '<div class="story-facts">' +
                        (dj1 ? '<div class="story-pill-box">Top DJ: <strong>' + esc(dj1.label) + '</strong> (' + esc(dj1.requests) + ' request)</div>' : '') +
                        (sum.peak_hour !== null && sum.peak_hour !== undefined ? '<div class="story-pill-box">Jam Paling Ramai: <strong>' + esc(fmtHour(sum.peak_hour)) + '</strong> (' + esc(sum.peak_hour_count) + ' lagu)</div>' : '') +
                        '<div class="story-pill-box">Skip Rate: <strong>' + esc(sum.skip_rate || 0) + '%</strong> • Request Teman <strong>' + esc(sum.request_plays || 0) + '</strong> vs Auto-Radio <strong>' + esc(sum.autoradio_plays || 0) + '</strong></div>' +
                    '</div>'
            });

            return slides;
        }

        storySingleton = {
            open: function (recap, onEnqueue) {
                state.recap = recap;
                state.onEnqueue = onEnqueue || null;
                state.slides = buildSlides(recap);
                state.idx = 0;
                labelEl.textContent = recap.selected_month_label || 'Recap';
                overlay.classList.add('open');
                renderSlide();
            },
            close: close,
            isOpen: function () {
                return overlay.classList.contains('open');
            }
        };
        return storySingleton;
    }

    window.createRecapView = function createRecapView(container, options) {
        options = options || {};
        var selectedMonth = '';
        var lastRecap = null;
        var isLoading = false;

        function renderEmpty(recap) {
            var months = recap.months || [];
            return renderHeader(recap, months) +
                '<div class="empty-box" style="padding:32px 18px;">' +
                    '<strong>Belum ada lagu selesai diputar di periode ' + esc(recap.selected_month_label) + '.</strong>' +
                    '<div style="margin-top:6px;">Putar lagu atau pilih bulan lain di atas untuk melihat statistik Recap.</div>' +
                '</div>';
        }

        function renderHeader(recap, months) {
            var sum = recap.summary || {};
            var vibe = sum.vibe || {};
            var opts = months.map(function (m) {
                var sel = recap.selected_month === m.key ? ' selected' : '';
                return '<option value="' + esc(m.key) + '"' + sel + '>' + esc(m.label) + ' (' + m.plays + ')</option>';
            }).join('');

            var hasCurrentInList = months.some(function (m) { return m.key === recap.current_month; });
            if (!hasCurrentInList && recap.current_month) {
                var selCur = recap.selected_month === recap.current_month ? ' selected' : '';
                opts = '<option value="' + esc(recap.current_month) + '"' + selCur + '>Bulan Ini (0)</option>' + opts;
            }
            opts += '<option value="all"' + (recap.selected_month === 'all' ? ' selected' : '') + '>Semua Waktu</option>';

            return '<div class="recap-hero">' +
                '<div class="recap-hero-top">' +
                    '<div>' +
                        '<div class="recap-eyebrow">YT MUSIC RECAP • ' + esc(recap.selected_month_label) + '</div>' +
                        '<h2 class="recap-hero-title">' + esc(vibe.title || 'Recap Musik Ruangan') + '</h2>' +
                        '<p class="recap-hero-desc">' + esc(vibe.desc || '') + '</p>' +
                    '</div>' +
                    '<span class="recap-vibe-badge">' + esc(vibe.badge || 'Recap') + '</span>' +
                '</div>' +
                '<div class="recap-controls">' +
                    '<div class="ui-select-wrap recap-select-wrap">' +
                        '<select class="ui-select recap-month-select" aria-label="Pilih periode Recap">' + opts + '</select>' +
                        ICONS.chevron +
                    '</div>' +
                    '<button class="ui-btn ui-btn--primary recap-story-btn" type="button"' + ((sum.total_plays || 0) === 0 ? ' disabled' : '') + '>' + ICONS.play + '<span>Putar Wrapped Story</span></button>' +
                    '<button class="ui-btn recap-ig-btn" type="button"' + ((sum.total_plays || 0) === 0 ? ' disabled' : '') + '>' + ICONS.share + '<span>Story IG</span></button>' +
                    '<button class="ui-btn recap-refresh-btn" type="button" title="Muat ulang Recap">' + ICONS.refresh + '<span>Muat Ulang</span></button>' +
                '</div>' +
            '</div>';
        }

        function render(recap) {
            lastRecap = recap;
            var sum = recap.summary || {};
            var months = recap.months || [];

            if ((sum.total_plays || 0) === 0) {
                container.innerHTML = renderEmpty(recap);
                return;
            }

            var songs = recap.top_songs || [];
            var artists = recap.top_artists || [];
            var requesters = recap.top_requesters || [];
            var skipped = recap.top_skipped || [];
            var hours = recap.hourly_counts || [];
            var top1 = songs[0] || null;
            var maxHourVal = Math.max.apply(null, [1].concat(hours));
            var totalOutcomes = (sum.total_plays || 0) + (sum.total_skips || 0);
            var skipBadge = (sum.skip_rate || 0) <= 15 ? 'Selera Akur' : ((sum.skip_rate || 0) >= 30 ? 'Picky Crowd' : 'Seimbang');

            var statsHtml = '<div class="recap-stats-grid">' +
                '<div class="recap-stat-card">' +
                    '<div class="recap-stat-label">Lagu Diputar</div>' +
                    '<div class="recap-stat-val">' + esc(sum.total_plays) + '</div>' +
                    '<div class="recap-stat-sub">' + esc(sum.unique_songs) + ' lagu unik</div>' +
                '</div>' +
                '<div class="recap-stat-card">' +
                    '<div class="recap-stat-label">Total Durasi</div>' +
                    '<div class="recap-stat-val">' + esc(fmtDurationWords(sum.known_duration_sec)) + '</div>' +
                    '<div class="recap-stat-sub">' + esc(sum.duration_tracked_plays) + ' dari ' + esc(sum.total_plays) + ' lagu terukur</div>' +
                '</div>' +
                '<div class="recap-stat-card">' +
                    '<div class="recap-stat-label">Artis &amp; Sumber</div>' +
                    '<div class="recap-stat-val">' + esc(sum.unique_artists) + ' <span class="recap-stat-unit">artis</span></div>' +
                    '<div class="recap-stat-sub">' + esc(sum.request_plays) + ' request • ' + esc(sum.autoradio_plays) + ' radio</div>' +
                '</div>' +
                '<div class="recap-stat-card">' +
                    '<div class="recap-stat-label">Skip Rate</div>' +
                    '<div class="recap-stat-val">' + esc(sum.skip_rate) + '%</div>' +
                    '<div class="recap-stat-sub">' + esc(skipBadge) + ' (' + esc(sum.total_skips) + '/' + esc(totalOutcomes) + ')</div>' +
                '</div>' +
            '</div>';

            var spotlightHtml = top1 ? (
                '<div class="recap-spotlight">' +
                    thumbImg(top1.thumbnail_url, top1.video_id, 'recap-spotlight-thumb') +
                    '<div class="recap-spotlight-meta">' +
                        '<div class="recap-eyebrow recap-spotlight-eyebrow">#1 TOP SONG • DIPUTAR ' + esc(top1.plays) + 'X</div>' +
                        '<div class="recap-spotlight-title">' + esc(top1.title) + '</div>' +
                        '<div class="recap-spotlight-artist">' + esc(top1.artist || 'YouTube Music') + (top1.total_duration_sec > 0 ? ' • ' + esc(fmtDurationWords(top1.total_duration_sec)) : '') + '</div>' +
                    '</div>' +
                    '<div class="track-actions">' + trackActionHtml(top1, true) + '</div>' +
                '</div>'
            ) : '';

            var topSongsHtml = '<div class="card" style="margin-bottom:16px;">' +
                '<div class="card-title">' +
                    '<span>Top Lagu ' + esc(recap.selected_month_label) + '</span>' +
                    '<span style="font-size:0.78rem;color:var(--text-muted);">Top ' + songs.length + '</span>' +
                '</div>' +
                spotlightHtml +
                '<div class="track-list">' +
                songs.map(function (it, idx) {
                    var rankCls = idx === 0 ? 'recap-rank is-top' : 'recap-rank';
                    return '<div class="track-row">' +
                        '<span class="' + rankCls + '">' + (idx + 1) + '</span>' +
                        thumbImg(it.thumbnail_url, it.video_id, 'track-thumb') +
                        '<div class="track-info">' +
                            '<div class="track-title">' + esc(it.title) + '</div>' +
                            '<div class="track-sub">' + esc(it.artist || 'YouTube Music') + '</div>' +
                        '</div>' +
                        '<span class="recap-count-pill">' + esc(it.plays) + 'x</span>' +
                        '<div class="track-actions">' + trackActionHtml(it, false) + '</div>' +
                    '</div>';
                }).join('') +
                '</div>' +
            '</div>';

            var topArtistsHtml = '<div class="card">' +
                '<div class="card-title"><span>Top Artis</span><span style="font-size:0.76rem;color:var(--text-muted);">Paling sering diputar</span></div>' +
                (artists.length === 0
                    ? '<div class="empty-box">Belum ada data artis.</div>'
                    : '<div class="track-list">' + artists.map(function (ar, idx) {
                        var rankCls = idx === 0 ? 'recap-rank is-top' : 'recap-rank';
                        return '<div class="track-row">' +
                            '<span class="' + rankCls + '">' + (idx + 1) + '</span>' +
                            thumbImg(ar.thumbnail_url, '', 'track-thumb') +
                            '<div class="track-info">' +
                                '<div class="track-title">' + esc(ar.artist) + '</div>' +
                                '<div class="track-sub">' + esc(ar.unique_tracks) + ' lagu' + (ar.top_song ? ' • Top: ' + esc(ar.top_song) : '') + '</div>' +
                            '</div>' +
                            '<span class="recap-count-pill">' + esc(ar.plays) + 'x</span>' +
                        '</div>';
                    }).join('') + '</div>') +
            '</div>';

            var topDjsHtml = '<div class="card">' +
                '<div class="card-title"><span>Top Request</span><span style="font-size:0.76rem;color:var(--text-muted);">Kontributor lagu</span></div>' +
                (requesters.length === 0
                    ? '<div class="empty-box">Belum ada request manual pada periode ini.</div>'
                    : '<div class="track-list">' + requesters.map(function (rq, idx) {
                        var rankCls = idx === 0 ? 'recap-rank is-top' : 'recap-rank';
                        return '<div class="track-row">' +
                            '<span class="' + rankCls + '">' + (idx + 1) + '</span>' +
                            '<div class="track-info">' +
                                '<div class="track-title">' + esc(rq.label) + '</div>' +
                                '<div class="track-sub">' + esc(rq.played) + ' diputar' + (rq.skipped > 0 ? ' • ' + esc(rq.skipped) + ' skip' : '') + (rq.top_song ? ' • Favorit: ' + esc(rq.top_song) : '') + '</div>' +
                            '</div>' +
                            '<span class="recap-count-pill">' + esc(rq.requests) + ' req</span>' +
                        '</div>';
                    }).join('') + '</div>') +
            '</div>';

            var barsHtml = '<div class="recap-hours-chart">' +
                hours.map(function (cnt, hr) {
                    var pct = cnt > 0 ? Math.max(10, Math.round((cnt / maxHourVal) * 100)) : 4;
                    var isPeak = sum.peak_hour === hr && cnt > 0;
                    return '<div class="recap-hour-col" title="Pukul ' + fmtHour(hr) + ': ' + cnt + ' lagu">' +
                        '<div class="recap-hour-bar' + (isPeak ? ' is-peak' : '') + '" style="height:' + pct + '%;"></div>' +
                        (hr % 3 === 0 ? '<span class="recap-hour-lbl">' + (hr < 10 ? '0' + hr : hr) + '</span>' : '<span class="recap-hour-lbl"></span>') +
                    '</div>';
                }).join('') +
            '</div>';

            var insightsHtml = '<div class="card">' +
                '<div class="card-title">' +
                    '<span>Jam Paling Ramai</span>' +
                    '<span style="font-size:0.76rem;color:var(--muted);">' +
                        (sum.peak_hour !== null && sum.peak_hour !== undefined ? ('Puncak ' + fmtHour(sum.peak_hour) + ' (' + sum.peak_hour_count + ' lagu)') : '') +
                    '</span>' +
                '</div>' +
                barsHtml +
                '<div class="recap-meta-pills">' +
                    '<span class="badge">' + esc(sum.active_days) + ' hari aktif</span>' +
                    (sum.peak_day ? '<span class="badge">Tersibuk: ' + esc(sum.peak_day.label) + ' (' + esc(sum.peak_day.plays) + ' lagu)</span>' : '') +
                '</div>' +
            '</div>';

            var skippedHtml = skipped.length > 0 ? (
                '<div class="card">' +
                    '<div class="card-title"><span>Paling Sering Di-Skip</span><span style="font-size:0.76rem;color:var(--muted);">Kurang cocok di momen itu</span></div>' +
                    '<div class="track-list">' + skipped.map(function (sk) {
                        return '<div class="track-row">' +
                            thumbImg(sk.thumbnail_url, sk.video_id, 'track-thumb') +
                            '<div class="track-info">' +
                                '<div class="track-title">' + esc(sk.title) + '</div>' +
                                '<div class="track-sub">' + esc(sk.artist || 'YouTube Music') + '</div>' +
                            '</div>' +
                            '<span class="recap-count-pill recap-count-pill--danger">' + esc(sk.skips) + 'x skip</span>' +
                        '</div>';
                    }).join('') + '</div>' +
                '</div>'
            ) : '';

            var bottomGridHtml = skippedHtml
                ? '<div class="recap-two-col" style="margin-bottom:14px;">' + insightsHtml + skippedHtml + '</div>'
                : '<div style="margin-bottom:14px;">' + insightsHtml + '</div>';

            container.innerHTML =
                renderHeader(recap, months) +
                statsHtml +
                topSongsHtml +
                '<div class="recap-two-col" style="margin-bottom:14px;">' + topArtistsHtml + topDjsHtml + '</div>' +
                bottomGridHtml;
        }

        async function load(month) {
            if (isLoading) return;
            isLoading = true;
            if (typeof month === 'string') {
                selectedMonth = month;
            }
            if (!lastRecap) {
                container.innerHTML = '<div class="empty-box">Menyiapkan Recap musik...</div>';
            }
            try {
                var tzOffset = -(new Date().getTimezoneOffset());
                var qs = 'api.php?action=recap&tz_offset=' + encodeURIComponent(String(tzOffset));
                if (selectedMonth) {
                    qs += '&month=' + encodeURIComponent(selectedMonth);
                }
                var res = await fetch(qs);
                var data = await res.json();
                if (!res.ok || !data.ok) {
                    throw new Error(data.error || ('HTTP ' + res.status));
                }
                selectedMonth = data.recap.selected_month || selectedMonth;
                render(data.recap);
            } catch (err) {
                container.innerHTML = '<div class="empty-box" style="color:#fecaca;">Gagal memuat Recap: ' + esc(err.message) + '</div>';
            } finally {
                isLoading = false;
            }
        }

        container.addEventListener('change', function (e) {
            var sel = e.target.closest('.recap-month-select');
            if (sel) {
                load(sel.value);
            }
        });

        container.addEventListener('click', function (e) {
            if (e.target.closest('.recap-refresh-btn')) {
                load(selectedMonth);
                return;
            }
            if (e.target.closest('.recap-story-btn')) {
                if (lastRecap && (lastRecap.summary && lastRecap.summary.total_plays > 0)) {
                    ensureStoryModal().open(lastRecap, options.onEnqueue);
                }
                return;
            }
            if (e.target.closest('.recap-ig-btn')) {
                if (lastRecap && (lastRecap.summary && lastRecap.summary.total_plays > 0) && typeof window.openRecapIgExport === 'function') {
                    window.openRecapIgExport(lastRecap, 'ringkas');
                }
                return;
            }
            var enqBtn = e.target.closest('.recap-enqueue-btn');
            if (enqBtn && typeof options.onEnqueue === 'function') {
                try {
                    var track = JSON.parse(enqBtn.dataset.track || '{}');
                    options.onEnqueue(track, enqBtn);
                } catch (_) {}
            }
        });

        return {
            load: load,
            refresh: function () { return load(selectedMonth); },
            getLastRecap: function () { return lastRecap; }
        };
    };

    window.isRecapStoryOpen = function () {
        return storySingleton ? storySingleton.isOpen() : false;
    };
})();
