<?php
// Local scope keeps the editor language dictionary intact.
return static function (string $language): string {
	$language = str_starts_with(strtolower($language), 'ru') ? 'ru-ru' : 'en-gb';
	$root = dirname(__DIR__, 3);
	$_ = [];
	require $root . '/admin/language/' . $language . '/kit/risk.php';
	$meta = json_decode(file_get_contents($root . '/install.json'), true, 512, JSON_THROW_ON_ERROR);
	$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	$ack = $_['text_risk_ack'];
	[$warning, $test] = explode("\n\n", $ack, 3);
	$risk = $meta['ocn']['notice'][$language] ?? '';

	return '<aside class="alert alert-warning mx-3 my-2 small" role="note" data-ocn-notice>'
		. '<strong>' . $escape($warning) . '</strong><br>' . $escape($risk . ' ' . $test) . '</aside>'
		. '<script src="../extension/ocn_exchange/admin/view/javascript/kit/notice.js" data-confirm="' . $escape($ack) . '"></script>';
};
