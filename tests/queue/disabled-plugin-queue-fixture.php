<?php

// Run only against a disposable Craft site, where Image Resizer is installed from this checkout:
// VERBB_IMAGE_RESIZER_TEST_APP=/path/to/disposable/craft php tests/queue/disabled-plugin-queue-fixture.php
// Database changes are rolled back and files are only written to a temporary folder.
use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use verbb\imageresizer\ImageResizer;
use verbb\imageresizer\jobs\ImageResize;

$appPath = getenv('VERBB_IMAGE_RESIZER_TEST_APP');

if (!$appPath || !is_file($appPath . '/bootstrap.php')) {
    throw new RuntimeException('Set VERBB_IMAGE_RESIZER_TEST_APP to a disposable Craft 5 application.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$root = sys_get_temp_dir() . '/image-resizer-queue-' . bin2hex(random_bytes(6));
$failures = 0;

function check(bool $condition, string $description): void
{
    global $failures;

    echo ($condition ? 'PASS' : 'FAIL') . " $description\n";
    $failures += $condition ? 0 : 1;
}

// Craft doesn’t load a disabled plugin, so it has no instance or translations.
function whileDisabled(callable $callback): mixed
{
    $plugin = ImageResizer::$plugin;
    $i18n = Craft::$app->getI18n();
    $translations = $i18n->translations['image-resizer'];

    ImageResizer::$plugin = null;
    unset($i18n->translations['image-resizer']);

    try {
        return $callback();
    } catch (Throwable $e) {
        return $e->getMessage();
    } finally {
        ImageResizer::$plugin = $plugin;
        $i18n->translations['image-resizer'] = $translations;
    }
}

FileHelper::createDirectory($root . '/files');
$app->getProjectConfig()->writeYamlAutomatically = false;
$settings = ImageResizer::$plugin->getSettings();
$settings->enabled = false;
$transaction = $app->getDb()->beginTransaction();

try {
    $handle = 'queue' . bin2hex(random_bytes(4));
    $filesystem = new Local(['name' => $handle, 'handle' => $handle, 'path' => $root . '/files', 'hasUrls' => false]);
    $volume = new Volume(['name' => $handle, 'handle' => $handle, 'fsHandle' => $handle]);

    if (!$app->getFs()->saveFilesystem($filesystem) || !$app->getVolumes()->saveVolume($volume)) {
        throw new RuntimeException('Unable to save the volume.');
    }

    $image = imagecreatetruecolor(1200, 900);
    imagejpeg($image, $root . '/photo.jpg');
    $asset = new Asset([
        'volumeId' => $volume->id,
        'newFolderId' => $app->getAssets()->getRootFolderByVolumeId($volume->id)->id,
        'tempFilePath' => $root . '/photo.jpg',
        'filename' => 'photo.jpg',
    ]);
    $asset->setScenario(Asset::SCENARIO_CREATE);

    if (!$app->getElements()->saveElement($asset)) {
        throw new RuntimeException('Unable to save the image: ' . json_encode($asset->getErrors()));
    }

    $width = fn(): int => getimagesize($root . '/files/photo.jpg')[0];
    $queue = $app->getQueue();
    $job = new ImageResize(['taskId' => 'disabled-plugin-queue', 'assetIds' => [$asset->id], 'imageWidth' => 300, 'imageHeight' => 300]);
    $id = $queue->push($job);

    check($job->getDescription() === 'Resizing images', 'the job keeps its name while Image Resizer is enabled');
    check(whileDisabled(fn() => $queue->getJobDetails($id)['job']->getDescription()) === 'Resizing images', 'Craft can name a waiting job while Image Resizer is disabled');
    // An error while Craft names the job is thrown from here, and ends the whole run.
    check(whileDisabled(fn() => $queue->executeJob($id)) === true, 'a waiting job doesn’t stop the queue while Image Resizer is disabled');
    check($queue->isFailed($id), 'the job is kept as failed, so it can be retried');
    check($width() === 1200, 'the image isn’t resized while Image Resizer is disabled');

    $queue->retry($id);
    $queue->executeJob($id);
    check($width() === 300, 'retrying the job resizes the image once Image Resizer is enabled');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }

    FileHelper::removeDirectory($root);
}

echo $failures ? "$failures failed\n" : "All passed\n";
exit($failures ? 1 : 0);
