<?php

// Run only against a disposable Craft site, where Image Resizer is installed from this checkout:
// VERBB_IMAGE_RESIZER_TEST_APP=/path/to/disposable/craft php tests/originals/originals-fixture.php
// Database changes are rolled back and files are only written to a temporary folder.
use craft\base\Fs;
use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use craft\models\VolumeFolder;
use verbb\imageresizer\ImageResizer;

$appPath = getenv('VERBB_IMAGE_RESIZER_TEST_APP');

if (!$appPath || !is_file($appPath . '/bootstrap.php')) {
    throw new RuntimeException('Set VERBB_IMAGE_RESIZER_TEST_APP to a disposable Craft 5 application.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$root = sys_get_temp_dir() . '/image-resizer-originals-' . bin2hex(random_bytes(6));
$failures = 0;

function check(bool $condition, string $description): void
{
    global $failures;

    echo ($condition ? 'PASS' : 'FAIL') . " $description\n";
    $failures += $condition ? 0 : 1;
}

// Stands in for a remote filesystem, so images are downloaded and written back rather than changed in place.
function remoteFsClass(): string
{
    $class = get_class(new class extends Fs {
        public string $path = '';
        private ?Local $_local = null;

        public static function displayName(): string
        {
            return 'Remote';
        }

        private function _local(): Local
        {
            return $this->_local ??= new Local(['path' => $this->path]);
        }

        public function getFileList(string $directory = '', bool $recursive = true): Generator
        {
            return $this->_local()->getFileList($directory, $recursive);
        }

        public function getFileSize(string $uri): int
        {
            return $this->_local()->getFileSize($uri);
        }

        public function getDateModified(string $uri): int
        {
            return $this->_local()->getDateModified($uri);
        }

        public function write(string $path, string $contents, array $config = []): void
        {
            $this->_local()->write($path, $contents, $config);
        }

        public function read(string $path): string
        {
            return $this->_local()->read($path);
        }

        public function writeFileFromStream(string $path, $stream, array $config = []): void
        {
            $this->_local()->writeFileFromStream($path, $stream, $config);
        }

        public function fileExists(string $path): bool
        {
            return $this->_local()->fileExists($path);
        }

        public function deleteFile(string $path): void
        {
            $this->_local()->deleteFile($path);
        }

        public function renameFile(string $path, string $newPath, array $config = []): void
        {
            $this->_local()->renameFile($path, $newPath);
        }

        public function copyFile(string $path, string $newPath, array $config = []): void
        {
            $this->_local()->copyFile($path, $newPath);
        }

        public function getFileStream(string $uriPath)
        {
            return $this->_local()->getFileStream($uriPath);
        }

        public function directoryExists(string $path): bool
        {
            return $this->_local()->directoryExists($path);
        }

        public function createDirectory(string $path, array $config = []): void
        {
            $this->_local()->createDirectory($path, $config);
        }

        public function deleteDirectory(string $path): void
        {
            $this->_local()->deleteDirectory($path);
        }

        public function renameDirectory(string $path, string $newName): void
        {
            $this->_local()->renameDirectory($path, $newName);
        }
    });

    return $class;
}

function createVolume(string $path, string $subpath = '', string $type = Local::class): Volume
{
    $handle = 'originals' . bin2hex(random_bytes(4));
    FileHelper::createDirectory($path);

    $fs = Craft::$app->getFs()->createFilesystem(['type' => $type, 'name' => $handle, 'handle' => $handle, 'settings' => ['path' => $path]]);

    if (!Craft::$app->getFs()->saveFilesystem($fs)) {
        throw new RuntimeException('Fixture filesystem should save: ' . json_encode($fs->getErrors()));
    }

    $volume = new Volume(['name' => $handle, 'handle' => $handle, 'fsHandle' => $handle, 'subpath' => $subpath]);

    if (!Craft::$app->getVolumes()->saveVolume($volume)) {
        throw new RuntimeException('Fixture volume should save: ' . json_encode($volume->getErrors()));
    }

    return $volume;
}

function folder(Volume $volume, string $path = ''): VolumeFolder
{
    return $path === '' ?
        Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id) :
        Craft::$app->getAssets()->ensureFolderByFullPathAndVolume($path, $volume, false);
}

// Each image is a solid colour, so a copy can be matched to the image it came from.
function createImage(string $colour, int $width = 1200, int $height = 800): string
{
    $path = tempnam(sys_get_temp_dir(), 'image') . '.png';
    $image = imagecreatetruecolor($width, $height);
    [$red, $green, $blue] = sscanf($colour, '%02x%02x%02x');
    imagefill($image, 0, 0, imagecolorallocate($image, $red, $green, $blue));

    // Noise keeps the resized file smaller than the source, so it isn't skipped for being larger.
    mt_srand(crc32($colour));

    for ($i = 0; $i < 20000; $i++) {
        imagesetpixel($image, mt_rand(20, $width - 1), mt_rand(20, $height - 1), mt_rand(0, 0xffffff));
    }

    imagepng($image, $path);

    return $path;
}

function upload(Volume $volume, string $folderPath, string $filename, string $source): Asset
{
    $asset = new Asset();
    $asset->tempFilePath = $source;
    $asset->setFilename($filename);
    $asset->newFolderId = folder($volume, $folderPath)->id;
    $asset->setVolumeId($volume->id);
    $asset->avoidFilenameConflicts = true;
    $asset->setScenario(Asset::SCENARIO_CREATE);

    if (!Craft::$app->getElements()->saveElement($asset)) {
        throw new RuntimeException("Fixture upload should save: $filename " . json_encode($asset->getErrors()));
    }

    return $asset;
}

function bulkResize(Volume $volume): void
{
    ob_start();
    Craft::$app->runAction('image-resizer/resize/bulk', ['volume' => $volume->handle, 'interactive' => false]);
    ob_end_clean();
}

// Lists the images in a folder as `colour widthxheight`, so the result doesn't depend on file names.
function images(string $path): array
{
    $images = [];

    foreach (is_dir($path) ? glob($path . '/*.png') : [] as $file) {
        $image = imagecreatefrompng($file);
        $images[] = sprintf('%06x %dx%d', imagecolorat($image, 2, 2), imagesx($image), imagesy($image));
    }

    sort($images);

    return $images;
}

function settings(array $values): void
{
    ImageResizer::$plugin->getSettings()->setAttributes($values, false);
}

$transaction = $app->getDb()->beginTransaction();

// Project config changes only need to last for this process.
$app->getProjectConfig()->writeYamlAutomatically = false;
$defaults = ['enabled' => true, 'useGlobalSettings' => true, 'imageWidth' => 600, 'imageHeight' => 600, 'skipLarger' => false, 'nonDestructiveResize' => true];

try {
    $setups = [
        ['originals', '', Local::class],
        ['_backups/originals', 'site', Local::class],
        ['originals', 'site', remoteFsClass()],
    ];

    foreach ($setups as $setup => [$originals, $subpath, $fsType]) {
        settings($defaults + ['originalsFolder' => $originals]);

        $case = 0;
        $start = function() use ($root, $setup, $originals, $subpath, $fsType, &$case): array {
            $path = $root . '/' . $setup . '/' . ++$case;
            $volumePath = $path . ($subpath ? '/' . $subpath : '');

            return [createVolume($path, $subpath, $fsType), $volumePath, $volumePath . '/' . $originals];
        };

        echo "-- $originals" . ($fsType === Local::class ? '' : ' on a remote filesystem') . "\n";

        // Uploads
        [$volume, $path, $copies] = $start();
        upload($volume, 'photos', 'same.png', createImage('aa0000'));
        upload($volume, 'team', 'same.png', createImage('00aa00'));
        check(images($copies) === ['00aa00 1200x800', 'aa0000 1200x800'], 'uploading images with the same name to two folders keeps both originals');
        check(is_file($copies . '/same.png') && images($path . '/photos') === ['aa0000 600x400'], 'the first original keeps its file name');
        upload($volume, 'news', 'same.png', createImage('00aa00'));
        check(count(images($copies)) === 2, 'uploading an image that already has an original doesn’t save another copy');

        [$volume, $path, $copies] = $start();
        $asset = upload($volume, 'photos', 'same.png', createImage('aa0000'));
        $app->getAssets()->replaceAssetFile($asset, createImage('00aa00'), 'same.png');
        check(images($copies) === ['00aa00 1200x800', 'aa0000 1200x800'], 'replacing an image with another of the same name keeps both originals');
        check(images($path . '/photos') === ['00aa00 600x400'], 'the replacement is resized');

        // Resizing existing images
        [$volume, $path, $copies] = $start();
        settings(['enabled' => false]);
        upload($volume, 'photos', 'same.png', createImage('aa0000'));
        upload($volume, 'team', 'same.png', createImage('00aa00'));
        upload($volume, '', 'other.png', createImage('0000aa'));
        settings(['enabled' => true]);
        bulkResize($volume);
        $expected = ['0000aa 1200x800', '00aa00 1200x800', 'aa0000 1200x800'];
        check(images($copies) === $expected, 'bulk resizing images with the same name keeps every original');
        bulkResize($volume);
        check(images($copies) === $expected, 'bulk resizing the volume again leaves the originals at full size');
        check(images($path . '/photos') === ['aa0000 600x400'] && images($path) === ['0000aa 600x400'], 'the images themselves are resized');

        [$volume, $path, $copies] = $start();
        upload($volume, 'photos', 'only.png', createImage('aa0000'));
        settings(['imageWidth' => 300]);
        bulkResize($volume);
        settings(['imageWidth' => 600]);
        check(images($path . '/photos') === ['aa0000 300x200'], 'an image can be resized again');
        check(images($copies) === ['aa0000 1200x800'], 'resizing an image again keeps only its original');
    }

    // The originals folder is only special while originals are being saved.
    settings($defaults + ['originalsFolder' => 'originals']);
    $volume = createVolume($root . '/inside');
    upload($volume, 'originals', 'inside.png', createImage('aa0000'));
    check(images($root . '/inside/originals') === ['aa0000 1200x800'], 'an image uploaded to the originals folder isn’t resized');
    upload($volume, 'originals-new', 'inside.png', createImage('00aa00'));
    check(images($root . '/inside/originals-new') === ['00aa00 600x400'], 'a folder with a similar name is resized');
    settings(['nonDestructiveResize' => false]);
    bulkResize($volume);
    check(images($root . '/inside/originals') === ['00aa00 600x400', 'aa0000 600x400'], 'the folder is resized like any other when originals aren’t being saved');
} finally {
    $transaction->rollBack();
    FileHelper::removeDirectory($root);
}

echo $failures ? "\n$failures failed\n" : "\nImage Resizer originals fixture passed.\n";
exit($failures ? 1 : 0);
