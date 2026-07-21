(function ($) {
	'use strict';

	$(function () {
		var $input = $('[data-fdsb-instant-search="1"]');
		var $rows = $('.fdsb-stats-table tbody tr');

		if ($input.length && $rows.length) {
			$input.on('input', function () {
				var query = String($(this).val()).toLocaleLowerCase();

				$rows.each(function () {
					var $row = $(this);
					var text = $row.find('td').first().text().toLocaleLowerCase();
					$row.toggle(query === '' || text.indexOf(query) !== -1);
				});
			});
		}

		$('[data-fdsb-confirm]').on('click', function (event) {
			var message = String($(this).data('fdsb-confirm') || '');
			if (message && !window.confirm(message)) {
				event.preventDefault();
			}
		});

		$('[data-fdsb-confirm-form]').on('submit', function (event) {
			var $form = $(this);
			var phrase = String($form.data('fdsb-confirm-phrase') || '');
			var promptMessage = String($form.data('fdsb-confirm-prompt') || '');
			var errorMessage = String($form.data('fdsb-confirm-error') || '');
			var message = String($form.data('fdsb-confirm-form') || '');
			var answer = window.prompt(promptMessage, '');

			if (answer === null) {
				event.preventDefault();
				return;
			}

			answer = String(answer).trim();
			if (!phrase || answer !== phrase) {
				event.preventDefault();
				if (errorMessage) {
					window.alert(errorMessage);
				}
				return;
			}

			$form.find('input[name="fdsb_reset_confirmation"]').val(answer);
			if (message && !window.confirm(message)) {
				event.preventDefault();
			}
		});

		var $migration = $('[data-fdsb-migration="1"]');
		if ($migration.length && window.fdsbAdmin && fdsbAdmin.ajaxUrl && fdsbAdmin.migrationNonce) {
			var $progress = $migration.find('progress');
			var $percent = $migration.find('.fdsb-migration-percent');
			var $message = $migration.find('.fdsb-migration-message');

			function failMigration(message) {
				$message.text(message || fdsbAdmin.migrationError);
				$migration.removeClass('notice-info').addClass('notice-error');
			}

			function runMigrationBatch() {
				$.post(fdsbAdmin.ajaxUrl, {
					action: 'fdsb_migrate_database_batch',
					nonce: fdsbAdmin.migrationNonce
				}).done(function (response) {
					var data = response && response.data ? response.data : {};
					if (!response || !response.success) {
						failMigration(data.message || fdsbAdmin.migrationError);
						return;
					}

					var progress = Math.max(0, Math.min(100, parseInt(data.progress, 10) || 0));
					$progress.val(progress);
					$percent.text(progress + ' %');
					if (data.status === 'complete') {
						$progress.val(100);
						$percent.text('100 %');
						$message.text(fdsbAdmin.migrationDone);
						$migration.removeClass('notice-info').addClass('notice-success');
						window.setTimeout(function () {
							window.location.reload();
						}, 1200);
						return;
					}

					if (data.status === 'verifying') {
						$message.text(fdsbAdmin.verifying);
					}
					var retryDelay = Math.max(25, parseInt(data.retryDelay, 10) || 25);
					window.setTimeout(runMigrationBatch, retryDelay);
				}).fail(function (xhr) {
					var response = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};
					failMigration(response.message || fdsbAdmin.migrationError);
				});
			}

			runMigrationBatch();
		}
	});
}(jQuery));
