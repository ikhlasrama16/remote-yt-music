import { execFile } from 'node:child_process';
import dgram from 'node:dgram';
import http from 'node:http';
import net from 'node:net';
import os from 'node:os';
import { URL } from 'node:url';
import { promisify } from 'node:util';
import { Innertube, UniversalCache } from 'youtubei.js';

const execFileAsync = promisify(execFile);

let port = 47831;
let mdnsAliasLabel = 'jdi-pc';
for (const arg of process.argv.slice(2)) {
  if (arg.startsWith('--port=')) {
    const parsed = Number.parseInt(arg.slice(7), 10);
    if (Number.isFinite(parsed) && parsed > 1024 && parsed < 65535) {
      port = parsed;
    }
  } else if (arg.startsWith('--mdns-host=')) {
    const clean = arg.slice(12).trim().toLowerCase().replace(/\.local\.?$/i, '').replace(/[^a-z0-9-]/g, '').slice(0, 32);
    if (clean) mdnsAliasLabel = clean;
  }
}

const startedAt = Date.now();
let ytInstance = null;
let ytPromise = null;
let ytError = '';

async function getYt() {
  if (ytInstance) return ytInstance;
  if (!ytPromise) {
    ytPromise = Innertube.create({
      lang: 'id',
      location: 'ID',
      cache: new UniversalCache(false),
      generate_session_locally: true,
      retrieve_player: false,
    }).then((yt) => {
      ytInstance = yt;
      ytError = '';
      return yt;
    }).catch((err) => {
      ytError = err?.message || String(err);
      ytPromise = null;
      throw err;
    });
  }
  return ytPromise;
}

// Warm up Innertube immediately on startup.
getYt().catch(() => {});

function textOf(val) {
  if (!val) return '';
  if (typeof val === 'string') return val.trim();
  if (typeof val.toString === 'function') {
    const s = val.toString();
    return s === '[object Object]' ? '' : s.trim();
  }
  if (typeof val.text === 'string') return val.text.trim();
  return '';
}

function pickThumbnail(thumbs, videoId = '') {
  if (Array.isArray(thumbs) && thumbs.length > 0) {
    const sorted = [...thumbs].sort((a, b) => (b.width || 0) - (a.width || 0));
    if (sorted[0]?.url) return sorted[0].url;
  }
  if (videoId) {
    return `https://i.ytimg.com/vi/${videoId}/hqdefault.jpg`;
  }
  return '';
}

function formatDuration(seconds) {
  const sec = Number.parseInt(seconds, 10);
  if (!Number.isFinite(sec) || sec <= 0) return '';
  const m = Math.floor(sec / 60);
  const s = sec % 60;
  return `${m}:${String(s).padStart(2, '0')}`;
}

function parseDurationSec(text) {
  if (!text) return 0;
  const parts = String(text).trim().split(/[:.]/).map((n) => Number.parseInt(n, 10));
  if (parts.length < 2 || parts.some((n) => !Number.isFinite(n))) return 0;
  if (parts.length === 2) return parts[0] * 60 + parts[1];
  if (parts.length === 3) return parts[0] * 3600 + parts[1] * 60 + parts[2];
  return 0;
}

function normalizeArtists(item) {
  if (Array.isArray(item?.artists) && item.artists.length > 0) {
    return item.artists.map((a) => a?.name).filter(Boolean).join(', ');
  }
  if (Array.isArray(item?.authors) && item.authors.length > 0) {
    return item.authors.map((a) => a?.name).filter(Boolean).join(', ');
  }
  if (item?.author?.name) return item.author.name;
  if (typeof item?.author === 'string') return item.author;
  return '';
}

function normalizeMusicListItem(raw) {
  if (!raw) return null;
  const itemType = raw.item_type || 'song';
  const epPayload = raw.endpoint?.payload || {};
  const rawId = raw.id || epPayload.videoId || epPayload.playlistId || '';

  const isPlaylist = itemType === 'playlist' || itemType === 'album' || (!epPayload.videoId && !!epPayload.playlistId);
  const videoId = isPlaylist ? '' : (epPayload.videoId || (/^[A-Za-z0-9_-]{11}$/.test(rawId) ? rawId : ''));
  let playlistId = isPlaylist ? (epPayload.playlistId || rawId) : (epPayload.playlistId || '');
  if (playlistId.startsWith('VL') && playlistId.length > 4) {
    playlistId = playlistId.slice(2);
  }

  if (!videoId && !playlistId) return null;

  const title = textOf(raw.title) || textOf(raw.name) || textOf(raw.flex_columns?.[0]?.title) || 'Untitled';
  let artist = normalizeArtists(raw);
  if (!artist && raw.subtitle) {
    artist = textOf(raw.subtitle);
  }
  if (!artist && raw.flex_columns?.[1]?.title) {
    artist = textOf(raw.flex_columns[1].title);
  }

  const durationSec = Number(raw.duration?.seconds || 0) || parseDurationSec(raw.duration?.text || '');
  const durationText = formatDuration(durationSec) || raw.duration?.text || '';
  const thumbs = raw.thumbnails || raw.thumbnail?.contents || raw.thumbnail || [];

  return {
    videoId,
    playlistId,
    itemType,
    title,
    artist,
    album: raw.album?.name || '',
    durationText: durationText || formatDuration(durationSec),
    durationSec,
    thumbnail: pickThumbnail(thumbs, videoId),
  };
}

function normalizeTwoRowItem(raw) {
  if (!raw) return null;
  const itemType = raw.item_type || 'song';
  const epPayload = raw.endpoint?.payload || {};
  const videoId = epPayload.videoId || (/^[A-Za-z0-9_-]{11}$/.test(raw.id || '') ? raw.id : '');
  let playlistId = epPayload.playlistId || '';
  if (!videoId && !playlistId && raw.id) {
    playlistId = raw.id;
  }
  if (playlistId.startsWith('VL') && playlistId.length > 4) {
    playlistId = playlistId.slice(2);
  }
  if (!videoId && !playlistId) return null;

  return {
    videoId,
    playlistId,
    itemType: videoId ? (itemType === 'video' ? 'video' : 'song') : (itemType || 'playlist'),
    title: textOf(raw.title) || 'Untitled',
    artist: normalizeArtists(raw) || textOf(raw.subtitle),
    album: '',
    durationText: '',
    durationSec: 0,
    thumbnail: pickThumbnail(raw.thumbnail, videoId),
  };
}

function normalizePlaylistPanelItem(entry) {
  if (!entry) return null;
  const item = entry.primary ? entry.primary : entry;
  const vid = item.video_id || item.endpoint?.payload?.videoId || '';
  if (!vid || !/^[A-Za-z0-9_-]{11}$/.test(vid)) return null;

  const durationSec = Number(item.duration?.seconds || 0) || parseDurationSec(item.duration?.text || '');
  const durationText = formatDuration(durationSec) || item.duration?.text || '';

  return {
    videoId: vid,
    playlistId: '',
    itemType: 'song',
    title: textOf(item.title) || `Track ${vid}`,
    artist: normalizeArtists(item),
    album: item.album?.name || '',
    durationText,
    durationSec,
    thumbnail: pickThumbnail(item.thumbnail, vid),
  };
}

async function handleSearch(params) {
  const q = (params.get('q') || '').trim();
  const type = (params.get('type') || 'song').trim();
  const limit = Math.max(5, Math.min(30, Number.parseInt(params.get('limit') || '20', 10) || 20));

  if (!q) return { ok: true, items: [] };
  if (type === 'lyrics') {
    return handleSearchByLyrics(params);
  }

  const yt = await getYt();
  const filters = type === 'all' ? undefined : { type };
  const res = await yt.music.search(q, filters);

  const items = [];
  const seen = new Set();

  const pushUnique = (norm) => {
    if (!norm) return;
    const key = norm.videoId ? `v:${norm.videoId}` : `p:${norm.playlistId}`;
    if (seen.has(key)) return;
    seen.add(key);
    items.push(norm);
  };

  for (const shelf of res.contents || []) {
    if (shelf?.contents && Array.isArray(shelf.contents)) {
      for (const node of shelf.contents) {
        if (items.length >= limit) break;
        pushUnique(normalizeMusicListItem(node));
      }
    }
    if (items.length >= limit) break;
  }

  return { ok: true, items: items.slice(0, limit) };
}

const EXPLORE_MOODS = {
  for_you: { label: 'Untuk Ruangan', params: '' },
  charts: { label: 'Charts ID', params: '' },
  indonesian_pop: { label: 'Pop Indo', params: 'ggMPOg1uX0gxY3AwaHloSU1B' },
  indie: { label: 'Indie', params: 'ggMPOg1uX21NWWpBbU01SDgy' },
  santai: { label: 'Santai', params: 'ggMPOg1uX1JOQWZFeDByc2Jm' },
  sedih: { label: 'Galau / Sedih', params: 'ggMPOg1uX3NISTh4UmtWcFgz' },
  rock_id: { label: 'Rock Indo', params: 'ggMPOg1uX25wZVFYNnpwYjdz' },
  pop: { label: 'Pop', params: 'ggMPOg1uX1E5RDhrSXU2WFlQ' },
  jpop: { label: 'J-Pop', params: 'ggMPOg1uXzAwSjVITDBZckJR' },
  kpop: { label: 'K-Pop', params: 'ggMPOg1uX0JrbjBDOFFPSzJW' },
  rnb: { label: 'R&B / Soul', params: 'ggMPOg1uX2JxQ2hxc2J5UFhR' },
  pesta: { label: 'Pesta', params: 'ggMPOg1uXzZIekI0NHRnUXFH' },
  rock: { label: 'Rock', params: 'ggMPOg1uXzJKTm5jUEZ5Uzlu' },
  dangdut: { label: 'Dangdut', params: 'ggMPOg1uX2wyOFBacVIxMGxI' },
};

function parseRawBrowseShelfItems(contents, limit = 16) {
  const items = [];
  const seen = new Set();

  for (const c of contents || []) {
    if (items.length >= limit) break;
    const li = c?.musicResponsiveListItemRenderer;
    const tw = c?.musicTwoRowItemRenderer;

    if (li) {
      const vid = li?.playlistItemData?.videoId || '';
      if (!vid || !/^[A-Za-z0-9_-]{11}$/.test(vid) || seen.has(`v:${vid}`)) continue;
      const title = extractRendererText(li?.flexColumns?.[0]?.musicResponsiveListItemFlexColumnRenderer?.text) || `Track ${vid}`;
      const rawArtist = extractRendererText(li?.flexColumns?.[1]?.musicResponsiveListItemFlexColumnRenderer?.text);
      const artist = cleanArtistForLyrics(rawArtist);
      const thumbs = li?.thumbnail?.musicThumbnailRenderer?.thumbnail?.thumbnails || [];
      if (isTrackNoise(title, '')) continue;
      seen.add(`v:${vid}`);
      items.push({
        videoId: vid,
        playlistId: '',
        itemType: 'song',
        title,
        artist,
        album: '',
        durationText: '',
        durationSec: 0,
        thumbnail: pickThumbnail(thumbs, vid),
      });
      continue;
    }

    if (tw) {
      const navEp = tw?.navigationEndpoint || {};
      const vid = navEp?.watchEndpoint?.videoId || '';
      let pid = navEp?.browseEndpoint?.browseId || navEp?.watchPlaylistEndpoint?.playlistId || '';
      if (pid.startsWith('VL') && pid.length > 4) {
        pid = pid.slice(2);
      }
      if (!vid && (!pid || pid.startsWith('UC') || pid.startsWith('FEmusic_') || pid.startsWith('MPREb_'))) {
        continue;
      }
      const key = vid ? `v:${vid}` : `p:${pid}`;
      if (seen.has(key)) continue;
      const title = extractRendererText(tw.title) || 'Untitled';
      const subtitle = extractRendererText(tw.subtitle);
      const thumbs = tw?.thumbnailRenderer?.musicThumbnailRenderer?.thumbnail?.thumbnails || [];
      seen.add(key);
      items.push({
        videoId: vid,
        playlistId: vid ? '' : pid,
        itemType: vid ? 'song' : 'playlist',
        title,
        artist: vid ? cleanArtistForLyrics(subtitle) : subtitle,
        album: '',
        durationText: '',
        durationSec: 0,
        thumbnail: pickThumbnail(thumbs, vid),
      });
    }
  }

  return items;
}

function parseRawBrowseSections(respData, maxItemsPerShelf = 14) {
  const rawSections = respData?.contents?.singleColumnBrowseResultsRenderer?.tabs?.[0]?.tabRenderer?.content?.sectionListRenderer?.contents || [];
  const sections = [];

  for (const sec of rawSections) {
    const car = sec?.musicCarouselShelfRenderer;
    const shelf = sec?.musicShelfRenderer;
    const title = extractRendererText(car?.header?.musicCarouselShelfBasicHeaderRenderer?.title || shelf?.title);
    const items = parseRawBrowseShelfItems(car?.contents || shelf?.contents || [], maxItemsPerShelf);
    if (items.length > 0) {
      sections.push({ title: title || 'Rekomendasi', items });
    }
  }
  return sections;
}

function dedupeCleanTracks(tracks, seenKeys, maxCount = 12) {
  const out = [];
  for (const t of tracks || []) {
    if (!t || !t.videoId) continue;
    if (isTrackNoise(t.title, '')) continue;
    const sk = normalizeSongKey(t.title, t.artist);
    if (seenKeys.has(`v:${t.videoId}`) || (sk && seenKeys.has(`s:${sk}`))) continue;
    seenKeys.add(`v:${t.videoId}`);
    if (sk) seenKeys.add(`s:${sk}`);
    out.push(t);
    if (out.length >= maxCount) break;
  }
  return out;
}

async function handleExplore(params) {
  const yt = await getYt();
  const rawMood = (params.get('mood') || 'for_you').trim().toLowerCase();
  const mood = Object.prototype.hasOwnProperty.call(EXPLORE_MOODS, rawMood) ? rawMood : 'for_you';
  const seeds = (params.get('seeds') || '')
    .split(',')
    .map((s) => s.trim())
    .filter((s) => /^[A-Za-z0-9_-]{11}$/.test(s))
    .slice(0, 2);

  if (mood === 'charts') {
    const sections = [];
    const [chartsRes, trendingPlRes, exploreRes] = await Promise.allSettled([
      yt.actions.execute('/browse', { browseId: 'FEmusic_charts', client: 'YTMUSIC', params: 'ggMGCgJJRA%3D%3D' }),
      handlePlaylist(new URLSearchParams({ id: 'OLAK5uy_n7Ig_LAUbKE6_ZeQ1pwHmJcEhwX7BekBo', limit: '16' })),
      yt.music.getExplore(),
    ]);

    if (trendingPlRes.status === 'fulfilled' && trendingPlRes.value?.items?.length) {
      sections.push({
        title: 'Trending 20 Indonesia',
        items: trendingPlRes.value.items.slice(0, 15),
      });
    }

    if (chartsRes.status === 'fulfilled' && chartsRes.value?.data) {
      for (const sec of parseRawBrowseSections(chartsRes.value.data, 12)) {
        const playlistsOnly = sec.items.filter((it) => !it.videoId && it.playlistId);
        if (playlistsOnly.length > 0) {
          sections.push({ title: sec.title, items: playlistsOnly });
        }
      }
    }

    if (exploreRes.status === 'fulfilled' && exploreRes.value) {
      for (const sec of exploreRes.value.sections || []) {
        const stitle = textOf(sec.header?.title);
        if (/album|jenis|mood/i.test(stitle)) continue;
        const songs = [];
        for (const node of sec.contents || []) {
          const norm = node.type === 'MusicResponsiveListItem'
            ? normalizeMusicListItem(node)
            : normalizeTwoRowItem(node);
          if (norm && norm.videoId && !isTrackNoise(norm.title, '')) {
            songs.push(norm);
          }
          if (songs.length >= 12) break;
        }
        if (songs.length > 0) {
          sections.push({ title: stitle || 'Trending Video Musik', items: songs });
        }
      }
    }

    return { ok: true, mood, sections };
  }

  if (mood !== 'for_you') {
    const moodCfg = EXPLORE_MOODS[mood];
    const resp = await yt.actions.execute('/browse', {
      browseId: 'FEmusic_moods_and_genres_category',
      params: moodCfg.params,
      client: 'YTMUSIC',
    });
    const rawSections = parseRawBrowseSections(resp?.data, 14);
    const sections = [];
    const directSongs = [];
    const playlistSections = [];
    let firstPlaylist = null;

    for (const sec of rawSections) {
      const songItems = sec.items.filter((it) => !!it.videoId);
      const plItems = sec.items.filter((it) => !it.videoId && !!it.playlistId);
      if (songItems.length > 0 && directSongs.length < 15) {
        directSongs.push(...songItems);
      }
      if (plItems.length > 0) {
        if (!firstPlaylist) firstPlaylist = plItems[0];
        playlistSections.push({ title: sec.title, items: plItems.slice(0, 12) });
      }
    }

    if (directSongs.length >= 4) {
      sections.push({
        title: `Lagu Pilihan • ${moodCfg.label}`,
        items: dedupeCleanTracks(directSongs, new Set(), 15),
      });
    } else if (firstPlaylist) {
      try {
        const plData = await handlePlaylist(new URLSearchParams({ id: firstPlaylist.playlistId, limit: '15' }));
        if (plData?.items?.length) {
          sections.push({
            title: `Lagu Pilihan: ${plData.title || firstPlaylist.title}`,
            items: dedupeCleanTracks(plData.items, new Set(), 15),
          });
        }
      } catch {
        // Ignore playlist preview failure; playlists still render below.
      }
    }

    for (const ps of playlistSections.slice(0, 4)) {
      sections.push(ps);
    }

    return { ok: true, mood, sections };
  }

  // Default "for_you": Personalized from room seeds + curated Indonesian mix + charts/playlists (zero MPREb_ album slop!)
  const sections = [];
  const seenKeys = new Set();
  for (const s of seeds) seenKeys.add(`v:${s}`);

  const radioPromises = seeds.map((vid) =>
    handleRadio(new URLSearchParams({ videoId: vid, limit: '16', mode: 'same_vibe' }))
      .catch(() => null)
  );
  const [homeRes, chartsTrendingRes, ...radioResults] = await Promise.allSettled([
    yt.music.getHomeFeed(),
    handlePlaylist(new URLSearchParams({ id: 'OLAK5uy_n7Ig_LAUbKE6_ZeQ1pwHmJcEhwX7BekBo', limit: '12' })),
    ...radioPromises,
  ]);

  for (let i = 0; i < radioResults.length; i++) {
    const r = radioResults[i];
    if (r.status !== 'fulfilled' || !r.value?.items?.length) continue;
    const rad = r.value;
    const clean = dedupeCleanTracks(rad.items, seenKeys, 12);
    if (clean.length >= 3) {
      const seedLabel = rad.seedTitle
        ? (rad.seedArtist ? `${rad.seedTitle} — ${cleanArtistForLyrics(rad.seedArtist)}` : rad.seedTitle)
        : '';
      const heading = i === 0
        ? (seedLabel ? `Rekomendasi Mirip: ${seedLabel}` : 'Rekomendasi Untuk Sesi Ini')
        : (seedLabel ? `Mix Dari Lagu Lainnya: ${seedLabel}` : 'Vibe Lainnya di Ruangan');
      sections.push({ title: heading, items: clean });
    }
  }

  const communityPlaylists = [];
  if (homeRes.status === 'fulfilled' && homeRes.value) {
    for (const sec of homeRes.value.sections || []) {
      const stitle = textOf(sec.header?.title);
      const secSongs = [];
      const secPlaylists = [];
      for (const node of sec.contents || []) {
        const norm = node.type === 'MusicResponsiveListItem'
          ? normalizeMusicListItem(node)
          : normalizeTwoRowItem(node);
        if (!norm) continue;
        if (norm.videoId) {
          secSongs.push(norm);
        } else if (norm.playlistId && !norm.playlistId.startsWith('MPREb_')) {
          secPlaylists.push(norm);
        }
      }
      const cleanSongs = dedupeCleanTracks(secSongs, seenKeys, 12);
      if (cleanSongs.length >= 3) {
        sections.push({ title: stitle || 'Mix Lagu Populer', items: cleanSongs });
      }
      if (secPlaylists.length > 0 && communityPlaylists.length < 10) {
        communityPlaylists.push(...secPlaylists);
      }
    }
  }

  if (chartsTrendingRes.status === 'fulfilled' && chartsTrendingRes.value?.items?.length) {
    const cleanTrending = dedupeCleanTracks(chartsTrendingRes.value.items, seenKeys, 10);
    if (cleanTrending.length > 0) {
      sections.push({ title: 'Trending Indonesia', items: cleanTrending });
    }
  }

  if (communityPlaylists.length > 0) {
    sections.push({
      title: 'Playlist Pilihan Komunitas',
      items: communityPlaylists.slice(0, 10),
    });
  }

  // Last-resort fallback only if all primary feeds failed
  if (sections.length === 0) {
    const explore = await yt.music.getExplore();
    for (const sec of explore.sections || []) {
      const stitle = textOf(sec.header?.title) || 'Explore';
      if (/album|jenis/i.test(stitle)) continue;
      const secItems = [];
      for (const node of sec.contents || []) {
        const norm = node.type === 'MusicResponsiveListItem'
          ? normalizeMusicListItem(node)
          : normalizeTwoRowItem(node);
        if (norm && (norm.videoId || (norm.playlistId && !norm.playlistId.startsWith('MPREb_')))) {
          secItems.push(norm);
        }
        if (secItems.length >= 12) break;
      }
      if (secItems.length > 0) {
        sections.push({ title: stitle, items: secItems });
      }
    }
  }

  return { ok: true, mood, sections };
}

async function handlePlaylist(params) {
  let id = (params.get('id') || '').trim();
  const limit = Math.max(1, Math.min(80, Number.parseInt(params.get('limit') || '50', 10) || 50));
  if (!id) throw new Error('Playlist ID kosong');

  const yt = await getYt();
  const items = [];
  const seen = new Set();
  let title = id;
  let author = '';
  let thumbnail = '';

  if (id.startsWith('MPREb_')) {
    const alb = await yt.music.getAlbum(id);
    title = textOf(alb.header?.title) || title;
    author = textOf(alb.header?.author?.name || alb.header?.subtitle) || author;
    thumbnail = pickThumbnail(alb.header?.thumbnail?.contents || alb.header?.thumbnails || []);
    for (const node of alb.contents || []) {
      if (items.length >= limit) break;
      const norm = normalizeMusicListItem(node);
      if (norm && norm.videoId && !seen.has(norm.videoId)) {
        seen.add(norm.videoId);
        if (!norm.artist && author) norm.artist = cleanArtistForLyrics(author);
        if (!norm.album) norm.album = title;
        if (thumbnail && norm.thumbnail.includes('/hqdefault.jpg')) norm.thumbnail = thumbnail;
        items.push(norm);
      }
    }
    return { ok: true, playlistId: id, title, author, thumbnail, items };
  }

  const collectYtmPlaylist = async (plId) => {
    let pl = await yt.music.getPlaylist(plId);
    title = textOf(pl.header?.title) || title;
    author = textOf(pl.header?.author?.name || pl.header?.subtitle) || author;
    thumbnail = pickThumbnail(pl.header?.thumbnail?.contents || pl.header?.thumbnails || []);

    const extractItems = (list) => {
      for (const node of list || []) {
        if (items.length >= limit) break;
        const norm = normalizeMusicListItem(node);
        if (norm && norm.videoId && !seen.has(norm.videoId)) {
          seen.add(norm.videoId);
          items.push(norm);
        }
      }
    };

    extractItems(pl.items);
    if (items.length < limit && pl.has_continuation) {
      try {
        pl = await pl.getContinuation();
        extractItems(pl.items);
      } catch {
        // Ignore continuation error.
      }
    }
  };

  try {
    await collectYtmPlaylist(id);
  } catch {
    if (!id.startsWith('VL')) {
      try {
        await collectYtmPlaylist(`VL${id}`);
      } catch {
        // Fallback to standard YouTube playlist parser below.
      }
    }
  }

  if (items.length === 0) {
    const stdPl = await yt.getPlaylist(id.startsWith('VL') ? id.slice(2) : id);
    title = textOf(stdPl.info?.title) || title;
    author = textOf(stdPl.info?.author?.name) || author;
    thumbnail = pickThumbnail(stdPl.info?.thumbnails || []);

    for (const v of stdPl.videos || []) {
      if (items.length >= limit) break;
      const vid = v.id || '';
      if (!vid || seen.has(vid)) continue;
      seen.add(vid);
      const durSec = Number(v.duration?.seconds || 0);
      items.push({
        videoId: vid,
        playlistId: '',
        itemType: 'video',
        title: textOf(v.title) || `Track ${vid}`,
        artist: textOf(v.author?.name) || '',
        album: '',
        durationText: v.duration?.text || formatDuration(durSec),
        durationSec: durSec,
        thumbnail: pickThumbnail(v.thumbnails, vid),
      });
    }
  }

  return { ok: true, playlistId: id, title, author, thumbnail, items };
}

async function fetchOembed(videoId) {
  try {
    const res = await fetch(`https://www.youtube.com/oembed?url=${encodeURIComponent(`https://www.youtube.com/watch?v=${videoId}`)}&format=json`);
    if (!res.ok) return { ok: false, status: res.status };
    const data = await res.json();
    return { ok: true, data };
  } catch {
    return { ok: false, status: 0 };
  }
}

async function handleTrack(params) {
  const videoId = (params.get('videoId') || '').trim();
  if (!/^[A-Za-z0-9_-]{11}$/.test(videoId)) {
    throw new Error('Video ID tidak valid');
  }

  const yt = await getYt();

  try {
    const panel = await yt.music.getUpNext(videoId, false);
    for (const entry of panel.contents || []) {
      const norm = normalizePlaylistPanelItem(entry);
      if (norm && norm.videoId === videoId) {
        return {
          ok: true,
          track: {
            ...norm,
            isEmbeddable: true,
            playabilityStatus: 'OK',
          },
        };
      }
    }
  } catch {
    // Fallback to oEmbed below.
  }

  const oe = await fetchOembed(videoId);
  if (oe.ok && oe.data) {
    return {
      ok: true,
      track: {
        videoId,
        playlistId: '',
        itemType: 'song',
        title: oe.data.title || `YouTube Track (${videoId})`,
        artist: String(oe.data.author_name || '').replace(/\s*-\s*Topic$/i, ''),
        album: '',
        durationText: '',
        durationSec: 0,
        thumbnail: oe.data.thumbnail_url || `https://i.ytimg.com/vi/${videoId}/hqdefault.jpg`,
        isEmbeddable: true,
        playabilityStatus: 'OK',
      },
    };
  }

  return {
    ok: true,
    track: {
      videoId,
      playlistId: '',
      itemType: 'song',
      title: `YouTube Track (${videoId})`,
      artist: 'YouTube Music',
      album: '',
      durationText: '',
      durationSec: 0,
      thumbnail: `https://i.ytimg.com/vi/${videoId}/hqdefault.jpg`,
      isEmbeddable: oe.status !== 401 && oe.status !== 403,
      playabilityStatus: oe.status === 401 ? 'EMBED_RESTRICTED' : 'UNKNOWN',
    },
  };
}

function extractRendererText(node) {
  if (!node) return '';
  if (typeof node === 'string') return node.trim();
  if (Array.isArray(node.runs)) {
    return node.runs.map((r) => r?.text || '').join('').trim();
  }
  return textOf(node);
}

function isTrackNoise(title, seedTitle) {
  const t = String(title || '').toLowerCase();
  const s = String(seedTitle || '').toLowerCase();
  const guardWords = [
    'karaoke',
    'minus one',
    'backing track',
    'instrumental',
    'teaser',
    'trailer',
    'reaction',
    'tutorial',
    '1 hour',
    '10 hour',
    'full album',
    'tracklist',
    'sped up',
    'slowed',
    'nightcore',
    'funkot',
    'jedag jedug',
    'koplo',
    'mashup',
  ];
  for (const w of guardWords) {
    if (t.includes(w) && !s.includes(w)) {
      return true;
    }
  }
  if (/\bdj\b/.test(t) && !/\bdj\b/.test(s)) {
    return true;
  }
  return false;
}

function normalizeArtistTokens(artistStr) {
  return String(artistStr || '')
    .toLowerCase()
    .split(/[,&•]+|\s+[x×]\s+|\bfeat\.?\b|\bft\.?\b/i)
    .map((s) => s.trim())
    .filter((s) => s.length >= 2);
}

function normalizeSongKey(title, artist) {
  const cleanTitle = String(title || '')
    .toLowerCase()
    .replace(/\([^)]*\)|\[[^\]]*\]/g, ' ')
    .replace(/\b(official|music|video|lyric|lyrics|audio|hd|4k|remastered|live)\b/g, ' ')
    .replace(/[^a-z0-9]+/g, ' ')
    .trim();
  const primaryArtist = normalizeArtistTokens(artist)[0] || '';
  return cleanTitle ? `${cleanTitle}::${primaryArtist}` : '';
}

async function fetchRelatedSignals(yt, videoId) {
  const result = {
    seedTitle: '',
    seedArtist: '',
    relatedTracks: [],
    similarArtists: new Set(),
    officialPlaylistIds: [],
  };

  try {
    const info = await yt.music.getInfo(videoId);
    result.seedTitle = textOf(info?.basic_info?.title);
    result.seedArtist = String(info?.basic_info?.author || '').replace(/\s*-\s*Topic$/i, '').trim();

    const relTab = (info?.tabs || []).find((t) => {
      const bid = t?.endpoint?.payload?.browseId || '';
      return typeof bid === 'string' && bid.startsWith('MPTRt_');
    });

    if (!relTab) return result;

    const resp = await yt.actions.execute('/browse', {
      browseId: relTab.endpoint.payload.browseId,
      client: 'YTMUSIC',
    });

    const secList = resp?.data?.contents?.sectionListRenderer?.contents || [];
    for (const sec of secList) {
      const car = sec?.musicCarouselShelfRenderer;
      const shelf = sec?.musicShelfRenderer;
      const secTitle = extractRendererText(
        car?.header?.musicCarouselShelfBasicHeaderRenderer?.title || shelf?.title
      );
      const lowerTitle = secTitle.toLowerCase();
      const contents = car?.contents || shelf?.contents || [];

      // Skip alternate performances / covers / remixes shelf ("Penampilan lainnya" / "Other performances").
      if (/penampilan|other performance|live version|covers?/i.test(lowerTitle)) {
        continue;
      }

      // Similar artists ("Artis serupa" / "Similar artists")
      if (/artis serupa|similar artist/i.test(lowerTitle)) {
        for (const c of contents) {
          const tw = c?.musicTwoRowItemRenderer;
          const li = c?.musicResponsiveListItemRenderer;
          const name = tw
            ? extractRendererText(tw.title)
            : extractRendererText(li?.flexColumns?.[0]?.musicResponsiveListItemFlexColumnRenderer?.text);
          for (const tok of normalizeArtistTokens(name)) {
            result.similarArtists.add(tok);
          }
        }
        continue;
      }

      // Recommended official YouTube Music playlists ("Playlist yang direkomendasikan")
      if (/playlist/i.test(lowerTitle)) {
        for (const c of contents) {
          const tw = c?.musicTwoRowItemRenderer;
          if (!tw) continue;
          const bid = tw?.navigationEndpoint?.browseEndpoint?.browseId || '';
          const sub = extractRendererText(tw.subtitle).toLowerCase();
          if (bid && (sub.includes('youtube music') || bid.startsWith('VLRDCLAK') || bid.startsWith('RDCLAK'))) {
            result.officialPlaylistIds.push(bid);
          }
        }
        continue;
      }

      // Related songs ("Kamu mungkin juga suka" / "You might also like")
      for (const c of contents) {
        const li = c?.musicResponsiveListItemRenderer;
        if (!li) continue;
        const vid = li?.playlistItemData?.videoId || '';
        if (!vid || !/^[A-Za-z0-9_-]{11}$/.test(vid)) continue;
        const col0 = extractRendererText(li?.flexColumns?.[0]?.musicResponsiveListItemFlexColumnRenderer?.text);
        const col1 = extractRendererText(li?.flexColumns?.[1]?.musicResponsiveListItemFlexColumnRenderer?.text);
        const thumbs = li?.thumbnail?.musicThumbnailRenderer?.thumbnail?.thumbnails || [];
        result.relatedTracks.push({
          videoId: vid,
          playlistId: '',
          itemType: 'song',
          title: col0 || `Track ${vid}`,
          artist: col1.replace(/\s*•\s*[\d,.]+\s*(?:rb|jt|k|m)?\s*x?\s*(?:ditonton|views|plays)?$/i, '').trim(),
          album: '',
          durationText: '',
          durationSec: 0,
          thumbnail: pickThumbnail(thumbs, vid),
        });
      }
    }
  } catch {
    // Non-fatal: caller falls back cleanly to getUpNext.
  }

  return result;
}

async function handleRadio(params) {
  const videoId = (params.get('videoId') || '').trim();
  const mode = (params.get('mode') || 'same_vibe').trim();
  const limit = Math.max(5, Math.min(40, Number.parseInt(params.get('limit') || '25', 10) || 25));
  if (!/^[A-Za-z0-9_-]{11}$/.test(videoId)) {
    throw new Error('Seed Video ID tidak valid');
  }

  const yt = await getYt();
  const [upNextRes, relatedRes] = await Promise.allSettled([
    yt.music.getUpNext(videoId, true),
    fetchRelatedSignals(yt, videoId),
  ]);

  const rel = relatedRes.status === 'fulfilled'
    ? relatedRes.value
    : { seedTitle: '', seedArtist: '', relatedTracks: [], similarArtists: new Set(), officialPlaylistIds: [] };

  let seedTitle = rel.seedTitle;
  let seedArtist = rel.seedArtist;
  const upNextTracks = [];

  if (upNextRes.status === 'fulfilled' && upNextRes.value) {
    for (const entry of upNextRes.value.contents || []) {
      const norm = normalizePlaylistPanelItem(entry);
      if (!norm) continue;
      if (norm.videoId === videoId) {
        if (!seedTitle) seedTitle = norm.title;
        if (!seedArtist) seedArtist = norm.artist;
        continue;
      }
      upNextTracks.push(norm);
    }
  }

  // Fallback to standard watch_next_feed if both UpNext and Related are sparse.
  if (upNextTracks.length < 5 && rel.relatedTracks.length < 5) {
    try {
      const info = await yt.getInfo(videoId);
      if (!seedTitle) seedTitle = textOf(info?.basic_info?.title);
      if (!seedArtist) seedArtist = String(info?.basic_info?.author || '').replace(/\s*-\s*Topic$/i, '').trim();
      for (const node of info.watch_next_feed || []) {
        const vid = node.id || node.video_id || '';
        if (!vid || !/^[A-Za-z0-9_-]{11}$/.test(vid) || vid === videoId) continue;
        const durSec = Number(node.duration?.seconds || 0);
        upNextTracks.push({
          videoId: vid,
          playlistId: '',
          itemType: 'video',
          title: textOf(node.title) || `Track ${vid}`,
          artist: textOf(node.author?.name) || '',
          album: '',
          durationText: node.duration?.text || formatDuration(durSec),
          durationSec: durSec,
          thumbnail: pickThumbnail(node.thumbnails, vid),
        });
      }
    } catch {
      // Ignore fallback errors.
    }
  }

  // Optionally supplement with top official YT Music genre/mood playlist when needed.
  let playlistTracks = [];
  if (rel.officialPlaylistIds.length > 0 && (upNextTracks.length + rel.relatedTracks.length) < 16) {
    try {
      const pl = await handlePlaylist(new URLSearchParams({ id: rel.officialPlaylistIds[0], limit: '15' }));
      playlistTracks = pl?.items || [];
    } catch {
      // Ignore optional playlist error.
    }
  }

  const seedArtistTokens = new Set(normalizeArtistTokens(seedArtist));
  const seedSongKey = normalizeSongKey(seedTitle, seedArtist);
  const candidateMap = new Map();
  const seenSongKeys = new Set();

  const mergeCandidate = (track, sourceName, rank, baseScore) => {
    if (!track || !track.videoId || track.videoId === videoId) return;
    if (track.durationSec > 0 && (track.durationSec < 45 || track.durationSec > 600)) return;
    if (isTrackNoise(track.title, seedTitle)) return;

    const songKey = normalizeSongKey(track.title, track.artist);
    if (seedSongKey && songKey === seedSongKey) return;

    let entry = candidateMap.get(track.videoId);
    if (!entry) {
      if (songKey && seenSongKeys.has(songKey)) return;
      if (songKey) seenSongKeys.add(songKey);
      entry = {
        track: { ...track },
        score: 0,
        sources: new Set(),
      };
      candidateMap.set(track.videoId, entry);
    } else {
      // Prefer richer metadata (duration, artist, thumbnail).
      if (!entry.track.durationText && track.durationText) {
        entry.track.durationText = track.durationText;
        entry.track.durationSec = track.durationSec;
      }
      if (!entry.track.artist && track.artist) entry.track.artist = track.artist;
    }

    entry.sources.add(sourceName);
    entry.score += Math.max(4, baseScore - rank * 1.5);
  };

  rel.relatedTracks.forEach((t, idx) => mergeCandidate(t, 'related', idx, 62));
  upNextTracks.forEach((t, idx) => mergeCandidate(t, 'upnext', idx, 54));
  playlistTracks.forEach((t, idx) => mergeCandidate(t, 'mood_playlist', idx, 36));

  const scored = [];
  for (const entry of candidateMap.values()) {
    const artistTokens = normalizeArtistTokens(entry.track.artist);
    const isSameArtist = artistTokens.some((tok) => seedArtistTokens.has(tok));
    const isSimilarArtist = artistTokens.some((tok) => rel.similarArtists.has(tok));

    // Synergy bonus: track appears in BOTH YT Music Related ("You might also like") and Up Next Radio.
    if (entry.sources.has('related') && entry.sources.has('upnext')) {
      entry.score += 28;
    }
    if (isSimilarArtist) {
      entry.score += mode === 'artist_radio' ? 28 : 22;
    }
    if (isSameArtist) {
      entry.score += mode === 'artist_radio' ? 34 : 6;
    }

    scored.push({
      ...entry.track,
      _score: entry.score,
      _artistKey: artistTokens[0] || entry.track.artist.toLowerCase(),
    });
  }

  scored.sort((a, b) => b._score - a._score);

  // Preserve top relevance order while preventing >2 back-to-back tracks from the same artist in same_vibe mode.
  const ordered = [];
  const overflow = [];
  const artistCounts = new Map();
  const perBatchCap = mode === 'artist_radio' ? 4 : 2;

  for (const item of scored) {
    const ak = item._artistKey || '';
    const cnt = ak ? (artistCounts.get(ak) || 0) : 0;
    if (ak && cnt >= perBatchCap) {
      overflow.push(item);
      continue;
    }
    if (ak) artistCounts.set(ak, cnt + 1);
    ordered.push(item);
  }

  const finalItems = ordered.concat(overflow).slice(0, limit).map(({ _score, _artistKey, ...clean }) => clean);

  return {
    ok: true,
    seedVideoId: videoId,
    seedTitle,
    seedArtist,
    similarArtists: Array.from(rel.similarArtists).slice(0, 8),
    items: finalItems,
  };
}

async function handleAlternative(params) {
  const title = (params.get('title') || '').trim();
  const artist = (params.get('artist') || '').trim();
  const excludeCsv = (params.get('exclude') || '').trim();
  const exclude = new Set(excludeCsv ? excludeCsv.split(',').map((s) => s.trim()) : []);

  if (!title) return { ok: true, track: null };

  const yt = await getYt();
  const queries = [
    `${title} ${artist} official video`.trim(),
    `${title} ${artist} lyrics`.trim(),
  ];

  const candidates = [];
  for (const q of queries) {
    try {
      const res = await yt.music.search(q, { type: 'video' });
      for (const shelf of res.contents || []) {
        for (const node of shelf.contents || []) {
          const norm = normalizeMusicListItem(node);
          if (norm && norm.videoId && !exclude.has(norm.videoId)) {
            candidates.push(norm);
          }
          if (candidates.length >= 6) break;
        }
        if (candidates.length >= 6) break;
      }
    } catch {
      // Try next query.
    }
    if (candidates.length >= 4) break;
  }

  for (const cand of candidates.slice(0, 5)) {
    const oe = await fetchOembed(cand.videoId);
    if (oe.ok) {
      return { ok: true, track: cand };
    }
  }

  return { ok: true, track: candidates[0] || null };
}

function cleanTrackTextForLyrics(text) {
  return String(text || '')
    .replace(/\([^)]*\)|\[[^\]]*\]/g, ' ')
    .replace(/\b(official|music|video|lyric|lyrics|audio|hd|4k|remastered|mv|visualizer)\b/gi, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function cleanArtistForLyrics(artist) {
  const parts = String(artist || '')
    .split('•')
    .map((s) => s.trim())
    .filter((s) => s && !/^\d{1,2}[:.]\d{2}$/.test(s) && !/ditonton|views|plays/i.test(s) && !/^(lagu|song|video|single|ep)$/i.test(s));
  return String(parts[0] || artist || '')
    .replace(/\s*-\s*Topic$/i, '')
    .trim();
}

function buildTitleArtistCandidates(title, artist) {
  const baseTitle = cleanTrackTextForLyrics(title) || String(title || '').trim();
  const baseArtist = cleanArtistForLyrics(artist);
  const candidates = [];
  const seen = new Set();

  const pushPair = (t, a) => {
    const ct = cleanTrackTextForLyrics(t) || String(t || '').trim();
    const ca = cleanArtistForLyrics(a);
    if (!ct) return;
    const key = `${ct.toLowerCase()}::${ca.toLowerCase()}`;
    if (seen.has(key)) return;
    seen.add(key);
    candidates.push({ title: ct, artist: ca });
  };

  pushPair(baseTitle, baseArtist);

  // Handle "Artist - Song Title" YouTube video titles
  const dashParts = String(title || '').split(/\s+[-–—]\s+/);
  if (dashParts.length === 2) {
    const left = dashParts[0].trim();
    const right = dashParts[1].trim();
    if (left && right) {
      pushPair(right, left);
      pushPair(left, right);
    }
  }

  return candidates;
}

function parseLrc(lrcText) {
  if (!lrcText) return [];
  const rawEntries = [];
  const lines = String(lrcText).split(/\r?\n/);
  const tagRe = /\[(\d{1,3}):(\d{2})(?:[.:](\d{1,3}))?\]/g;

  for (const rawLine of lines) {
    const matches = [...rawLine.matchAll(tagRe)];
    if (matches.length === 0) continue;
    const text = rawLine.replace(tagRe, '').trim();
    for (const m of matches) {
      const min = Number.parseInt(m[1], 10);
      const sec = Number.parseInt(m[2], 10);
      const fracRaw = m[3] || '0';
      const ms = fracRaw.length === 1
        ? Number.parseInt(fracRaw, 10) * 100
        : fracRaw.length === 2
          ? Number.parseInt(fracRaw, 10) * 10
          : Number.parseInt(fracRaw.slice(0, 3), 10);
      const timeMs = (min * 60 + sec) * 1000 + ms;
      rawEntries.push({ timeMs, text });
    }
  }

  rawEntries.sort((a, b) => a.timeMs - b.timeMs);

  const cleaned = [];
  for (let i = 0; i < rawEntries.length; i++) {
    const cur = rawEntries[i];
    if (cur.text === '') {
      const next = rawEntries[i + 1];
      const prev = cleaned[cleaned.length - 1];
      if (cleaned.length > 0 && next && (next.timeMs - cur.timeMs) >= 4500 && prev && !prev.isBreak) {
        cleaned.push({ timeMs: cur.timeMs, text: '♪  •  •  •  ♪', isBreak: true });
      }
      continue;
    }
    cleaned.push({ timeMs: cur.timeMs, text: cur.text, isBreak: false });
  }
  return cleaned;
}

function normalizeWords(str) {
  return String(str || '')
    .toLowerCase()
    .replace(/[^a-z0-9\s]/g, ' ')
    .split(/\s+/)
    .filter((w) => w.length >= 2);
}

function wordOverlapScore(a, b) {
  const wa = new Set(normalizeWords(a));
  const wb = new Set(normalizeWords(b));
  if (wa.size === 0 || wb.size === 0) return 0;
  let hits = 0;
  for (const w of wa) {
    if (wb.has(w)) hits++;
  }
  return hits / Math.max(wa.size, wb.size);
}

async function fetchLrclibLyrics(title, artist, durationSec, opts = {}) {
  const cleanTitle = cleanTrackTextForLyrics(title) || String(title || '').trim();
  const cleanArtist = cleanArtistForLyrics(artist);
  const primaryArtist = normalizeArtistTokens(cleanArtist)[0] || cleanArtist;
  const allowTitleOnly = !!opts.allowTitleOnly;

  if (!cleanTitle) return null;

  const headers = { 'User-Agent': 'RemoteYTMusic/1.0 (https://github.com/local/remote-yt-music)' };

  const tryRecord = (rec) => {
    if (!rec || typeof rec !== 'object') return null;
    const syncedLines = parseLrc(rec.syncedLyrics || '');
    const plainLines = String(rec.plainLyrics || '')
      .split(/\r?\n/)
      .map((s) => s.trimEnd());
    if (syncedLines.length < 3 && plainLines.filter(Boolean).length < 2) return null;
    return {
      syncedLines,
      plainLines,
      matchedTitle: rec.trackName || cleanTitle,
      matchedArtist: rec.artistName || cleanArtist,
    };
  };

  // 1. Exact lookup via /api/get
  if (cleanArtist && !allowTitleOnly) {
    try {
      const qs = new URLSearchParams({
        track_name: cleanTitle,
        artist_name: cleanArtist,
      });
      if (durationSec > 0) qs.set('duration', String(Math.round(durationSec)));
      const res = await fetch(`https://lrclib.net/api/get?${qs.toString()}`, {
        headers,
        signal: AbortSignal.timeout(4000),
      });
      if (res.ok) {
        const parsed = tryRecord(await res.json());
        if (parsed && parsed.syncedLines.length >= 3) return parsed;
      }
    } catch {
      // Fall through to search fallback.
    }
  }

  // 2. Search fallback via /api/search
  try {
    const searchUrl = allowTitleOnly
      ? `https://lrclib.net/api/search?track_name=${encodeURIComponent(cleanTitle)}`
      : `https://lrclib.net/api/search?q=${encodeURIComponent(`${cleanTitle} ${primaryArtist}`.trim())}`;
    const res = await fetch(searchUrl, {
      headers,
      signal: AbortSignal.timeout(4000),
    });
    if (!res.ok) return null;
    const list = await res.json();
    if (!Array.isArray(list) || list.length === 0) return null;

    let best = null;
    let bestScore = -999;

    for (const item of list.slice(0, 12)) {
      const candidate = tryRecord(item);
      if (!candidate) continue;

      const titleSim = wordOverlapScore(cleanTitle, item.trackName || item.name || '');
      if (allowTitleOnly && titleSim < 0.85) continue;
      if (titleSim < 0.34) continue;

      let score = titleSim * 60;
      if (cleanArtist && !allowTitleOnly) {
        const artistSim = wordOverlapScore(cleanArtist, item.artistName || '');
        if (artistSim === 0 && !String(item.artistName || '').toLowerCase().includes(primaryArtist.toLowerCase())) {
          score -= 25;
        } else {
          score += artistSim * 40;
        }
      }

      if (candidate.syncedLines.length >= 3) score += 50;
      if (durationSec > 0 && Number(item.duration || 0) > 0) {
        const diff = Math.abs(Number(item.duration) - durationSec);
        if (!allowTitleOnly && diff > 25) continue;
        score += Math.max(0, 25 - Math.min(25, diff));
      }

      if (score > bestScore) {
        bestScore = score;
        best = candidate;
      }
    }

    return bestScore >= (allowTitleOnly ? 55 : 30) ? best : null;
  } catch {
    return null;
  }
}

async function fetchYtmLyrics(yt, videoId) {
  try {
    const lyr = await Promise.race([
      yt.music.getLyrics(videoId),
      new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), 4500)),
    ]);
    const rawText = lyr?.description?.text || '';
    if (!rawText.trim()) return null;
    const lines = rawText.split(/\r?\n/).map((l) => l.trimEnd());
    if (lines.filter(Boolean).length < 2) return null;
    const footer = textOf(lyr?.footer) || 'YouTube Music';
    return { plainLines: lines, source: footer };
  } catch {
    return null;
  }
}

function buildLyricsResult(videoId, title, artist, source, syncedLines, plainLines) {
  const hasSynced = Array.isArray(syncedLines) && syncedLines.length >= 3;
  return {
    ok: true,
    found: true,
    synced: hasSynced,
    videoId,
    title,
    artist,
    source,
    lines: hasSynced ? syncedLines : [],
    plainLines: plainLines.length ? plainLines : (hasSynced ? syncedLines.map((l) => l.text) : []),
  };
}

async function handleLyrics(params) {
  const videoId = (params.get('videoId') || '').trim();
  let title = (params.get('title') || '').trim();
  let artist = (params.get('artist') || '').trim();
  let durationSec = Math.max(0, Number.parseInt(params.get('durationSec') || '0', 10) || 0);

  if (!/^[A-Za-z0-9_-]{11}$/.test(videoId)) {
    throw new Error('Video ID tidak valid');
  }

  const yt = await getYt();
  if (!title) {
    try {
      const tr = await handleTrack(new URLSearchParams({ videoId }));
      if (tr?.track) {
        title = tr.track.title || '';
        artist = tr.track.artist || '';
        durationSec = tr.track.durationSec || durationSec;
      }
    } catch {
      // Ignore metadata fetch failure.
    }
  }

  const pairs = buildTitleArtistCandidates(title, artist);
  const primary = pairs[0] || { title: cleanTrackTextForLyrics(title), artist: cleanArtistForLyrics(artist) };

  // Tier 1: Parallel LRCLIB (primary pair) + YT Music lyrics on exact videoId
  const [lrcRes, ytmRes] = await Promise.allSettled([
    fetchLrclibLyrics(primary.title, primary.artist, durationSec),
    fetchYtmLyrics(yt, videoId),
  ]);

  let bestLrc = lrcRes.status === 'fulfilled' ? lrcRes.value : null;
  let bestYtm = ytmRes.status === 'fulfilled' ? ytmRes.value : null;

  // Check parsed "Artist - Title" variants if primary pair didn't yield synced lyrics
  if ((!bestLrc || bestLrc.syncedLines.length < 3) && pairs.length > 1) {
    for (const pair of pairs.slice(1)) {
      const altLrc = await fetchLrclibLyrics(pair.title, pair.artist, durationSec);
      if (altLrc && (!bestLrc || altLrc.syncedLines.length > bestLrc.syncedLines.length)) {
        bestLrc = altLrc;
      }
      if (bestLrc && bestLrc.syncedLines.length >= 3) break;
    }
  }

  if (bestLrc && bestLrc.syncedLines.length >= 3) {
    return buildLyricsResult(videoId, title || bestLrc.matchedTitle, cleanArtistForLyrics(artist) || bestLrc.matchedArtist, 'LRCLIB (Synced)', bestLrc.syncedLines, bestLrc.plainLines);
  }

  // Tier 2: Check alternate YT Music song uploads of the same title (catches cover/solo vs original band!)
  if (!bestYtm && primary.title) {
    try {
      const searchRes = await yt.music.search(primary.title, { type: 'song' });
      const candidates = [];
      for (const shelf of searchRes.contents || []) {
        for (const node of shelf.contents || []) {
          const norm = normalizeMusicListItem(node);
          if (!norm || !norm.videoId || norm.videoId === videoId) continue;
          if (wordOverlapScore(primary.title, norm.title) >= 0.85) {
            candidates.push(norm);
          }
          if (candidates.length >= 3) break;
        }
        if (candidates.length >= 3) break;
      }

      for (const cand of candidates) {
        const candArtist = cleanArtistForLyrics(cand.artist);
        const [candYtmRes, candLrcRes] = await Promise.allSettled([
          fetchYtmLyrics(yt, cand.videoId),
          candArtist && candArtist.toLowerCase() !== primary.artist.toLowerCase()
            ? fetchLrclibLyrics(primary.title, candArtist, cand.durationSec || durationSec)
            : Promise.resolve(null),
        ]);
        const cLrc = candLrcRes.status === 'fulfilled' ? candLrcRes.value : null;
        if (cLrc && cLrc.syncedLines.length >= 3) {
          return buildLyricsResult(videoId, title, cleanArtistForLyrics(artist), `LRCLIB (Synced • ${cLrc.matchedArtist})`, cLrc.syncedLines, cLrc.plainLines);
        }
        const cYtm = candYtmRes.status === 'fulfilled' ? candYtmRes.value : null;
        if (cYtm && !bestYtm) {
          bestYtm = {
            ...cYtm,
            source: `${cYtm.source || 'YouTube Music'} (${candArtist || cand.title})`,
          };
        }
      }
    } catch {
      // Ignore YT Music alternate search failure.
    }
  }

  // Tier 3: Distinctive multi-word title-only fallback on LRCLIB (e.g. cover songs)
  const titleWords = normalizeWords(primary.title);
  if (titleWords.length >= 2 && primary.title.length >= 8) {
    const titleOnlyLrc = await fetchLrclibLyrics(primary.title, '', durationSec, { allowTitleOnly: true });
    if (titleOnlyLrc && titleOnlyLrc.syncedLines.length >= 3) {
      return buildLyricsResult(
        videoId,
        title || titleOnlyLrc.matchedTitle,
        cleanArtistForLyrics(artist),
        `LRCLIB (Synced • ${titleOnlyLrc.matchedArtist})`,
        titleOnlyLrc.syncedLines,
        titleOnlyLrc.plainLines
      );
    }
    if (!bestLrc && titleOnlyLrc && titleOnlyLrc.plainLines.filter(Boolean).length >= 2) {
      bestLrc = {
        ...titleOnlyLrc,
        sourceLabel: `LRCLIB (${titleOnlyLrc.matchedArtist})`,
      };
    }
  }

  // Tier 4: Plain lyrics fallback (YT Music first, then LRCLIB plain)
  if (bestYtm && bestYtm.plainLines.length > 0) {
    return buildLyricsResult(videoId, title, cleanArtistForLyrics(artist), bestYtm.source || 'YouTube Music', [], bestYtm.plainLines);
  }

  if (bestLrc && bestLrc.plainLines.filter(Boolean).length >= 2) {
    return buildLyricsResult(videoId, title || bestLrc.matchedTitle, cleanArtistForLyrics(artist) || bestLrc.matchedArtist, bestLrc.sourceLabel || 'LRCLIB', [], bestLrc.plainLines);
  }

  return {
    ok: true,
    found: false,
    synced: false,
    videoId,
    title,
    artist: cleanArtistForLyrics(artist),
    source: '',
    lines: [],
    plainLines: [],
  };
}

async function handleLyricsSearch(params) {
  const q = cleanTrackTextForLyrics(params.get('q') || '') || (params.get('q') || '').trim();
  if (!q) return { ok: true, items: [] };

  const headers = { 'User-Agent': 'RemoteYTMusic/1.0 (https://github.com/local/remote-yt-music)' };
  const yt = await getYt();

  const [lrcRes, ytmRes] = await Promise.allSettled([
    fetch(`https://lrclib.net/api/search?q=${encodeURIComponent(q)}`, {
      headers,
      signal: AbortSignal.timeout(4500),
    }).then((r) => (r.ok ? r.json() : [])),
    yt.music.search(q, { type: 'song' }),
  ]);

  const results = [];
  if (lrcRes.status === 'fulfilled' && Array.isArray(lrcRes.value)) {
    for (const item of lrcRes.value.slice(0, 8)) {
      if (!item || (!item.syncedLyrics && !item.plainLyrics)) continue;
      results.push({
        kind: 'lrclib',
        lrclibId: Number(item.id),
        videoId: '',
        title: item.trackName || item.name || q,
        artist: item.artistName || '',
        album: item.albumName || '',
        durationSec: Math.round(Number(item.duration || 0)),
        synced: !!item.syncedLyrics,
        source: item.syncedLyrics ? 'LRCLIB (Synced)' : 'LRCLIB (Teks)',
      });
    }
  }

  if (ytmRes.status === 'fulfilled' && ytmRes.value) {
    let addedYtm = 0;
    for (const shelf of ytmRes.value.contents || []) {
      for (const node of shelf.contents || []) {
        const norm = normalizeMusicListItem(node);
        if (!norm || !norm.videoId) continue;
        results.push({
          kind: 'ytm',
          lrclibId: 0,
          videoId: norm.videoId,
          title: norm.title,
          artist: cleanArtistForLyrics(norm.artist),
          album: norm.album || '',
          durationSec: norm.durationSec || 0,
          synced: false,
          source: 'YouTube Music',
        });
        addedYtm++;
        if (addedYtm >= 4) break;
      }
      if (addedYtm >= 4) break;
    }
  }

  return { ok: true, items: results };
}

async function handleLyricsPick(params) {
  const kind = (params.get('kind') || '').trim();
  const targetVideoId = (params.get('targetVideoId') || '').trim();
  const lrclibId = Number.parseInt(params.get('lrclibId') || '0', 10) || 0;
  const ytmVid = (params.get('ytmVid') || '').trim();

  if (kind === 'lrclib' && lrclibId > 0) {
    const headers = { 'User-Agent': 'RemoteYTMusic/1.0 (https://github.com/local/remote-yt-music)' };
    const res = await fetch(`https://lrclib.net/api/get/${lrclibId}`, {
      headers,
      signal: AbortSignal.timeout(4500),
    });
    if (!res.ok) throw new Error('Data lirik LRCLIB tidak ditemukan.');
    const rec = await res.json();
    const syncedLines = parseLrc(rec.syncedLyrics || '');
    const plainLines = String(rec.plainLyrics || '').split(/\r?\n/).map((s) => s.trimEnd());
    if (syncedLines.length < 3 && plainLines.filter(Boolean).length < 2) {
      throw new Error('Entri lirik kosong.');
    }
    return buildLyricsResult(
      targetVideoId || '',
      rec.trackName || '',
      rec.artistName || '',
      syncedLines.length >= 3 ? `LRCLIB (Synced • ${rec.artistName || ''})` : `LRCLIB (${rec.artistName || ''})`,
      syncedLines,
      plainLines
    );
  }

  if (kind === 'ytm' && /^[A-Za-z0-9_-]{11}$/.test(ytmVid)) {
    const yt = await getYt();
    const ytm = await fetchYtmLyrics(yt, ytmVid);
    if (!ytm || !ytm.plainLines.length) {
      throw new Error('Lagu YouTube Music tersebut tidak memiliki lirik.');
    }
    return buildLyricsResult(targetVideoId || ytmVid, '', '', ytm.source || 'YouTube Music', [], ytm.plainLines);
  }

  throw new Error('Pilihan lirik tidak valid.');
}

function normalizeLyricToken(tok) {
  return String(tok || '')
    .toLowerCase()
    .replace(/['’`]/g, '')
    .replace(/[^a-z0-9]/g, '')
    .trim();
}

function tokenizeLyricText(str) {
  return String(str || '')
    .toLowerCase()
    .replace(/['’`]/g, '')
    .replace(/[^a-z0-9\s]/g, ' ')
    .split(/\s+/)
    .map((w) => w.trim())
    .filter((w) => w.length >= 1);
}

function consonantSkeleton(word) {
  return String(word || '').replace(/[aeiou]/g, '');
}

function isEditDistAtMostOne(a, b) {
  const la = a.length;
  const lb = b.length;
  if (Math.abs(la - lb) > 1) return false;
  let i = 0;
  let j = 0;
  let diffs = 0;
  while (i < la && j < lb) {
    if (a[i] === b[j]) {
      i++;
      j++;
    } else {
      diffs++;
      if (diffs > 1) return false;
      if (la > lb) i++;
      else if (lb > la) j++;
      else {
        i++;
        j++;
      }
    }
  }
  if (i < la || j < lb) diffs++;
  return diffs <= 1;
}

function lyricTokenSimilarity(qTok, lTok) {
  if (!qTok || !lTok) return 0;
  if (qTok === lTok) return 1;
  // Common Indonesian/English lyric contractions (e.g. t'lah/telah, ku/aku, tak/tidak, cause/because)
  if ((qTok === 'ku' && lTok === 'aku') || (qTok === 'aku' && lTok === 'ku')) return 0.9;
  if ((qTok === 'tak' && lTok === 'tidak') || (qTok === 'tidak' && lTok === 'tak')) return 0.9;
  if ((qTok === 'kau' && lTok === 'engkau') || (qTok === 'engkau' && lTok === 'kau')) return 0.9;
  if ((qTok === 'cause' && lTok === 'because') || (qTok === 'because' && lTok === 'cause')) return 0.9;
  if (qTok.length >= 3 && lTok.length >= 3) {
    const skQ = consonantSkeleton(qTok);
    const skL = consonantSkeleton(lTok);
    if (skQ.length >= 3 && skQ === skL) return 0.85;
  }
  if (qTok.length >= 4 && lTok.length >= 4 && isEditDistAtMostOne(qTok, lTok)) {
    return 0.82;
  }
  return 0;
}

function trimLyricSnippet(text, maxLen = 140) {
  const clean = String(text || '').replace(/\s+/g, ' ').trim();
  if (clean.length <= maxLen) return clean;
  return `${clean.slice(0, maxLen - 1).trimEnd()}…`;
}

function matchLyricsSnippet(plainLines, query) {
  const cleanQ = String(query || '')
    .replace(/\b(lirik|lyrics|lyric)\b/gi, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  const qTokens = tokenizeLyricText(cleanQ);
  if (qTokens.length === 0 || !Array.isArray(plainLines) || plainLines.length === 0) {
    return { matched: false, score: 0, snippet: '' };
  }

  const qNorm = qTokens.join(' ');
  const nonEmptyLines = plainLines
    .map((l) => String(l || '').replace(/\s+/g, ' ').trim())
    .filter((l) => l.length > 0 && !/^\[.*\]$/.test(l));

  if (nonEmptyLines.length === 0) {
    return { matched: false, score: 0, snippet: '' };
  }

  const windows = [];
  for (let i = 0; i < nonEmptyLines.length; i++) {
    windows.push(nonEmptyLines[i]);
    if (i + 1 < nonEmptyLines.length) {
      windows.push(`${nonEmptyLines[i]} / ${nonEmptyLines[i + 1]}`);
    }
  }

  let bestScore = 0;
  let bestSnippet = '';

  for (const win of windows) {
    const winTokens = tokenizeLyricText(win);
    if (winTokens.length === 0) continue;
    const winNorm = winTokens.join(' ');

    if (qNorm.length >= 4 && winNorm.includes(qNorm)) {
      // Prefer tighter single-line match over 2-line pair on exact hit
      const exactScore = 110 - (win.includes(' / ') ? 4 : 0);
      if (exactScore > bestScore) {
        bestScore = exactScore;
        bestSnippet = win;
      }
      continue;
    }

    let matchedWeight = 0;
    let matchedCount = 0;
    let lastPos = -1;
    let inOrderHits = 0;

    for (const qt of qTokens) {
      let bestSim = 0;
      let bestPos = -1;
      for (let j = 0; j < winTokens.length; j++) {
        const sim = lyricTokenSimilarity(qt, winTokens[j]);
        if (sim > bestSim || (sim === bestSim && sim > 0 && lastPos >= 0 && j > lastPos && bestPos <= lastPos)) {
          bestSim = sim;
          bestPos = j;
        }
      }
      if (bestSim >= 0.8) {
        matchedWeight += bestSim;
        matchedCount++;
        if (bestPos > lastPos) {
          inOrderHits++;
          lastPos = bestPos;
        }
      }
    }

    const minNeeded = qTokens.length === 1 ? 1 : Math.max(2, Math.ceil(qTokens.length * 0.6));
    if (matchedCount < minNeeded) continue;

    const coverage = matchedWeight / qTokens.length;
    const orderRatio = inOrderHits / qTokens.length;
    const score = coverage * 75 + orderRatio * 25 - (win.includes(' / ') ? 3 : 0);

    if (score > bestScore) {
      bestScore = score;
      bestSnippet = win;
    }
  }

  const threshold = qTokens.length === 1 ? 85 : 58;
  if (bestScore >= threshold && bestSnippet) {
    return {
      matched: true,
      score: Math.round(bestScore),
      snippet: trimLyricSnippet(bestSnippet, 140),
    };
  }
  return { matched: false, score: 0, snippet: '' };
}

async function handleSearchByLyrics(params) {
  const rawQ = (params.get('q') || '').trim();
  const limit = Math.max(5, Math.min(25, Number.parseInt(params.get('limit') || '16', 10) || 16));
  if (!rawQ) return { ok: true, items: [] };

  const baseQ = rawQ.replace(/\b(lirik|lyrics|lyric)\b/gi, ' ').replace(/\s+/g, ' ').trim() || rawQ;
  const yt = await getYt();

  const queries = [
    { q: baseQ, weight: 36 },
    { q: `${baseQ} lyrics`, weight: 28 },
    { q: `${baseQ} lirik`, weight: 28 },
  ];

  const searchResults = await Promise.allSettled(
    queries.map((entry) => yt.music.search(entry.q, { type: 'song' }))
  );

  const candidateMap = new Map();
  const seenSongKeys = new Set();

  searchResults.forEach((res, qIdx) => {
    if (res.status !== 'fulfilled' || !res.value) return;
    const weight = queries[qIdx].weight;
    let rank = 0;
    for (const shelf of res.value.contents || []) {
      for (const node of shelf.contents || []) {
        const norm = normalizeMusicListItem(node);
        if (!norm || !norm.videoId) continue;
        if (isTrackNoise(norm.title, baseQ)) continue;

        const songKey = normalizeSongKey(norm.title, norm.artist);
        let entry = candidateMap.get(norm.videoId);
        if (!entry) {
          if (songKey && seenSongKeys.has(songKey)) continue;
          if (songKey) seenSongKeys.add(songKey);
          entry = {
            track: norm,
            searchScore: 0,
            hits: 0,
            lyricMatched: false,
            lyricScore: 0,
            lyricSnippet: '',
            lyricSource: '',
          };
          candidateMap.set(norm.videoId, entry);
        }
        entry.hits += 1;
        entry.searchScore += Math.max(6, weight - rank * 2.5);
        rank++;
        if (rank >= 12) break;
      }
      if (rank >= 12) break;
    }
  });

  const candidates = Array.from(candidateMap.values());
  candidates.forEach((c) => {
    if (c.hits >= 2) c.searchScore += c.hits * 12;
  });
  candidates.sort((a, b) => b.searchScore - a.searchScore);

  const toVerify = candidates.slice(0, 8);
  await Promise.allSettled(
    toVerify.map(async (cand, idx) => {
      let plainLines = null;
      let source = '';

      try {
        const ytm = await Promise.race([
          fetchYtmLyrics(yt, cand.track.videoId),
          new Promise((resolve) => setTimeout(() => resolve(null), 2600)),
        ]);
        if (ytm && Array.isArray(ytm.plainLines) && ytm.plainLines.length > 0) {
          plainLines = ytm.plainLines;
          source = 'YouTube Music';
        }
      } catch {
        // Non-fatal
      }

      if (!plainLines && idx < 4) {
        try {
          const lrc = await Promise.race([
            fetchLrclibLyrics(cand.track.title, cand.track.artist, cand.track.durationSec || 0),
            new Promise((resolve) => setTimeout(() => resolve(null), 2400)),
          ]);
          if (lrc) {
            const lines = (lrc.plainLines && lrc.plainLines.length > 0)
              ? lrc.plainLines
              : (lrc.syncedLines || []).map((l) => l.text);
            if (lines.length > 0) {
              plainLines = lines;
              source = 'LRCLIB';
            }
          }
        } catch {
          // Non-fatal
        }
      }

      if (plainLines) {
        const m = matchLyricsSnippet(plainLines, baseQ);
        if (m.matched) {
          cand.lyricMatched = true;
          cand.lyricScore = m.score;
          cand.lyricSnippet = m.snippet;
          cand.lyricSource = source;
        }
      }
    })
  );

  candidates.sort((a, b) => {
    const scoreA = (a.lyricMatched ? 500 + a.lyricScore * 2 : 0) + a.searchScore;
    const scoreB = (b.lyricMatched ? 500 + b.lyricScore * 2 : 0) + b.searchScore;
    return scoreB - scoreA;
  });

  const finalItems = candidates.slice(0, limit).map((c) => ({
    ...c.track,
    lyricMatched: c.lyricMatched,
    lyricSnippet: c.lyricSnippet,
    lyricSource: c.lyricSource,
  }));

  return { ok: true, items: finalItems };
}

const deviceNameCache = new Map();
const devicePending = new Map();

function cleanDeviceLabel(raw) {
  let s = String(raw || '').replace(/[\u0000-\u001f\u007f]/g, '').trim();
  s = s.replace(/\.local\.?$/i, '').replace(/\s+/g, ' ').replace(/^[-_.]+|[-_.]+$/g, '');
  if (!s) return '';
  const low = s.toLowerCase();
  if (low === 'localhost' || low === 'teman' || low.includes('in-addr') || low === 'arpa') return '';
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(s)) return '';
  return s.slice(0, 32);
}

function readDnsWireName(buf, startOffset) {
  const labels = [];
  let offset = startOffset;
  let endOffset = -1;
  let jumps = 0;

  while (offset >= 0 && offset < buf.length && jumps < 12) {
    const len = buf[offset];
    if (len === 0) {
      if (endOffset === -1) endOffset = offset + 1;
      return { name: labels.join('.'), nextOffset: endOffset };
    }
    if ((len & 0xc0) === 0xc0) {
      if (offset + 1 >= buf.length) return null;
      if (endOffset === -1) endOffset = offset + 2;
      offset = ((len & 0x3f) << 8) | buf[offset + 1];
      jumps++;
      continue;
    }
    if (len > 63 || offset + 1 + len > buf.length) return null;
    labels.push(buf.subarray(offset + 1, offset + 1 + len).toString('utf8'));
    offset += 1 + len;
  }
  return null;
}

function probeNetBiosName(ip, timeoutMs = 650) {
  return new Promise((resolve) => {
    let sock;
    let settled = false;
    const finish = (val) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      try { sock?.close(); } catch {}
      resolve(val);
    };
    const timer = setTimeout(() => finish(null), timeoutMs);
    timer.unref?.();

    try {
      sock = dgram.createSocket('udp4');
      sock.unref?.();
      // NetBIOS Node Status wildcard '*' query packet on UDP/137
      const pkt = Buffer.from([
        0xab, 0xcd, 0x00, 0x00, 0x00, 0x01, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00,
        0x20, 0x43, 0x4b, ...Array(30).fill(0x41), 0x00,
        0x00, 0x21, 0x00, 0x01,
      ]);
      sock.on('message', (msg) => {
        if (msg.length < 57) return finish(null);
        const count = msg[56];
        let off = 57;
        let fallback = null;
        for (let i = 0; i < count && off + 18 <= msg.length; i++) {
          const rawName = msg.subarray(off, off + 15).toString('latin1');
          const suffix = msg[off + 15];
          const flags = msg.readUInt16BE(off + 16);
          const isGroup = (flags & 0x8000) !== 0;
          if (!isGroup) {
            const clean = cleanDeviceLabel(rawName);
            if (clean) {
              if (suffix === 0x00 || suffix === 0x20) return finish(clean);
              if (!fallback) fallback = clean;
            }
          }
          off += 18;
        }
        finish(fallback);
      });
      sock.on('error', () => finish(null));
      sock.send(pkt, 137, ip, (err) => {
        if (err) finish(null);
      });
    } catch {
      finish(null);
    }
  });
}

function normalizeIpAddress(raw) {
  let s = String(raw || '').trim().replace(/%\S+$/, '');
  if (s.toLowerCase().startsWith('::ffff:')) {
    const tail = s.slice(7);
    if (net.isIPv4(tail)) s = tail;
  }
  return s;
}

function expandIpv6Hex(ip) {
  if (!net.isIPv6(ip)) return '';
  const halves = ip.toLowerCase().split('::');
  if (halves.length > 2) return '';
  const left = halves[0] ? halves[0].split(':') : [];
  const right = halves.length === 2 && halves[1] ? halves[1].split(':') : [];
  const missing = 8 - (left.length + right.length);
  if (missing < 0) return '';
  const groups = [...left, ...Array(halves.length === 2 ? missing : 0).fill('0'), ...right];
  if (groups.length !== 8) return '';
  return groups.map((g) => g.padStart(4, '0')).join('');
}

function isOwnHostIp(ip) {
  const norm = normalizeIpAddress(ip);
  if (!norm) return false;
  if (norm === '127.0.0.1' || norm === '::1') return true;
  const hex = expandIpv6Hex(norm);
  const ifaces = os.networkInterfaces();
  for (const entries of Object.values(ifaces)) {
    for (const info of entries || []) {
      const addr = normalizeIpAddress(info.address);
      if (addr === norm) return true;
      if (hex && expandIpv6Hex(addr) === hex) return true;
    }
  }
  return false;
}

function buildReverseArpaLabels(ip) {
  if (net.isIPv4(ip)) {
    return [...ip.split('.').reverse(), 'in-addr', 'arpa'];
  }
  const hex = expandIpv6Hex(ip);
  if (hex.length === 32) {
    return [...hex.split('').reverse(), 'ip6', 'arpa'];
  }
  return null;
}

async function resolveIpv4FromIpv6Neighbor(ip6) {
  const targetHex = expandIpv6Hex(ip6);
  if (!targetHex) return '';
  try {
    const [n6, n4] = await Promise.all([
      execFileAsync('netsh', ['interface', 'ipv6', 'show', 'neighbors'], { timeout: 900, windowsHide: true }),
      execFileAsync('arp', ['-a'], { timeout: 900, windowsHide: true }),
    ]);
    let mac = '';
    for (const line of String(n6.stdout || '').split(/\r?\n/)) {
      const parts = line.trim().split(/\s+/);
      if (parts.length >= 2 && net.isIPv6(parts[0]) && expandIpv6Hex(parts[0]) === targetHex) {
        const cand = parts[1].toLowerCase().replace(/:/g, '-');
        if (/^[0-9a-f]{2}(-[0-9a-f]{2}){5}$/.test(cand) && cand !== '00-00-00-00-00-00' && cand !== 'ff-ff-ff-ff-ff-ff') {
          mac = cand;
          break;
        }
      }
    }
    if (!mac) return '';
    for (const line of String(n4.stdout || '').split(/\r?\n/)) {
      const m = line.trim().match(/^(\d{1,3}(?:\.\d{1,3}){3})\s+([0-9a-f]{2}(?:-[0-9a-f]{2}){5})\s+/i);
      if (m && m[2].toLowerCase() === mac && !m[1].endsWith('.255') && !m[1].startsWith('224.') && !m[1].startsWith('239.')) {
        return m[1];
      }
    }
  } catch {
    // Ignore neighbor lookup errors.
  }
  return '';
}

function probeMdnsPtrName(ip, timeoutMs = 700) {
  return new Promise((resolve) => {
    const revLabels = buildReverseArpaLabels(ip);
    if (!revLabels) return resolve(null);

    const sockets = [];
    let settled = false;
    const finish = (val) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      for (const s of sockets) {
        try { s.close(); } catch {}
      }
      resolve(val);
    };
    const timer = setTimeout(() => finish(null), timeoutMs);
    timer.unref?.();

    try {
      const qname = Buffer.concat([
        ...revLabels.map((lbl) => {
          const b = Buffer.from(lbl, 'ascii');
          return Buffer.concat([Buffer.from([b.length]), b]);
        }),
        Buffer.from([0]),
      ]);
      const header = Buffer.from([
        0x00, 0x00, 0x00, 0x00,
        0x00, 0x01, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00,
      ]);
      const qtail = Buffer.from([0x00, 0x0c, 0x00, 0x01]);
      const pkt = Buffer.concat([header, qname, qtail]);

      const onMsg = (msg) => {
        if (msg.length < 12) return;
        const qd = msg.readUInt16BE(4);
        const rrTotal = msg.readUInt16BE(6) + msg.readUInt16BE(8) + msg.readUInt16BE(10);
        let off = 12;
        for (let i = 0; i < qd; i++) {
          const qn = readDnsWireName(msg, off);
          if (!qn || qn.nextOffset + 4 > msg.length) return;
          off = qn.nextOffset + 4;
        }
        for (let i = 0; i < rrTotal; i++) {
          const rn = readDnsWireName(msg, off);
          if (!rn || rn.nextOffset + 10 > msg.length) return;
          off = rn.nextOffset;
          const rtype = msg.readUInt16BE(off);
          const rdlen = msg.readUInt16BE(off + 8);
          off += 10;
          if (off + rdlen > msg.length) return;
          if (rtype === 12) {
            const target = readDnsWireName(msg, off);
            if (target?.name) {
              const firstLabel = cleanDeviceLabel(target.name.split('.')[0]);
              if (firstLabel) return finish(firstLabel);
            }
          }
          off += rdlen;
        }
      };

      const sock4 = dgram.createSocket({ type: 'udp4', reuseAddr: true });
      sockets.push(sock4);
      sock4.unref?.();
      sock4.on('message', onMsg);
      sock4.on('error', () => {});
      sock4.bind(0, () => {
        try { sock4.send(pkt, 5353, '224.0.0.251'); } catch {}
        if (net.isIPv4(ip)) {
          try { sock4.send(pkt, 5353, ip); } catch {}
        }
      });

      if (net.isIPv6(ip)) {
        const sock6 = dgram.createSocket({ type: 'udp6', reuseAddr: true });
        sockets.push(sock6);
        sock6.unref?.();
        sock6.on('message', onMsg);
        sock6.on('error', () => {});
        sock6.bind(0, () => {
          try { sock6.send(pkt, 5353, 'ff02::fb'); } catch {}
          try { sock6.send(pkt, 5353, ip); } catch {}
        });
      }
    } catch {
      finish(null);
    }
  });
}

async function handleResolveDevice(params) {
  const ip = normalizeIpAddress(params.get('ip') || '');
  if (!ip || net.isIP(ip) === 0 || ip === '0.0.0.0') {
    return { ok: true, ip, name: '', source: '', cached: false };
  }

  if (isOwnHostIp(ip)) {
    const localName = mdnsAliasLabel || cleanDeviceLabel(os.hostname()) || 'Host PC';
    return { ok: true, ip, name: localName, source: 'local', cached: false };
  }

  const now = Date.now();
  const hit = deviceNameCache.get(ip);
  if (hit && hit.expiresAt > now) {
    return { ok: true, ip, name: hit.name, source: hit.source, cached: true };
  }

  if (!devicePending.has(ip)) {
    const p = (async () => {
      let nbName = null;
      let mdnsName = null;

      if (net.isIPv4(ip)) {
        [nbName, mdnsName] = await Promise.all([
          probeNetBiosName(ip, 650),
          probeMdnsPtrName(ip, 700),
        ]);
      } else {
        const [mdns6, peerIp4] = await Promise.all([
          probeMdnsPtrName(ip, 700),
          resolveIpv4FromIpv6Neighbor(ip),
        ]);
        mdnsName = mdns6;
        if (!mdnsName && peerIp4) {
          const [nb4, mdns4] = await Promise.all([
            probeNetBiosName(peerIp4, 550),
            probeMdnsPtrName(peerIp4, 550),
          ]);
          mdnsName = mdns4;
          nbName = nb4;
        }
      }

      const name = mdnsName || nbName || '';
      const source = mdnsName ? 'mdns' : (nbName ? 'netbios' : '');
      const ttlMs = name ? 1800000 : 180000;
      if (deviceNameCache.size > 500) {
        const firstKey = deviceNameCache.keys().next().value;
        if (firstKey) deviceNameCache.delete(firstKey);
      }
      deviceNameCache.set(ip, { name, source, expiresAt: Date.now() + ttlMs });
      return { name, source };
    })().finally(() => {
      devicePending.delete(ip);
    });
    devicePending.set(ip, p);
  }

  const resolved = await devicePending.get(ip);
  return { ok: true, ip, name: resolved.name, source: resolved.source, cached: false };
}

function sanitizeMdnsAlias(raw) {
  const clean = String(raw || '')
    .trim()
    .toLowerCase()
    .replace(/\.local\.?$/i, '')
    .replace(/[^a-z0-9-]/g, '-')
    .replace(/-+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 32);
  if (!clean || clean === 'localhost') return '';
  return clean;
}

function encodeDnsName(name) {
  const parts = String(name || '').replace(/\.$/, '').split('.').filter(Boolean);
  return Buffer.concat([
    ...parts.map((p) => {
      const b = Buffer.from(p, 'utf8');
      return Buffer.concat([Buffer.from([b.length]), b]);
    }),
    Buffer.from([0]),
  ]);
}

function ipv6ToWireBytes(ip) {
  const hex = expandIpv6Hex(normalizeIpAddress(ip));
  if (hex.length !== 32) return null;
  return Buffer.from(hex, 'hex');
}

function getPhysicalHostIps() {
  const v4 = [];
  const v6 = [];
  for (const [ifName, entries] of Object.entries(os.networkInterfaces())) {
    if (/vethernet|wsl|hyper-v|vmware|virtualbox|loopback|bluetooth|local area connection\*/i.test(ifName)) {
      continue;
    }
    const list = entries || [];
    const hasVirtualV4 = list.some((e) => e.family === 'IPv4' && (e.address === '192.168.56.1' || e.address === '192.168.32.1'));
    const hasRealV4 = list.some((e) => e.family === 'IPv4' && !e.internal && !e.address.startsWith('169.254.') && e.address !== '192.168.56.1' && e.address !== '192.168.32.1');
    if (hasVirtualV4 || !hasRealV4) continue;
    for (const e of list) {
      if (e.internal) continue;
      if (e.family === 'IPv4' && !e.address.startsWith('169.254.')) {
        v4.push(e.address);
      } else if (e.family === 'IPv6' && e.address.toLowerCase().startsWith('fe80:')) {
        v6.push(e.address.replace(/%\S+$/, ''));
      }
    }
  }
  return { v4, v6 };
}

let mdnsSock4 = null;
let mdnsJoinedIps = new Set();
let mdnsTimer = null;

function buildMdnsAnswerPacket(queryId, aliasFqdn, wantA, wantAAAA, v4, v6) {
  const qnBuf = encodeDnsName(aliasFqdn);
  const ans = [];
  if (wantA) {
    for (const ip of v4) {
      const octets = ip.split('.').map(Number);
      if (octets.length === 4) {
        ans.push(Buffer.concat([qnBuf, Buffer.from([0x00, 0x01, 0x80, 0x01, 0x00, 0x00, 0x00, 0x78, 0x00, 0x04]), Buffer.from(octets)]));
      }
    }
  }
  if (wantAAAA) {
    for (const ip of v6) {
      const bytes = ipv6ToWireBytes(ip);
      if (bytes) {
        ans.push(Buffer.concat([qnBuf, Buffer.from([0x00, 0x1c, 0x80, 0x01, 0x00, 0x00, 0x00, 0x78, 0x00, 0x10]), bytes]));
      }
    }
  }
  if (ans.length === 0) return null;
  const hdr = Buffer.alloc(12);
  hdr.writeUInt16BE(queryId, 0);
  hdr.writeUInt16BE(0x8400, 2);
  hdr.writeUInt16BE(ans.length, 6);
  return Buffer.concat([hdr, ...ans]);
}

function refreshMdnsMemberships() {
  if (!mdnsSock4) return;
  const { v4 } = getPhysicalHostIps();
  const activeSet = new Set(v4);
  for (const oldIp of [...mdnsJoinedIps]) {
    if (!activeSet.has(oldIp)) {
      try { mdnsSock4.dropMembership('224.0.0.251', oldIp); } catch {}
      mdnsJoinedIps.delete(oldIp);
    }
  }
  for (const ip of v4) {
    if (!mdnsJoinedIps.has(ip)) {
      try {
        mdnsSock4.addMembership('224.0.0.251', ip);
        mdnsJoinedIps.add(ip);
      } catch {}
    }
  }
}

function announceMdnsAlias() {
  if (!mdnsAliasLabel) return;
  if (!mdnsSock4) {
    startMdnsResponder();
    return;
  }
  const osHost = cleanDeviceLabel(os.hostname()).toLowerCase();
  if (mdnsAliasLabel === osHost) return;
  refreshMdnsMemberships();
  const { v4, v6 } = getPhysicalHostIps();
  const pkt = buildMdnsAnswerPacket(0, `${mdnsAliasLabel}.local`, true, true, v4, v6);
  if (!pkt) return;
  for (const ip of v4) {
    try {
      mdnsSock4.setMulticastInterface(ip);
      mdnsSock4.send(pkt, 5353, '224.0.0.251');
    } catch {}
  }
}

function startMdnsResponder() {
  if (!mdnsTimer) {
    mdnsTimer = setInterval(announceMdnsAlias, 20000);
    mdnsTimer.unref?.();
  }
  if (mdnsSock4) return;
  try {
    mdnsSock4 = dgram.createSocket({ type: 'udp4', reuseAddr: true });
    mdnsSock4.unref?.();
    mdnsSock4.on('error', () => {
      try { mdnsSock4?.close(); } catch {}
      mdnsSock4 = null;
      mdnsJoinedIps.clear();
    });
    mdnsSock4.on('message', (msg, rinfo) => {
      if (!mdnsAliasLabel || msg.length < 12 || (msg.readUInt16BE(2) & 0x8000)) return;
      const aliasFqdn = `${mdnsAliasLabel}.local`;
      const osHostFqdn = `${cleanDeviceLabel(os.hostname()).toLowerCase()}.local`;
      if (aliasFqdn === osHostFqdn) return;

      const qd = msg.readUInt16BE(4);
      let off = 12;
      let wantA = false;
      let wantAAAA = false;
      for (let i = 0; i < qd; i++) {
        const qn = readDnsWireName(msg, off);
        if (!qn || qn.nextOffset + 4 > msg.length) return;
        const qt = msg.readUInt16BE(qn.nextOffset);
        off = qn.nextOffset + 4;
        if (qn.name.toLowerCase() === aliasFqdn) {
          if (qt === 1 || qt === 255) wantA = true;
          if (qt === 28 || qt === 255) wantAAAA = true;
        }
      }
      if (!wantA && !wantAAAA) return;

      const { v4, v6 } = getPhysicalHostIps();
      const qid = rinfo.port === 5353 ? 0 : msg.readUInt16BE(0);
      const pkt = buildMdnsAnswerPacket(qid, aliasFqdn, wantA, wantAAAA, v4, v6);
      if (!pkt) return;
      for (const ip of v4) {
        try {
          mdnsSock4.setMulticastInterface(ip);
          mdnsSock4.send(pkt, 5353, '224.0.0.251');
        } catch {}
      }
      if (rinfo.port !== 5353) {
        try { mdnsSock4.send(pkt, rinfo.port, rinfo.address); } catch {}
      }
    });
    mdnsSock4.bind(5353, () => {
      announceMdnsAlias();
    });
  } catch {
    mdnsSock4 = null;
  }
}

startMdnsResponder();

function readJsonBody(req, maxBytes = 65536) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let total = 0;
    req.on('data', (chunk) => {
      total += chunk.length;
      if (total > maxBytes) {
        reject(new Error('Payload too large'));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('end', () => {
      try {
        const raw = Buffer.concat(chunks).toString('utf8').trim();
        resolve(raw ? JSON.parse(raw) : {});
      } catch {
        resolve({});
      }
    });
    req.on('error', reject);
  });
}

async function handleResolveTracks(body) {
  const input = Array.isArray(body?.tracks) ? body.tracks.slice(0, 12) : [];
  if (input.length === 0) {
    return { ok: true, items: [] };
  }

  const settled = await Promise.allSettled(
    input.map(async (reqItem) => {
      const title = String(reqItem?.title || '').trim();
      const artist = String(reqItem?.artist || '').trim();
      const reason = String(reqItem?.reason || '').trim();
      if (!title) return null;
      const q = artist ? `${title} ${artist}` : title;
      const searchRes = await handleSearch(new URLSearchParams({ q, type: 'song', limit: '4' }));
      const candidates = (searchRes?.items || []).filter((it) => it && it.videoId);
      if (candidates.length === 0) return null;

      let best = candidates[0];
      if (artist) {
        const artistTok = artist.toLowerCase().split(/[,&•]/)[0].trim();
        if (artistTok.length >= 2) {
          const matched = candidates.find((c) => String(c.artist || '').toLowerCase().includes(artistTok));
          if (matched) best = matched;
        }
      }
      return { ...best, ai_reason: reason };
    })
  );

  const items = [];
  const seen = new Set();
  for (const r of settled) {
    if (r.status !== 'fulfilled' || !r.value || !r.value.videoId) continue;
    if (seen.has(r.value.videoId)) continue;
    seen.add(r.value.videoId);
    items.push(r.value);
  }
  return { ok: true, items };
}

function sendJson(res, status, payload) {
  const body = JSON.stringify(payload);
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
  });
  res.end(body);
}

const server = http.createServer(async (req, res) => {
  try {
    const reqUrl = new URL(req.url || '/', `http://127.0.0.1:${port}`);
    const path = reqUrl.pathname;

    if (req.method === 'GET' && path === '/health') {
      return sendJson(res, 200, {
        ok: true,
        pid: process.pid,
        port,
        uptime_seconds: Math.floor((Date.now() - startedAt) / 1000),
        innertube_ready: ytInstance !== null,
        mdns_host: mdnsAliasLabel,
        error: ytError || null,
      });
    }

    if (req.method === 'GET' && path === '/set_mdns') {
      const next = sanitizeMdnsAlias(reqUrl.searchParams.get('host') || '');
      if (next) {
        mdnsAliasLabel = next;
        announceMdnsAlias();
      }
      return sendJson(res, 200, { ok: true, mdns_host: mdnsAliasLabel });
    }

    if (req.method === 'POST' && path === '/shutdown') {
      sendJson(res, 200, { ok: true, message: 'Shutting down' });
      setTimeout(() => process.exit(0), 120);
      return;
    }

    if (req.method === 'GET' && path === '/search') {
      return sendJson(res, 200, await handleSearch(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/search_by_lyrics') {
      return sendJson(res, 200, await handleSearchByLyrics(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/explore') {
      return sendJson(res, 200, await handleExplore(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/playlist') {
      return sendJson(res, 200, await handlePlaylist(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/track') {
      return sendJson(res, 200, await handleTrack(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/radio') {
      return sendJson(res, 200, await handleRadio(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/alternative') {
      return sendJson(res, 200, await handleAlternative(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/lyrics') {
      return sendJson(res, 200, await handleLyrics(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/lyrics_search') {
      return sendJson(res, 200, await handleLyricsSearch(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/lyrics_pick') {
      return sendJson(res, 200, await handleLyricsPick(reqUrl.searchParams));
    }
    if (req.method === 'GET' && path === '/resolve_device') {
      return sendJson(res, 200, await handleResolveDevice(reqUrl.searchParams));
    }
    if (req.method === 'POST' && path === '/resolve_tracks') {
      const body = await readJsonBody(req);
      return sendJson(res, 200, await handleResolveTracks(body));
    }

    return sendJson(res, 404, { ok: false, error: 'Not found' });
  } catch (err) {
    return sendJson(res, 500, {
      ok: false,
      error: err?.message || 'Internal service error',
    });
  }
});

server.listen(port, '127.0.0.1', () => {
  console.log(`Remote YT Music service listening on http://127.0.0.1:${port}`);
});
