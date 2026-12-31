<?php
namespace verbb\imageresizer\services;

use verbb\imageresizer\ImageResizer;
use verbb\imageresizer\models\Settings;

use Craft;
use craft\base\Component;
use craft\base\Image;
use craft\base\LocalFsInterface;
use craft\elements\Asset;
use craft\helpers\App;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\Db;
use craft\helpers\Image as ImageHelper;
use craft\models\Volume;
use craft\models\VolumeFolder;

use DateTime;
use Exception;
use Throwable;

use yii\base\InvalidConfigException;

class Resize extends Component
{
    private const MAX_SVG_HEADER_BYTES = 1048576;


    // Public Methods
    // =========================================================================

    /**
     * @param int|null $width
     * @param int|null $height
     * @param null $taskId
     *
     * @return bool Whether resized bytes were successfully persisted.
     * @throws InvalidConfigException
     */
    public function resize(Asset $asset, string $filename, string $path, ?int $width = null, ?int $height = null, $taskId = null): bool
    {
        $volume = $asset->getVolume();
        $assetIndexer = Craft::$app->getAssetIndexer();

        // Does the volume exist?
        if (!$volume) {
            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-no-volume', $filename);

            return false;
        }

        /* @var Settings $settings */
        $settings = ImageResizer::$plugin->getSettings();

        // Originals are the only full-size copies, so a bulk resize of their volume must leave them alone.
        if ($settings->nonDestructiveResize && $this->_isInOriginalsFolder($asset, $settings)) {
            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-original', $filename);

            return false;
        }

        // Prefer the supplied filename/asset extension over the temp path. Upload temp files (and some
        // remote FS cache paths) can be extensionless or use uniqid entropy as a fake extension
        // (e.g. `upload….66030315`), which would falsely fail canManipulateAsImage().
        $extension = pathinfo($filename, PATHINFO_EXTENSION)
            ?: $asset->getExtension()
            ?: pathinfo($path, PATHINFO_EXTENSION);

        if (!ImageHelper::canManipulateAsImage($extension)) {
            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-non-image', $filename, [
                'path' => $path,
                'extension' => $extension,
            ]);

            return false;
        }

        $isGif = strtolower($extension) === 'gif';

        // Match Craft, which leaves GIFs untouched when `transformGifs` is disabled.
        if ($isGif && !Craft::$app->getConfig()->getGeneral()->transformGifs) {
            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-gif-disabled', $filename);

            return false;
        }

        $isUploadOperation = in_array($asset->getScenario(), [Asset::SCENARIO_CREATE, Asset::SCENARIO_REPLACE], true);
        $hasLocalUploadSource = $isUploadOperation && $asset->tempFilePath === $path && is_file($path);
        $isLocalVolume = $volume->getFs() instanceof LocalFsInterface;
        $writeBackToVolume = false;
        $managedLocalPath = null;
        $workingPath = null;
        $createdWorkingCopy = false;
        $outputPath = null;

        // A remote transform-source path is only a cache. Always fetch the volume object for existing
        // assets, while leaving real CREATE/REPLACE temp files for Craft to upload normally.
        if ((!$isLocalVolume && !$hasLocalUploadSource) || !is_file($path)) {
            try {
                $remoteSize = $volume->getFileSize($asset->getPath());

                if ($remoteSize > $settings->maxSourceFileSize) {
                    ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-source-limits', $filename, [
                        'reason' => 'file-size',
                        'size' => $remoteSize,
                        'limit' => $settings->maxSourceFileSize,
                    ]);

                    return false;
                }

                $managedLocalPath = AssetsHelper::tempFilePath($extension);

                // Use the supplied filename's extension for replacement uploads, where Craft still exposes
                // the existing asset filename until after this event.
                $withinFileSizeLimit = $this->_downloadFileWithinLimit($volume, $asset->getPath(), $managedLocalPath, $settings->maxSourceFileSize);

                if (!$withinFileSizeLimit) {
                    @unlink($managedLocalPath);

                    ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-source-limits', $filename, [
                        'reason' => 'file-size',
                        'limit' => $settings->maxSourceFileSize,
                    ]);

                    return false;
                }

                $path = $managedLocalPath;
                $writeBackToVolume = true;
                clearstatcache(true, $path);
            } catch (Throwable $e) {
                @unlink($managedLocalPath);

                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'error', $filename, [
                    'message' => 'Unable to download image for resize: ' . $e->getMessage(),
                    'path' => $path,
                ]);

                return false;
            }

            if (!is_file($path)) {
                @unlink($managedLocalPath);

                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'error', $filename, [
                    'message' => 'Unable to download image for resize to a local file.',
                    'path' => $path,
                ]);

                return false;
            }
        }

        try {
            $originalSize = filesize($path);

            if ($originalSize === false) {
                throw new Exception('Unable to determine source image size.');
            }

            if ($originalSize > $settings->maxSourceFileSize) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-source-limits', $filename, [
                    'reason' => 'file-size',
                    'size' => $originalSize,
                    'limit' => $settings->maxSourceFileSize,
                ]);

                return false;
            }

            // Imagick resizes animated GIFs frame by frame, which can exhaust memory or time during the
            // save, and GD keeps only the first frame, which drops the animation.
            if ($isGif && $this->_isAnimatedGif($path)) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-animated-gif', $filename);

                return false;
            }

            // Craft handles animated WebP images the same way on Imagick, so they have the same problems.
            if (strtolower($extension) === 'webp' && $this->_isAnimatedWebp($path)) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-animated-webp', $filename);

                return false;
            }

            $sourceDimensions = $this->_sourceImageDimensions($path, $extension);

            if ($sourceDimensions === null) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-source-unverified', $filename);

                return false;
            }

            [$sourceWidth, $sourceHeight] = $sourceDimensions;
            $exceedsDimensionLimit = $sourceWidth > $settings->maxSourceDimension || $sourceHeight > $settings->maxSourceDimension;
            $exceedsPixelLimit = $sourceWidth > intdiv($settings->maxSourcePixels, $sourceHeight);

            if ($exceedsDimensionLimit || $exceedsPixelLimit) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-source-limits', $filename, [
                    'reason' => $exceedsDimensionLimit ? 'dimensions' : 'pixels',
                    'width' => $sourceWidth,
                    'height' => $sourceHeight,
                    'dimensionLimit' => $settings->maxSourceDimension,
                    'pixelLimit' => $settings->maxSourcePixels,
                ]);

                return false;
            }

            // Imagick determines encode/decode format from the filename. Upload temps can be
            // extensionless (`phpXXXX`) or end in uniqid entropy (`upload….66030315`), which
            // GD will often sniff but Imagick will refuse. Work on a copy with a real extension.
            $workingPath = $path;
            $pathExtension = (string)pathinfo($path, PATHINFO_EXTENSION);

            if (!ImageHelper::canManipulateAsImage($pathExtension)) {
                $workingPath = AssetsHelper::tempFilePath($extension);
                $createdWorkingCopy = true;

                if (!@copy($path, $workingPath)) {
                    ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'error', $filename, [
                        'message' => 'Unable to copy image to a working file with a valid extension.',
                        'path' => $path,
                        'workingPath' => $workingPath,
                    ]);

                    return false;
                }

                clearstatcache(true, $workingPath);
            }

            // Upload requests often have a tighter memory_limit than queue/CLI bulk resizes.
            App::maxPowerCaptain();

            $image = Craft::$app->getImages()->loadImage($workingPath);

            // Save some existing properties for logging (see savings)
            $originalProperties = [
                'width' => (int)$image->getWidth(),
                'height' => (int)$image->getHeight(),
                'size' => (int)$originalSize,
            ];

            // We can have settings globally, or per asset source. Check!
            // Our maximum width/height for assets from plugin settings
            $imageWidth = ImageResizer::$plugin->getService()->getSettingForAssetSource($asset->getVolumeId(), 'imageWidth');
            $imageHeight = ImageResizer::$plugin->getService()->getSettingForAssetSource($asset->getVolumeId(), 'imageHeight');

            // Allow for overrides passed on-demand, where 0 removes that limit for this resize.
            $imageWidth = $width ?? $imageWidth;
            $imageHeight = $height ?? $imageHeight;

            // A blank or 0 limit leaves that dimension unconstrained, so only the other limit applies.
            $maxWidth = (int)$imageWidth > 0 ? (int)$imageWidth : null;
            $maxHeight = (int)$imageHeight > 0 ? (int)$imageHeight : null;

            // Calculate the new height and width from the configured bounds while preserving aspect ratio.
            $needsResize = ($maxWidth && $image->getWidth() > $maxWidth) || ($maxHeight && $image->getHeight() > $maxHeight);

            if (!$needsResize) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-under-limits', $filename);

                return false;
            }

            $ratios = [];

            if ($maxWidth) {
                $ratios[] = $maxWidth / ((int)$image->getWidth());
            }

            if ($maxHeight) {
                $ratios[] = $maxHeight / ((int)$image->getHeight());
            }

            $ratio = min($ratios);
            $newWidth = (int)$image->getWidth() * $ratio;
            $newHeight = (int)$image->getHeight() * $ratio;

            $this->_resizeImage($image, $newWidth, $newHeight);

            if (method_exists($image, 'setQuality')) {
                $imageQuality = (int)ImageResizer::$plugin->getService()->getSettingForAssetSource($asset->getVolumeId(), 'imageQuality');

                $image->setQuality(ImageResizer::$plugin->getService()->getImageQuality($workingPath, $imageQuality));
            }

            // Always encode away from the source so encoder or EXIF-rotation failures cannot truncate it.
            $outputPath = $this->_createSiblingTempPath($path, $extension);
            ImageResizer::$plugin->getService()->saveAs($image, $outputPath);
            clearstatcache(true, $outputPath);

            $outputSize = filesize($outputPath);

            if ($outputSize === false) {
                throw new Exception('Unable to determine resized image size.');
            }

            if ($settings->skipLarger && $outputSize >= $originalProperties['size']) {
                ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'skipped-larger-result', $filename);

                return false;
            }

            // Save the original only when a staged resize has actually been selected. This remains
            // best-effort so backup or indexing failures do not abort the requested resize.
            if ($settings->nonDestructiveResize) {
                try {
                    $folderPath = $settings->getOriginalsFolderPath();

                    if ($folderPath === null) {
                        throw new Exception('The originals folder setting must be a folder path inside the volume.');
                    }

                    if (!$volume->directoryExists($folderPath)) {
                        $volume->createDirectory($folderPath);
                    }

                    $backupPath = $workingPath;
                    $managedBackupPath = null;
                    $stream = null;

                    try {
                        if ($this->_shouldSanitizeUploadBackup($asset)) {
                            $managedBackupPath = AssetsHelper::tempFilePath($extension);

                            if (!@copy($workingPath, $managedBackupPath)) {
                                throw new Exception('Unable to copy image for non-destructive backup cleaning.');
                            }

                            ImageHelper::cleanImageByPath($managedBackupPath);
                            $backupPath = $managedBackupPath;
                        }

                        $filePath = $this->_getOriginalFilePath($volume, $asset, $folderPath, $filename, $backupPath);

                        if ($filePath !== null) {
                            $stream = @fopen($backupPath, 'rb');

                            if ($stream === false) {
                                throw new Exception('Unable to open image for non-destructive backup.');
                            }

                            $volume->writeFileFromStream($filePath, $stream, []);
                        }
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }

                        if ($managedBackupPath && is_file($managedBackupPath)) {
                            @unlink($managedBackupPath);
                        }
                    }

                    // Craft never indexes folders that start with an underscore, so backups saved there stay out of Assets.
                    if ($filePath !== null && $this->_isIndexableFolder($folderPath)) {
                        try {
                            $session = $assetIndexer->createIndexingSession([$volume]);
                            $assetIndexer->indexFile($volume, $filePath, $session->id);
                            $assetIndexer->stopIndexingSession($session);
                        } catch (Exception $indexException) {
                            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'error', $filename, [
                                'message' => 'Saved originals backup, but failed to index it: ' . $indexException->getMessage(),
                                'path' => $filePath,
                            ]);
                        }
                    }
                } catch (Throwable $backupException) {
                    ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'error', $filename, [
                        'message' => 'Non-destructive originals backup failed: ' . $backupException->getMessage(),
                    ]);
                }
            }

            $outputMtime = filemtime($outputPath);

            if ($writeBackToVolume) {
                $this->_writeFileToVolume($volume, $asset->getPath(), $outputPath);
            } else {
                $this->_replaceLocalFile($outputPath, $path);
            }

            $newProperties = [
                'width' => (int)$image->getWidth(),
                'height' => (int)$image->getHeight(),
                'size' => (int)$outputSize,
            ];

            $asset->width = $newProperties['width'];
            $asset->height = $newProperties['height'];
            $asset->size = $newProperties['size'];
            $asset->dateModified = $outputMtime !== false ? new DateTime('@' . $outputMtime) : new DateTime();

            // Uploads clear transforms during Craft's normal relocation. Bulk operations need to do it here,
            // including deleting any stale remote transform-source cache that may have existed beforehand.
            if (!$isUploadOperation && $asset->id) {
                try {
                    Craft::$app->getImageTransforms()->deleteAllTransformData($asset);
                } catch (Throwable $e) {
                    Craft::warning('Unable to clear transforms after resizing asset: ' . $e->getMessage(), __METHOD__);
                }
            }

            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'success', $filename, ['prev' => $originalProperties, 'curr' => $newProperties]);

            return true;
        } catch (Throwable $e) {
            $message = $e->getMessage();

            if ($previous = $e->getPrevious()) {
                $message .= ' — ' . $previous->getMessage();
            }

            ImageResizer::$plugin->getLogs()->resizeLog($taskId, 'error', $filename, [
                'message' => $message,
                'path' => $path,
                'workingPath' => $workingPath,
            ]);

            return false;
        } finally {
            if ($createdWorkingCopy && is_file($workingPath)) {
                @unlink($workingPath);
            }

            if ($managedLocalPath && is_file($managedLocalPath)) {
                @unlink($managedLocalPath);
            }

            if ($outputPath && is_file($outputPath)) {
                @unlink($outputPath);
            }
        }
    }


    // Private Methods
    // =========================================================================
    /**
     * @param int|null $width
     * @param int|null $height
     */
    private function _resizeImage(Image $image, ?int $width = null, ?int $height = null): void
    {
        // Calculate the missing width/height for the asset - ensure aspect ratio is maintained
        $dimensions = ImageHelper::calculateMissingDimension($width, $height, $image->getWidth(), $image->getHeight());

        $image->resize($dimensions[0], $dimensions[1]);
    }

    /**
     * Read source dimensions without invoking the image decoder.
     *
     * @return array{int, int}|null
     */
    private function _sourceImageDimensions(string $path, string $extension): ?array
    {
        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            return null;
        }

        try {
            if (strtolower($extension) === 'svg') {
                $svg = stream_get_contents($stream, self::MAX_SVG_HEADER_BYTES);

                if (
                    $svg === false ||
                    !preg_match('/<svg\b/i', $svg, $svgMatch, PREG_OFFSET_CAPTURE) ||
                    ($svgTagEnd = strpos($svg, '>', $svgMatch[0][1])) === false
                ) {
                    return null;
                }

                $svgTag = substr($svg, $svgMatch[0][1], $svgTagEnd - $svgMatch[0][1] + 1);
                $dimensions = ImageHelper::parseSvgSize($svgTag);
            } else {
                $dimensions = ImageHelper::imageSizeByStream($stream);
            }
        } finally {
            fclose($stream);
        }

        if (!is_array($dimensions) || count($dimensions) < 2) {
            return null;
        }

        $width = (int)$dimensions[0];
        $height = (int)$dimensions[1];

        if ($width < 1 || $height < 1) {
            return null;
        }

        return [$width, $height];
    }

    /**
     * Whether a GIF holds more than one frame, read from its block structure without decoding it.
     * Malformed or truncated files report false and are left to the decoder as before.
     */
    private function _isAnimatedGif(string $path): bool
    {
        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            return false;
        }

        try {
            // Header and logical screen descriptor.
            $header = fread($stream, 13);

            if ($header === false || strlen($header) < 13 || !str_starts_with($header, 'GIF')) {
                return false;
            }

            $this->_skipGifColorTable($stream, ord($header[10]));

            $frames = 0;

            while (($introducer = fgetc($stream)) !== false) {
                if ($introducer === "\x2C") {
                    // Image descriptor, one per frame.
                    if (++$frames > 1) {
                        return true;
                    }

                    $descriptor = fread($stream, 9);

                    if ($descriptor === false || strlen($descriptor) < 9) {
                        return false;
                    }

                    $this->_skipGifColorTable($stream, ord($descriptor[8]));

                    // LZW minimum code size, followed by the image data sub-blocks.
                    fgetc($stream);
                } elseif ($introducer === "\x21") {
                    // Extension label, followed by the extension's sub-blocks.
                    fgetc($stream);
                } else {
                    // Trailer, or an unexpected byte in a malformed file.
                    return false;
                }

                if (!$this->_skipGifSubBlocks($stream)) {
                    return false;
                }
            }
        } finally {
            fclose($stream);
        }

        return false;
    }

    /**
     * Whether a WebP holds more than one animation frame, read from its RIFF chunks without decoding it.
     * Malformed or truncated files report false and are left to the decoder as before.
     */
    private function _isAnimatedWebp(string $path): bool
    {
        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            return false;
        }

        try {
            $header = fread($stream, 12);

            if ($header === false || strlen($header) < 12 || !str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WEBP') {
                return false;
            }

            $frames = 0;

            while (($chunk = fread($stream, 8)) !== false && strlen($chunk) === 8) {
                $size = unpack('V', substr($chunk, 4, 4))[1];

                // Each frame of an animation is stored in its own ANMF chunk.
                if (substr($chunk, 0, 4) === 'ANMF' && ++$frames > 1) {
                    return true;
                }

                // Chunk data is padded to an even length.
                if (fseek($stream, $size + ($size & 1), SEEK_CUR) !== 0) {
                    return false;
                }
            }
        } finally {
            fclose($stream);
        }

        return false;
    }

    /**
     * Skip the color table that follows a GIF descriptor when its packed flags declare one.
     */
    private function _skipGifColorTable($stream, int $flags): void
    {
        if ($flags & 0x80) {
            fseek($stream, 3 * (2 << ($flags & 0x07)), SEEK_CUR);
        }
    }

    /**
     * Skip a GIF sub-block chain, returning false if the file ends before its terminator.
     */
    private function _skipGifSubBlocks($stream): bool
    {
        while (($size = fgetc($stream)) !== false) {
            $size = ord($size);

            if ($size === 0) {
                return true;
            }

            fseek($stream, $size, SEEK_CUR);
        }

        return false;
    }

    /**
     * Download a volume file with a hard copy bound derived from the source byte limit.
     */
    private function _downloadFileWithinLimit(Volume $volume, string $uriPath, string $localPath, int $maxBytes): bool
    {
        $input = $volume->getFileStream($uriPath);
        $output = @fopen($localPath, 'wb');

        if ($output === false) {
            fclose($input);

            throw new Exception('Unable to open local image path for download.');
        }

        try {
            $copyLimit = $maxBytes >= PHP_INT_MAX ? PHP_INT_MAX : max(1, $maxBytes + 1);
            $bytes = stream_copy_to_stream($input, $output, $copyLimit);

            if ($bytes === false) {
                throw new Exception('Unable to download image for resize.');
            }

            return $bytes <= $maxBytes;
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * Whether Craft is configured to clean this upload before saving it to the volume.
     */
    private function _shouldSanitizeUploadBackup(Asset $asset): bool
    {
        if (
            $asset->propagating ||
            !in_array($asset->getScenario(), [Asset::SCENARIO_CREATE, Asset::SCENARIO_REPLACE], true)
        ) {
            return false;
        }

        return $asset->sanitizeOnUpload ?? (
            !Craft::$app->getRequest()->getIsCpRequest() ||
            Craft::$app->getConfig()->getGeneral()->sanitizeCpImageUploads
        );
    }

    private function _isInOriginalsFolder(Asset $asset, Settings $settings): bool
    {
        $originalsPath = $settings->getOriginalsFolderPath();

        if ($originalsPath === null) {
            return false;
        }

        // Uploads aren't in their folder yet
        if ($asset->newLocation) {
            [$folderId] = AssetsHelper::parseFileLocation($asset->newLocation);
        } else {
            $folderId = $asset->folderId;
        }

        $folder = $folderId ? Craft::$app->getAssets()->getFolderById((int)$folderId) : null;

        return $folder && str_starts_with((string)$folder->path, $originalsPath);
    }

    /**
     * Returns where to save an image's original, or `null` when it already has one.
     */
    private function _getOriginalFilePath(Volume $volume, Asset $asset, string $folderPath, string $filename, string $backupPath): ?string
    {
        $filePath = $folderPath . $filename;

        if (!$volume->fileExists($filePath)) {
            return $filePath;
        }

        if ($this->_isSameFile($volume, $filePath, $backupPath)) {
            return null;
        }

        // An image that's resized again is no longer the original, so keep the copy it already has. An upload is always
        // a new image, and when other images share the file name, the existing copy could belong to any of them.
        $isUpload = in_array($asset->getScenario(), [Asset::SCENARIO_CREATE, Asset::SCENARIO_REPLACE], true);

        if (!$isUpload && !$this->_hasSharedFilename($asset, $folderPath)) {
            return null;
        }

        // Name the copy after its contents, so saving the same image again finds the existing copy.
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $filePath = $folderPath . pathinfo($filename, PATHINFO_FILENAME) . '_' . substr(sha1_file($backupPath), 0, 12) . ($extension !== '' ? '.' . $extension : '');

        return $volume->fileExists($filePath) ? null : $filePath;
    }

    private function _isSameFile(Volume $volume, string $filePath, string $localPath): bool
    {
        // Comparing sizes first avoids downloading most files from remote volumes.
        if ($volume->getFileSize($filePath) !== filesize($localPath)) {
            return false;
        }

        $stream = $volume->getFileStream($filePath);

        try {
            $hash = hash_init('sha1');
            hash_update_stream($hash, $stream);

            return hash_final($hash) === sha1_file($localPath);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function _hasSharedFilename(Asset $asset, string $folderPath): bool
    {
        // Saved originals are assets too, and deleted images may have left their original behind.
        $folders = Craft::$app->getAssets()->findFolders(['volumeId' => $asset->getVolumeId(), 'path' => Db::escapeParam($folderPath)]);

        return Asset::find()
            ->volumeId($asset->getVolumeId())
            ->filename(Db::escapeParam($asset->getFilename()))
            ->id(['not', $asset->id])
            ->folderId($folders ? ['not', ...array_map(static fn(VolumeFolder $folder) => $folder->id, array_values($folders))] : null)
            ->site('*')
            ->status(null)
            ->trashed(null)
            ->exists();
    }

    /**
     * Whether Craft's asset indexer accepts files in this folder. It rejects any path with a segment
     * that starts with an underscore.
     */
    private function _isIndexableFolder(string $folderPath): bool
    {
        foreach (explode('/', trim($folderPath, '/')) as $segment) {
            if (str_starts_with($segment, '_')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replace a volume file with the contents of a local path.
     */
    private function _writeFileToVolume(Volume $volume, string $uriPath, string $localPath): void
    {
        $stream = @fopen($localPath, 'rb');

        if ($stream === false) {
            throw new Exception('Unable to open resized image for writing to volume.');
        }

        try {
            // Filesystem adapters replace the object as part of the write. Deleting first would leave
            // the asset missing if the replacement upload fails.
            $volume->writeFileFromStream($uriPath, $stream, []);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Create an encoder target beside the file it may replace, preserving rename atomicity.
     */
    private function _createSiblingTempPath(string $path, string $extension): string
    {
        $tempPath = @tempnam(dirname($path), '.image-resizer-');

        if ($tempPath === false) {
            throw new Exception('Unable to create a temporary image beside ' . $path);
        }

        $outputPath = $tempPath . '.' . $extension;

        if (!@rename($tempPath, $outputPath)) {
            @unlink($tempPath);

            throw new Exception('Unable to prepare a temporary image beside ' . $path);
        }

        return $outputPath;
    }

    /**
     * Replace a local file without exposing it to encoder failures or partial direct writes.
     */
    private function _replaceLocalFile(string $stagedPath, string $targetPath): void
    {
        $permissions = @fileperms($targetPath);

        if ($permissions !== false) {
            @chmod($stagedPath, $permissions & 0777);
        }

        // POSIX replaces an existing destination atomically. Some Windows filesystems reject that form,
        // so retain the original under a sibling name while retrying there.
        if (@rename($stagedPath, $targetPath)) {
            return;
        }

        $rollbackPath = @tempnam(dirname($targetPath), '.image-resizer-original-');

        if ($rollbackPath === false) {
            throw new Exception('Unable to prepare a safe local image replacement.');
        }

        @unlink($rollbackPath);

        if (!@rename($targetPath, $rollbackPath)) {
            throw new Exception('Unable to preserve the original image before replacement.');
        }

        if (@rename($stagedPath, $targetPath)) {
            @unlink($rollbackPath);

            return;
        }

        if (!@rename($rollbackPath, $targetPath)) {
            if (!@copy($rollbackPath, $targetPath)) {
                throw new Exception('Unable to replace the image or restore its original. The original remains at ' . $rollbackPath);
            }

            @unlink($rollbackPath);
        }

        throw new Exception('Unable to replace the image. Its original was restored.');
    }
}
