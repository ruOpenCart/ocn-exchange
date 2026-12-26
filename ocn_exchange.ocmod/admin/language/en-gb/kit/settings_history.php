<?php
require __DIR__ . '/risk.php';

$_['button_settings_reset'] = 'Cancel';
$_['text_settings_reset'] = 'Discard all unsaved changes and return to the last saved settings?' . "\n\n" . $_['text_risk_ack'];
$_['tab_settings_history'] = 'History';
$_['tab_settings_backups'] = 'Backups';

$_['history_labels'] = json_encode([
	'risk' => $_['text_risk_ack'],
	'history' => 'Change history',
	'backups' => 'Backups',
	'backupHelp' => 'Backups only include saved settings. Save your latest changes first if you want to include them.',
	'newModule' => 'Save the module to view its change history.',
	'newBackups' => 'Save the module to create backups.',
	'emptyHistory' => 'No changes yet.',
	'emptyBackups' => 'No backups yet.',
	'emptyChanges' => 'No details available for comparison.',
	'unknown' => 'Not specified',
	'field' => 'Setting',
	'before' => 'Before',
	'after' => 'After',
	'list' => 'Refresh',
	'clear' => 'Clear history',
	'backup' => 'Create backup',
	'restore' => 'Restore',
	'delete' => 'Delete',
	'deleteAll' => 'Delete all',
	'download' => 'Download JSON',
	'import' => 'Import',
	'importTitle' => 'Restore from a file',
	'importHelp' => 'Choose a JSON file up to 1 MB downloaded here for these settings on this site. Modified files will fail the signature check.',
	'choose' => 'Choose a backup file.',
	'invalid' => 'Choose a valid JSON file up to 1 MB.',
	'confirmClear' => 'Clear the change history? Backups will be kept. This cannot be undone.',
	'confirmDelete' => 'Delete the backup from %s? This cannot be undone.',
	'confirmDeleteAll' => 'Delete all backups of these settings? The change history will be kept. Deleted backups cannot be recovered.',
	'confirmRestore' => 'Restore the backup from %s? It will replace the current settings. Unsaved changes will be lost.',
	'confirmImport' => 'Replace the current settings with the selected file? Unsaved changes will be lost.',
	'loading' => 'Loading history and backups…',
	'working' => 'Working…',
	'downloaded' => 'Your download has started.',
	'failed' => 'The request failed. Refresh the list and try again.'
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$_['text_done'] = 'Done.';
$_['error_action'] = 'Action failed. Check permissions and that the backup belongs to this instance.';
