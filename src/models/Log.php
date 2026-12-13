<?php
namespace verbb\imageresizer\models;

use Craft;
use craft\base\Model;

use DateTime;

class Log extends Model
{
    // Properties
    // =========================================================================

    public ?DateTime $dateTime = null;
    public ?string $taskId = null;
    public ?string $handle = null;
    public ?string $filename = null;
    public mixed $data = null;
    public ?string $message = null;


    // Public Methods
    // =========================================================================

    public function getResult(): string
    {
        $parts = explode('-', $this->handle);

        return $parts[0] ?? 'error';
    }

    public function getDescription(): string
    {
        return match ($this->handle) {
            'success' => Craft::t('image-resizer', 'Resized successfully.'),
            'skipped-animated-gif' => Craft::t('image-resizer', 'Animated GIFs are not resized.'),
            'skipped-animated-webp' => Craft::t('image-resizer', 'Animated WebP images are not resized.'),
            'skipped-original' => Craft::t('image-resizer', 'Images in the Originals Folder are not resized.'),
            'skipped-gif-disabled' => Craft::t('image-resizer', 'GIFs are not resized while the transformGifs config setting is disabled.'),
            'skipped-larger-result' => Craft::t('image-resizer', 'Resizing would result in a larger file size.'),
            'skipped-non-image' => Craft::t('image-resizer', 'Image cannot be resized (not manipulatable).'),
            'skipped-source-limits' => Craft::t('image-resizer', 'Image exceeds the configured source safety limits.'),
            'skipped-source-unverified' => Craft::t('image-resizer', 'Image dimensions could not be safely determined.'),
            'skipped-under-limits' => Craft::t('image-resizer', 'Image already under maximum width/height.'),
            'skipped-no-volume' => Craft::t('image-resizer', 'Volume not found.'),
            'skipped-no-volume-type' => Craft::t('image-resizer', 'Source type not found.'),
            'skipped-volume-disabled' => Craft::t('image-resizer', 'Volume not enabled to auto-resize on upload.'),
            'error' => Craft::t('image-resizer', 'Error.'),
            default => $this->message,
        };
    }
}
