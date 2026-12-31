<?php

declare(strict_types=1);

if (!function_exists('ui_e')) {
    function ui_e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('ui_icon')) {
    function ui_icon(string $name, string $class = ''): string
    {
        $paths = [
            'brand' => '<path d="M4 14v-4m4 7V7m4 12V5m4 10V9m4 5v-4" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/>',
            'home' => '<path d="M4 10.5L12 4l8 6.5V19a1 1 0 0 1-1 1h-4.5v-5.5h-5V20H5a1 1 0 0 1-1-1v-8.5z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/>',
            'grid' => '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.75"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.75"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.75"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.75"/>',
            'queue' => '<path d="M4 6h12M4 11h12M4 16h8m7-2v6m-3-3h6" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
            'playlist' => '<path d="M4 6h11M4 11h11M4 16h7m8-5v7.5a2 2 0 1 1-1.5-1.94V11h3.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'lyrics' => '<path d="M12 4a3 3 0 0 1 3 3v4a3 3 0 1 1-6 0V7a3 3 0 0 1 3-3zm-6 7a6 6 0 0 0 12 0m-6 6v3m-3 0h6" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
            'radio' => '<circle cx="12" cy="12" r="2" fill="currentColor"/><path d="M8.5 8.5a5 5 0 0 0 0 7m7-7a5 5 0 0 1 0 7M5.5 5.5a9.5 9.5 0 0 0 0 13m13-13a9.5 9.5 0 0 1 0 13" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
            'search' => '<circle cx="11" cy="11" r="6.5" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M16 16l4 4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
            'heart' => '<path d="M12 19.5s-6.5-4.35-8-8.2C2.8 8.3 4.8 5.5 7.7 5.5c1.7 0 3.2.9 4.3 2.3 1.1-1.4 2.6-2.3 4.3-2.3 2.9 0 4.9 2.8 3.7 5.8-1.5 3.85-8 8.2-8 8.2z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/>',
            'settings' => '<circle cx="12" cy="12" r="3" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.01a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.01a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" fill="none" stroke="currentColor" stroke-width="1.6"/>',
            'play' => '<path d="M7.5 5.5l11 6.5-11 6.5V5.5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>',
            'pause' => '<path d="M8.5 5.5v13m7-13v13" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/>',
            'prev' => '<path d="M6 6v12m12-11.5L9.5 12 18 17.5v-11z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'next' => '<path d="M18 6v12M6 6.5L14.5 12 6 17.5v-11z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'shuffle' => '<path d="M16 4h4v4M4 19l5.5-5.5M14.5 8.5L20 4m0 12v4h-4m4 0l-6-6M4 5l5.5 5.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'repeat' => '<path d="M17 3l3 3-3 3M4 11V9a3 3 0 0 1 3-3h13M7 21l-3-3 3-3m13-2v2a3 3 0 0 1-3 3H4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'volume' => '<path d="M4 9.5h4l5-4v13l-5-4H4v-5zm12.5-.5a4.5 4.5 0 0 1 0 6m2.5-8.5a8 8 0 0 1 0 11" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'chevron-up' => '<path d="M6 14l6-6 6 6" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'chevron-left' => '<path d="M15 6l-6 6 6 6" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'chevron-right' => '<path d="M9 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'menu' => '<path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'close' => '<path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'switch' => '<path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 16l4-4-4-4m4 4H4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
            'qr' => '<rect x="4" y="4" width="6" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.75"/><rect x="14" y="4" width="6" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.75"/><rect x="4" y="14" width="6" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M14 14h2v2h-2zm4 0h2v2h-2zm-4 4h2v2h-2zm4 0h2v2h-2z" fill="currentColor"/>',
            'ban' => '<circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M6.3 6.3l11.4 11.4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
            'chart' => '<path d="M5 19V11m5 8V6m5 13v-5m5 5V9" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>',
        ];

        $body = $paths[$name] ?? $paths['home'];
        $clsAttr = $class !== '' ? ' class="' . ui_e($class) . '"' : '';
        return '<svg viewBox="0 0 24 24"' . $clsAttr . ' aria-hidden="true" focusable="false">' . $body . '</svg>';
    }
}
