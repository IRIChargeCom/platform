<?php
// central_api/tests/test_webp.php
$url = "https://1dafe.ir/wp-content/uploads/2025/12/%d8%a7%d9%88%d8%b2%d8%a7%da%a9%d8%a7-%d9%86%d8%a7%db%8c%da%a9%db%8c-%d8%ac%d9%84%d9%88%d8%a8%d8%b3%d8%aa%d9%87.webp";

echo "Downloading image...\n";
$content = file_get_contents($url);
if ($content === false) {
    die("Failed to download image.\n");
}

$tempFile = __DIR__ . "/temp_test.webp";
file_put_contents($tempFile, $content);
echo "Saved to $tempFile. Size: " . strlen($content) . " bytes\n";

if (!function_exists('imagecreatefromwebp')) {
    die("imagecreatefromwebp function does not exist.\n");
}

echo "Attempting to create image from WebP...\n";
$img = @imagecreatefromwebp($tempFile);
if ($img === false) {
    echo "Failed to create image from WebP using GD library.\n";
    // Check if error_get_last() has anything
    print_r(error_get_last());
} else {
    echo "Success! Image loaded successfully.\n";
    $jpegFile = __DIR__ . "/temp_test.jpg";
    imagejpeg($img, $jpegFile, 90);
    echo "Saved converted JPEG to $jpegFile. Size: " . filesize($jpegFile) . " bytes\n";
    imagedestroy($img);
    unlink($jpegFile);
}

unlink($tempFile);
