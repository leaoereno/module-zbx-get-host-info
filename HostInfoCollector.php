<?php declare(strict_types = 1);

namespace Modules\GetHostInfo;

/**
 * Coleta e normaliza, via API do Zabbix, toda a configuracao de um host.
 *
 * Compartilhada entre os dois controllers do modulo:
 * - Actions\GetHostInfoView   (tela gethostinfo.view)
 * - Actions\GetHostInfoExport (exportacao gethostinfo.export: CSV/XLSX/HTML/PDF)
 *
 * Mantem a mesma logica/normalizacao nos dois lugares, para que o que a tela
 * mostra seja exatamente o que os arquivos exportados contem.
 */
class HostInfoCollector {

	/** Quantidade maxima de sugestoes retornadas pelo autocomplete (ver searchHosts()). */
	private const AUTOCOMPLETE_LIMIT = 20;

	/**
	 * Nomes e cores de severidade padrao do Zabbix (fallback quando
	 * settings.get falha ou foi revogado na role do usuario atual).
	 */
	private const DEFAULT_SEVERITY_NAMES = [
		0 => 'Not classified', 1 => 'Information', 2 => 'Warning',
		3 => 'Average', 4 => 'High', 5 => 'Disaster'
	];
	private const DEFAULT_SEVERITY_COLORS = [
		0 => '97AAB3', 1 => '7499FF', 2 => 'FFC859',
		3 => 'FFA059', 4 => 'E97659', 5 => 'E45959'
	];

	/** Labels amigaveis (chave EN -> dicionario Lang) para campos de inventario. */
	public static function inventoryLabels(): array {
		return [
			'type' => 'Type', 'type_full' => 'Type (full)', 'name' => 'Name', 'alias' => 'Alias',
			'os' => 'OS', 'os_full' => 'OS (full)', 'os_short' => 'OS (short)',
			'serialno_a' => 'Serial A', 'serialno_b' => 'Serial B', 'tag' => 'Tag',
			'asset_tag' => 'Asset tag', 'macaddress_a' => 'MAC A', 'macaddress_b' => 'MAC B',
			'hardware' => 'Hardware', 'hardware_full' => 'Hardware (full)',
			'software' => 'Software', 'software_full' => 'Software (full)',
			'software_app_a' => 'Software app A', 'software_app_b' => 'Software app B',
			'software_app_c' => 'Software app C', 'software_app_d' => 'Software app D',
			'software_app_e' => 'Software app E', 'contact' => 'Contact', 'location' => 'Location',
			'location_lat' => 'Latitude', 'location_lon' => 'Longitude', 'notes' => 'Notes',
			'chassis' => 'Chassis', 'model' => 'Model', 'hw_arch' => 'HW architecture',
			'vendor' => 'Vendor', 'contract_number' => 'Contract number',
			'installer_name' => 'Installer', 'deployment_status' => 'Deployment status',
			'url_a' => 'URL A', 'url_b' => 'URL B', 'url_c' => 'URL C',
			'host_networks' => 'Host networks', 'host_netmask' => 'Host netmask',
			'host_router' => 'Host router', 'oob_ip' => 'OOB IP', 'oob_netmask' => 'OOB netmask',
			'oob_router' => 'OOB router', 'date_hw_purchase' => 'HW purchase date',
			'date_hw_install' => 'HW install date', 'date_hw_expiry' => 'HW expiry date',
			'date_hw_decomm' => 'HW decommission date', 'site_address_a' => 'Site address A',
			'site_address_b' => 'Site address B', 'site_address_c' => 'Site address C',
			'site_city' => 'Site city', 'site_state' => 'Site state', 'site_country' => 'Site country',
			'site_zip' => 'Site ZIP', 'site_rack' => 'Site rack', 'site_notes' => 'Site notes',
			'poc_1_name' => 'POC 1 name', 'poc_1_email' => 'POC 1 email',
			'poc_1_phone_a' => 'POC 1 phone A', 'poc_1_phone_b' => 'POC 1 phone B',
			'poc_1_cell' => 'POC 1 cell', 'poc_1_screen' => 'POC 1 screen', 'poc_1_notes' => 'POC 1 notes',
			'poc_2_name' => 'POC 2 name', 'poc_2_email' => 'POC 2 email',
			'poc_2_phone_a' => 'POC 2 phone A', 'poc_2_phone_b' => 'POC 2 phone B',
			'poc_2_cell' => 'POC 2 cell', 'poc_2_screen' => 'POC 2 screen', 'poc_2_notes' => 'POC 2 notes'
		];
	}

	/**
	 * Busca hosts (nome tecnico OU display name) contendo $term, sob demanda.
	 *
	 * Substitui a antiga pre-carga de ate 3000 nomes ordenados alfabeticamente:
	 * com muitos hosts, o corte alfabetico excluia da lista qualquer host cujo
	 * nome tecnico viesse depois do limite (ex.: termo "pam" nunca encontrava
	 * os hosts de "pamcary" porque eles ficavam fora dos primeiros N
	 * alfabeticos) — e o autocomplete so acertava, por coincidencia, hosts com
	 * o termo no meio de nomes que sobraram dentro do corte. Buscando direto
	 * na API a cada termo digitado, nao existe mais corte: qualquer host que
	 * contenha o termo aparece, nao importa onde cairia na ordenacao global.
	 *
	 * @return string[] nomes (tecnico e/ou display) que contem $term, deduplicados
	 */
	public function searchHosts(string $term, int $limit = self::AUTOCOMPLETE_LIMIT): array {
		$hosts = \API::Host()->get([
			'output'      => ['host', 'name'],
			'search'      => ['host' => $term, 'name' => $term],
			'searchByAny' => true,
			'sortfield'   => 'host',
			// Folga sobre $limit: um host pode bater so em 'host' OU so em
			// 'name', entao o filtro abaixo pode descartar uma das duas
			// colunas por linha retornada pela API.
			'limit'       => $limit * 2
		]);

		$names = [];
		foreach ($hosts as $h) {
			if (mb_stripos($h['host'], $term) !== false) {
				$names[] = $h['host'];
			}
			if (!empty($h['name']) && $h['name'] !== $h['host'] && mb_stripos($h['name'], $term) !== false) {
				$names[] = $h['name'];
			}
		}

		$names = array_values(array_unique($names));
		sort($names, SORT_NATURAL | SORT_FLAG_CASE);

		return array_slice($names, 0, $limit);
	}

	/**
	 * Resolve o host pelo nome tecnico OU display name.
	 *
	 * @return array{state: string, hostid?: string, match_count?: int}
	 *         state: 'none' | 'multiple' | 'found'
	 */
	public function resolveHostId(string $search): array {
		$matches = \API::Host()->get([
			'output'      => ['hostid'],
			'filter'      => ['host' => $search, 'name' => $search],
			'searchByAny' => true
		]);

		if (count($matches) === 0) {
			return ['state' => 'none'];
		}

		if (count($matches) > 1) {
			return ['state' => 'multiple', 'match_count' => count($matches)];
		}

		return ['state' => 'found', 'hostid' => $matches[0]['hostid']];
	}

	private function getSeveritySettings(): array {
		try {
			$settings = \API::Settings()->get([
				'output' => ['severity_color_0', 'severity_color_1', 'severity_color_2',
				             'severity_color_3', 'severity_color_4', 'severity_color_5',
				             'severity_name_0', 'severity_name_1', 'severity_name_2',
				             'severity_name_3', 'severity_name_4', 'severity_name_5']
			]);

			if ($settings) {
				return $settings;
			}
		}
		catch (\Throwable $e) {
			// segue para o fallback abaixo
		}

		$fallback = [];
		foreach (self::DEFAULT_SEVERITY_NAMES as $prio => $name) {
			$fallback['severity_name_'.$prio]  = Lang::t($name);
			$fallback['severity_color_'.$prio] = self::DEFAULT_SEVERITY_COLORS[$prio];
		}

		return $fallback;
	}

	/**
	 * Resolve, para um lote de itens/triggers ja no host, o nome do template
	 * que diretamente originou cada um (via o campo 'templateid', que aponta
	 * para o item/trigger "pai" no template). So um nivel: se o template
	 * linkado ao host por sua vez herda de outro template (templates
	 * encadeados), isto mostra o template diretamente linkado ao host — o
	 * mesmo que ja aparece em "Templates" no card Geral — e nao a origem mais
	 * profunda da cadeia. Suficiente para o caso comum e evita N chamadas de
	 * API recursivas por host.
	 *
	 * @param string $entity       'Item' ou 'Trigger'
	 * @param array  $template_ids templateid (id do item/trigger pai) de cada linha
	 * @return array templateid => nome do template
	 */
	private function resolveTemplateNames(string $entity, array $template_ids): array {
		$template_ids = array_values(array_unique(array_filter($template_ids)));

		if (!$template_ids) {
			return [];
		}

		try {
			if ($entity === 'Item') {
				$rows = \API::Item()->get([
					'itemids'     => $template_ids,
					'output'      => ['itemid'],
					'selectHosts' => ['host', 'name'],
					'webitems'    => true
				]);
				$id_field = 'itemid';
			}
			else {
				$rows = \API::Trigger()->get([
					'triggerids'  => $template_ids,
					'output'      => ['triggerid'],
					'selectHosts' => ['host', 'name']
				]);
				$id_field = 'triggerid';
			}
		}
		catch (\Throwable $e) {
			// Correlacao de template e cosmetica: se a sub-chamada falhar,
			// os itens/triggers continuam listados, so sem o nome do template.
			return [];
		}

		$names = [];
		foreach ($rows as $row) {
			$owner = $row['hosts'][0] ?? null;
			if ($owner !== null) {
				$names[$row[$id_field]] = ($owner['name'] !== '') ? $owner['name'] : $owner['host'];
			}
		}

		return $names;
	}

	/**
	 * Coleta e normaliza toda a configuracao do host.
	 */
	public function collectHostInfo(string $hostid): array {
		$hosts = \API::Host()->get([
			'hostids'               => [$hostid],
			'output'                => ['hostid', 'host', 'name', 'status', 'description',
			                            'proxyid', 'maintenance_status', 'inventory_mode'],
			'selectHostGroups'      => ['groupid', 'name'],
			'selectInterfaces'      => ['interfaceid', 'type', 'main', 'available', 'error',
			                            'ip', 'dns', 'port', 'useip'],
			'selectInventory'       => 'extend',
			'selectMacros'          => ['hostmacroid', 'macro', 'value', 'description', 'type', 'automatic'],
			'selectParentTemplates' => ['templateid', 'name', 'uuid'],
			'selectTags'            => ['tag', 'value', 'automatic']
		]);

		if (!$hosts) {
			// Host removido/perdeu permissao entre o get() de resolucao e
			// esta coleta. Lanca para o catch generico no controller em vez
			// de deixar $host = null cascatear em avisos silenciosos.
			throw new \RuntimeException('Host not found or no longer accessible.');
		}

		$host = $hosts[0];

		// --- Proxy (7.0: host.proxyid + proxy.name) -----------------------
		// !empty() ja cobre '0'/''/null; o proxyid so chega vazio quando o
		// host nao tem proxy atribuido.
		$proxy_name = null;
		if (!empty($host['proxyid'])) {
			$proxies = \API::Proxy()->get([
				'proxyids' => [$host['proxyid']],
				'output'   => ['name']
			]);
			if ($proxies) {
				$proxy_name = $proxies[0]['name'];
			}
		}

		// --- Cores e nomes de severidade ------------------------------------
		// settings.get e liberado para qualquer tipo de usuario por padrao,
		// mas o metodo pode ser revogado numa role customizada. Sem
		// try/catch, isso derrubaria a tela inteira so por causa da
		// severidade das triggers -> cai para a paleta padrao do Zabbix.
		$settings = $this->getSeveritySettings();

		// --- Itens --------------------------------------------------------
		$items_raw = \API::Item()->get([
			'hostids'        => [$hostid],
			'webitems'       => true,
			'templated'      => null,
			'output'         => ['itemid', 'type', 'name', 'key_', 'delay', 'history',
			                     'trends', 'status', 'state', 'description', 'templateid'],
			'selectTriggers' => ['triggerid', 'description'],
			'sortfield'      => 'name'
		]);

		// Template de origem de cada item (ver resolveTemplateNames()).
		$item_tpl_names = $this->resolveTemplateNames('Item', array_column($items_raw, 'templateid'));

		$items = [];
		foreach ($items_raw as $it) {
			$trigger_titles = [];
			foreach (($it['triggers'] ?? []) as $t) {
				$trigger_titles[] = $t['description'];
			}
			$items[] = [
				'name'           => $it['name'],
				'key_'           => $it['key_'],
				'delay'          => $it['delay'],
				'history'        => $it['history'],
				'trends'         => $it['trends'],
				'description'    => $it['description'],
				'status'         => (int)$it['status'],
				'state'          => (int)$it['state'],
				'template'       => $item_tpl_names[$it['templateid']] ?? null,
				'triggers_count' => count($it['triggers'] ?? []),
				'triggers_list'  => $trigger_titles
			];
		}

		// --- Triggers -----------------------------------------------------
		$triggers_raw = \API::Trigger()->get([
			'hostids'           => [$hostid],
			'output'            => ['triggerid', 'description', 'expression', 'priority',
			                        'status', 'state', 'templateid'],
			'expandExpression'  => true,
			'expandDescription' => true,
			'sortfield'         => ['priority', 'description'],
			'sortorder'         => 'DESC'
		]);

		// Template de origem de cada trigger (ver resolveTemplateNames()).
		$trigger_tpl_names = $this->resolveTemplateNames('Trigger', array_column($triggers_raw, 'templateid'));

		$triggers = [];
		foreach ($triggers_raw as $tr) {
			$prio = (int)$tr['priority'];
			$triggers[] = [
				'description' => $tr['description'],
				'expression'  => $tr['expression'],
				'priority'    => $prio,
				'sev_name'    => $settings['severity_name_'.$prio] ?? null,
				'sev_color'   => $settings['severity_color_'.$prio] ?? null,
				'status'      => (int)$tr['status'],
				'state'       => (int)$tr['state'],
				'template'    => $trigger_tpl_names[$tr['templateid']] ?? null
			];
		}

		// --- Inventario (apenas campos preenchidos) -----------------------
		$inventory = [];
		if (!empty($host['inventory']) && is_array($host['inventory'])) {
			foreach ($host['inventory'] as $k => $v) {
				if ($k === 'hostid' || $k === 'inventory_mode') {
					continue;
				}
				if ($v !== null && trim((string)$v) !== '') {
					$inventory[$k] = $v;
				}
			}
		}

		// --- Macros -------------------------------------------------------
		$macros = [];
		foreach (($host['macros'] ?? []) as $m) {
			$macros[] = [
				'macro'       => $m['macro'],
				// Macros do tipo Secret/Vault nao retornam 'value' pela API.
				'value'       => array_key_exists('value', $m) ? $m['value'] : null,
				'is_secret'   => !array_key_exists('value', $m),
				'description' => $m['description'] ?? '',
				'automatic'   => (int)($m['automatic'] ?? 0)
			];
		}

		// --- Interfaces ---------------------------------------------------
		$iface_type = [1 => 'Agent', 2 => 'SNMP', 3 => 'IPMI', 4 => 'JMX'];
		$interfaces = [];
		foreach (($host['interfaces'] ?? []) as $if) {
			$interfaces[] = [
				'type'      => $iface_type[(int)$if['type']] ?? ('#'.$if['type']),
				'ip'        => $if['ip'] ?? '',
				'dns'       => $if['dns'] ?? '',
				'port'      => $if['port'] ?? '',
				'useip'     => (int)($if['useip'] ?? 1),
				'main'      => (int)($if['main'] ?? 0),
				'available' => (int)($if['available'] ?? 0),
				'error'     => $if['error'] ?? ''
			];
		}

		// --- Tags ---------------------------------------------------------
		$tags = [];
		foreach (($host['tags'] ?? []) as $t) {
			$tags[] = ['tag' => $t['tag'], 'value' => $t['value'] ?? ''];
		}

		// --- Groups / Templates -------------------------------------------
		$groups = [];
		foreach (($host['hostgroups'] ?? []) as $g) {
			$groups[] = $g['name'];
		}
		sort($groups, SORT_NATURAL | SORT_FLAG_CASE);

		$templates = [];
		foreach (($host['parentTemplates'] ?? []) as $tpl) {
			$templates[] = ['name' => $tpl['name'], 'uuid' => $tpl['uuid'] ?? ''];
		}

		return [
			'host'               => $host['host'],
			'name'               => $host['name'],
			'status'             => (int)$host['status'],
			'maintenance_status' => (int)$host['maintenance_status'],
			'description'        => $host['description'],
			'proxy'              => $proxy_name,
			'interfaces'         => $interfaces,
			'groups'             => $groups,
			'templates'          => $templates,
			'tags'               => $tags,
			'macros'             => $macros,
			'inventory'          => $inventory,
			'items'              => $items,
			'triggers'           => $triggers
		];
	}
}
