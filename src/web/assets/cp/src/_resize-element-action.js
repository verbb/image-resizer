if (typeof Craft.ImageResizer === typeof undefined) {
    Craft.ImageResizer = {};
}

(function($) {

Craft.ImageResizer.ResizeElementAction = Garnish.Base.extend({

    init: function(imageWidth, imageHeight, type, canViewLogs) {
        var settings = {
            width: imageWidth,
            height: imageHeight,
            canViewLogs: canViewLogs,
        };

        var resizeTrigger = new Craft.ElementActionTrigger({
            // handle: 'ImageResizer_ResizeImage',
            type: type,
            batch: true,
            validateSelection: function($selectedItems) {
                var documents = $selectedItems.find('.element.hasicon').length;
                return (documents > 0) ? false : true;
            },
            activate: function($selectedItems) {
                new Craft.ImageResizer.ResizeModal($selectedItems.find('.element'), $selectedItems, settings);
            }
        });
    },

});

Craft.ImageResizer.BulkResizeAssetFolder = Garnish.Base.extend({

    init: function(imageWidth, imageHeight, canViewLogs) {
        var settings = {
            width: imageWidth,
            height: imageHeight,
            canViewLogs: canViewLogs,
        };

        $('.bulk-resize-btn').on('click', function() {
            settings.assetFolderId = $(this).data('id');
            settings.assetFolderName = $(this).data('name');
            settings.bulkResize = true;

            new Craft.ImageResizer.ResizeModal('', '', settings);
        });
    },

});

Craft.ImageResizer.ResizeModal = Garnish.Modal.extend({
    $element: null,
    $selectedItems: null,
    settings: null,

    $container: null,
    $footer: null,
    $body: null,
    $buttons: null,
    $closeBtn: null,
    $cancelBtn: null,
    $saveBtn: null,
    $footerSpinner: null,

    init: function($element, $selectedItems, settings) {
        this.$element = $element;
        this.$selectedItems = $selectedItems;
        this.settings = settings;

        this.desiredWidth = '450';
        this.desiredHeight = '340';

        var plural = ($selectedItems.length == 1) ? '' : 's';

        // Build the modal
        this.$container = $('<div class="modal fitted image-resizer-modal"></div>').appendTo(Garnish.$bod);
        this.$footer = $('<div class="footer"/>').appendTo(this.$container);

        // Handle case for bulk-resize
        var subfoldersHtml = '';

        if (settings.bulkResize) {
            var actionDescription = '<strong>all images in ' + settings.assetFolderName + '</strong>';

            subfoldersHtml = '<p>' +
                '<input class="checkbox" type="checkbox" id="settings-includeSubfolders">' +
                '<label for="settings-includeSubfolders">' + Craft.t('image-resizer', 'Include subfolders') + '</label>' +
            '</p>';
        } else {
            var actionDescription = '<strong>' + $selectedItems.length + '</strong> image' + plural;
        }

        // Per-volume settings have no single limit to show, so describe each volume's limits instead.
        // Otherwise, a width or height of 0 means that dimension has no limit.
        var width = parseInt(settings.width, 10) || 0;
        var height = parseInt(settings.height, 10) || 0;

        if (settings.width === '' && settings.height === '') {
            var summary = Craft.t('image-resizer', 'You are about to resize {desc} to the maximum width and height set for each volume. Alternatively, set the width and height limits below for on-demand resizing.', { desc: actionDescription });
        } else if (width && height) {
            var summary = Craft.t('image-resizer', 'You are about to resize {desc} to be a maximum of {width}px wide and {height}px high. Alternatively, set the width and height limits below for on-demand resizing.', { desc: actionDescription, width: width, height: height });
        } else if (width) {
            var summary = Craft.t('image-resizer', 'You are about to resize {desc} to be a maximum of {width}px wide. Alternatively, set the width and height limits below for on-demand resizing.', { desc: actionDescription, width: width });
        } else if (height) {
            var summary = Craft.t('image-resizer', 'You are about to resize {desc} to be a maximum of {height}px high. Alternatively, set the width and height limits below for on-demand resizing.', { desc: actionDescription, height: height });
        } else {
            var summary = Craft.t('image-resizer', 'You are about to resize {desc}, but no width or height limit is set. Set the limits below for on-demand resizing.', { desc: actionDescription });
        }

        var bodyHtml = '<div class="body">' +
            '<div class="modal-content">' +
                '<div class="modal-main">' +
                    '<div class="modal-elements">' +
                        '<h1>' + Craft.t('image-resizer', 'Resize Images') + '</h1>' +
                        '<p>' + summary + '</p>' +

                        '<input class="text" type="text" id="settings-imageWidth" size="10" name="settings[imageWidth]" value="' + settings.width + '" autocomplete="off"> ' + Craft.t('image-resizer', 'width') + ' &nbsp;&nbsp;' +
                        '<input class="text" type="text" id="settings-imageHeight" size="10" name="settings[imageHeight]" value="' + settings.height + '" autocomplete="off"> ' + Craft.t('image-resizer', 'height') +
                        '<p class="light">' + Craft.t('image-resizer', 'Enter 0 for no limit in that dimension.') + '</p>' +

                        subfoldersHtml +

                        '<p><strong>' + Craft.t('image-resizer', 'Caution') + ':</strong> ' + Craft.t('image-resizer', 'This operation permanently alters your images.') + '</p>' +
                    '</div>' +
                '</div>' +
            '</div>' +
        '</div>';

        var $body = $(bodyHtml).appendTo(this.$container);

        this.base(this.$container, this.settings);

        this.$footerSpinner = $('<div class="spinner hidden"/>').appendTo(this.$footer);
        this.$buttons = $('<div class="buttons rightalign first"/>').appendTo(this.$footer);
        this.$closeBtn = $('<div class="btn close hidden">'+Craft.t('image-resizer', 'Close')+'</div>').appendTo(this.$buttons);
        this.$cancelBtn = $('<div class="btn cancel">'+Craft.t('image-resizer', 'Cancel')+'</div>').appendTo(this.$buttons);
        this.$saveBtn = $('<div class="btn submit">'+Craft.t('image-resizer', 'Resize')+'</div>').appendTo(this.$buttons);

        this.$body = $body;

        this.addListener(this.$closeBtn, 'activate', 'onFadeOut');
        this.addListener(this.$cancelBtn, 'activate', 'onFadeOut');
        this.addListener(this.$saveBtn, 'activate', 'saveSettings');
    },

    onFadeOut: function() {
        this.hide();
    },

    saveSettings: function() {
        var dataIds = [];
        var modal = this;

        if (this.$selectedItems.length) {
            this.$selectedItems.each(function(index, element) {
                dataIds[index] = $(element).data('id');
            });
        }

        this.$footerSpinner.removeClass('hidden');

        // Allow override
        var imageWidth = this.$body.find('#settings-imageWidth').val();
        var imageHeight = this.$body.find('#settings-imageHeight').val();

        // Generate a random ID to keep track of this task run
        var taskId = this.generateId();

        if (this.settings.bulkResize) {
            var data = {
                taskId: taskId,
                bulkResize: this.settings.bulkResize,
                assetFolderId: this.settings.assetFolderId,
                includeSubfolders: this.$body.find('#settings-includeSubfolders').prop('checked'),
            }
        } else {
            var data = {
                taskId: taskId,
                assetIds: dataIds,
            }
        }

        // Untouched limits are left out so each image uses its own volume's settings.
        if (imageWidth !== String(this.settings.width) || imageHeight !== String(this.settings.height)) {
            data.imageWidth = imageWidth;
            data.imageHeight = imageHeight;
        }

        // Trigger the task creation
        Craft.sendActionRequest('POST', 'image-resizer/base/resize-element-action', { data })
            .then((response) => {
                new Craft.ImageResizer.ResizeTaskProgress(this, taskId, response.data.jobId, function() {
                    modal.$footerSpinner.addClass('hidden');

                    modal.$closeBtn.removeClass('hidden');
                    modal.$cancelBtn.addClass('hidden');
                    modal.$saveBtn.addClass('hidden');

                    setTimeout($.proxy(function() {
                        if (Craft.elementIndex) {
                            Craft.elementIndex.updateElements();
                        }
                    }), 1000);

                });
            })
            .catch(({response}) => {
                modal.$footerSpinner.addClass('hidden');

                if (response && response.data && response.data.message) {
                    Craft.cp.displayError(response.data.message);
                } else {
                    Craft.cp.displayError();
                }
            });
    },

    generateId: function() {
        var text = "";
        var possible = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";

        for (var i = 0; i < 5; i++) {
            text += possible.charAt(Math.floor(Math.random() * possible.length));
        }

        return text;
    },

});

Craft.ImageResizer.ResizeTaskProgress = Garnish.Base.extend({
    modal: null,
    taskId: null,
    jobId: null,
    task: null,
    updateTasksTimeout: null,

    completed: false,

    callback: null,

    init: function(modal, taskId, jobId, callback) {
        this.modal = modal;
        this.taskId = taskId;
        this.jobId = jobId;
        this.callback = callback;

        // Trigger running the queue from JS, so as not to lock the browser session
        setTimeout($.proxy(function() {
            Craft.sendActionRequest('POST', 'queue/run');
        }, this), 500);

        setTimeout($.proxy(function() {
            this.updateTasks();
        }, this), 1500);
    },

    updateTasks: function() {
        Craft.sendActionRequest('POST', 'queue/get-job-info?dontExtendSession=1')
            .then((response) => {
                // Only follow this resize's own job. Other jobs can be ahead of it in the queue.
                var jobs = response.data.jobs || [];
                var taskInfo = null;

                for (var i = 0; i < jobs.length; i++) {
                    if (this.jobId !== null && this.jobId !== undefined && String(jobs[i].id) === String(this.jobId)) {
                        taskInfo = jobs[i];
                        break;
                    }
                }

                this.showTaskInfo(taskInfo);
            });
    },

    showTaskInfo: function(taskInfo) {
        if (!this.task) {
            this.task = new Craft.ImageResizer.ResizeTaskProgress.Task(this.modal, this.taskId, taskInfo);
        } else if (taskInfo) {
            this.task.updateStatus(taskInfo);
        }

        // 1 = waiting, 2 = reserved, 3 = done, 4 = failed
        if (taskInfo && (taskInfo.status == 1 || taskInfo.status == 2)) {
            this.updateTasksTimeout = setTimeout($.proxy(this, 'updateTasks'), 500);

            return;
        }

        // The job has left the queue (or finished), so its summary is complete. A failed job shows its own message.
        if (!taskInfo || taskInfo.status != 4) {
            this.task.complete();
        }

        this.completed = true;
        this.callback();
    },
});

Craft.ImageResizer.ResizeTaskProgress.Task = Garnish.Base.extend({
    taskId: null,
    modal: null,
    id: null,
    level: null,
    description: null,

    status: null,
    progress: null,

    $container: null,
    $statusContainer: null,
    $descriptionContainer: null,

    _progressBar: null,

    init: function(modal, taskId, info) {
        this.taskId = taskId;
        this.modal = modal;

        if (info) {
            this.id = info.id;
            this.level = info.level;
            this.description = info.description;
        }

        this.$container = $('<div class="task"/>').appendTo(this.modal.$body.find('.modal-main'));
        this.$statusContainer = $('<div class="task-status"/>').appendTo(this.$container);

        this.$container.data('task', this);

        if (info) {
            this.updateStatus(info);
        }
    },

    updateStatus: function(info) {
        if (this.status != info.status) {
            this.$statusContainer.empty();
            this.status = info.status;

            // 1 = waiting, 2 = reserved, 3 = done, 4 = failed
            switch (this.status) {
                case 1: {
                    this._progressBar = new Craft.ProgressBar(this.$statusContainer);
                    this._progressBar.showProgressBar();
                    break;
                }
                case 2: {
                    this._progressBar = new Craft.ProgressBar(this.$statusContainer);
                    this._progressBar.showProgressBar();
                    break;
                }
                case 4: {
                    var html = Craft.t('image-resizer', 'Processing failed.');

                    if (this.modal.settings.canViewLogs) {
                        html += ' <a class="go" href="' + Craft.getUrl('image-resizer/logs') + '">' + Craft.t('image-resizer', 'View logs') + '</a>';
                    }

                    $('<div class="error">' + html + '</div>').appendTo(this.$statusContainer);
                    break;
                }
            }
        }

        if (this.status == 1 || this.status == 2) {
            this._progressBar.setProgressPercentage(info.progress / 100);
        }
    },

    complete: function() {
        // Get the summary of our processing
        var data = { taskId: this.taskId };

        Craft.sendActionRequest('POST', 'image-resizer/base/get-task-summary', { data })
            .then((response) => {
                var html = '<span class="success">' + Craft.t('image-resizer', 'Success') + ': ' + response.data.summary.success + ', </span>' +
                    '<span class="skipped">' + Craft.t('image-resizer', 'Skipped') + ': ' + response.data.summary.skipped + ', </span>' +
                    '<span class="error">' + Craft.t('image-resizer', 'Error') + ': ' + response.data.summary.error + '</span>';

                if (this.modal.settings.canViewLogs) {
                    html += ' <a class="go" href="' + Craft.getUrl('image-resizer/logs') + '">' + Craft.t('image-resizer', 'View logs') + '</a>';
                }

                this.$statusContainer.empty();
                $('<div>' + html + '</div>').appendTo(this.$statusContainer);
            });
    },

    destroy: function() {
        this.$container.remove();
        this.base();
    }
});

})(jQuery);
