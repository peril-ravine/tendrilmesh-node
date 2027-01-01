<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Geo;

/** Shared geodesy helpers — single source for haversine distance. */
final class GeoMath
{
    public const EARTH_KM = 6371.0088;

    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dp = deg2rad($lat2 - $lat1);
        $dl = deg2rad($lng2 - $lng1);
        $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;

        return 2 * self::EARTH_KM * asin(sqrt($a));
    }
}
