# DESIGN.md: Remote YT Music Design System

> **Source of Truth** untuk membangun komponen UI global yang reusable, konsisten, dan maintainable di `remote-yt-music` (`index.php` & `host.php`).
> Diekstrak secara terukur dari referensi visual (frame `1799x1350px` @ `1.25x` DSF = `1440x1080px` CSS viewport).

---

## 1. Visual Direction & Antislop Dials

- **Identity**: Dark editorial music player dengan kanvas obsidian gelap, floating sidebar lembut, aksen brand oranye hangat, aksen filter/status teal, dan kartu lagu yang menyerap warna dominan cover album (ambient tint) sehingga fokus utama selalu jatuh ke artwork musik.
- **Dial**: `ENERGY 2 / RHYTHM 2 / MOTION 2`
  - **ENERGY 2 (Balanced)**: Kanvas sangat gelap dan tenang (`#0C0E15`) yang memberi panggung penuh pada artwork musik berwarna kaya dan aksen tunggal terkendali.
  - **RHYTHM 2 (Consistent with breaks)**: Grid 2-kolom utama yang stabil, dipecah oleh hero coverflow 5-kartu bertumpuk di atas, strip filter pill horizontal di tengah, dan baris kartu media di bawah.
  - **MOTION 2 (Purposeful transitions)**: Transisi halus saat berpindah slide hero carousel, hover/press pada kartu & tombol, dan pergeseran scrubber pemutar; mematuhi `prefers-reduced-motion: reduce`.
- **Theme Policy (R-21)**: Dark-first secara sengaja karena aplikasi pemutar musik ruang/LAN dipakai berjam-jam di layar host maupun HP dalam kondisi ruangan redup, serta membuat warna cover album tampil kontras tanpa silau.
- **Palette Discipline (R-29)**:
  - **Neutrals**: `#0C0E15` (canvas), `#181B22` (sidebar), `#1D1F2B` (player dock), `#23252E` (input), `#313236` (active surface).
  - **Brand Accent**: `#F86A08` (khusus identitas logo/brand mark, tidak dipakai sembarangan di seluruh tombol).
  - **Interactive Accent**: `#147E71` / `#169383` (khusus filter pill aktif, status aktif, dan badge tier/koneksi).
  - **Dynamic Media Tint**: Warna ambient per kartu lagu (diambil dari artwork atau preset mood, terbatas di latar kartu media saja).

---

## 2. Design Tokens (`:root` CSS Custom Properties)

Simpan sebagai `assets/css/tokens.css` dan jadikan satu-satunya sumber nilai warna, tipografi, spasi, radius, dan elevasi. **Dilarang menulis hex atau px mentah di file komponen.**

```css
:root {
  /* =========================================================
     1. COLOR TOKENS (Measured from Reference 1440x1080)
     ========================================================= */
  /* Surfaces */
  --bg-canvas: #0c0e15;           /* Main app shell background */
  --bg-sidebar: #181b22;          /* Floating left sidebar panel */
  --bg-player: #1d1f2b;           /* Docked bottom playback bar */
  --bg-input: #23252e;            /* Search input & dark field fill */
  --bg-surface-hover: #272a2f;    /* Circular icon buttons & hover fill */
  --bg-surface-active: #313236;   /* Active sidebar navigation pill */
  --bg-pill-idle: transparent;    /* Outlined category chip fill */
  --bg-badge-teal: #1e2e30;       /* Soft dark teal badge background */

  /* Borders & Dividers */
  --border-subtle: #1f232c;       /* Player bar top hairline & subtle dividers */
  --border-pill: #636770;         /* Category chip outline (WCAG 3:1+ on #0C0E15) */
  --border-pill-ref: #575a5f;     /* Raw sampled reference outline */
  --border-glass: rgba(255, 255, 255, 0.14); /* Subtle rim on hero cover cards */

  /* Text */
  --text-primary: #ffffff;        /* Headings, track titles, active nav */
  --text-secondary: #b8bcc6;      /* Inactive nav items, secondary labels */
  --text-muted: #9a9ea8;          /* Placeholders, artist names, timestamps */
  --text-disabled: #6c6e78;       /* Disabled controls & inactive icons */

  /* Brand & Semantic Accents */
  --accent-brand: #f86a08;        /* Brand mark & logo wordmark */
  --accent-teal: #147e71;         /* Active filter pill (WCAG AA 4.94:1 w/ #FFF) */
  --accent-teal-ref: #169383;     /* Raw reference teal (use w/ #0C0E15 text or icons) */
  --accent-teal-soft: #619e97;    /* Badge/status text on #1E2E30 */
  --accent-teal-bright: #8ce0d6;  /* High-contrast status text on dark */

  /* Playback Scrubber & Controls */
  --player-play-bg: rgba(255, 255, 255, 0.28); /* Translucent circular play button */
  --player-play-bg-hover: rgba(255, 255, 255, 0.38);
  --scrubber-track: #6c6e78;      /* Unfilled progress bar */
  --scrubber-fill: #f8f8fe;       /* Filled progress bar & thumb */
  --scrubber-thumb-halo: rgba(248, 248, 254, 0.28);

  /* Semantic Feedback (Aligned to Dark Obsidian Palette) */
  --status-success: #22c55e;
  --status-warning: #f59e0b;
  --status-danger: #ef4444;
  --focus-ring: #8ce0d6;

  /* =========================================================
     2. TYPOGRAPHY TOKENS
     ========================================================= */
  --font-sans: "Plus Jakarta Sans", "DM Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  --font-mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;

  /* Type Scale */
  --text-hero-title: clamp(1.375rem, 1.8vw, 1.75rem);  /* 22px - 28px Bold */
  --text-section: 1.25rem;        /* 20px SemiBold ("Select Categories", "Popular songs") */
  --text-brand: 1.125rem;         /* 18px Bold ("RhythmoTune") */
  --text-body: 0.9375rem;         /* 15px Medium (nav items, player track title) */
  --text-sm: 0.875rem;            /* 14px Regular/Medium (search, pills, card title) */
  --text-xs: 0.75rem;             /* 12px Regular (artist subtitle, timestamps) */
  --text-2xs: 0.6875rem;          /* 11px Medium (tier/status pill) */

  --leading-tight: 1.2;
  --leading-normal: 1.45;
  --tracking-tight: -0.02em;
  --tracking-normal: 0em;

  /* =========================================================
     3. SPACING & LAYOUT TOKENS (Normalized to 1440x1080)
     ========================================================= */
  --space-1: 4px;
  --space-2: 8px;
  --space-3: 12px;
  --space-4: 16px;
  --space-5: 20px;
  --space-6: 24px;
  --space-7: 28px;
  --space-8: 32px;

  --shell-padding: 24px;          /* Outer gutter around floating sidebar & main */
  --sidebar-width: 268px;         /* Scaled cleanly from 295px@1440 */
  --topbar-height: 52px;          /* Search bar & user actions row */
  --player-height: 88px;          /* Docked bottom playback bar */
  --tap-min: 44px;                /* Minimum touch target (WCAG / R-03) */

  /* =========================================================
     4. RADIUS TOKENS (R-11: Deliberate Hierarchy)
     ========================================================= */
  --radius-sm: 8px;               /* Mini playlist thumbs, small badges */
  --radius-md: 12px;              /* Sidebar active nav item */
  --radius-lg: 18px;              /* Popular song cards, sidebar floating panel */
  --radius-xl: 24px;              /* Hero coverflow cards, outer app frame */
  --radius-pill: 9999px;          /* Search bar, category chips, circular icon buttons */

  /* =========================================================
     5. ELEVATION & MOTION TOKENS (Measured from Video Reference)
     ========================================================= */
  --shadow-hero-center: 0 24px 48px rgba(0, 0, 0, 0.58);
  --shadow-hero-side: 0 14px 30px rgba(0, 0, 0, 0.42);
  --shadow-card: 0 10px 24px rgba(0, 0, 0, 0.28);
  --shadow-player: 0 -8px 24px rgba(0, 0, 0, 0.35);

  /* Easing Curves */
  --ease-standard: cubic-bezier(0.22, 1, 0.36, 1);    /* Decelerate smoothly (dock, reveals, cards) */
  --ease-emphasized: cubic-bezier(0.16, 1, 0.3, 1);   /* Crisp snappy entrance (view wipe, hero) */
  --ease-exit: cubic-bezier(0.4, 0, 1, 1);            /* Fast clean exit */
  --ease-spring-soft: cubic-bezier(0.34, 1.35, 0.64, 1); /* Subtle tactile bounce for play button */

  /* Durations (Snappy Production Scale from Reference Choreography) */
  --dur-micro: 140ms;             /* Hover, active row highlight, icon press */
  --dur-fast: 180ms;              /* Pill toggle, button state, focus ring */
  --dur-base: 280ms;              /* Card reveal, queue row enter, dock controls */
  --dur-dock: 340ms;              /* Bottom player bar slide-up entrance */
  --dur-view: 420ms;              /* View transition wipe & hero cover reveal */

  /* Stagger Steps */
  --stagger-row: 45ms;            /* Tracklist / Queue item cascade (cap max 8 items) */
  --stagger-card: 60ms;           /* Horizontal media card shelf cascade */
  --stagger-meta: 50ms;           /* Title -> Artist -> CTA vertical reveal */

  /* Motion Offsets */
  --move-y-sm: 10px;              /* Text & track row vertical slide */
  --move-y-md: 16px;              /* Card & hero content lift */
  --move-x-queue: 24px;           /* Queue / Now Playing right-to-left glide */
  --scale-card-enter: 0.94;       /* Card pop-in starting scale */
  --scale-btn-press: 0.96;        /* Active press feedback */

  --z-base: 1;
  --z-hero-far: 2;
  --z-hero-mid: 3;
  --z-hero-center: 4;
  --z-sticky: 20;
  --z-player: 40;
  --z-modal: 60;
}
```

### Verified WCAG AA Contrast Matrix (R-25)

| Pair | Foreground | Background | Ratio | Status |
|---|---|---|---|---|
| Heading / Title on Canvas | `#FFFFFF` | `#0C0E15` | `19.28:1` | PASS AA & AAA |
| Active Nav on Sidebar | `#FFFFFF` | `#181B22` | `17.23:1` | PASS AA & AAA |
| Active Nav on Pill | `#FFFFFF` | `#313236` | `12.80:1` | PASS AA & AAA |
| Inactive Nav on Sidebar | `#B8BCC6` | `#181B22` | `9.06:1` | PASS AA & AAA |
| Placeholder on Search Input | `#9A9EA8` | `#23252E` | `5.69:1` | PASS AA |
| Artist / Time on Player Bar | `#9A9EA8` | `#1D1F2B` | `6.10:1` | PASS AA |
| Active Pill Label (Adjusted AA) | `#FFFFFF` | `#147E71` | `4.94:1` | PASS AA |
| Active Pill Label (Ref Teal Dark Text) | `#0C0E15` | `#169383` | `5.08:1` | PASS AA |
| Brand Wordmark on Sidebar | `#F86A08` | `#181B22` | `5.79:1` | PASS AA |
| Tier Badge Text on Soft Teal | `#619E97` | `#1E2E30` | `4.60:1` | PASS AA |

> **Catatan Kontras**: Teal mentah referensi (`#169383`) dengan teks putih memiliki rasio `3.79:1` (cukup untuk teks besar/ikon, kurang untuk teks normal 14px). Gunakan `--accent-teal` (`#147E71`, rasio `4.94:1`) untuk chip teks putih agar lulus WCAG AA tanpa mengubah karakter warna teal-nya.

---

## 3. Global Layout Shell Architecture

Aplikasi menggunakan **Fixed App Shell 3-Zona** yang tetap nyaman di desktop maupun mobile:

```text
+-------------------------------------------------------------------+
|  [Shell Padding 24px on #0C0E15]                                  |
|  +---------------+   +-----------------------------------------+  |
|  | Floating      |   | Top Header Bar (Search + User/Actions)  |  |
|  | Sidebar       |   +-----------------------------------------+  |
|  | (#181B22,     |   | Hero Stacked Coverflow Carousel         |  |
|  |  radius 18px) |   +-----------------------------------------+  |
|  |               |   | Select Categories (Horizontal Pill Bar) |  |
|  | - Brand       |   +-----------------------------------------+  |
|  | - Primary Nav |   | Popular Songs / Queue Card Shelf        |  |
|  | - Playlists   |   | (Horizontal Scroll / Responsive Grid)   |  |
|  | - Footer Act  |   +-----------------------------------------+  |
|  +---------------+                                                |
+===================================================================+
|  Docked Bottom Player Bar (#1D1F2B, height 88px, full width)      |
|  [Track Meta]        [Prev / Play / Next + Scrubber]   [Utilities]|
+-------------------------------------------------------------------+
```

- **CSS Grid Shell**:
  - Desktop (`>= 1024px`): `grid-template-columns: var(--sidebar-width) minmax(0, 1fr);` dengan `gap: var(--space-7)` di dalam area konten utama, dan `padding-bottom: calc(var(--player-height) + var(--space-6))` agar konten paling bawah tidak tertutup player dock.
  - Scroll hanya terjadi di area `<main>` (bukan `overflow: hidden` permanen pada `html`/`body`), sehingga tetap ramah aksesibilitas dan zoom `90%–125%`.

---

## 4. Global Reusable Component Specifications

Setiap komponen dirancang **data-driven**, bebas dari teks hardcoded, dan bisa dipakai ulang di `index.php` (Guest) maupun `host.php` (Host Panel).

### 4.1 `AppSidebar` (`.ui-sidebar`)
- **Visual**: Panel mengambang (`background: var(--bg-sidebar)`, `border-radius: var(--radius-lg)`, `padding: 24px 16px`), tinggi penuh mengikuti viewport di atas player bar.
- **Struktur Slot**:
  1. **Brand Header**: Ikon waveform/logo (`24x24px`, warna `--accent-brand`) + wordmark (`--text-brand`, `700`, `--accent-brand`).
  2. **Nav Group (`.ui-nav-list`)**: Item `height: 44px`, `padding: 0 14px`, `gap: 12px`, `border-radius: var(--radius-md)`.
     - `default`: teks `--text-secondary`, ikon stroke `1.75px` ukuran `20px`.
     - `hover`: `background: rgba(255, 255, 255, 0.05)`, teks `--text-primary`.
     - `active` (`aria-current="page"`): `background: var(--bg-surface-active)`, teks `--text-primary`, `font-weight: 600`.
  3. **Collapsible List (`.ui-sidebar-group`)**: Header dengan tombol chevron (aksesibel `aria-expanded`) + daftar item dengan thumbnail `32x32px` (`radius: var(--radius-sm)`) dan label 1 baris (`text-overflow: ellipsis`).
  4. **Footer Action**: Terdorong ke bawah (`margin-top: auto`), gaya sama seperti nav item muted (mis. akses Switch Host/Guest atau Logout).

### 4.2 `TopActionBar` (`.ui-topbar`)
- **Struktur**: Flex horizontal `justify-content: space-between`, `align-items: center`, `gap: var(--space-4)`.
- **Search Input (`.ui-search`)**:
  - `max-width: 480px`, `width: 100%`, `height: 48px`, `border-radius: var(--radius-pill)`, `background: var(--bg-input)`, `padding: 0 20px`.
  - Ikon search `20px` di sisi kanan (warna `--text-secondary`), placeholder `--text-muted`.
  - `focus-within`: `box-shadow: 0 0 0 2px var(--focus-ring)` tanpa menghilangkan kontras teks.
- **Right Cluster (`.ui-topbar-actions`)**:
  - **Identity Chip**: Avatar `40x40px` bulat + nama (`14px`, `600`, `--text-primary`) + status badge opsional (`.ui-badge--teal`, `font-size: 11px`, `padding: 2px 8px`, `border-radius: var(--radius-pill)`).
  - **Circular Icon Buttons (`.ui-icon-btn`)**: `44x44px` bulat, `background: var(--bg-surface-hover)`, ikon `20px` `--text-primary`. Wajib memiliki `aria-label`.

### 4.3 `HeroCoverflow` (`.ui-coverflow`)
- **Visual**: Panggung 5 kartu bertumpuk simetris secara horizontal, memusatkan 1 track unggulan/sedang diputar di tengah.
- **Geometri 5-Slot (Desktop)**:
  - **Center Card (`data-slot="0"`)**: `340px - 410px` (aspect-ratio `1 / 1.04`), `border-radius: var(--radius-xl)`, `z-index: var(--z-hero-center)`, `border: 1px solid var(--border-glass)`, `box-shadow: var(--shadow-hero-center)`.
  - **Inner Sides (`data-slot="-1" | "1"`)**: tinggi `~82%` kartu tengah, geser horizontal keluar ±58%, `opacity: 0.78`, `z-index: var(--z-hero-mid)`.
  - **Outer Sides (`data-slot="-2" | "2"`)**: tinggi `~68%` kartu tengah, geser horizontal keluar ±105%, `opacity: 0.45`, `z-index: var(--z-hero-far)`.
- **Overlay Kartu Tengah**:
  - Gradien gelap bawah (`linear-gradient(to top, rgba(12, 14, 21, 0.88) 0%, rgba(12, 14, 21, 0.35) 45%, transparent 100%)`) agar teks judul & artis selalu lulus WCAG AA di atas gambar apa pun.
  - Kiri bawah: Judul lagu (`--text-hero-title`, `700`, `--text-primary`) + Artis (`14px`, `--text-secondary`).
  - Kanan bawah: Tombol Play bulat `52x52px` (`background: rgba(255, 255, 255, 0.22)`, `backdrop-filter: blur(8px)`, border `1px solid rgba(255, 255, 255, 0.24)`). *(Memenuhi batas R-10: blur hanya di 1 elemen aksen).*

### 4.4 `SectionHeader` & `FilterPillBar` (`.ui-section-head`, `.ui-pill-bar`)
- **Section Header**: Flex `justify-content: space-between`, `align-items: center`, `margin-bottom: var(--space-4)`.
  - Kiri: Heading `<h2>` (`--text-section`, `600`, `--text-primary`).
  - Kanan: Pasangan tombol panah `<` `>` (`.ui-pager-btn`, `36x36px` visual / `44x44px` hit area, transparan, ikon `--text-secondary`, hover `--text-primary`).
- **Filter Pill (`.ui-pill`)**:
  - `min-height: 40px` (`44px` di mobile), `padding: 0 20px`, `border-radius: var(--radius-pill)`, `font-size: var(--text-sm)`, `font-weight: 500`, `white-space: nowrap`.
  - `default`: `background: transparent`, `border: 1px solid var(--border-pill)`, `color: var(--text-secondary)`.
  - `hover`: `border-color: var(--text-primary)`, `color: var(--text-primary)`.
  - `active` (`aria-pressed="true"`): `background: var(--accent-teal)`, `border-color: var(--accent-teal)`, `color: var(--text-primary)`.

### 4.5 `MediaCard` (`.ui-media-card`)
- **Visual Khas Referensi**: Kartu musik kompak berbingkai warna ambient (`--card-tint`) yang membungkus cover album dan menyatu ke footer teks di bawahnya.
- **Geometri**:
  - Lebar `176px - 196px` (dalam shelf horizontal dengan `gap: 16px` atau grid adaptif `repeat(auto-fill, minmax(172px, 1fr))`).
  - `border-radius: var(--radius-lg)`, `padding: 10px 10px 14px`, `background: linear-gradient(180deg, var(--card-tint-top, #272a34) 0%, var(--card-tint-bottom, #181b22) 100%)`.
  - **Artwork**: `aspect-ratio: 1 / 1`, `width: 100%`, `object-fit: cover`, `border-radius: 12px`, atribut `width` & `height` wajib diisi (R-40).
  - **Meta**: Rata tengah (`text-align: center`), `margin-top: 10px`.
    - Judul: `13px - 14px`, `600`, `--text-primary`, 1 baris (`line-clamp: 1`).
    - Artis: `12px`, `400`, `rgba(255, 255, 255, 0.78)`, 1 baris (`line-clamp: 1`).
  - **Interaksi**: Seluruh kartu atau tombol play di dalam kartu menggunakan elemen `<button>` / `<a href>` semantik (R-39), dengan `transform: translateY(-3px)` pada hover dan `outline: 2px solid var(--focus-ring)` pada `focus-visible`.

### 4.6 `BottomPlayerBar` (`.ui-player-dock`)
- **Visual**: Bilah penuh menempel di bawah (`position: fixed; inset: auto 0 0 0; height: var(--player-height); background: var(--bg-player); border-top: 1px solid var(--border-subtle); z-index: var(--z-player);`).
- **Grid 3-Kolom**: `grid-template-columns: minmax(200px, 1fr) minmax(320px, 2fr) minmax(160px, 1fr); align-items: center; padding: 0 24px; gap: 20px;`.
  1. **Kiri (Now Playing)**: Thumbnail `48x48px` (`radius: 10px`) + Judul (`15px`, `600`, `--text-primary`) + Artis (`12px`, `--text-muted`).
  2. **Tengah (Transport + Scrubber)**:
     - Baris tombol kiri-tengah: `Prev` (`36px`), `Play/Pause` (`46x46px` bulat, `background: var(--player-play-bg)`), `Next` (`36px`).
     - Scrubber horizontal (`<input type="range">` aksesibel): track `height: 3px` (`--scrubber-track`), fill `--scrubber-fill`, thumb `12px` putih dengan halo `--scrubber-thumb-halo`; timestamp `0:53` di kiri bawah dan `3:58` di kanan bawah (`11px`, `font-variant-numeric: tabular-nums`, `--text-muted`).
  3. **Kanan (Utilities)**: Tombol ikon `Like/Vote`, `Shuffle`, `Repeat`, `Volume` (`40x40px`, ikon `18px`, state aktif memakai `--accent-teal-bright`).

---

## 5. Required Component States (R-27, R-32, R-39)

Setiap komponen interaktif dan daftar data wajib mengimplementasikan state berikut sejak awal:

| State | Visual & Behavioral Rule |
|---|---|
| `default` | Kontras teks >= 4.5:1, ikon & border >= 3:1, `cursor: pointer` pada seluruh kontrol aktif. |
| `hover` | Perubahan latar/border + elevasi ringan (`150ms var(--ease-standard)`), tidak mengandalkan perubahan warna saja. |
| `focus-visible` | `outline: 2px solid var(--focus-ring); outline-offset: 2px;` (dilarang `outline: none` tanpa pengganti). |
| `active / selected` | Sidebar memakai `--bg-surface-active`, Filter pill memakai `--accent-teal`, Utility icon memakai `--accent-teal-bright` + indikator titik bawah `4px`. |
| `disabled` | `opacity: 0.45`, `cursor: not-allowed`, atribut `disabled` / `aria-disabled="true"`. |
| `loading` | Skeleton block berdimensi tetap (reserved `aspect-ratio` agar CLS = 0) dengan shimmer halus (berhenti saat `prefers-reduced-motion`). |
| `empty` | Pesan singkat kontekstual + 1 aksi relevan (mis. "Belum ada lagu di antrean. Cari lagu di atas atau aktifkan Auto-Radio."). |
| `error` | Banner/kartu dengan aksen `--status-danger`, pesan error jelas, dan tombol `Coba Lagi` yang benar-benar memanggil ulang request. |

---

## 6. Responsive & Mobile Reflow Rules (R-03)

| Breakpoint | Shell & Sidebar | Hero Coverflow | Cards & Pills | Bottom Player Bar |
|---|---|---|---|---|
| **Desktop (`>= 1200px`)** | Floating sidebar `268px` permanen + main content | 5 kartu bertumpuk penuh | Shelf horizontal + tombol `< >` | 3 kolom penuh (`88px`) |
| **Tablet (`768px - 1199px`)** | Sidebar menyusut jadi rail ikon `76px` atau drawer toggle | 3 kartu bertumpuk (tengah + 2 sisi) | Shelf horizontal geser sentuh | 3 kolom kompak (`80px`), volume jadi popover |
| **Mobile (`< 768px`)** | Sidebar menjadi **Slide-over Drawer** (tombol menu di topbar) + tidak ada overflow horizontal | 1 kartu fokus utama + peek kartu berikutnya (`scroll-snap-type: x mandatory`) | Pill swipe horizontal (`min-height: 44px`), kartu 2 kolom / swipe | Mini player 2 baris (`72px`) dengan progress hairline di tepi atas |

---

## 7. Mapping ke `remote-yt-music` (Maintainable Component Architecture)

Agar komponen global benar-benar terpakai di `index.php` (Halaman Tamu) dan `host.php` (Panel Host) tanpa duplikasi CSS:

| Global Component | Dipakai di `index.php` (Tamu) | Dipakai di `host.php` (Host) |
|---|---|---|
| `AppSidebar` | Navigasi: Beranda/Explore, Antrean, Lirik, Aktivitas/Recap + daftar Mood/Playlist | Navigasi: Speaker & Queue, QR LAN, Auto-Radio, Ban List, Pengaturan |
| `TopActionBar` | Pencarian lagu/lirik/URL YouTube + Identitas Tamu (IP/Nama) + tombol Recap | Status YT Music Service (`Aktif/Offline`), tombol Recap, link Halaman Tamu |
| `HeroCoverflow` | Sorotan lagu sedang diputar + lagu berikutnya di antrean / rekomendasi Explore | Kartu Now Playing utama (menggantikan kotak player kaku) + preview antrean berikutnya |
| `FilterPillBar` | Filter tipe pencarian (`Semua`, `Lagu`, `Video`, `Playlist`, `Lirik`) & Mood Explore | Filter antrean (`Semua`, `Request Tamu`, `Auto-Radio`, `Riwayat`) |
| `MediaCard` | Hasil pencarian, Explore Charts, dan rekomendasi lagu dengan tombol `+ Antre` | Preview Auto-Radio & kartu lagu di daftar antrean / riwayat |
| `BottomPlayerBar` | Mini status Now Playing sinkron + tombol Vote Skip & Lirik | Kontrol Speaker Host penuh (`Prev`, `Play/Pause`, `Next`, `Seek`, `Shuffle`, `Repeat`, `Volume`, `Mute ESC`) |

### Struktur File CSS yang Disarankan

```text
assets/css/
├── tokens.css          # Seluruh :root custom properties dari Section 2 (termasuk motion tokens)
├── base.css            # Reset ringan, typography, focus-visible, cursor
├── motion.css          # Keyframes, stagger helpers, view transitions, prefers-reduced-motion
├── layout.css          # App shell, floating sidebar, responsive drawer, sticky dock
└── components/
    ├── sidebar.css     # .ui-sidebar, .ui-nav-item, .ui-sidebar-group
    ├── topbar.css      # .ui-topbar, .ui-search, .ui-icon-btn, .ui-badge
    ├── coverflow.css   # .ui-coverflow (5-slot stacked hero)
    ├── pills.css       # .ui-section-head, .ui-pill-bar, .ui-pill
    ├── media-card.css  # .ui-media-card (ambient-tinted track card)
    └── player-dock.css # .ui-player-dock (fixed bottom playback bar)
```

---

## 8. Motion & Choreography System (Measured from Video Reference)

Diekstrak dari referensi video `15.5s @ 60fps` dan dikalibrasi ke durasi produksi web yang responsif (seluruh koreografi selesai di bawah `650ms`, GPU-composited hanya pada `transform`, `opacity`, dan `clip-path`).

### 8.1 Prinsip Inti Motion
1. **Persistent Shell Invariance**: `AppSidebar` dan `BottomPlayerBar` **tidak pernah ikut ter-unmount atau re-animate** saat berpindah tampilan (`Explore <-> Antrean <-> Detail Playlist <-> Pengaturan`). Audio/YouTube IFrame player tetap berjalan mulus tanpa jeda.
2. **GPU-Only Properties**: Dilarang menganimasikan `width`, `height`, `top`, `left`, atau `margin`. Gunakan `transform` (`translate3d`, `scale`) + `opacity` + `clip-path`.
3. **Capped Stagger**: Stagger daftar (`--stagger-row: 45ms`, `--stagger-card: 60ms`) dibatasi maksimal **8 item pertama** (`--i: min(index, 7)`), agar daftar panjang (mis. 30+ lagu di antrean) tidak pernah terasa lambat.
4. **Accessible Motion Gate (R-39)**: Seluruh animasi non-esensial wajib berhenti total saat `@media (prefers-reduced-motion: reduce)` aktif.

### 8.2 Lima Pola Koreografi Global

| Pola Motion | Pemicu (Trigger) | Koreografi & Timing (dari Referensi) | Target Komponen |
|---|---|---|---|
| **1. Dock Player Entrance** | Lagu pertama mulai diputar / antrean aktif | Container dock naik dari bawah (`translateY(100%) -> 0`, `340ms var(--ease-standard)`); garis progress top-edge menyapu `scaleX(0 -> 1)` (`260ms`); tombol Play tengah pop `scale(0.85 -> 1)` (`220ms var(--ease-spring-soft)`, delay `120ms`). | `.ui-player-dock` |
| **2. Directional View Wipe** | Pindah tab/halaman (`Explore -> Detail/Queue/Settings`) | Panel tampilan baru masuk dengan sapuan bersih kanan-ke-kiri (`clip-path: inset(0 0 0 100%) -> inset(0 0 0 0)`, `420ms var(--ease-emphasized)`), diikuti hero artwork reveal (`scale(0.94) -> 1`, delay `80ms`) dan metadata stagger (`--stagger-meta: 50ms`). | `[data-view-stage]` |
| **3. Staggered Shelf Pop-In** | Initial load atau hasil pencarian baru | Kartu media muncul dari kiri ke kanan (`opacity: 0; transform: translateY(16px) scale(0.94)` -> normal, `280ms var(--ease-standard)`, delay `calc(var(--i) * 60ms)`). | `.ui-media-card` |
| **4. Queue Right-to-Left Cascade** | Panel antrean / Now Playing dibuka atau diperbarui | Baris lagu meluncur halus dari kanan (`translateX(24px) -> 0`, `opacity: 0 -> 1`, `280ms var(--ease-standard)`, delay `calc(var(--i) * 45ms)`). | `.ui-queue-row` |
| **5. Active Track & Control Micro-Feedback** | Klik lagu, klik filter pill, hover tombol | Baris lagu aktif mengisi latar pill lembut (`140ms var(--ease-standard)` tanpa pergeseran tinggi/CLS); tombol ditekan turun `scale(0.96)` (`100ms`); kartu media hover naik `translateY(-3px)` (`180ms`). | `.ui-queue-row`, `.ui-pill`, `.ui-icon-btn` |

### 8.3 Reusable CSS Blueprint (`assets/css/motion.css`)

```css
/* =========================================================
   REUSABLE MOTION PRIMITIVES (GPU-ONLY)
   ========================================================= */

/* 1. Dock Player Slide-Up Entrance */
@keyframes ui-dock-enter {
  from {
    opacity: 0;
    transform: translate3d(0, 100%, 0);
  }
  to {
    opacity: 1;
    transform: translate3d(0, 0, 0);
  }
}

.ui-player-dock[data-state="entering"] {
  animation: ui-dock-enter var(--dur-dock) var(--ease-standard) both;
}

/* 2. Directional View Transition Wipe (Right -> Left) */
@keyframes ui-view-wipe-in {
  from {
    opacity: 0.6;
    clip-path: inset(0 0 0 100%);
  }
  to {
    opacity: 1;
    clip-path: inset(0 0 0 0);
  }
}

.ui-view-enter {
  animation: ui-view-wipe-in var(--dur-view) var(--ease-emphasized) both;
}

/* 3. Media Card Staggered Pop-In (set inline --i: 0..7) */
@keyframes ui-card-pop {
  from {
    opacity: 0;
    transform: translate3d(0, var(--move-y-md), 0) scale(var(--scale-card-enter));
  }
  to {
    opacity: 1;
    transform: translate3d(0, 0, 0) scale(1);
  }
}

.ui-animate-card {
  animation: ui-card-pop var(--dur-base) var(--ease-standard) both;
  animation-delay: calc(min(var(--i, 0), 7) * var(--stagger-card));
}

/* 4. Queue / Tracklist Row Cascade (Right -> Left Glide) */
@keyframes ui-queue-slide {
  from {
    opacity: 0;
    transform: translate3d(var(--move-x-queue), 0, 0);
  }
  to {
    opacity: 1;
    transform: translate3d(0, 0, 0);
  }
}

.ui-animate-queue-row {
  animation: ui-queue-slide var(--dur-base) var(--ease-standard) both;
  animation-delay: calc(min(var(--i, 0), 7) * var(--stagger-row));
}

/* 5. Vertical Metadata & Track Row Reveal */
@keyframes ui-fade-up {
  from {
    opacity: 0;
    transform: translate3d(0, var(--move-y-sm), 0);
  }
  to {
    opacity: 1;
    transform: translate3d(0, 0, 0);
  }
}

.ui-animate-fade-up {
  animation: ui-fade-up var(--dur-base) var(--ease-standard) both;
  animation-delay: calc(min(var(--i, 0), 7) * var(--stagger-meta));
}

/* 6. Shared Tactile Micro-Interactions */
.ui-interactive {
  transition:
    transform var(--dur-fast) var(--ease-standard),
    background-color var(--dur-micro) var(--ease-standard),
    border-color var(--dur-micro) var(--ease-standard),
    color var(--dur-micro) var(--ease-standard);
}

.ui-interactive:active:not(:disabled) {
  transform: scale(var(--scale-btn-press));
}

/* 7. Reduced Motion Accessibility Gate (R-39) */
@media (prefers-reduced-motion: reduce) {
  *,
  *::before,
  *::after {
    animation-duration: 0.01ms !important;
    animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important;
    scroll-behavior: auto !important;
  }
}
```

### 8.4 JavaScript Integration Rule (Thin & Maintainable)
- Gunakan helper ringan `applyStagger(containerSelector, itemSelector)` yang hanya menuliskan custom property `--i` (`el.style.setProperty('--i', Math.min(index, 7))`) saat daftar dirender ulang.
- Saat berpindah view di `index.php` / `host.php`, pakai native `document.startViewTransition?.(() => renderView())` jika didukung browser, dengan fallback otomatis ke kelas `.ui-view-enter`.

---

## 9. Decision Log (Antislop R-31)

- **Why `#0C0E15` + `#181B22` + `#1D1F2B`?** Menciptakan 3 tingkat elevasi permukaan gelap yang jelas tanpa memerlukan border tebal atau shadow berlebihan di setiap kotak.
- **Why `#F86A08` only on brand & `#147E71` only on active filter/status?** Menjaga batas palet (R-29) agar warna brand tetap ikonik dan tidak bertabrakan dengan warna cover album yang beragam.
- **Why stacked coverflow hero + ambient-tinted square cards?** Memberi satu titik fokus visual yang kuat di layar (Lever: One Focal Point) sekaligus identitas khas aplikasi musik dibandingkan daftar tabel generik.
- **Why floating rounded sidebar (`18px`) + pill controls (`9999px`)?** Hirarki radius yang konsisten (R-11): wadah besar memakai sudut lembut `18px–24px`, kontrol aksi/filter memakai kapsul `9999px`.
- **Why `Plus Jakarta Sans` / `DM Sans`?** Karakter geometris-humanis yang rapi untuk judul lagu dan angka durasi (`tabular-nums`), mudah dibaca di tema gelap pada ukuran kecil `12px–14px`.
