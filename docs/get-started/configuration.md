# Configuration

You can customise Image Resizer’s settings using a PHP configuration file. This is optional: each setting has a default, so you only need to include the values you want to change.

To override a setting, create `image-resizer.php` in your Craft project’s `/config` directory and return an array of setting names and values. For example, the following will set the global image width to 1600 pixels:

```php
<?php

return [
    'imageWidth' => 1600,
];
```

All other settings keep their defaults. Add any further settings you want to change to the same array. The options below explain the available settings and their defaults. You can also manage many of these settings in the control panel under **Settings → Image Resizer**.

## Configuration Options

::: reference
### `useGlobalSettings`

**Type:** `bool` · **Default:** `true`

Whether to use the "global" top-level settings, or per-asset source.
:::


::: reference
### `enabled`

**Type:** `bool` · **Default:** `true`

Whether to resize images automatically when they’re uploaded. Turning this off doesn’t affect the **Resize image** action, bulk resizing or the console command.
:::


::: reference
### `imageWidth`

**Type:** `int|null` · **Default:** `2048`

The maximum width in pixels allowed for uploaded images. Set it to `null` or `0` for no width limit, so images are only limited by [`imageHeight`](#imageheight).
:::


::: reference
### `imageHeight`

**Type:** `int|null` · **Default:** `2048`

The maximum height in pixels allowed for uploaded images. Set it to `null` or `0` for no height limit, so images are only limited by [`imageWidth`](#imagewidth). For example, a 2000 × 8000 image with a 1000-pixel width limit and no height limit is resized to 1000 × 4000.
:::


::: reference
### `imageQuality`

**Type:** `int` · **Default:** `100`

The quality of resized images, from 1 to 100. Set it to `0` to use Craft’s `defaultImageQuality` config setting.
:::

Image Resizer checks each source image against the following global safety limits before decoding it. These limits apply to automatic, bulk, and console resizing. An image that exceeds a limit is left unchanged and recorded as skipped in the resize log.


::: reference
### `maxSourceFileSize`

**Type:** `int` · **Default:** `104857600`

The maximum source image file size, in bytes, that Image Resizer will process. The default is 100 MiB.

This is a global safety limit and cannot be configured per volume.
:::


::: reference
### `maxSourceDimension`

**Type:** `int` · **Default:** `25000`

The maximum source image width or height, in pixels, that Image Resizer will process.

This is a global safety limit and cannot be configured per volume.
:::


::: reference
### `maxSourcePixels`

**Type:** `int` · **Default:** `50000000`

The maximum total source image pixel count that Image Resizer will process. The default is 50 megapixels.

This is a global safety limit and cannot be configured per volume.
:::


::: reference
### `skipLarger`

**Type:** `bool` · **Default:** `true`

Whether to skip resulting larger images.
:::


::: reference
### `nonDestructiveResize`

**Type:** `bool` · **Default:** `false`

Whether to save a pre-resize copy in the [`originalsFolder`](#originalsfolder). Upload backups follow Craft’s configured image sanitisation and metadata settings.

If the copy can’t be saved, the image is still resized and the error is added to the logs.

Copies keep the image’s file name. When the folder already has a different image with that name, such as from an image in another folder, the new copy gets a short code added to its name, such as `photo_3f9a2c1b7d04.jpg`. Resizing an image again keeps the copy saved the first time. If other images share its name, the version it was resized from is kept as well, because the existing copy could belong to any of them.

Images in the originals folder aren’t resized while this setting is on, even when you bulk resize the whole volume.
:::


::: reference
### `originalsFolder`

**Type:** `string` · **Default:** `'originals'`

The folder in each volume where [`nonDestructiveResize`](#nondestructiveresize) saves pre-resize copies. Use a path relative to the volume, such as `_originals` or `backups/originals`, without `..` or a leading slash.

Craft doesn’t index folders that start with an underscore, so a name such as `_originals` keeps the copies on the file system but out of the Assets index. Changing the folder only affects new copies, so any copies in the previous folder stay where they are. The previous folder is then treated like any other, so leave it out when you bulk resize.
:::


::: reference
### `assetSourceSettings`

**Type:** `array` · **Default:** `[]`

Provide `enabled`, `imageWidth`, `imageHeight`, and `imageQuality` as an array, keyed by the volume ID. Ensure that you set `useGlobalSettings` to `false`.

A volume’s `imageWidth` or `imageHeight` that’s blank or `null` uses the top-level value. Set it to `0` for no limit in that dimension on that volume. An `imageQuality` that’s blank, `null` or `0` uses the top-level value.
:::


Setting the `useGlobalSettings` to `true` will ignore any settings defined in `assetSourceSettings`, and rely on the top-level `enabled`, `imageWidth`, `imageHeight`, etc.

```php
<?php

return [
    '*' => [
        'useGlobalSettings' => true,
        'enabled' => true,
        'imageWidth' => 2048,
        'imageHeight' => 2048,

        // Any settings here will be ignored.
        'assetSourceSettings' => [
            // ...
        ],
    ]
];
```

Setting `useGlobalSettings` to `false` uses each volume’s own settings from `assetSourceSettings`. The top-level `enabled` is ignored, so a volume without `enabled` set to `true` isn’t resized on upload. The top-level `imageWidth`, `imageHeight` and `imageQuality` are used for any volume that doesn’t set its own. All other settings, such as `skipLarger`, always apply to every volume.

```php
<?php

return [
    '*' => [
        'useGlobalSettings' => false,

        // Ignored, because each volume sets its own
        'enabled' => true,

        // Used by any volume that doesn’t set its own
        'imageWidth' => 2048,
        'imageHeight' => 2048,
        
        'assetSourceSettings' => [
            '1' => [
                'enabled' => true,
                'imageWidth' => 2048,
                'imageHeight' => 2048,
            ],
            '2' => [
                'enabled' => true,
                'imageWidth' => 2048,
                'imageHeight' => 2048,
            ],
            // ...
        ],
    ]
];
```
