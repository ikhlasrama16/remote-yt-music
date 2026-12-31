<?php

declare(strict_types=1);

if (!function_exists('ui_render_design_system_assets')) {
    /**
     * Emits cache-busted <link> tags for the global design system CSS layers
     * and the thin ui-motion.js helper.
     */
    function ui_render_design_system_assets(string $baseDir): void
    {
        $baseDir = rtrim($baseDir, '/\\');
        $stylesheets = [
            'assets/css/tokens.css',
            'assets/css/base.css',
            'assets/css/motion.css',
            'assets/css/layout.css',
            'assets/css/components/sidebar.css',
            'assets/css/components/topbar.css',
            'assets/css/components/coverflow.css',
            'assets/css/components/pills.css',
            'assets/css/components/forms.css',
            'assets/css/components/media-card.css',
            'assets/css/components/player-dock.css',
            'assets/css/components/lyrics.css',
            'assets/css/components/recap.css',
        ];

        foreach ($stylesheets as $relPath) {
            $ver = (int) @filemtime($baseDir . DIRECTORY_SEPARATOR . $relPath);
            echo '    <link rel="stylesheet" href="' . htmlspecialchars($relPath, ENT_QUOTES, 'UTF-8') . '?v=' . $ver . '">' . "\n";
        }

        $motionJs = 'assets/js/ui-motion.js';
        $motionVer = (int) @filemtime($baseDir . DIRECTORY_SEPARATOR . $motionJs);
        echo '    <script src="' . $motionJs . '?v=' . $motionVer . '" defer></script>' . "\n";
    }
}
