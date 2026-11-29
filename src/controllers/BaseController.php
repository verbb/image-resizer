<?php
namespace verbb\imageresizer\controllers;

use Craft;
use craft\base\Volume;
use craft\elements\Asset;
use craft\web\Controller;

use verbb\imageresizer\ImageResizer;
use verbb\imageresizer\jobs\ImageResize;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

class BaseController extends Controller
{
    // Constants
    // =========================================================================

    private const MAX_RESIZE_DIMENSION = 100000;


    // Public Methods
    // =========================================================================

    public function actionSettings()
    {
        $settings = ImageResizer::$plugin->getSettings();

        $sourceOptions = array();
        $folderOptions = array();

        /** @var Volume $source */
        foreach (Craft::$app->volumes->getAllVolumes() as $source) {
            $sourceOptions[] = array('label' => $source->name, 'value' => $source->id);
        }

        $assetTree = Craft::$app->assets->getFolderTreeByVolumeIds(Craft::$app->volumes->getAllVolumeIds());
        ImageResizer::$plugin->getService()->getAssetFolders($assetTree, $folderOptions);

        $this->renderTemplate('image-resizer/settings/index.html', array(
            'settings' => $settings,
            'folderOptions' => $folderOptions,
            'sourceOptions' => $sourceOptions,
        ));
    }

    /**
     * @return \yii\web\Response
     * @throws \yii\web\BadRequestHttpException
     */
    public function actionResizeElementAction(): \yii\web\Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireCpRequest();
        $this->requirePermission('imageResizer-resizeImage');

        $request = Craft::$app->getRequest();

        $assetIds = $request->getBodyParam('assetIds');
        $assetFolderId = $request->getBodyParam('assetFolderId');
        $bulkResize = $this->_getBooleanBodyParam('bulkResize', false);
        $imageWidth = $this->_getResizeDimension('imageWidth');
        $imageHeight = $this->_getResizeDimension('imageHeight');
        $taskId = $request->getBodyParam('taskId');

        if ($bulkResize) {
            if ($assetIds !== null) {
                throw new BadRequestHttpException('Asset IDs cannot be combined with a folder resize.');
            }

            // A missing folder ID would remove the folder filter and select every asset on the site.
            $assetFolderId = $this->_getPositiveInteger($assetFolderId, 'assetFolderId');
            $folder = Craft::$app->getAssets()->getFolderById($assetFolderId);

            if (!$folder || !$folder->volumeId) {
                throw new BadRequestHttpException('A valid asset folder is required.');
            }

            $assets = Asset::find()
                ->limit(null)
                ->folderId($folder->id)
                ->all();
        } else {
            if ($assetFolderId !== null) {
                throw new BadRequestHttpException('An asset folder requires a folder resize.');
            }

            $assetIds = $this->_getAssetIds($assetIds);
            $assetsById = Asset::find()
                ->id($assetIds)
                ->status(null)
                ->indexBy('id')
                ->all();

            if (count($assetsById) !== count($assetIds)) {
                throw new BadRequestHttpException('One or more selected assets could not be found.');
            }

            $assets = [];

            foreach ($assetIds as $assetId) {
                $assets[] = $assetsById[$assetId];
            }
        }

        if (!$assets) {
            throw new BadRequestHttpException('No assets were found for this resize.');
        }

        // Authorize the complete snapshot before queueing anything so mixed selections fail atomically.
        $assetIds = [];

        foreach ($assets as $asset) {
            $this->_requireReplacePermission($asset);

            $assetIds[] = (int)$asset->id;
        }

        Craft::$app->queue->push(new ImageResize([
            'description' => 'Resizing images',
            'taskId' => $taskId,
            'assetIds' => $assetIds,
            'imageWidth' => $imageWidth,
            'imageHeight' => $imageHeight,
        ]));

        return $this->asJson(array('success' => true));
    }

    /**
     * @return \yii\web\Response
     * @throws \yii\web\BadRequestHttpException
     */
    public function actionGetTaskSummary(): \yii\web\Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $taskId = Craft::$app->getRequest()->getParam('taskId');

        $result = ImageResizer::$plugin->logs->getLogsForTaskId($taskId);

        $summary = array(
            'success' => 0,
            'skipped' => 0,
            'error' => 0,
        );

        // Split the logs for this task into success/skipped/error
        foreach ($result as $entry) {
            $summary[$entry->result]++;
        }

        return $this->asJson(array('summary' => $summary));
    }


    // Private Methods
    // =========================================================================

    private function _getAssetIds($value): array
    {
        if (!is_array($value) || !$value) {
            throw new BadRequestHttpException('At least one asset must be selected.');
        }

        $assetIds = [];

        foreach ($value as $assetId) {
            $assetIds[] = $this->_getPositiveInteger($assetId, 'assetIds');
        }

        return array_values(array_unique($assetIds));
    }

    private function _getBooleanBodyParam(string $name, bool $default): bool
    {
        $value = Craft::$app->getRequest()->getBodyParam($name, $default);

        // Craft 3's `postActionRequest()` sends form-encoded data, so booleans arrive as "true" or "false".
        $boolean = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($boolean === null) {
            throw new BadRequestHttpException("The $name parameter must be a boolean.");
        }

        return $boolean;
    }

    private function _getPositiveInteger($value, string $name, ?int $maximum = null): int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value))) {
            throw new BadRequestHttpException("The $name parameter must be a positive integer.");
        }

        $options = ['min_range' => 1];

        if ($maximum !== null) {
            $options['max_range'] = $maximum;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => $options]);

        if ($integer === false) {
            throw new BadRequestHttpException("The $name parameter must be a positive integer.");
        }

        return $integer;
    }

    private function _getResizeDimension(string $name): int
    {
        $value = Craft::$app->getRequest()->getRequiredBodyParam($name);

        try {
            return $this->_getPositiveInteger($value, $name, self::MAX_RESIZE_DIMENSION);
        } catch (BadRequestHttpException $e) {
            throw new BadRequestHttpException("The $name parameter must be between 1 and " . self::MAX_RESIZE_DIMENSION . '.');
        }
    }

    /**
     * Resizing overwrites the original file, so mirror Craft's own checks for replacing an asset's file.
     * Craft 3 keeps these helpers protected on `AssetsController`, so they're inlined here.
     */
    private function _requireReplacePermission(Asset $asset)
    {
        if (!$asset->volumeId) {
            throw new BadRequestHttpException('Only assets in a volume can be resized.');
        }

        $userSession = Craft::$app->getUser();
        $volumeUid = $asset->getVolume()->uid;

        if (!$userSession->checkPermission("replaceFilesInVolume:$volumeUid")) {
            throw new ForbiddenHttpException('User is not permitted to perform this action.');
        }

        if ($asset->uploaderId != $userSession->getId() && !$userSession->checkPermission("replacePeerFilesInVolume:$volumeUid")) {
            throw new ForbiddenHttpException('User is not permitted to perform this action.');
        }
    }

}
