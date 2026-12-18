<?php
declare(strict_types=1);

// Return a bounded JPEG without the original file name, EXIF or GPS metadata.
function dispute_photo_jpeg(?array $file): ?string
{
    if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $error = $file['error'] ?? null;
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        || ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Saiz gambar melebihi 5 MB.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Muat naik gagal. Pilih semula gambar dan cuba lagi.');
    }
    $path = $file['tmp_name'];
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        throw new InvalidArgumentException('Pilih gambar JPG, PNG atau WebP yang sah.');
    }
    [$w, $h] = $info;
    if (!$w || !$h || max($w, $h) > 8192 || $w * $h > 20000000) {
        throw new InvalidArgumentException('Resolusi terlalu tinggi. Pilih gambar sehingga 20 megapiksel dan 8192 piksel setiap sisi.');
    }
    if (!function_exists('imagecreatefromstring')) {
        throw new RuntimeException('PHP GD is required for dispute photos.');
    }
    $src = @imagecreatefromstring(file_get_contents($path));
    if (!$src) {
        throw new InvalidArgumentException('Gambar tidak boleh dibaca. Pilih gambar lain.');
    }
    $scale = min(1, 1920 / max($w, $h));
    $width = max(1, (int)round($w * $scale));
    $height = max(1, (int)round($h * $scale));
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, 0xffffff);
    imagecopyresampled($image, $src, 0, 0, 0, 0, $width, $height, $w, $h);
    unset($src);

    // Apply phone camera orientation before stripping metadata.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $orientation = (int)(@exif_read_data($path, 'IFD0')['Orientation'] ?? 1);
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
        };
        if ($angle) $image = imagerotate($image, $angle, 0xffffff);
    }
    ob_start();
    try {
        if (!imagejpeg($image, null, 88) || !ob_get_length()) {
            throw new RuntimeException('Could not encode dispute photo.');
        }
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
