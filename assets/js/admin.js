(function ($) {
	'use strict';

	function updateDeliveryHint() {
		$('.erdl-protected-help').removeClass('hide-if-js').prop('hidden', $('input[name="delivery_mode"]:checked').val() !== 'protected');
	}

	$(updateDeliveryHint);
	$(document).on('change', 'input[name="delivery_mode"]', updateDeliveryHint);

	function fileRow() {
		return $('<div class="erdl-file-row">' +
			'<input class="erdl-file-id" type="hidden" name="file_ids[]" value="">' +
			'<input class="erdl-protected-path" type="hidden" name="protected_paths[]" value="">' +
			'<input class="regular-text erdl-file-url" type="url" name="file_urls[]" placeholder="File URL" value="">' +
			'<input class="regular-text erdl-file-label" type="text" name="file_labels[]" placeholder="File label" value="">' +
			'<button type="button" class="button erdl-select-file">Select File</button> ' +
			'<button type="button" class="button erdl-remove-file">Remove</button>' +
			'<label class="erdl-protected-upload"><span>Protected upload</span><input type="file" name="protected_uploads[]"></label>' +
		'</div>');
	}

	$(document).on('click', '.erdl-add-file', function (event) {
		event.preventDefault();
		$('.erdl-files').append(fileRow());
	});

	$(document).on('click', '.erdl-remove-file', function (event) {
		event.preventDefault();
		if ($('.erdl-file-row').length > 1) {
			$(this).closest('.erdl-file-row').remove();
		}
	});

	$(document).on('click', '.erdl-select-file', function (event) {
		event.preventDefault();
		var row = $(this).closest('.erdl-file-row');

		var frame = wp.media({
			title: 'Select download file',
			button: { text: 'Use this file' },
			multiple: false
		});

		frame.on('select', function () {
			var attachment = frame.state().get('selection').first().toJSON();
			row.find('.erdl-file-id').val(attachment.id);
			row.find('.erdl-protected-path').val('');
			row.find('.erdl-file-url').val(attachment.url);
			if (!row.find('.erdl-file-label').val()) {
				row.find('.erdl-file-label').val(attachment.title || attachment.filename);
			}
		});

		frame.open();
	});
})(jQuery);
