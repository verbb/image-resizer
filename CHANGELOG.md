# Changelog

## Unreleased

### Fixed
- Fixed a waiting “Resizing images” job stopping the rest of Craft’s queue while Image Resizer is disabled. The job now fails instead, and can be retried from the queue manager once Image Resizer is enabled again.
- Fixed code that’s deprecated in PHP 8.4 and later.

## 4.1.2 - 2026-12-28

### Changed
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

## 4.1.1 - 2026-12-19

### Fixed
- Fixed originals not being saved for images with the same file name as another image in the volume, when `nonDestructiveResize` is on. The extra original is saved with a short code added to its file name.
- Fixed bulk resizing a volume also resizing the saved originals, when `nonDestructiveResize` is on.

## 4.1.0 - 2026-12-11

### Added
- Added read-only plugin settings for admins when `allowAdminChanges` is disabled, including access to Resize Bulk. ([#90](https://github.com/verbb/image-resizer/issues/90), [#57](https://github.com/verbb/image-resizer/issues/57))
- Added an “Include subfolders” option when bulk resizing a folder, to resize images in all of its subfolders as well. ([#84](https://github.com/verbb/image-resizer/issues/84))
- Added the “Originals Folder” setting (`originalsFolder`) to choose where non-destructive resizing saves original images. Folders that start with an underscore, such as `_originals`, stay out of Assets. ([#61](https://github.com/verbb/image-resizer/issues/61))
- Added the ability to leave the image width or height blank for no limit in that dimension, so long images can be limited by width alone. Per-volume settings use `0` for no limit, as a blank value still uses the all-volume setting. ([#56](https://github.com/verbb/image-resizer/issues/56))
- Added support for entering `0` as the width or height when resizing images on demand, for no limit in that dimension. ([#56](https://github.com/verbb/image-resizer/issues/56))

### Changed
- A width or height of `0` now means no limit in that dimension. Before, a volume set to `0` used the all-volume limit, and an all-volume width or height saved as `0` or blank stopped uploads being resized while still re-saving them. Check any volume or global setting of `0` after updating. ([#56](https://github.com/verbb/image-resizer/issues/56))

### Fixed
- Fixed animated GIFs being resized, which could fail the upload or drop the animation. Animated GIFs are now skipped. ([#86](https://github.com/verbb/image-resizer/issues/86))
- Fixed GIFs being resized when Craft’s `transformGifs` config setting is disabled. ([#86](https://github.com/verbb/image-resizer/issues/86))
- Fixed animated WebP images being resized, which could fail the upload or drop the animation. Animated WebP images are now skipped.
- Fixed the “Resize image” element action and bulk resizing using the all-volume width and height instead of each volume’s own settings. ([#72](https://github.com/verbb/image-resizer/issues/72))
- Fixed people who aren’t admins being unable to open the resize logs, even with the “View all resize logs” permission. Give them the new “Access Image Resizer” permission as well.
- Fixed the Logs page showing a Settings tab to people who aren’t admins.
- Fixed the resize summary sometimes showing the wrong counts, or showing twice, when the queue had other jobs or a resize took a while.

## 4.0.21 - 2026-11-24

### Added
- Added an empty state to the Logs page, with a link to bulk resizing for admins.
- Added an empty state to the General Settings and Resize Bulk settings when there are no asset volumes, with a link to add one.

### Changed
- The Logs page now hides “Clear logs” when there are no log entries.

## 4.0.20 - 2026-11-01

### Fixed
- Fixed the per-volume “Quality” setting not being used when resizing images.

## 4.0.19 - 2026-10-22

### Changed
- Updated the frontend build toolchain to Vite 8.3.4.

## 4.0.18 - 2026-10-17

### Fixed
- Fixed the “Resize on upload” setting appearing enabled after saving when disabled for an individual volume.

## 4.0.17 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

## 4.0.16 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 4.0.15 - 2026-10-05

### Fixed
- Fixed a medium-severity denial-of-service vulnerability affecting source image decoding.
- Fixed a low-severity denial-of-service vulnerability affecting resize log retention and reading.

## 4.0.14 - 2026-10-02

### Added
- Added dedicated permissions for viewing and clearing resize logs.

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed a low-severity authorization vulnerability affecting resize logs.

## 4.0.13 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed a high-severity authorization vulnerability. ([GHSA-fw3m-w98j-3hg6](https://github.com/verbb/image-resizer/security/advisories/GHSA-fw3m-w98j-3hg6))
- Fixed a medium-severity authorization vulnerability affecting resize logs and task summaries.
- Fixed a medium-severity image sanitization vulnerability.
- Fixed local and remote resize persistence so skipped or failed resizes preserve originals and configured volume subpaths are honored.
- Fixed replacing an asset with a different file type using the previous file's extension, which could skip image resizing or write image data to a non-image file. ([#96](https://github.com/verbb/image-resizer/issues/96))

## 4.0.12 - 2026-09-23

### Fixed
- Fix saving one settings page resetting settings on the other pages.

## 4.0.11 - 2026-09-20

### Fixed
- Fixed the Resize Bulk settings page returning a 404 error. ([#95](https://github.com/verbb/image-resizer/issues/95))
- Fixed Bulk Resize buttons not opening the resize modal. ([#95](https://github.com/verbb/image-resizer/issues/95))

## 4.0.10 - 2026-09-14

### Changed
- Updated documentation for clearer, more consistent guidance.

## 4.0.9 - 2026-09-13

### Changed
- Normalize plugin settings.

## 4.0.8 - 2026-09-04

### Fixed
- Fix asset uploads failing on Craft Cloud with `stream_copy_to_stream(): Argument #2 ($to) must be of type resource, false given` when resizing on upload. #94.
- Fix `nonDestructiveResize` leaving uploaded images at their original dimensions when saving/indexing the `originals/` backup threw an error (the resize was aborted after the copy had already succeeded).
- Only create the `originals/` backup when an image actually exceeds the configured max width/height.

## 4.0.7 - 2026-08-20

### Fixed
- Fix remote-volume resizes logging `prev.size` as `false` (missing `clearstatcache` after download), which caused a division-by-zero on the logs page. #93.
- Fix resize-on-upload being skipped as “not manipulatable” when the temp file path lacks a real image extension (e.g. Craft Cloud / remote filesystem workflows). #89.

## 4.0.6 - 2026-03-24

### Fixed
- Fix `getImageTransformSourcePath` handling based on asset propagation.
- Fix order of operations check for create/replace asset scenarios.

## 4.0.5 - 2026-03-15

### Fixed
- Fix resizing ocurring on non create/replace asset scenarios.

## 4.0.4 - 2025-07-18

### Changed
- Remove `lsolesen/pel` dependency.

## 4.0.3 - 2025-03-04

### Added
- Add `image-resizer/resize/bulk` console command.

## 4.0.2 - 2025-02-05

### Fixed
- Fix an error when bulk-resizing images.

## 4.0.1 - 2024-07-24

### Added
- Add “Manage Resize for All Volumes” plugin setting and re-organise Resize settings template to better differentiate between all-volume and volume-specific settings

### Changed
- Update English translations.

### Fixed
- Fix images not being resized when volume-specific settings weren’t set

## 4.0.0 - 2024-05-13

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

## 3.0.14 - 2025-07-18

### Changed
- Remove `lsolesen/pel` dependency.

## 3.0.13 - 2025-03-04

### Added
- Add `image-resizer/resize/bulk` console command.

## 3.0.12 - 2024-07-24

### Added
- Add “Manage Resize for All Volumes” plugin setting and re-organise Resize settings template to better differentiate between all-volume and volume-specific settings

### Changed
- Update English translations.

### Fixed
- Fix images not being resized when volume-specific settings weren’t set

## 3.0.11 - 2024-01-30

### Fixed
- Fix bulk resize not working for non-local filesystems.
- Fix an error when uploading an asset in some instances.
- Fix bulk resize volume name formatting.
- Fix asset volume-specific settings not being properly set.

## 3.0.10 - 2024-01-23

### Fixed
- Fix an error when downloading temporary files for remote volumes when images exist within a subfolder.

## 3.0.9 - 2023-12-14

### Fixed
- Fix file size estimate checks to rely on real file sizes.

## 3.0.8 - 2023-10-10

### Changed
- Improve performance when resizing images and larger-than checks.

### Fixed
- Fix an error when trying to process remote-filesystem assets.
- Fix filesize estimation to detect resulting larger images not being correct.

## 3.0.7 - 2023-08-17

### Fixed
- Fix an issue when using with Servd Assets.

## 3.0.6 - 2023-05-08

### Fixed
- Fix an error when uploading assets.

## 3.0.5 - 2023-05-02

### Changed
- Only admins are now allowed to access plugin settings.

### Fixed
- Fix an error when fetching asset source settings.

## 3.0.4 - 2022-11-08

### Fixed
- Fix an error introduced in 3.0.3.

## 3.0.3 - 2022-10-29

### Fixed
- Fix an error when asset-indexing resized images.

## 3.0.2 - 2022-09-16

### Fixed
- Fix bulk resize actions not working correctly.

## 3.0.1 - 2022-07-15

### Added
- Add translations.

### Changed
- Replace deprecated `Craft.postActionRequest()` for JS.

### Fixed
- Fix an error with `ImageHelper` class. (thanks @nicolaskrebs).

## 3.0.0 - 2022-07-10

### Added
- Add checks for registering events for performance.

### Changed
- Now requires PHP `8.0.2+`.
- Now requires Craft `4.0.0+`.
- Rename service classes.
- Rename base plugin methods.

## 2.2.2 - 2023-10-10

### Fixed
- Fix an error when trying to process remote-filesystem assets.
- Fix filesize estimation to detect resulting larger images not being correct.

## 2.2.1 - 2023-08-17

### Fixed
- Fix an issue when using with Servd Assets.

## 2.2.0 - 2022-12-06

### Changed
- Improve performance when resizing images and larger-than checks.

## 2.1.1 - 2022-04-04

### Fixed
- Fix images not being rotated correctly, according to the `rotateImagesOnUploadByExifData` Craft config setting.

## 2.1.0 - 2021-02-19

### Changed
- Now requires Craft 3.6+.

### Fixed
- Fix `createDir` deprecation message for asset volumes in Craft 3.6+.

## 2.0.10 - 2020-07-14

### Fixed
- Move plugin settings to class, instead of composer.json. May help with plugin settings not appearing.

## 2.0.9 - 2020-05-22

### Fixed
- Fix stored XSS in Bulk Resize action. Thanks Paweł Hałdrzyński (Limpid Security).
- Fix CSRF issues with log-clear controller action. Thanks Paweł Hałdrzyński (Limpid Security).

## 2.0.8 - 2020-04-16

### Fixed
- Fix logging error `Call to undefined method setFileLogging()`.

## 2.0.7 - 2020-04-15

### Added
- Craft 3.4 compatibility.

### Changed
- File logging now checks if the overall Craft app uses file logging.
- Log files now only include `GET` and `POST` additional variables.
- Add back image-cleaning of EXIF data.

## 2.0.6 - 2019-09-18

### Fixed
- Fix incorrect action URL for clear-tasks.
- Remove forced asset validation, which skips image processing.

## 2.0.5 - 2019-06-04

### Added
- Add override notice for settings fields.

### Fixed
- Fix deprecation error for `removeFile()`.
- Prevent images being processed twice on upload when a conflicting asset was found.

## 2.0.4 - 2018-10-24

### Fixed
- Add asset indexing when creating files in `originals`. This will make the folder actually appear in Assets.
- Fix processing image multiple times on remote volumes.

## 2.0.3 - 2018-05-08

### Fixed
- Fix PHP 7.2 `count()` issue
- Fix handling when using dynamic paths in asset field

## 2.0.2 - 2018-02-25

### Changed
- Set minimum requirement to `^3.0.0-RC11`

### Fixed
- Fix resize event occurring on asset-save

## 2.0.1 - 2018-02-12

### Fixed
- Fix plugin icon in some circumstances

## 2.0.0 - 2018-02-10

### Added
- Craft 3 initial release.

## 1.0.1 - 2017-10-17

### Added
- Verbb marketing (new plugin icon, readme, etc).

### Fixed
- Ensure custom order for crop options is respected (and automatically selected).
- Fix issue for remote images not correctly reading image dimensions (causing incorrect cropping).
- Use ImagesLoaded.js for better UI feedback when dealing with large or remote images.
- Fix issue when clearing logs.

## 1.0.0 - 2017-03-25

### Added
- Added brand new logging system showing success/skips/error. Also shows summary after bulk-resizing images (in the modal window).
- Added non-destructive options for resizing and cropping. Originals will be saved in an `originals` folder relative to your asset.
- Added a `Clear pending tasks` button to Settings > Other.

### Changed
- Cropping and resizing now preserves EXIF and other metadata for images.
- Resizing tasks refactored, which makes better sense rather than re-using the `assets.onBeforeUploadAsset` event.
- Refactor plugin templates for common layout.

### Fixed
- Properly implement translations throughout the plugin.
- Fixes for Craft 2.6.2962 and Craft 2.6.2951.

## 0.1.4 - 2016-06-28

### Added
- Permissions added for crop and resize element actions. Choose whether your users have access to these functions.

### Changed
- Non-admins can now crop or resize images.

## 0.1.3 - 2016-06-23

### Added
- You can now specify width and height sizes on-demand in the Resizing modal window.
- Resizing can be done on an entire folder through Image Resizer settings (Bulk Resize tab).
- Allow custom aspect ratios to be defined for cropping.

### Changed
- Resizing now checks if the resulting file size is larger than the original. If larger, no action is taken.
- You can now specify per-asset source settings, with fallbacks to your global settings.

## 0.1.2 - 2016-02-24

### Added
- Added support for Amazon S3, Rackspace Cloud Files, and Google Cloud Storage asset sources.

### Changed
- Using `assets.onBeforeUploadAsset` instead of `assets.onSaveAsset`.
- Elements now auto-refresh after crop or resize.
- Refactoring for better performance.

## 0.1.1 - 2016-01-13

### Fixed
- Fixed issue with plugin release feed url.

## 0.1.0 - 2015-12-01

### Added
- Craft 2.5 support, including release feed and icons.

## 0.0.7 - 2015-10-02

### Changed
- Better error-catching for resizing.

### Fixed
- Fix to ensure images uploaded are both an image, and manipulatable.

## 0.0.6 - 2015-09-24

### Added
- Added cropping option to Element Actions.

## 0.0.5 - 2015-09-23

### Changed
- Performance improvements - now uses Tasks to handle batch resizing.

## 0.0.4 - 2015-09-21

### Fixed
- Fix to make sure environment variables are parsed for asset sources.

## 0.0.3 - 2015-09-20

### Added
- Added batch processing for existing assets.
- Added image quality option.

## 0.0.2 - 2015-09-19

### Added
- Added option to restrict resizing to specific Asset sources.

### Changed
- Moved hook from `onBeforeSaveAsset` to `onSaveAsset`.
- Asset record is updated after resize, reflecting new image width/height/size.

## 0.0.1 - 2015-09-18

- Initial release
