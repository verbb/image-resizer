<?php
namespace verbb\imageresizer\controllers;

use verbb\imageresizer\ImageResizer;
use verbb\imageresizer\jobs\ImageResize;
use verbb\imageresizer\models\Settings;

use Craft;
use craft\elements\Asset;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

class BaseController extends Controller
{
    // Constants
    // =========================================================================

    private const MAX_RESIZE_DIMENSION = 100000;


    // Properties
    // =========================================================================

    protected array|int|bool $allowAnonymous = ['clear-tasks'];


    // Public Methods
    // =========================================================================

    public function actionSettings(): Response
    {
        /* @var Settings $settings */
        $settings = ImageResizer::$plugin->getSettings();

        $sourceOptions = [];
        $folderOptions = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $source) {
            $sourceOptions[] = ['label' => $source->name, 'value' => $source->id];
        }

        $assetTree = Craft::$app->getAssets()->getFolderTreeByVolumeIds(Craft::$app->getVolumes()->getAllVolumeIds());
        ImageResizer::$plugin->getService()->getAssetFolders($assetTree, $folderOptions);

        return $this->renderTemplate('image-resizer/settings/index.html', [
            'settings' => $settings,
            'folderOptions' => $folderOptions,
            'sourceOptions' => $sourceOptions,
        ]);
    }

    /**
     * @throws BadRequestHttpException
     */
    public function actionResizeElementAction(): Response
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

            $assets = array_map(fn(int $assetId): Asset => $assetsById[$assetId], $assetIds);
        }

        if (!$assets) {
            throw new BadRequestHttpException('No assets were found for this resize.');
        }

        // Authorize the complete snapshot before queueing anything so mixed selections fail atomically.
        foreach ($assets as $asset) {
            $this->_requireReplacePermission($asset);
        }

        $assetIds = array_map(fn(Asset $asset): int => (int)$asset->id, $assets);

        Craft::$app->getQueue()->push(new ImageResize([
            'description' => 'Resizing images',
            'taskId' => $taskId,
            'assetIds' => $assetIds,
            'imageWidth' => $imageWidth,
            'imageHeight' => $imageHeight,
        ]));

        return $this->asJson(['success' => true]);
    }

    /**
     * @throws BadRequestHttpException
     */
    public function actionGetTaskSummary(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $taskId = $request->getParam('taskId');

        $result = ImageResizer::$plugin->getLogs()->getLogsForTaskId($taskId);

        $summary = [
            'success' => 0,
            'skipped' => 0,
            'error' => 0,
        ];

        // Split the logs for this task into success/skipped/error
        foreach ($result as $entry) {
            $summary[$entry->result]++;
        }

        return $this->asJson(['summary' => $summary]);
    }


    // Private Methods
    // =========================================================================

    private function _getAssetIds(mixed $value): array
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

        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1') {
            return true;
        }

        if ($value === 0 || $value === '0') {
            return false;
        }

        throw new BadRequestHttpException("The $name parameter must be a boolean.");
    }

    private function _getPositiveInteger(mixed $value, string $name, ?int $maximum = null): int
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
        } catch (BadRequestHttpException) {
            throw new BadRequestHttpException("The $name parameter must be between 1 and " . self::MAX_RESIZE_DIMENSION . '.');
        }
    }

    /**
     * Resizing overwrites the original file, so mirror Craft's own checks for replacing an asset's file.
     * Craft's `AssetsControllerTrait` helpers only arrived in Craft 4.5, so they're inlined here.
     */
    private function _requireReplacePermission(Asset $asset): void
    {
        if (!$asset->volumeId) {
            throw new BadRequestHttpException('Only assets in a volume can be resized.');
        }

        $userSession = Craft::$app->getUser();
        $volumeUid = $asset->getVolume()->uid;

        if (!$userSession->checkPermission("replaceFiles:$volumeUid")) {
            throw new ForbiddenHttpException('User is not permitted to perform this action.');
        }

        if ($asset->uploaderId != $userSession->getId() && !$userSession->checkPermission("replacePeerFiles:$volumeUid")) {
            throw new ForbiddenHttpException('User is not permitted to perform this action.');
        }
    }

}
