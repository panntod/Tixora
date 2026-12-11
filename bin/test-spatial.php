<?php
declare(strict_types=1);

/** Lightweight, dependency-free tests for spatial input and GeoJSON helpers. */
require_once __DIR__ . '/../api/helpers/SpatialHelper.php';

$passed = 0;
$failed = 0;
$test = static function (string $name, callable $callback) use (&$passed, &$failed): void {
    try {
        $callback();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "[FAIL] {$name}: {$e->getMessage()}\n");
    }
};
$expect = static function (bool $condition, string $message = 'Assertion failed'): void {
    if (!$condition) { throw new RuntimeException($message); }
};
$expectThrows = static function (callable $fn, string $class = InvalidArgumentException::class): void {
    try { $fn(); } catch (Throwable $e) {
        if ($e instanceof $class) { return; }
        throw new RuntimeException('Unexpected exception type: ' . get_class($e));
    }
    throw new RuntimeException('Expected exception was not thrown.');
};

$test('coordinates: valid WGS84 pair', static function () use ($expect): void {
    $result = SpatialHelper::parseCoordinates('-7.9666', '112.6326');
    $expect($result === ['latitude' => -7.9666, 'longitude' => 112.6326]);
});
$test('coordinates: both blank means no point', static function () use ($expect): void {
    $expect(SpatialHelper::parseCoordinates('', '') === null);
});
$test('coordinates: partial pair rejected', static function () use ($expectThrows): void {
    $expectThrows(static fn() => SpatialHelper::parseCoordinates('-7.9', ''));
});
$test('coordinates: latitude outside range rejected', static function () use ($expectThrows): void {
    $expectThrows(static fn() => SpatialHelper::parseCoordinates('90.001', '0'));
});
$test('coordinates: longitude outside range rejected', static function () use ($expectThrows): void {
    $expectThrows(static fn() => SpatialHelper::parseCoordinates('0', '180.001'));
});
$test('coordinates: non-finite number rejected', static function () use ($expectThrows): void {
    $expectThrows(static fn() => SpatialHelper::parseCoordinates('INF', '0'));
});
$test('coordinates: boolean and array values rejected', static function () use ($expectThrows): void {
    $expectThrows(static fn() => SpatialHelper::parseCoordinates(true, false));
    $expectThrows(static fn() => SpatialHelper::parseCoordinates(['-7.9'], '112.6'));
});
$test('GeoJSON: coordinate order is longitude then latitude', static function () use ($expect): void {
    $collection = SpatialHelper::toFeatureCollection([[
        'id' => 'event-1', 'title' => 'Seminar', 'latitude' => '-7.9', 'longitude' => '112.6',
    ]]);
    $expect($collection['type'] === 'FeatureCollection');
    $expect($collection['features'][0]['geometry']['coordinates'] === [112.6, -7.9]);
    $expect(!isset($collection['features'][0]['properties']['latitude']));
    $expect(!isset($collection['features'][0]['properties']['longitude']));
});
$test('GeoJSON: invalid coordinate rows are skipped', static function () use ($expect): void {
    $collection = SpatialHelper::toFeatureCollection([
        ['id' => 'bad', 'latitude' => '999', 'longitude' => '0'],
        ['id' => 'missing', 'latitude' => null, 'longitude' => 0],
        ['id' => 'good', 'latitude' => 0, 'longitude' => 0],
    ]);
    $expect(count($collection['features']) === 1);
    $expect($collection['features'][0]['properties']['id'] === 'good');
});
$test('tile URL: invalid provider falls back to HTTPS OSM template', static function () use ($expect): void {
    require_once __DIR__.'/../api/helpers/ConfigHelper.php';
    EnvHelper::load();
    $previous = getenv('TIXORA_MAP_TILE_URL');
    $oldApp=getenv('APP_ENV'); $oldTx=getenv('TIXORA_ENV');
    putenv('APP_ENV=production'); putenv('TIXORA_ENV=production');
    putenv('TIXORA_MAP_TILE_URL=https://tiles.example.com/{z}/{x}/{y}.png');
    $expect(SpatialHelper::tileUrl() === 'https://tiles.example.com/{z}/{x}/{y}.png');
    putenv('TIXORA_MAP_TILE_URL=http://tiles.example.com/{z}/{x}/{y}.png');
    putenv('APP_ENV=production');
    $expect(SpatialHelper::tileUrl() === 'https://tile.openstreetmap.org/{z}/{x}/{y}.png');
    if ($previous === false) putenv('TIXORA_MAP_TILE_URL'); else putenv('TIXORA_MAP_TILE_URL=' . $previous);
    putenv($oldApp===false?'APP_ENV':'APP_ENV='.$oldApp);
    putenv($oldTx===false?'TIXORA_ENV':'TIXORA_ENV='.$oldTx);
});

echo "\nSpatial helper tests: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
