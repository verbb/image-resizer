<?php
namespace verbb\imageresizer\controllers;

use verbb\imageresizer\ImageResizer;
use verbb\imageresizer\models\Settings;

use Craft;
use craft\helpers\Cp;
use craft\web\Controller;

use yii\web\Response;

use verbb\base\controllers\SettingsController as BaseSettingsController;

class SettingsController extends BaseSettingsController
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        // Verbb Base requires admin changes for every settings action. Viewing only needs an admin, so the
        // settings can be shown read-only where admin changes are disallowed. Saving keeps Verbb Base's check.
        if ($action->id !== 'index') {
            return parent::beforeAction($action);
        }

        if (!Controller::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requireAdmin(false);

        return true;
    }

    public function actionIndex(): Response
    {
        /* @var Settings $settings */
        $settings = ImageResizer::$plugin->getSettings();
        $readOnly = !Craft::$app->getConfig()->getGeneral()->allowAdminChanges;

        $sourceOptions = [];
        $folderOptions = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $source) {
            $sourceOptions[] = ['label' => $source->name, 'value' => $source->id];
        }

        $assetTree = ImageResizer::$plugin->getService()->getAssetFolderTree(Craft::$app->getVolumes()->getAllVolumeIds());
        ImageResizer::$plugin->getService()->getAssetFolders($assetTree, $folderOptions);

        // Craft 5.6 added the read-only notice. Earlier releases show the disabled settings without it.
        $readOnlyNotice = $readOnly && method_exists(Cp::class, 'readOnlyNoticeHtml') ? Cp::readOnlyNoticeHtml() : null;

        return $this->renderTemplate('image-resizer/settings', [
            'settings' => $settings,
            'selectedTab' => Craft::$app->getRequest()->getSegment(3) ?: 'general',
            'folderOptions' => $folderOptions,
            'sourceOptions' => $sourceOptions,
            'readOnly' => $readOnly,
            'readOnlyNotice' => $readOnlyNotice,
        ]);
    }
}
