<?php
namespace verbb\imageresizer\elementactions;

use verbb\imageresizer\web\assets\cp\ImageResizerAsset;
use verbb\imageresizer\ImageResizer;
use verbb\imageresizer\models\Settings;

use Craft;
use craft\base\ElementAction;
use craft\helpers\Json;

use yii\base\InvalidConfigException;

class ResizeImage extends ElementAction
{
    // Public Methods
    // =========================================================================

    public function getTriggerLabel(): string
    {
        return Craft::t('image-resizer', 'Resize image');
    }

    /**
     * @throws InvalidConfigException
     */
    public function getTriggerHtml(): ?string
    {
        /* @var Settings $settings */
        $settings = ImageResizer::$plugin->getSettings();

        // With per-volume settings there's no single limit to show, so the modal starts blank and each image uses its own volume's settings.
        // Otherwise a blank or 0 limit shows as 0, which the modal also accepts as "no limit".
        $imageWidth = $settings->useGlobalSettings ? (int)$settings->imageWidth : '';
        $imageHeight = $settings->useGlobalSettings ? (int)$settings->imageHeight : '';
        $type = Json::encode(static::class);
        $user = Craft::$app->getUser();

        // The logs page also needs plugin access, so only link to it when the user can open it.
        $canViewLogs = Json::encode($user->checkPermission('accessPlugin-' . ImageResizer::$plugin->id) && $user->checkPermission('imageResizer-viewLogs'));

        Craft::$app->getView()->registerAssetBundle(ImageResizerAsset::class);

        Craft::$app->getView()->registerJs('new Craft.ImageResizer.ResizeElementAction(' .
            '"' . $imageWidth . '", ' .
            '"' . $imageHeight . '", '
            . $type . ', '
            . $canViewLogs .
            ');');

        return null;
    }
}
