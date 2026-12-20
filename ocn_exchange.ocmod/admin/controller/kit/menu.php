<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange\Kit;

use Opencart\System\Library\Extension\OcnExchange\Kit\Package;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/package.php';

/**
 * Event admin/view/common/column_left/before: adds this package to the shared "OCN" section.
 * The first package that does not find the section creates it, the others append to it.
 */
class Menu extends \Opencart\System\Engine\Controller {
	public const SECTION = 'menu-ocn';
	private const LIMIT = 20;

	public function index(string &$route, array &$data): void {
		$package = Package::current();
		$menu = $package->menu();

		if (!$menu || !$this->user->hasPermission('access', $menu['route']) || !isset($this->session->data['user_token'])) {
			return;
		}

		$this->load->language($menu['route'], 'ocn_exchange_menu');
		$this->load->language('extension/ocn_exchange/kit/menu', 'ocn_exchange_menu_common');
		$title = $this->language->get('ocn_exchange_menu_text_ocn_menu');

		if ($title === 'ocn_exchange_menu_text_ocn_menu') {
			$title = preg_replace('/^OCN:\s*/u', '', strip_tags($this->language->get('ocn_exchange_menu_heading_title')));
		}

		$query = 'user_token=' . $this->session->data['user_token'];
		$item = [
			'id'       => 'menu-' . $package->code(),
			'name'     => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
			'href'     => $this->url->link($menu['route'], $query),
			'children' => [],
			'sort'     => self::sortKey($menu['sort_order'], $title)
		];

		if ($menu['module']) {
			// Instances of a layout module: each opens its editor, the last entry creates a new one.
			$this->load->model('setting/module');
			$modules = $this->model_setting_module->getModulesByCode($menu['module']);
			usort($modules, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

			foreach (array_slice($modules, 0, self::LIMIT) as $module) {
				$item['children'][] = [
					'name'     => htmlspecialchars(html_entity_decode($module['name'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8'),
					'href'     => $this->url->link($menu['route'], $query . '&module_id=' . (int)$module['module_id']),
					'children' => []
				];
			}

			if (count($modules) > self::LIMIT) {
				$item['children'][] = [
					'name'     => $this->language->get('ocn_exchange_menu_common_text_all'),
					'href'     => $this->url->link('marketplace/extension', $query . '&type=module'),
					'children' => []
				];
			}

			if ($item['children']) {
				$item['children'][] = [
					'name'     => $this->language->get('ocn_exchange_menu_common_text_add') . ' <i class="fa-solid fa-plus float-end lh-base" aria-hidden="true"></i>',
					'href'     => $this->url->link($menu['route'], $query),
					'children' => []
				];
				$item['href'] = '';
			}
		}

		// OpenCart already draws a disclosure arrow for a parent item.
		if ($item['children']) {
			// Reserve the two native markers, including the leading marker's hover margin.
			$item['name'] = '<span class="d-inline-block align-middle text-break" style="max-width:calc(100% - 64px)">' . $item['name'] . '</span>';
		} else {
			$item['name'] .= ' <i class="' . $menu['icon'] . ' float-end lh-base" aria-hidden="true"></i>';
		}

		$data['menus'] ??= [];
		$section = null;

		foreach ($data['menus'] as $index => $entry) {
			if (($entry['id'] ?? '') === self::SECTION) {
				$section = $index;
				break;
			}
		}

		if ($section === null) {
			$data['menus'][] = [
				'id'       => self::SECTION,
				'icon'     => 'fa-solid fa-layer-group',
				'name'     => 'OCN',
				'href'     => '',
				'children' => []
			];
			$section = array_key_last($data['menus']);
		}

		$children = &$data['menus'][$section]['children'];

		foreach ($children as $child) {
			// Older themes can already provide a direct link without an item id.
			if (($child['id'] ?? '') === $item['id'] || ($item['href'] !== '' && ($child['href'] ?? '') === $item['href'])) {
				return;
			}
		}

		$children[] = $item;
		usort($children, static fn(array $a, array $b): int => strcasecmp($a['sort'] ?? self::sortKey(0, strip_tags($a['name'] ?? '')), $b['sort'] ?? self::sortKey(0, strip_tags($b['name'] ?? ''))));
	}

	/** Entries of other packages and of AI Simple without a sort key count as sort order 0. */
	private static function sortKey(int $order, string $title): string {
		return sprintf('%06d', max(0, min(999999, $order))) . "\0" . trim($title);
	}
}
