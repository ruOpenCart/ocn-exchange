<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../ocn_exchange.ocmod/system/library/exchange/flow_images.php';
$url = 'https://raw.githubusercontent.com/ruOpenCart/ocn-exchange/v1.7.0/images/icon.png';
$raw = \OcnExchange\Source::image($url);
if (!hash_equals(hash_file('sha256', __DIR__ . '/../images/icon.png'), hash('sha256', $raw))) throw new RuntimeException('Icon mismatch');
$images = new \Ocn\Exchange\FlowImages();
$row = iterator_to_array($images->rows([['image'=>$url]], ['image'], false))[0];
if (!preg_match('~^catalog/ocn_exchange/[a-f0-9]{64}\.png$~D', $row['image'])) throw new RuntimeException('Invalid path');
echo 'HTTPS verified image and GD preview OK ', strlen($raw), ' bytes', PHP_EOL;
