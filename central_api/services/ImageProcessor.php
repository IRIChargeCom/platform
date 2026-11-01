<?php
// E:\proje\my_api\central_api\services\ImageProcessor.php

class ImageProcessor {

    /**
     * Applies a PNG watermark to an image (URL or local path) and saves it to a temp path.
     *
     * @param string $sourcePathOrUrl The original image path or internet URL.
     * @param string $watermarkPath   The local path to the transparent PNG watermark logo.
     * @param string $outputPath      The local destination path to save the watermarked image.
     * @param int $position           Position of watermark: 1 (Center), 2 (Top-Right), 3 (Bottom-Right), 4 (Bottom-Left)
     * @param int $padding            Margin from image edges in pixels.
     * @return bool                   True on success, false on failure.
     */
    public static function applyWatermark(string $sourcePathOrUrl, string $watermarkPath, string $outputPath, int $position = 3, int $padding = 20): bool {
        try {
            // Self-healing path resolution for relative paths
            if (!file_exists($watermarkPath)) {
                $resolvedPath = false;
                $cleanedPath = ltrim(str_replace('\\', '/', $watermarkPath), '/');
                $candidates = [
                    (isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] . '/' . $cleanedPath : ''),
                    __DIR__ . '/../' . $cleanedPath,
                    __DIR__ . '/../../' . $cleanedPath,
                    __DIR__ . '/../../../' . $cleanedPath,
                    dirname(__DIR__, 2) . '/' . $cleanedPath,
                    dirname(__DIR__, 1) . '/' . $cleanedPath
                ];
                foreach ($candidates as $cand) {
                    if (!empty($cand) && file_exists($cand)) {
                        $resolvedPath = $cand;
                        break;
                    }
                }
                if ($resolvedPath) {
                    $watermarkPath = $resolvedPath;
                } else {
                    error_log("ImageProcessor Error: Watermark file does not exist at '{$watermarkPath}'.");
                    return false;
                }
            }

            // 1. Get Source image contents
            // Try local filesystem first (avoids slow/failing HTTP self-referencing)
            $sourceData = false;
            if (!file_exists($sourcePathOrUrl)) {
                // It's a URL — try to resolve to local path
                if (class_exists('MessengerService')) {
                    $localPath = MessengerService::_urlToLocalPath($sourcePathOrUrl);
                    if ($localPath && file_exists($localPath)) {
                        $sourceData = @file_get_contents($localPath);
                    }
                }
                // Fallback: download via HTTP with Persian filename handling
                if ($sourceData === false && class_exists('MessengerService')) {
                    $sourceData = MessengerService::_downloadImage($sourcePathOrUrl);
                }
                // Final fallback: raw download
                if ($sourceData === false) {
                    $sourceData = @file_get_contents($sourcePathOrUrl);
                }
            } else {
                // It's already a local file
                $sourceData = @file_get_contents($sourcePathOrUrl);
            }
            if ($sourceData === false) {
                error_log("ImageProcessor Error: Failed to load source image from '{$sourcePathOrUrl}'.");
                return false;
            }

            // 2. Load Source image from string
            $sourceImage = @imagecreatefromstring($sourceData);
            if ($sourceImage === false) {
                error_log("ImageProcessor Error: Failed to create GD image from source data.");
                return false;
            }

            // 3. Load transparent PNG watermark
            $watermarkImage = @imagecreatefrompng($watermarkPath);
            if ($watermarkImage === false) {
                error_log("ImageProcessor Error: Failed to load watermark PNG from '{$watermarkPath}'.");
                imagedestroy($sourceImage);
                return false;
            }

            // Keep transparency of the watermark
            imagealphablending($watermarkImage, false);
            imagesavealpha($watermarkImage, true);

            // Get dimensions
            $sourceW = imagesx($sourceImage);
            $sourceH = imagesy($sourceImage);
            $watermarkW = imagesx($watermarkImage);
            $watermarkH = imagesy($watermarkImage);

            // 4. Smart resizing of watermark if it is too big for the product image
            // Watermark shouldn't exceed 25% of the product image width
            $maxWidth = $sourceW * 0.25;
            if ($watermarkW > $maxWidth) {
                $scaleRatio = $maxWidth / $watermarkW;
                $newW = (int)($watermarkW * $scaleRatio);
                $newH = (int)($watermarkH * $scaleRatio);

                $resizedWatermark = imagecreatetruecolor($newW, $newH);
                imagealphablending($resizedWatermark, false);
                imagesavealpha($resizedWatermark, true);
                
                // Keep transparency during resize
                $transparentColor = imagecolorallocatealpha($resizedWatermark, 0, 0, 0, 127);
                imagefill($resizedWatermark, 0, 0, $transparentColor);

                imagecopyresampled($resizedWatermark, $watermarkImage, 0, 0, 0, 0, $newW, $newH, $watermarkW, $watermarkH);
                imagedestroy($watermarkImage);
                $watermarkImage = $resizedWatermark;
                $watermarkW = $newW;
                $watermarkH = $newH;
            }

            // 5. Calculate position coordinates
            $destX = 0;
            $destY = 0;

            switch ($position) {
                case 1: // Center
                    $destX = (int)(($sourceW - $watermarkW) / 2);
                    $destY = (int)(($sourceH - $watermarkH) / 2);
                    break;
                case 2: // Top-Right
                    $destX = $sourceW - $watermarkW - $padding;
                    $destY = $padding;
                    break;
                case 4: // Bottom-Left
                    $destX = $padding;
                    $destY = $sourceH - $watermarkH - $padding;
                    break;
                case 3: // Bottom-Right (Default)
                default:
                    $destX = $sourceW - $watermarkW - $padding;
                    $destY = $sourceH - $watermarkH - $padding;
                    break;
            }

            // Ensure coordinates are within boundaries
            $destX = max(0, $destX);
            $destY = max(0, $destY);

            // 6. Superimpose the transparent watermark onto the main image
            // We use imagecopy instead of imagecopymerge because imagecopy supports full PNG alpha transparency.
            imagealphablending($sourceImage, true);
            imagecopy($sourceImage, $watermarkImage, $destX, $destY, 0, 0, $watermarkW, $watermarkH);

            // 7. Save output based on extension
            $extension = strtolower(pathinfo($outputPath, PATHINFO_EXTENSION));
            $success = false;

            switch ($extension) {
                case 'png':
                    $success = @imagepng($sourceImage, $outputPath);
                    break;
                case 'webp':
                    $success = @imagewebp($sourceImage, $outputPath, 85);
                    break;
                case 'jpg':
                case 'jpeg':
                default:
                    $success = @imagejpeg($sourceImage, $outputPath, 90);
                    break;
            }

            // 8. Cleanup GD memory resources
            imagedestroy($sourceImage);
            imagedestroy($watermarkImage);

            return $success;

        } catch (Throwable $e) {
            error_log("ImageProcessor Exception: " . $e->getMessage());
            return false;
        }
    }
}
