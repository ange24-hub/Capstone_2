<?php

namespace App\Services;

/** Small-count candidates; fitting uses only the supplied historical prefix. */
class SmallCountForecast
{
    public function predict(array $counts, string $method): float
    {
        if (! $counts || array_filter($counts, fn ($count) => ! is_int($count) || $count < 0)) {
            throw new \InvalidArgumentException('Complete nonnegative integer counts are required.');
        }
        if ($method === 'median') {
            sort($counts);
            $size = count($counts);
            return ($counts[intdiv($size - 1, 2)] + $counts[intdiv($size, 2)]) / 2;
        }
        if ($method === 'poisson_median') {
            $lambda = array_sum($counts) / count($counts);
            // Tinago's counts are small. Refuse numerically unstable use outside that scope.
            if ($lambda > 100) throw new \InvalidArgumentException('Poisson median candidate supports means up to 100.');
            $probability = exp(-$lambda);
            $cumulative = $probability;
            $count = 0;
            while ($cumulative < .5) {
                $count++;
                $probability *= $lambda / $count;
                $cumulative += $probability;
            }
            return (float) $count;
        }
        if ($method !== 'croston01') throw new \InvalidArgumentException('Unknown small-count method.');
        // Croston's original fixed alpha=.1: smooth positive size and inter-arrival interval separately.
        // https://otexts.com/fpp3/practical.html#time-series-of-counts
        $quantity = $interval = null;
        $previous = -1;
        foreach (array_values($counts) as $index => $count) {
            if ($count === 0) continue;
            if ($quantity === null) {
                $quantity = $count;
                $interval = $index + 1;
            } else {
                $quantity = .1 * $count + .9 * $quantity;
                $interval = .1 * ($index - $previous) + .9 * $interval;
            }
            $previous = $index;
        }
        return $quantity === null ? 0.0 : $quantity / $interval;
    }
}
