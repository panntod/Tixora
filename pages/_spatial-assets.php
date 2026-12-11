<?php
// Shared, pinned Leaflet assets used by event maps, location pickers, and analytics.
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css"
    integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="anonymous">
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/spatial-maps.css?v=<?= @filemtime(__DIR__ . '/../assets/spatial-maps.css') ?: time() ?>">
<script defer src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"
    integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="anonymous"></script>
<script defer src="<?= BASE_URL ?>/assets/heatmap-analytics-core.js?v=<?= @filemtime(__DIR__ . '/../assets/heatmap-analytics-core.js') ?: time() ?>"></script>
<script defer src="<?= BASE_URL ?>/assets/spatial-maps.js?v=<?= @filemtime(__DIR__ . '/../assets/spatial-maps.js') ?: time() ?>"></script>
