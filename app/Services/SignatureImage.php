<?php

namespace App\Services;

final class SignatureImage
{
    public static function forReport(string $dataUri): string
    {
        $comma = strpos($dataUri, ',');
        if ($comma === false || !preg_match('~^data:image/(?:png|jpeg);base64,~', $dataUri)) return $dataUri;
        $bytes = base64_decode(substr($dataUri, $comma + 1), true);
        $png = $bytes === false ? null : self::frame($bytes);
        return $png === null ? $dataUri : 'data:image/png;base64,'.base64_encode($png);
    }

    public static function frame(string $bytes, bool $requireStroke = false): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            || $info[0] * $info[1] > 16000000 || !function_exists('imagecreatefromstring')) return null;
        $source = @imagecreatefromstring($bytes);
        if (!$source) return null;
        $scale = min(1, 1200 / max($info[0], $info[1]));
        $w = max(1, (int) round($info[0] * $scale));
        $h = max(1, (int) round($info[1] * $scale));
        $image = self::canvas($w, $h);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);

        // Estimate plain paper color from all four edges, ignoring transparent pixels.
        $samples = [[], [], []];
        for ($i = 0; $i < 32; $i++) {
            $x = (int) round(($w - 1) * $i / 31);
            $y = (int) round(($h - 1) * $i / 31);
            foreach ([[$x, 0], [$x, $h-1], [0, $y], [$w-1, $y]] as [$sx, $sy]) {
                $c = imagecolorat($image, $sx, $sy);
                if (($c >> 24) < 32) {
                    foreach ([16, 8, 0] as $channel => $shift) $samples[$channel][] = ($c >> $shift) & 255;
                }
            }
        }
        $paper = array_map(function ($channel) {
            sort($channel);
            return $channel[intdiv(count($channel), 2)] ?? 255;
        }, $samples);
        if (max($paper) < 90) $paper = [255, 255, 255];
        $left = $w; $right = -1; $top = $h; $bottom = -1; $ink = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($image, $x, $y);
                $contrast = max(abs((($c >> 16) & 255) - $paper[0]), abs((($c >> 8) & 255) - $paper[1]), abs(($c & 255) - $paper[2]));
                $opacity = (127 - ($c >> 24)) * min(1, max(0, ($contrast - 30) / 48));
                if ($opacity < 7) {
                    imagesetpixel($image, $x, $y, 0x7fffffff);
                    continue;
                }
                imagesetpixel($image, $x, $y, ((127 - (int) round($opacity)) << 24) | ($c & 0xffffff));
                $left = min($left, $x); $right = max($right, $x);
                $top = min($top, $y); $bottom = max($bottom, $y); $ink++;
            }
        }
        if (!$ink || ($requireStroke && ($ink < 40 || $right-$left < 8 || $bottom-$top < 4))) return null;
        $width = $right - $left + 1; $height = $bottom - $top + 1;
        $scale = min(352 / $width, 64 / $height);
        $dw = max(1, (int) round($width * $scale)); $dh = max(1, (int) round($height * $scale));
        $frame = self::canvas(360, 72);
        imagecopyresampled($frame, $image, intdiv(360-$dw, 2), intdiv(72-$dh, 2), $left, $top, $dw, $dh, $width, $height);
        ob_start();
        imagepng($frame);
        return ob_get_clean();
    }

    private static function canvas(int $w, int $h): \GdImage
    {
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 0x7fffffff);
        return $image;
    }
}
