<?php
namespace verbb\imageresizer\models;

use Craft;
use craft\base\Model;

class Settings extends Model
{
    // Properties
    // =========================================================================

    public bool $useGlobalSettings = true;
    public bool $enabled = true;
    public ?int $imageWidth = 2048;
    public ?int $imageHeight = 2048;
    public int $imageQuality = 100;
    public int $maxSourceFileSize = 104857600;
    public int $maxSourceDimension = 25000;
    public int $maxSourcePixels = 50000000;
    public array $assetSourceSettings = [];
    public bool $skipLarger = true;
    public bool $nonDestructiveResize = false;
    public string $originalsFolder = 'originals';
    public bool $nonDestructiveCrop = false;


    // Public Methods
    // =========================================================================

    public function rules(): array
    {
        return [
            [['maxSourceFileSize', 'maxSourceDimension', 'maxSourcePixels'], 'integer', 'min' => 1],
            [['originalsFolder'], 'validateOriginalsFolder', 'skipOnEmpty' => false],
        ];
    }

    public function validateOriginalsFolder(string $attribute): void
    {
        if ($this->getOriginalsFolderPath() === null) {
            $this->addError($attribute, Craft::t('image-resizer', 'Enter a folder path inside the volume, such as “_originals”, without “..” or a leading slash.'));
        }
    }

    /**
     * Returns the originals folder as a volume-relative path with a trailing slash, or `null` when the
     * value isn't a safe folder path inside the volume. Values from `config/image-resizer.php` skip model
     * validation, so resizing relies on this check as well.
     */
    public function getOriginalsFolderPath(): ?string
    {
        $folder = trim($this->originalsFolder);

        if ($folder === '' || str_starts_with($folder, '/')) {
            return null;
        }

        $folder = rtrim($folder, '/');

        foreach (explode('/', $folder) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/[\\\\:*?"<>|\x00-\x1F]/', $segment)) {
                return null;
            }
        }

        return $folder . '/';
    }

}
